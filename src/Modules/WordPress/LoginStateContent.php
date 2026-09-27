<?php
/**
 * Server-rendered content visibility by authentication state.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Support\RenderedContentHtml;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class LoginStateContent implements ModuleInterface {
	/** @var bool */
	private $registered = false;

	/** @var bool */
	private $block_registered = false;

	/** @var bool */
	private $private_response_marked = false;

	public function __construct( array $settings ) {
		unset( $settings );
	}

	/** @return void */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		add_shortcode( 'featurepack_show', array( $this, 'render_shortcode' ) );
		add_shortcode( 'vital_show', array( $this, 'render_shortcode' ) );
		add_filter( 'pre_render_block', array( $this, 'pre_render_block' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'send_private_headers_action' ), 0 );
		if ( did_action( 'init' ) ) {
			$this->register_block();
		} else {
			add_action( 'init', array( $this, 'register_block' ) );
		}
	}

	/** @return void */
	public function send_private_headers_action() {
		$this->send_private_headers();
	}

	/**
	 * Match Uncanny's useful `for="loggedin"` and `for="loggedout"` behavior,
	 * while failing closed for missing or forged audience values so protected
	 * presentation content is never exposed by a typo.
	 *
	 * @param array  $attributes Shortcode attributes.
	 * @param string $content Nested content.
	 * @return string
	 */
	public function render_shortcode( $attributes = array(), $content = '' ) {
		$attributes = shortcode_atts(
			array( 'for' => '' ),
			is_array( $attributes ) ? $attributes : array(),
			'featurepack_show'
		);
		$state      = $this->normalize_state( $attributes['for'] );
		if ( '' === $state ) {
			return '';
		}

		$this->mark_private_response( 'runtime-output' );
		if ( ! $this->is_visible( $state ) ) {
			return '';
		}

		// Filter authored HTML before executing registered shortcodes, preserving their rendered forms.
		return wp_kses( do_shortcode( wp_kses_post( $this->string_value( $content ) ) ), RenderedContentHtml::allowed_html() );
	}

	/** @return void */
	public function register_block() {
		if ( $this->block_registered || ! function_exists( 'register_block_type' ) ) {
			return;
		}
		if ( class_exists( 'WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( 'lms-crafter-featurepack/login-state-content' ) ) {
			$this->block_registered = true;
			return;
		}

		wp_register_script(
			'lmscfp-login-state-content-block',
			LMSCFP_URL . 'assets/login-state-content-block.js',
			array( 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-element', 'wp-i18n' ),
			LMSCFP_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-login-state-content-block', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}

		$registered = register_block_type(
			'lms-crafter-featurepack/login-state-content',
			array(
				'api_version'     => 3,
				'editor_script'   => 'lmscfp-login-state-content-block',
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => array(
					'for' => array(
						'type'    => 'string',
						'default' => 'loggedin',
						'enum'    => array( 'loggedin', 'loggedout' ),
					),
				),
				'supports'        => array(
					'html' => false,
				),
			)
		);

		$this->block_registered = false !== $registered;
	}

	/**
	 * @param array  $attributes Block attributes.
	 * @param string $content Rendered inner blocks.
	 * @return string
	 */
	public function render_block( $attributes = array(), $content = '' ) {
		if ( ! is_array( $attributes ) ) {
			return '';
		}

		$state = $this->normalize_state( isset( $attributes['for'] ) ? $attributes['for'] : 'loggedin' );
		if ( '' === $state ) {
			return '';
		}

		$this->mark_private_response( 'runtime-output' );
		if ( ! $this->is_visible( $state ) ) {
			return '';
		}

		// Escape after child rendering, preserving only post HTML and declarative forms.
		return wp_kses( $this->string_value( $content ), RenderedContentHtml::allowed_html() );
	}

	/**
	 * Short-circuit a hidden Vital Addons block before WordPress renders any of
	 * its Inner Blocks. Returning an empty string here prevents nested dynamic
	 * callbacks, asset queues, remote requests, and other render-time side
	 * effects from running for the wrong audience.
	 *
	 * @param string|null   $pre_render   Earlier short-circuit result.
	 * @param array         $parsed_block Parsed block data.
	 * @param \WP_Block|null $parent_block Parent block when nested.
	 * @return string|null
	 */
	public function pre_render_block( $pre_render, $parsed_block, $parent_block = null ) {
		unset( $parent_block );
		if ( ! is_array( $parsed_block ) || ! isset( $parsed_block['blockName'] ) || 'lms-crafter-featurepack/login-state-content' !== $parsed_block['blockName'] ) {
			return $pre_render;
		}

		$attributes = isset( $parsed_block['attrs'] ) && is_array( $parsed_block['attrs'] ) ? $parsed_block['attrs'] : array();
		$state      = $this->normalize_state( isset( $attributes['for'] ) ? $attributes['for'] : 'loggedin' );
		if ( '' === $state ) {
			return '';
		}

		$this->mark_private_response( 'runtime-output' );
		return $this->is_visible( $state ) ? $pre_render : '';
	}

	/**
	 * Mark a singular page containing stored conditional content private before
	 * WordPress sends response headers. Runtime-injected shortcodes and blocks
	 * are covered independently by their render boundaries.
	 *
	 * @return bool Whether the current response received the private boundary.
	 */
	public function send_private_headers() {
		if ( ! $this->current_request_contains_conditional_content() ) {
			return false;
		}

		return $this->mark_private_response( 'stored-content' );
	}

	/** @param string $state Requested state. @return bool */
	private function is_visible( $state ) {
		if ( 'loggedin' === $state ) {
			return is_user_logged_in();
		}
		if ( 'loggedout' === $state ) {
			return ! is_user_logged_in();
		}
		return false;
	}

	/**
	 * @param mixed $state Requested audience state.
	 * @return string
	 */
	private function normalize_state( $state ) {
		if ( ! is_string( $state ) ) {
			return '';
		}

		$state = sanitize_key( $state );
		return in_array( $state, array( 'loggedin', 'loggedout' ), true ) ? $state : '';
	}

	/**
	 * @return bool
	 */
	private function current_request_contains_conditional_content() {
		if ( $this->is_system_request() || ! is_singular() ) {
			return false;
		}

		$post = get_queried_object();
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return false;
		}

		$source = is_string( $post->post_content ) ? $post->post_content : '';
		if ( '' === $source ) {
			return false;
		}

		$has_shortcode = function_exists( 'has_shortcode' ) && ( has_shortcode( $source, 'featurepack_show' ) || has_shortcode( $source, 'vital_show' ) );
		$has_block     = function_exists( 'has_block' ) && has_block( 'lms-crafter-featurepack/login-state-content', $source );

		return $has_shortcode || $has_block;
	}

	/**
	 * @param string $source Detection boundary exposed to cache integrations.
	 * @return bool
	 */
	private function mark_private_response( $source ) {
		if ( $this->private_response_marked ) {
			return true;
		}
		if ( $this->is_system_request() ) {
			return false;
		}

		$this->private_response_marked = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache interoperability constant.
			define( 'DONOTCACHEPAGE', true );
		}
		if ( function_exists( 'nocache_headers' ) && ( 'cli' === PHP_SAPI || ! headers_sent() ) ) {
			PrivateResponse::send_headers();
		}

		do_action(
			'lmscfp_login_state_content_private_response',
			array(
				'module_id'    => 'conditional-content-login-state',
				'personalized' => true,
				'source'       => 'stored-content' === $source ? 'stored-content' : 'runtime-output',
			)
		);

		return true;
	}

	/**
	 * @return bool
	 */
	private function is_system_request() {
		return is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| is_feed()
			|| is_embed()
			|| is_preview();
	}

	/**
	 * Convert only values that can safely represent rendered markup.
	 *
	 * @param mixed $value Potential shortcode or block content.
	 * @return string
	 */
	private function string_value( $value ) {
		return is_string( $value ) || is_numeric( $value ) ? (string) $value : '';
	}
}
