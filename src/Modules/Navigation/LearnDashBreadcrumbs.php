<?php
/**
 * Server-rendered, shared-step-aware LearnDash breadcrumbs.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;

defined( 'ABSPATH' ) || exit;

final class LearnDashBreadcrumbs implements ModuleInterface {
	private const SEPARATOR_MAX_LENGTH       = 8;
	private const DASHBOARD_LABEL_MAX_LENGTH = 60;

	/** @var array<string,mixed> */
	private $settings;
	/** @var FrontendAppearance */
	private $appearance;
	/** @var bool */
	private $outputs_registered = false;
	/** @var array<int,int[]> */
	private $course_steps_cache = array();

	public function __construct( array $settings ) {
		$separator = isset( $settings['separator'] ) && is_scalar( $settings['separator'] )
			? $this->bounded_text( (string) $settings['separator'], self::SEPARATOR_MAX_LENGTH )
			: '';
		$label     = isset( $settings['dashboard_label'] ) && is_scalar( $settings['dashboard_label'] )
			? $this->bounded_text( (string) $settings['dashboard_label'], self::DASHBOARD_LABEL_MAX_LENGTH )
			: '';

		$this->settings   = array(
			'separator'       => '' !== trim( $separator ) ? $separator : '›',
			'show_current'    => ! array_key_exists( 'show_current', $settings ) || ! empty( $settings['show_current'] ),
			'dashboard_page'  => isset( $settings['dashboard_page'] ) && is_scalar( $settings['dashboard_page'] )
				? absint( $settings['dashboard_page'] )
				: 0,
			'dashboard_label' => '' !== trim( $label ) ? $label : __( 'Dashboard', 'vital-addons-for-learndash' ),
		);
		$this->appearance = new FrontendAppearance( $settings, 'learndash-breadcrumbs' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( did_action( 'init' ) ) {
			$this->register_outputs();
			return;
		}

		add_action( 'init', array( $this, 'register_outputs' ), 20 );
	}

	/**
	 * Register the shortcode, dynamic block, and lazy style.
	 *
	 * @return void
	 */
	public function register_outputs() {
		if ( $this->outputs_registered ) {
			return;
		}

		$this->outputs_registered = true;
		add_shortcode( 'featurepack_breadcrumbs', array( $this, 'render_shortcode' ) );
		add_shortcode( 'vital_breadcrumbs', array( $this, 'render_shortcode' ) );

		FrontendAppearance::register_style();
		wp_register_style( 'lmscfp-breadcrumbs', LMSCFP_URL . 'assets/breadcrumbs.css', array( FrontendAppearance::STYLE_HANDLE ), AssetVersion::for_file( 'assets/breadcrumbs.css' ) );
		wp_register_script(
			'lmscfp-breadcrumbs-block',
			LMSCFP_URL . 'assets/breadcrumbs.js',
			array( 'wp-blocks', 'wp-components', 'wp-element', 'wp-i18n' ),
			LMSCFP_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-breadcrumbs-block', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}

		register_block_type(
			'lms-crafter-featurepack/learndash-breadcrumbs',
			array(
				'api_version'     => 3,
				'editor_script'   => 'lmscfp-breadcrumbs-block',
				'render_callback' => array( $this, 'render_block' ),
				'supports'        => array( 'html' => false ),
				'uses_context'    => array( 'postId' ),
			)
		);
	}

	/**
	 * @param array       $attributes Dynamic block attributes.
	 * @param string      $content Saved block content.
	 * @param object|null $block Parsed block instance.
	 * @return string
	 */
	public function render_block( $attributes = array(), $content = '', $block = null ) {
		$post_id = 0;
		if (
			is_object( $block )
			&& isset( $block->context )
			&& is_array( $block->context )
			&& isset( $block->context['postId'] )
			&& is_scalar( $block->context['postId'] )
		) {
			$post_id = absint( $block->context['postId'] );
		}

		return $this->render( $post_id, 0 );
	}

	/**
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $attributes = array() ) {
		$attributes = shortcode_atts(
			array(
				'post_id'   => 0,
				'course_id' => 0,
			),
			(array) $attributes,
			'featurepack_breadcrumbs'
		);

		$post_id   = is_scalar( $attributes['post_id'] ) ? absint( $attributes['post_id'] ) : 0;
		$course_id = is_scalar( $attributes['course_id'] ) ? absint( $attributes['course_id'] ) : 0;

		return $this->render( $post_id, $course_id );
	}

	/**
	 * Render one semantic breadcrumb trail.
	 *
	 * @param int $post_id Optional LearnDash post ID.
	 * @param int $course_id Optional shared-step course context.
	 * @return string
	 */
	public function render( $post_id = 0, $course_id = 0 ) {
		$post_id   = is_scalar( $post_id ) ? absint( $post_id ) : 0;
		$course_id = is_scalar( $course_id ) ? absint( $course_id ) : 0;
		$context   = $this->resolve_context( $post_id, $course_id );
		if ( empty( $context ) ) {
			return '';
		}

		$items = $this->build_items( $context );
		$items = apply_filters( 'lmscfp_breadcrumb_items', $items, $context );
		$items = $this->normalize_items( $items );
		if ( empty( $items ) ) {
			return '';
		}

		$list = '';
		foreach ( $items as $index => $item ) {
			$separator = $index > 0
				? '<span class="lmscfp-breadcrumbs__separator" aria-hidden="true">' . esc_html( $this->settings['separator'] ) . '</span>'
				: '';
			$content   = $item['current']
				? '<span aria-current="page">' . esc_html( $item['label'] ) . '</span>'
				: '<a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['label'] ) . '</a>';

			$list .= '<li class="lmscfp-breadcrumbs__item">' . $separator . $content . '</li>';
		}

		wp_enqueue_style( 'lmscfp-breadcrumbs' );

		return '<nav ' . $this->appearance->attributes( 'lmscfp-breadcrumbs' ) . ' aria-label="' . esc_attr__( 'Course breadcrumb', 'vital-addons-for-learndash' ) . '"><ol>' . $list . '</ol></nav>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
	}

	/**
	 * Resolve a valid LearnDash hierarchy context.
	 *
	 * @param int $post_id Optional post ID.
	 * @param int $course_id Optional course ID.
	 * @return array{post:\WP_Post,course:\WP_Post,parents:int[]}|array{}
	 */
	public function resolve_context( $post_id = 0, $course_id = 0 ) {
		$post_id   = is_scalar( $post_id ) ? absint( $post_id ) : 0;
		$course_id = is_scalar( $course_id ) ? absint( $course_id ) : 0;
		$post      = $post_id > 0 ? get_post( $post_id ) : get_queried_object();
		if (
			! is_a( $post, 'WP_Post' )
			|| ! in_array( $post->post_type, $this->supported_post_types(), true )
			|| 'publish' !== $post->post_status
		) {
			return array();
		}

		if ( 'sfwd-courses' === $post->post_type ) {
			$course_id = $post->ID;
		} elseif ( $course_id <= 0 && function_exists( 'learndash_get_course_id' ) ) {
			try {
				$resolved_course_id = learndash_get_course_id( $post->ID );
			} catch ( \Throwable $error ) {
				unset( $error );
				return array();
			}

			$course_id = is_scalar( $resolved_course_id ) ? absint( $resolved_course_id ) : 0;
		}

		$course = get_post( $course_id );
		if ( ! is_a( $course, 'WP_Post' ) || 'sfwd-courses' !== $course->post_type || 'publish' !== $course->post_status ) {
			return array();
		}

		if ( 'sfwd-courses' !== $post->post_type && ! $this->step_belongs_to_course( $post->ID, $course_id ) ) {
			return array();
		}

		$parents = array();
		if ( 'sfwd-courses' !== $post->post_type && function_exists( 'learndash_course_get_all_parent_step_ids' ) ) {
			try {
				$resolved_parents = learndash_course_get_all_parent_step_ids( $course_id, $post->ID );
			} catch ( \Throwable $error ) {
				unset( $error );
				return array();
			}

			foreach ( (array) $resolved_parents as $parent_id ) {
				$parent_id = is_scalar( $parent_id ) ? absint( $parent_id ) : 0;
				if (
					$parent_id <= 0
					|| $parent_id === $post->ID
					|| $parent_id === $course_id
					|| in_array( $parent_id, $parents, true )
				) {
					continue;
				}

				$parents[] = $parent_id;
			}
		}

		return array(
			'post'    => $post,
			'course'  => $course,
			'parents' => $parents,
		);
	}

	/**
	 * @param array{post:\WP_Post,course:\WP_Post,parents:int[]} $context Resolved hierarchy.
	 * @return array<int,array{label:string,url:string,current:bool}>
	 */
	private function build_items( array $context ) {
		$items = array(
			array(
				'label'   => __( 'Home', 'vital-addons-for-learndash' ),
				'url'     => home_url( '/' ),
				'current' => false,
			),
		);

		$dashboard = get_post( $this->settings['dashboard_page'] );
		if ( is_a( $dashboard, 'WP_Post' ) && 'page' === $dashboard->post_type && 'publish' === $dashboard->post_status ) {
			$dashboard_url = get_permalink( $dashboard->ID );
			if ( untrailingslashit( $dashboard_url ) !== untrailingslashit( home_url( '/' ) ) ) {
				$items[] = array(
					'label'   => $this->settings['dashboard_label'],
					'url'     => $dashboard_url,
					'current' => false,
				);
			}
		}

		$current_is_course = 'sfwd-courses' === $context['post']->post_type;
		$items[]           = array(
			'label'   => get_the_title( $context['course']->ID ),
			'url'     => $current_is_course ? '' : get_permalink( $context['course']->ID ),
			'current' => $current_is_course && $this->settings['show_current'],
		);

		if ( $current_is_course ) {
			return $this->settings['show_current'] ? $items : array_slice( $items, 0, -1 );
		}

		foreach ( $context['parents'] as $parent_id ) {
			$parent = get_post( $parent_id );
			if (
				! is_a( $parent, 'WP_Post' )
				|| ! in_array( $parent->post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
				|| 'publish' !== $parent->post_status
			) {
				continue;
			}

			$items[] = array(
				'label'   => get_the_title( $parent->ID ),
				'url'     => $this->step_permalink( $parent->ID, $context['course']->ID ),
				'current' => false,
			);
		}

		if ( $this->settings['show_current'] ) {
			$items[] = array(
				'label'   => get_the_title( $context['post']->ID ),
				'url'     => '',
				'current' => true,
			);
		}

		return $items;
	}

	/**
	 * Re-sanitize filtered items and keep only the final current-page marker.
	 *
	 * @param mixed $items Filtered items.
	 * @return array<int,array{label:string,url:string,current:bool}>
	 */
	private function normalize_items( $items ) {
		$candidates = array();
		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$label   = isset( $item['label'] ) && is_scalar( $item['label'] )
				? sanitize_text_field( (string) $item['label'] )
				: '';
			$current = ! empty( $item['current'] );
			$url     = isset( $item['url'] ) && is_scalar( $item['url'] )
				? esc_url_raw( (string) $item['url'] )
				: '';
			if ( '' === $label ) {
				continue;
			}

			$candidates[] = array(
				'label'   => $label,
				'url'     => $url,
				'current' => $current,
			);
		}

		$last_current = -1;
		foreach ( $candidates as $index => $item ) {
			if ( $item['current'] ) {
				$last_current = $index;
			}
		}

		$clean = array();
		foreach ( $candidates as $index => $item ) {
			$is_current = $index === $last_current;
			if ( ! $is_current && '' === $item['url'] ) {
				continue;
			}

			$clean[] = array(
				'label'   => $item['label'],
				'url'     => $is_current ? '' : $item['url'],
				'current' => $is_current,
			);
		}

		return $clean;
	}

	/**
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private function step_belongs_to_course( $step_id, $course_id ) {
		if ( ! function_exists( 'learndash_get_course_steps' ) ) {
			return false;
		}

		$course_id = absint( $course_id );
		$step_id   = absint( $step_id );
		if ( ! isset( $this->course_steps_cache[ $course_id ] ) ) {
			try {
				$step_ids = learndash_get_course_steps( $course_id, array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) );
			} catch ( \Throwable $error ) {
				unset( $error );
				return false;
			}

			$this->course_steps_cache[ $course_id ] = array_values(
				array_unique(
					array_map( 'absint', (array) $step_ids )
				)
			);
		}

		return in_array( $step_id, $this->course_steps_cache[ $course_id ], true );
	}

	/**
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @return string
	 */
	private function step_permalink( $step_id, $course_id ) {
		try {
			$permalink = function_exists( 'learndash_get_step_permalink' )
				? learndash_get_step_permalink( $step_id, $course_id )
				: get_permalink( $step_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return '';
		}

		return is_scalar( $permalink ) ? (string) $permalink : '';
	}

	/**
	 * @return string[]
	 */
	private function supported_post_types() {
		return array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' );
	}

	/**
	 * Keep direct runtime construction aligned with the saved settings schema.
	 *
	 * @param string $value Raw text.
	 * @param int    $maximum_length Character limit.
	 * @return string
	 */
	private function bounded_text( $value, $maximum_length ) {
		$value = sanitize_text_field( $value );

		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, $maximum_length )
			: substr( $value, 0, $maximum_length );
	}
}
