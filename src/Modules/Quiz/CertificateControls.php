<?php
/**
 * Earned-certificate list and LearnDash certificate-link controls.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Quiz;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Certificates\EarnedCertificateRepository;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use LMSCrafter\FeaturePack\Widgets\CertificateWidget;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

final class CertificateControls implements ModuleInterface {
	/** @var array<string,mixed> */
	private $settings;

	/** @var EarnedCertificateRepository */
	private $repository;
	/** @var FrontendAppearance */
	private $appearance;

	/** @var bool */
	private $outputs_registered = false;

	/** @var bool */
	private $registered = false;

	/** @var bool */
	private $widget_registered = false;

	/** @var bool */
	private $private_response_marked = false;

	public function __construct( array $settings, ?EarnedCertificateRepository $repository = null ) {
		$this->settings   = array(
			'show_courses'    => $this->boolean_setting( $settings, 'show_course_certificates', true, false ),
			'show_quizzes'    => $this->boolean_setting( $settings, 'show_quiz_certificates', true, false ),
			'show_groups'     => $this->boolean_setting( $settings, 'show_group_certificates', true, false ),
			'title_source'    => $this->choice_setting( $settings, 'title_source', array( 'source', 'certificate' ), 'source' ),
			'default_heading' => $this->text_setting( $settings, 'default_heading', '' ),
			'empty_message'   => $this->html_setting( $settings, 'empty_message', __( 'Complete courses to earn certificates.', 'vital-addons-for-learndash' ) ),
			'sort_by'         => $this->choice_setting( $settings, 'sort_by', array( 'date_earned', 'title' ), 'date_earned' ),
			'sort_order'      => strtoupper( $this->choice_setting( $settings, 'sort_order', array( 'asc', 'desc' ), 'desc' ) ),
			'open_new_tab'    => $this->boolean_setting( $settings, 'open_links_new_tab', true, true ),
		);
		$this->repository = null !== $repository ? $repository : new EarnedCertificateRepository();
		$this->appearance = new FrontendAppearance( $settings, 'certificate-display-link-controls' );
	}

	/**
	 * Register parity outputs and safe native-link handling.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		add_filter( 'learndash_certificate_html', array( $this, 'filter_native_certificate_html' ), 20, 3 );
		add_filter( 'ld_course_certificate', array( $this, 'filter_native_certificate_html' ), 20, 4 );
		// Modules load on init (priority 20), but WordPress fires widgets_init
		// from init priority 1. Hooking widgets_init at that point would never
		// run, so register straight away once it has already fired.
		if ( did_action( 'widgets_init' ) ) {
			$this->register_widget();
		} else {
			add_action( 'widgets_init', array( $this, 'register_widget' ) );
		}
		add_action( 'template_redirect', array( $this, 'send_private_headers_action' ), 0 );
		add_action( 'template_redirect', array( $this, 'render_group_certificate_pdf_action' ), 4 );

		if ( did_action( 'init' ) ) {
			$this->register_outputs();
			return;
		}

		add_action( 'init', array( $this, 'register_outputs' ), 20 );
	}

	/**
	 * WordPress action adapter for the early stored-content cache boundary.
	 *
	 * @return void
	 */
	public function send_private_headers_action() {
		$this->send_private_headers();
	}

	/**
	 * Stop LearnDash's group-certificate renderer from falling through to its
	 * disallowed response after a valid PDF has already been written.
	 *
	 * @return void
	 */
	public function render_group_certificate_pdf_action() {
		$this->prepare_native_course_or_quiz_pdf_response();

		if ( $this->render_group_certificate_pdf() ) {
			exit;
		}
	}

	/**
	 * Isolate potential native course and quiz PDF responses from outer HTML
	 * transformation buffers before LearnDash's priority-five handler runs.
	 *
	 * Vital Addons does not authorize or render these two branches. LearnDash
	 * remains solely responsible for the certificate assignment, current viewer,
	 * learner, nonce, completion, quiz attempt, and threshold decisions. A failed
	 * decision therefore still reaches LearnDash's native denial response.
	 *
	 * @return void
	 */
	private function prepare_native_course_or_quiz_pdf_response() {
		if (
			! function_exists( 'learndash_get_post_type_slug' )
			|| ! is_singular( learndash_get_post_type_slug( 'certificate' ) )
			|| empty( $_GET['cert-nonce'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- LearnDash owns verification at priority five.
			|| ! empty( $_GET['group_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The group branch uses Vital Addons's complete authorized renderer below.
		) {
			return;
		}

		$has_course = ! empty( $_GET['course_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only; LearnDash validates the value and nonce.
		$has_quiz   = ! empty( $_GET['quiz'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence only; LearnDash validates the value and nonce.
		if ( ! $has_course && ! $has_quiz ) {
			return;
		}

		$this->prepare_pdf_response();
	}

	/**
	 * Render one fully authorized native LearnDash group certificate request.
	 *
	 * LearnDash 5.1.9 does not terminate its group branch after TCPDF output,
	 * unlike its course and quiz branches. The trailing disallowed message
	 * corrupts the PDF cross-reference table and Chrome displays a blank page.
	 * This narrow early handler preserves LearnDash's post, assignment, group
	 * completion, viewer, impersonation, and nonce checks before rendering.
	 *
	 * @return bool Whether Vital Addons rendered the native PDF response.
	 */
	public function render_group_certificate_pdf() {
		if (
			! function_exists( 'learndash_get_post_type_slug' )
			|| ! function_exists( 'learndash_get_user_group_status' )
			|| ! function_exists( 'learndash_get_setting' )
			|| ! is_singular( learndash_get_post_type_slug( 'certificate' ) )
			|| empty( $_GET['group_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below against LearnDash's user-bound certificate action.
			|| empty( $_GET['cert-nonce'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below against LearnDash's user-bound certificate action.
		) {
			return false;
		}

		$group_id       = absint( wp_unslash( $_GET['group_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		$certificate_id = absint( get_queried_object_id() );
		$certificate    = get_post( $certificate_id );
		$group          = get_post( $group_id );
		$view_user_id   = get_current_user_id();
		if (
			$group_id <= 0
			|| $certificate_id <= 0
			|| $view_user_id <= 0
			|| ! $certificate instanceof \WP_Post
			|| ! $group instanceof \WP_Post
			|| learndash_get_post_type_slug( 'certificate' ) !== $certificate->post_type
			|| learndash_get_post_type_slug( 'group' ) !== $group->post_type
			|| absint( learndash_get_setting( $group_id, 'certificate' ) ) !== $certificate_id
		) {
			return false;
		}

		$can_view_others = ( function_exists( 'learndash_is_admin_user' ) && learndash_is_admin_user() )
			|| ( function_exists( 'learndash_is_group_leader_user' ) && learndash_is_group_leader_user() );
		$cert_user_id    = $view_user_id;
		if ( $can_view_others && ! empty( $_GET['user'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only after the viewer capability boundary.
			$cert_user_id = absint( wp_unslash( $_GET['user'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Covered by the certificate nonce below.
		}
		if ( $cert_user_id <= 0 ) {
			return false;
		}

		$nonce = sanitize_text_field( wp_unslash( $_GET['cert-nonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is the nonce value being verified.
		if (
			false === wp_verify_nonce( $nonce, $group_id . $cert_user_id . $view_user_id )
			|| 'completed' !== learndash_get_user_group_status( $group_id, $cert_user_id, true )
		) {
			return false;
		}

		$this->prepare_pdf_response();

		$original_user_id = $view_user_id;
		if ( $can_view_others && $cert_user_id !== $view_user_id ) {
			wp_set_current_user( $cert_user_id );
		}

		$args = array(
			'cert_id' => $certificate_id,
			'user_id' => $cert_user_id,
			'post_id' => $group_id,
		);

		try {
			if ( has_action( 'learndash_tcpdf_init' ) ) {
				do_action( 'learndash_tcpdf_init', $args );
				return true;
			}

			if ( ! function_exists( 'learndash_certificate_post_shortcode' ) && defined( 'LEARNDASH_LMS_PLUGIN_DIR' ) ) {
				$pdf_renderer = trailingslashit( LEARNDASH_LMS_PLUGIN_DIR ) . 'includes/ld-convert-post-pdf.php';
				if ( is_readable( $pdf_renderer ) ) {
					require_once $pdf_renderer;
				}
			}
			if ( ! function_exists( 'learndash_certificate_post_shortcode' ) ) {
				return false;
			}

			learndash_certificate_post_shortcode( $args );
			return true;
		} finally {
			if ( get_current_user_id() !== $original_user_id ) {
				wp_set_current_user( $original_user_id );
			}
		}
	}

	/**
	 * Keep HTML optimizers and page caches away from a binary PDF response.
	 *
	 * LearnDash creates its own output buffer for TCPDF. Removing any outer HTML
	 * transformation buffers first lets that PDF buffer flush directly to PHP's
	 * response stream without changing byte offsets in the PDF cross-reference
	 * table. CLI test runners keep their own capture buffers untouched.
	 *
	 * @return void
	 */
	private function prepare_pdf_response() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache interoperability constant.
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTMINIFY' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard optimizer interoperability constant.
			define( 'DONOTMINIFY', true );
		}

		if ( 'cli' === PHP_SAPI ) {
			return;
		}

		while ( ob_get_level() > 0 ) {
			$status = ob_get_status();
			if ( isset( $status['flags'] ) && 0 === ( $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				break;
			}
			if ( ! ob_end_clean() ) {
				break;
			}
		}
	}

	/**
	 * Mark a singular page containing the certificate shortcode or block private
	 * before WordPress sends response headers.
	 *
	 * @return bool Whether the response received private-cache protection.
	 */
	public function send_private_headers() {
		if ( ! $this->current_request_renders_certificates() ) {
			return false;
		}

		return $this->mark_private_response( 'stored-content' );
	}

	/**
	 * Register the shortcode and dynamic block once.
	 *
	 * @return void
	 */
	public function register_outputs() {
		if ( $this->outputs_registered ) {
			return;
		}

		$this->outputs_registered = true;
		add_shortcode( 'featurepack_certificates', array( $this, 'render_shortcode' ) );
		add_shortcode( 'vital_certificates', array( $this, 'render_shortcode' ) );

		FrontendAppearance::register_style();
		wp_register_style( 'lmscfp-certificates', LMSCFP_URL . 'assets/certificate-controls.css', array( FrontendAppearance::STYLE_HANDLE ), AssetVersion::for_file( 'assets/certificate-controls.css' ) );
		wp_register_script(
			'lmscfp-certificates-block',
			LMSCFP_URL . 'assets/certificate-controls.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
			LMSCFP_VERSION,
			true
		);
		wp_localize_script(
			'lmscfp-certificates-block',
			'lmscfpCertificateBlockConfig',
			array(
				'showCourses' => $this->settings['show_courses'],
				'showQuizzes' => $this->settings['show_quizzes'],
				'showGroups'  => $this->settings['show_groups'],
				'orderBy'     => $this->settings['sort_by'],
				'order'       => $this->settings['sort_order'],
			)
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-certificates-block', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}

		register_block_type(
			'lms-crafter-featurepack/earned-certificates',
			array(
				'api_version'     => 3,
				'editor_script'   => 'lmscfp-certificates-block',
				'render_callback' => array( $this, 'render_block' ),
				'supports'        => array(
					'html' => false,
				),
				'attributes'      => array(
					'heading'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'showCourses' => array(
						'type'    => 'boolean',
						'default' => $this->settings['show_courses'],
					),
					'showQuizzes' => array(
						'type'    => 'boolean',
						'default' => $this->settings['show_quizzes'],
					),
					'showGroups'  => array(
						'type'    => 'boolean',
						'default' => $this->settings['show_groups'],
					),
					'orderBy'     => array(
						'type'    => 'string',
						'default' => $this->settings['sort_by'],
					),
					'order'       => array(
						'type'    => 'string',
						'default' => $this->settings['sort_order'],
					),
				),
			)
		);
	}

	/**
	 * @return void
	 */
	public function register_widget() {
		if ( $this->widget_registered ) {
			return;
		}

		$this->widget_registered = true;
		$widget                  = new CertificateWidget( $this );
		register_widget( $widget );

		// WP_Widget_Factory registers widget instances from widgets_init at
		// priority 100. A widget added after that must register itself, or it
		// never appears under Appearance → Widgets or in the Customizer.
		if ( did_action( 'widgets_init' ) && ! doing_action( 'widgets_init' ) ) {
			$widget->_register();
		}
	}

	/**
	 * @param array $attributes Dynamic block attributes.
	 * @return string
	 */
	public function render_block( $attributes = array() ) {
		$attributes = is_array( $attributes ) ? $attributes : array();

		return $this->render_list(
			array(
				'title'               => isset( $attributes['heading'] ) && is_scalar( $attributes['heading'] ) ? (string) $attributes['heading'] : '',
				'course_certificates' => $this->block_visibility( $attributes, 'showCourses', $this->settings['show_courses'] ),
				'quiz_certificates'   => $this->block_visibility( $attributes, 'showQuizzes', $this->settings['show_quizzes'] ),
				'group_certificates'  => $this->block_visibility( $attributes, 'showGroups', $this->settings['show_groups'] ),
				'orderby'             => isset( $attributes['orderBy'] ) ? $attributes['orderBy'] : '',
				'order'               => isset( $attributes['order'] ) ? $attributes['order'] : '',
			)
		);
	}

	/**
	 * Match Uncanny's certificate shortcode controls with Vital Addons naming.
	 *
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $attributes = array() ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$attributes = shortcode_atts(
			array(
				'class'               => 'lmscfp-certificate-list',
				'title'               => $this->settings['default_heading'],
				'no-cert-message'     => $this->settings['empty_message'],
				'course_certificates' => $this->settings['show_courses'] ? 'show' : 'hide',
				'quiz_certificates'   => $this->settings['show_quizzes'] ? 'show' : 'hide',
				'group_certificates'  => $this->settings['show_groups'] ? 'show' : 'hide',
				'orderby'             => $this->settings['sort_by'],
				'order'               => $this->settings['sort_order'],
			),
			(array) $attributes,
			'featurepack_certificates'
		);

		return $this->render_list( $attributes );
	}

	/**
	 * Shared view used by shortcode, block, and classic widget.
	 *
	 * @param array $attributes View attributes.
	 * @return string
	 */
	public function render_list( array $attributes = array() ) {
		$this->mark_private_response( 'runtime-output' );

		if ( ! is_user_logged_in() ) {
			return '';
		}

		$attributes = shortcode_atts(
			array(
				'class'               => 'lmscfp-certificate-list',
				'title'               => '',
				'no-cert-message'     => $this->settings['empty_message'],
				'course_certificates' => $this->settings['show_courses'] ? 'show' : 'hide',
				'quiz_certificates'   => $this->settings['show_quizzes'] ? 'show' : 'hide',
				'group_certificates'  => $this->settings['show_groups'] ? 'show' : 'hide',
				'orderby'             => $this->settings['sort_by'],
				'order'               => $this->settings['sort_order'],
			),
			$attributes
		);

		$types = array(
			'course' => $this->visibility_attribute( $attributes['course_certificates'], $this->settings['show_courses'] ),
			'quiz'   => $this->visibility_attribute( $attributes['quiz_certificates'], $this->settings['show_quizzes'] ),
			'group'  => $this->visibility_attribute( $attributes['group_certificates'], $this->settings['show_groups'] ),
		);
		$items = $this->sort_items(
			$this->repository->find_current( $types ),
			$attributes['orderby'],
			$attributes['order']
		);

		$classes = $this->sanitize_classes( is_scalar( $attributes['class'] ) ? (string) $attributes['class'] : '' );
		$heading = is_scalar( $attributes['title'] ) ? sanitize_text_field( (string) $attributes['title'] ) : '';
		$output  = '<div ' . $this->appearance->attributes( $classes ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
		if ( '' !== $heading ) {
			$output .= '<h2 class="lmscfp-certificate-list__heading">' . esc_html( $heading ) . '</h2>';
		}

		if ( empty( $items ) ) {
			$empty_message = is_scalar( $attributes['no-cert-message'] )
				? wp_kses_post( (string) $attributes['no-cert-message'] )
				: $this->settings['empty_message'];
			$output       .= '<div class="lmscfp-certificate-list__empty">' . $empty_message . '</div>';
		} else {
			$output .= '<ul class="lmscfp-certificate-list__items">';
			foreach ( $items as $item ) {
				$label      = 'certificate' === $this->settings['title_source'] && '' !== trim( $item['certificate_title'] )
					? $item['certificate_title']
					: $item['source_title'];
				$link_attrs = $this->settings['open_new_tab'] ? ' target="_blank" rel="noopener noreferrer"' : '';
				$type_label = $this->type_label( $item['type'] );
				/* translators: 1: LearnDash item type, 2: course, quiz, or group title. */
				$aria_label = sprintf( __( '%1$s certificate for %2$s', 'vital-addons-for-learndash' ), $type_label, $item['source_title'] );
				$output    .= '<li class="lmscfp-certificate-list__item lmscfp-certificate-list__item--' . esc_attr( $item['type'] ) . '">';
				$output    .= '<a href="' . esc_url( $item['url'] ) . '" data-date-earned="' . esc_attr( $item['date_earned'] ) . '" aria-label="' . esc_attr( $aria_label ) . '"' . $link_attrs . '>';
				$output    .= '<span class="lmscfp-certificate-list__type" aria-hidden="true">' . esc_html( $type_label ) . '</span>';
				$output    .= '<span class="lmscfp-certificate-list__title">' . esc_html( $label ) . '</span>';
				$output    .= '<span class="lmscfp-certificate-list__action" aria-hidden="true">' . esc_html__( 'View certificate', 'vital-addons-for-learndash' ) . '</span>';
				$output    .= '<span class="lmscfp-certificate-list__arrow" aria-hidden="true">&rarr;</span>';
				$output    .= '</a>';
				$output    .= '</li>';
			}
			$output .= '</ul>';
		}
		$output .= '</div>';

		wp_enqueue_style( 'lmscfp-certificates' );
		return $output;
	}

	/**
	 * Apply the module's tab preference to LearnDash's native certificate links.
	 * PowerPack uses raw string replacement; the HTML processor preserves every
	 * existing attribute and adds the reverse-tabnabbing protections it omits.
	 *
	 * @param string $html LearnDash certificate HTML.
	 * @param mixed  ...$context Additional LearnDash hook context.
	 * @return string
	 */
	public function filter_native_certificate_html( $html, ...$context ) {
		unset( $context );
		if ( ! is_string( $html ) || '' === $html || ! class_exists( WP_HTML_Tag_Processor::class ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			if ( $this->settings['open_new_tab'] ) {
				$processor->set_attribute( 'target', '_blank' );
				$relations = preg_split( '/\s+/', strtolower( (string) $processor->get_attribute( 'rel' ) ), -1, PREG_SPLIT_NO_EMPTY );
				$relations = array_unique( array_merge( (array) $relations, array( 'noopener', 'noreferrer' ) ) );
				$processor->set_attribute( 'rel', implode( ' ', $relations ) );
			} else {
				$processor->remove_attribute( 'target' );
				$relations = preg_split( '/\s+/', strtolower( (string) $processor->get_attribute( 'rel' ) ), -1, PREG_SPLIT_NO_EMPTY );
				$relations = array_values( array_diff( (array) $relations, array( 'noopener', 'noreferrer' ) ) );
				if ( empty( $relations ) ) {
					$processor->remove_attribute( 'rel' );
				} else {
					$processor->set_attribute( 'rel', implode( ' ', array_unique( $relations ) ) );
				}
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * @param array<int,array<string,mixed>> $items Certificate items.
	 * @param string                         $order_by Sort field.
	 * @param string                         $order Sort direction.
	 * @return array<int,array<string,mixed>>
	 */
	private function sort_items( array $items, $order_by, $order ) {
		$order_by = is_scalar( $order_by ) ? sanitize_key( (string) $order_by ) : '';
		$order    = is_scalar( $order ) ? strtoupper( sanitize_key( (string) $order ) ) : '';
		$order_by = in_array( $order_by, array( 'title', 'date_earned' ), true ) ? $order_by : $this->settings['sort_by'];
		$order    = in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : $this->settings['sort_order'];

		usort(
			$items,
			function ( $first, $second ) use ( $order_by, $order ) {
				if ( 'title' === $order_by ) {
					$first_title  = 'certificate' === $this->settings['title_source'] ? $first['certificate_title'] : $first['source_title'];
					$second_title = 'certificate' === $this->settings['title_source'] ? $second['certificate_title'] : $second['source_title'];
					$result       = strcasecmp( $first_title, $second_title );
				} else {
					$result = $first['date_earned'] <=> $second['date_earned'];
					if ( 0 === $result ) {
						$result = strcasecmp( $first['source_title'], $second['source_title'] );
					}
				}

				return 'DESC' === $order ? -$result : $result;
			}
		);

		return $items;
	}

	/**
	 * @param string $classes User-entered class list.
	 * @return string
	 */
	private function sanitize_classes( $classes ) {
		$clean = array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', trim( $classes ) ) ) );
		if ( empty( $clean ) ) {
			$clean = array( 'lmscfp-certificate-list' );
		}

		if ( ! in_array( 'lmscfp-certificate-list', $clean, true ) ) {
			$clean[] = 'lmscfp-certificate-list';
		}

		return implode( ' ', array_unique( $clean ) );
	}

	/**
	 * @param string $type Certificate type.
	 * @return string
	 */
	private function type_label( $type ) {
		$labels = array(
			'course' => __( 'Course', 'vital-addons-for-learndash' ),
			'quiz'   => __( 'Quiz', 'vital-addons-for-learndash' ),
			'group'  => __( 'Group', 'vital-addons-for-learndash' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : __( 'LearnDash', 'vital-addons-for-learndash' );
	}

	/**
	 * Read one stored boolean without letting malformed values enable output.
	 *
	 * @param array  $settings Raw settings.
	 * @param string $key Setting key.
	 * @param bool   $fallback Missing-value fallback.
	 * @param bool   $malformed_fallback Invalid-value fallback.
	 * @return bool
	 */
	private function boolean_setting( array $settings, $key, $fallback, $malformed_fallback ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return $fallback;
		}

		$value = $settings[ $key ];
		if ( true === $value || 1 === $value || '1' === $value ) {
			return true;
		}
		if ( false === $value || 0 === $value || '0' === $value ) {
			return false;
		}

		return $malformed_fallback;
	}

	/**
	 * @param array<int|string,mixed> $settings Raw settings.
	 * @param string                  $key Setting key.
	 * @param string[]                $allowed Allowed values.
	 * @param string                  $fallback Safe fallback.
	 * @return string
	 */
	private function choice_setting( array $settings, $key, array $allowed, $fallback ) {
		if ( ! isset( $settings[ $key ] ) || ! is_scalar( $settings[ $key ] ) ) {
			return $fallback;
		}

		$value = sanitize_key( (string) $settings[ $key ] );
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * @param array<int|string,mixed> $settings Raw settings.
	 * @param string                  $key Setting key.
	 * @param string                  $fallback Safe fallback.
	 * @return string
	 */
	private function text_setting( array $settings, $key, $fallback ) {
		return isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] )
			? sanitize_text_field( (string) $settings[ $key ] )
			: $fallback;
	}

	/**
	 * @param array<int|string,mixed> $settings Raw settings.
	 * @param string                  $key Setting key.
	 * @param string                  $fallback Safe fallback.
	 * @return string
	 */
	private function html_setting( array $settings, $key, $fallback ) {
		return isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] )
			? wp_kses_post( (string) $settings[ $key ] )
			: $fallback;
	}

	/**
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param string              $key Attribute key.
	 * @param bool                $fallback Module fallback.
	 * @return string
	 */
	private function block_visibility( array $attributes, $key, $fallback ) {
		if ( ! array_key_exists( $key, $attributes ) || ! is_bool( $attributes[ $key ] ) ) {
			return $fallback ? 'show' : 'hide';
		}

		return $attributes[ $key ] ? 'show' : 'hide';
	}

	/**
	 * @param mixed $value Shortcode visibility value.
	 * @param bool  $fallback Module fallback.
	 * @return bool
	 */
	private function visibility_attribute( $value, $fallback ) {
		if ( ! is_scalar( $value ) ) {
			return $fallback;
		}

		$value = sanitize_key( (string) $value );
		if ( 'show' === $value ) {
			return true;
		}
		if ( 'hide' === $value ) {
			return false;
		}

		return $fallback;
	}

	/**
	 * Detect only stored singular content that directly contains Vital Addons's
	 * certificate shortcode or dynamic block. Runtime widgets, reusable blocks,
	 * and page-builder output are protected again when the renderer executes.
	 *
	 * @return bool
	 */
	private function current_request_renders_certificates() {
		if ( $this->is_system_request() || ! is_singular() ) {
			return false;
		}

		$post = get_queried_object();
		if ( ! is_a( $post, 'WP_Post' ) || ! is_string( $post->post_content ) || '' === $post->post_content ) {
			return false;
		}

		$has_shortcode = function_exists( 'has_shortcode' ) && ( has_shortcode( $post->post_content, 'featurepack_certificates' ) || has_shortcode( $post->post_content, 'vital_certificates' ) );
		$has_block     = function_exists( 'has_block' ) && has_block( 'lms-crafter-featurepack/earned-certificates', $post->post_content );

		return $has_shortcode || $has_block;
	}

	/**
	 * Apply one request-local private-cache boundary without exposing a user ID,
	 * certificate URL, or completion data to cache integrations.
	 *
	 * @param string $source Stored-content or runtime detection boundary.
	 * @return bool Whether the request received private-cache protection.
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
			'lmscfp_certificate_private_response',
			array(
				'module_id'    => 'certificate-display-link-controls',
				'personalized' => true,
				'source'       => 'stored-content' === $source ? 'stored-content' : 'runtime-output',
			)
		);

		return true;
	}

	/**
	 * Keep shared-cache headers away from normal system requests.
	 *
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
}
