<?php
/**
 * Track and render safe global or course-specific Resume Learning links.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;
use LMSCrafter\FeaturePack\Support\SiteScopedUserMeta;

defined( 'ABSPATH' ) || exit;

final class ResumeLearning implements ModuleInterface {
	public const META_KEY                = '_lmscfp_resume_learning';
	private const MAX_COURSES            = 50;
	private const BUTTON_TEXT_MAX_LENGTH = 60;

	/** @var array<string,mixed> */
	private $settings;
	/** @var ReadOnlyCourseAccess */
	private $access;
	/** @var FrontendAppearance */
	private $appearance;
	/** @var array<string,array<int>> */
	private $course_steps_cache = array();
	/** @var bool */
	private $outputs_registered = false;
	/** @var bool */
	private $private_response_marked = false;

	/**
	 * Return the Resume Learning key owned by the current site.
	 *
	 * @return string
	 */
	public static function meta_key() {
		return SiteScopedUserMeta::key( self::META_KEY );
	}

	public function __construct( array $settings, ?ReadOnlyCourseAccess $access = null ) {
		$button_text = isset( $settings['button_text'] ) && is_scalar( $settings['button_text'] )
			? $this->bounded_text( (string) $settings['button_text'], self::BUTTON_TEXT_MAX_LENGTH )
			: '';

		$this->settings   = array(
			'button_text'            => '' !== $button_text
				? $button_text
				: __( 'Resume learning', 'vital-addons-for-learndash' ),
			'show_step_title'        => $this->boolean_setting( $settings, 'show_step_title', true ),
			'hide_completed_courses' => $this->boolean_setting( $settings, 'hide_completed_courses', true ),
		);
		$this->access     = null !== $access ? $access : new ReadOnlyCourseAccess();
		$this->appearance = new FrontendAppearance( $settings, 'resume-learning-button' );
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'wp', array( $this, 'record_visit_action' ), 30 );
		add_action( 'template_redirect', array( $this, 'send_private_resume_headers_action' ), 0 );
		if ( did_action( 'init' ) ) {
			$this->register_outputs();
		} else {
			add_action( 'init', array( $this, 'register_outputs' ), 20 );
		}
		add_action( 'learndash_delete_user_data', array( $this, 'clear_all' ), 10, 1 );
		add_action( 'learndash_update_user_activity', array( $this, 'clear_reset_course' ), 10, 1 );
	}

	/**
	 * WordPress action adapter for the testable visit recorder.
	 *
	 * @return void
	 */
	public function record_visit_action() {
		$this->record_visit();
	}

	/**
	 * WordPress action adapter for the testable private-response detector.
	 *
	 * @return void
	 */
	public function send_private_resume_headers_action() {
		$this->send_private_resume_headers();
	}

	/**
	 * Mark a stored page containing a Resume shortcode or block private before
	 * WordPress sends response headers.
	 *
	 * @return bool Whether this request is protected from shared page caching.
	 */
	public function send_private_resume_headers() {
		if ( ! $this->current_request_renders_resume() ) {
			return false;
		}

		return $this->mark_private_response( 'stored-content' );
	}

	/**
	 * Enqueue the small scoped stylesheet only for an actual Resume control.
	 *
	 * WordPress prints styles enqueued during dynamic rendering through its late
	 * style pipeline. This keeps unrelated theme pages completely free of
	 * Vital Addons presentation assets, including pages where a stored Resume
	 * shortcode resolves to no visible destination.
	 *
	 * @return bool Whether the stylesheet was enqueued for a front-end response.
	 */
	public function enqueue_frontend_style() {
		if ( $this->is_system_request() ) {
			return false;
		}

		wp_enqueue_style( 'lmscfp-resume-learning' );
		return true;
	}

	/**
	 * Record only a canonical front-end LearnDash course or step visit.
	 *
	 * @return bool Whether the stored destination changed.
	 */
	public function record_visit() {
		if (
			$this->is_system_request()
			|| ! is_singular( $this->supported_post_types() )
		) {
			return false;
		}

		$step = get_queried_object();
		if ( ! is_a( $step, 'WP_Post' ) ) {
			return false;
		}

		if ( 'publish' !== $step->post_status ) {
			return false;
		}

		$course_id = 0;
		if ( 'sfwd-courses' === $step->post_type ) {
			$course_id = absint( $step->ID );
		} elseif ( function_exists( 'learndash_get_course_id' ) ) {
			try {
				$resolved_course = learndash_get_course_id( $step->ID );
				$course_id       = is_scalar( $resolved_course ) ? absint( $resolved_course ) : 0;
			} catch ( \Throwable $error ) {
				unset( $error );
				return false;
			}
		}

		return $this->remember_step( get_current_user_id(), absint( $step->ID ), $course_id );
	}

	/**
	 * Store one validated visit in a compact per-user record.
	 *
	 * Public for real WordPress integration coverage.
	 *
	 * @param int $user_id Learner ID.
	 * @param int $step_id Course/step ID.
	 * @param int $course_id Course ID.
	 * @return bool Whether the stored destination changed.
	 */
	public function remember_step( $user_id, $step_id, $course_id ) {
		$user_id   = $this->positive_id( $user_id );
		$step_id   = $this->positive_id( $step_id );
		$course_id = $this->positive_id( $course_id );
		$step      = get_post( $step_id );

		if (
			$user_id <= 0
			|| $course_id <= 0
			|| ! is_a( $step, 'WP_Post' )
			|| ! in_array( $step->post_type, $this->supported_post_types(), true )
			|| ! $this->destination_is_valid( $step_id, $course_id, $user_id )
		) {
			return false;
		}

		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			if ( $attempt > 0 ) {
				// A failed compare-and-swap means another request changed the
				// value; re-read it from the database, not the stale cache.
				wp_cache_delete( $user_id, 'user_meta' );
			}
			$stored    = get_user_meta( $user_id, self::meta_key(), true );
			$data      = $this->normalize_resume_data( $stored );
			$next_item = array(
				'step_id'    => $step_id,
				'course_id'  => $course_id,
				'visited_at' => time(),
			);
			$current   = $data['latest'];

			$same_latest = isset( $current['step_id'], $current['course_id'] ) && $step_id === $current['step_id'] && $course_id === $current['course_id'];
			$same_course = 'sfwd-courses' === $step->post_type
				|| (
					isset( $data['courses'][ $course_id ]['step_id'] )
					&& $step_id === (int) $data['courses'][ $course_id ]['step_id']
				);
			if ( $same_latest && $same_course ) {
				return false;
			}

			$data['latest'] = $next_item;
			if ( 'sfwd-courses' !== $step->post_type ) {
				$data['courses'][ $course_id ] = $next_item;
				$data['courses']               = $this->prune_courses( $data['courses'] );
			}

			if ( $this->compare_and_swap_data( $user_id, $stored, $data ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve a validated destination, falling back from stale/completed records.
	 *
	 * @param int $user_id Learner ID.
	 * @param int $course_id Optional course scope.
	 * @return array{step_id:int,course_id:int}|array{}
	 */
	public function resolve_destination( $user_id, $course_id = 0 ) {
		$user_id   = $this->positive_id( $user_id );
		$course_id = $this->positive_id( $course_id );
		if ( $user_id <= 0 ) {
			return array();
		}

		$data = $this->resume_data( $user_id );
		if ( $course_id > 0 ) {
			$candidate = isset( $data['courses'][ $course_id ] ) ? $data['courses'][ $course_id ] : array();
		} else {
			$candidate = isset( $data['latest'] ) ? $data['latest'] : array();
			$course_id = isset( $candidate['course_id'] ) ? absint( $candidate['course_id'] ) : 0;
		}

		if ( empty( $candidate ) || $course_id <= 0 ) {
			return array();
		}

		if ( $this->settings['hide_completed_courses'] && $this->course_is_complete( $user_id, $course_id ) ) {
			return array();
		}

		$step_id = isset( $candidate['step_id'] ) ? $this->positive_id( $candidate['step_id'] ) : 0;
		if ( $this->destination_is_valid( $step_id, $course_id, $user_id ) ) {
			$post_type = get_post_type( $step_id );
			if ( 'sfwd-courses' === $post_type || ! $this->step_is_complete( $user_id, $step_id, $course_id, $post_type ) ) {
				return array(
					'step_id'   => $step_id,
					'course_id' => $course_id,
				);
			}
		}

		if ( ! $this->course_is_accessible( $course_id, $user_id, $course_id ) ) {
			return array();
		}

		$fallback_id = $this->first_incomplete_step( $user_id, $course_id );
		if ( $fallback_id > 0 ) {
			return array(
				'step_id'   => $fallback_id,
				'course_id' => $course_id,
			);
		}

		return $this->destination_is_valid( $course_id, $course_id, $user_id )
			? array(
				'step_id'   => $course_id,
				'course_id' => $course_id,
			)
			: array();
	}

	/**
	 * Register shortcodes, block, and lazy front-end style.
	 *
	 * @return void
	 */
	public function register_outputs() {
		if ( $this->outputs_registered ) {
			return;
		}

		$this->outputs_registered = true;
		add_shortcode( 'featurepack_resume', array( $this, 'render_shortcode' ) );
		add_shortcode( 'vital_resume', array( $this, 'render_shortcode' ) );
		add_shortcode( 'featurepack_course_resume', array( $this, 'render_shortcode' ) );
		add_shortcode( 'vital_course_resume', array( $this, 'render_shortcode' ) );

		FrontendAppearance::register_style();
		wp_register_style( 'lmscfp-resume-learning', LMSCFP_URL . 'assets/resume-learning.css', array( FrontendAppearance::STYLE_HANDLE ), AssetVersion::for_file( 'assets/resume-learning.css' ) );
		wp_register_script(
			'lmscfp-resume-learning-block',
			LMSCFP_URL . 'assets/resume-learning.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
			LMSCFP_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-resume-learning-block', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}
		// The editor shows the module's "Show destination title" setting until a
		// block explicitly overrides it.
		wp_localize_script(
			'lmscfp-resume-learning-block',
			'lmscfpResumeLearningBlockConfig',
			array( 'showTitle' => $this->settings['show_step_title'] ? '1' : '0' )
		);

		register_block_type(
			'lms-crafter-featurepack/resume-learning',
			array(
				'api_version'     => 3,
				'editor_script'   => 'lmscfp-resume-learning-block',
				'render_callback' => array( $this, 'render_block' ),
				'supports'        => array( 'html' => false ),
				'attributes'      => array(
					'courseId'  => array(
						'type'    => 'integer',
						'default' => 0,
					),
					// No default: an untouched block follows the module setting,
					// exactly like the [featurepack_resume] shortcode.
					'showTitle' => array(
						'type' => 'boolean',
					),
				),
			)
		);
	}

	/**
	 * @param array $attributes Dynamic block attributes.
	 * @return string
	 */
	public function render_block( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$course_id  = isset( $attributes['courseId'] ) ? $this->positive_id( $attributes['courseId'] ) : 0;
		$shortcode  = array( 'course_id' => $course_id );
		if ( isset( $attributes['showTitle'] ) && is_bool( $attributes['showTitle'] ) ) {
			$shortcode['show_title'] = $attributes['showTitle'] ? 'yes' : 'no';
		}

		return $this->render_shortcode( $shortcode );
	}

	/**
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $attributes = array() ) {
		// This runtime boundary also covers widgets, reusable blocks, page builders,
		// and theme templates whose stored page content cannot be inspected early.
		$this->mark_private_response( 'runtime-output' );

		$attributes = is_array( $attributes ) ? $attributes : array();
		$attributes = shortcode_atts(
			array(
				'course_id'  => 0,
				'show_title' => $this->settings['show_step_title'] ? 'yes' : 'no',
				'url_only'   => 'no',
			),
			$attributes,
			'featurepack_resume'
		);

		$course_id   = isset( $attributes['course_id'] ) ? $this->positive_id( $attributes['course_id'] ) : 0;
		$destination = $this->resolve_destination( get_current_user_id(), $course_id );
		if ( empty( $destination ) ) {
			return '';
		}

		$current = get_queried_object();
		if ( is_a( $current, 'WP_Post' ) && (int) $current->ID === $destination['step_id'] ) {
			return '';
		}

		$url = $this->destination_url( $destination, get_current_user_id() );
		if ( '' === $url ) {
			return '';
		}
		if ( $this->attribute_is_yes( isset( $attributes['url_only'] ) ? $attributes['url_only'] : 'no' ) ) {
			return esc_url( $url );
		}

		$post = get_post( $destination['step_id'] );
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return '';
		}

		$title = is_scalar( $post->post_title ) ? (string) $post->post_title : '';
		if ( '' === trim( $title ) ) {
			return '';
		}

		try {
			$filtered_text = apply_filters( 'lmscfp_resume_learning_text', $this->settings['button_text'], $destination );
		} catch ( \Throwable $error ) {
			unset( $error );
			return '';
		}
		$button_text = is_scalar( $filtered_text ) ? $this->bounded_text( (string) $filtered_text, self::BUTTON_TEXT_MAX_LENGTH ) : '';
		if ( '' === $button_text ) {
			$button_text = $this->settings['button_text'];
		}
		$show_title = $this->attribute_is_yes( isset( $attributes['show_title'] ) ? $attributes['show_title'] : 'no' );
		/* translators: %s: LearnDash course or step title. */
		$aria_label = sprintf( __( 'Resume learning: %s', 'vital-addons-for-learndash' ), $title );
		$this->enqueue_frontend_style();

		return sprintf(
			'<a %1$s href="%2$s" aria-label="%3$s"><span class="lmscfp-resume-button__label">%4$s</span>%5$s</a>',
			$this->appearance->attributes( 'lmscfp-resume-button' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
			esc_url( $url ),
			esc_attr( $aria_label ),
			esc_html( $button_text ),
			$show_title ? '<span class="lmscfp-resume-button__title">' . esc_html( $title ) . '</span>' : ''
		);
	}

	/**
	 * Clear every Vital Addons resume record when LearnDash clears user data.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function clear_all( $user_id ) {
		$user_id = $this->positive_id( $user_id );
		if ( $user_id > 0 ) {
			delete_user_meta( $user_id, self::meta_key() );
		}
	}

	/**
	 * Remove one course destination after a LearnDash course-progress reset.
	 *
	 * @param array $activity Activity payload.
	 * @return void
	 */
	public function clear_reset_course( $activity ) {
		if (
			! is_array( $activity )
			|| 'course' !== ( isset( $activity['activity_type'] ) ? $activity['activity_type'] : '' )
			|| 'update' !== ( isset( $activity['activity_action'] ) ? $activity['activity_action'] : '' )
			|| ! isset( $activity['activity_meta'] )
			|| ! is_array( $activity['activity_meta'] )
			|| ! array_key_exists( 'steps_completed', $activity['activity_meta'] )
			|| ! is_scalar( $activity['activity_meta']['steps_completed'] )
			|| 0 !== (int) $activity['activity_meta']['steps_completed']
		) {
			return;
		}

		$user_id   = isset( $activity['user_id'] ) ? $this->positive_id( $activity['user_id'] ) : 0;
		$course_id = isset( $activity['course_id'] ) ? $this->positive_id( $activity['course_id'] ) : 0;
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return;
		}

		for ( $attempt = 0; $attempt < 3; ++$attempt ) {
			if ( $attempt > 0 ) {
				wp_cache_delete( $user_id, 'user_meta' );
			}
			$stored = get_user_meta( $user_id, self::meta_key(), true );
			$data   = $this->normalize_resume_data( $stored );
			if ( ! isset( $data['courses'][ $course_id ] ) && ( empty( $data['latest']['course_id'] ) || $course_id !== (int) $data['latest']['course_id'] ) ) {
				return;
			}

			unset( $data['courses'][ $course_id ] );
			if ( isset( $data['latest']['course_id'] ) && $course_id === (int) $data['latest']['course_id'] ) {
				$data['latest'] = $this->latest_course_item( $data['courses'] );
			}

			if ( empty( $data['latest'] ) && empty( $data['courses'] ) ) {
				if ( $this->compare_and_delete_data( $user_id, $stored ) ) {
					return;
				}
				continue;
			}

			if ( $this->compare_and_swap_data( $user_id, $stored, $data ) ) {
				return;
			}
		}
	}

	/**
	 * @return string[]
	 */
	private function supported_post_types() {
		return array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' );
	}

	/**
	 * @param int $user_id User ID.
	 * @return array{latest:array,courses:array}
	 */
	private function resume_data( $user_id ) {
		return $this->normalize_resume_data( get_user_meta( $this->positive_id( $user_id ), self::meta_key(), true ) );
	}

	/**
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @param int $resource_id Course or step ID used for the LearnDash access filter.
	 * @return bool
	 */
	private function course_is_accessible( $course_id, $user_id, $resource_id = 0 ) {
		try {
			return $this->access->has_access( $course_id, $user_id, $resource_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function destination_is_valid( $step_id, $course_id, $user_id ) {
		$step_id   = $this->positive_id( $step_id );
		$course_id = $this->positive_id( $course_id );
		$user_id   = $this->positive_id( $user_id );
		$post_type = get_post_type( $step_id );
		if (
			$step_id <= 0
			|| $course_id <= 0
			|| $user_id <= 0
			|| ! in_array( $post_type, $this->supported_post_types(), true )
			|| 'publish' !== get_post_status( $step_id )
			|| ! $this->course_is_accessible( $course_id, $user_id, $step_id )
		) {
			return false;
		}

		if ( 'sfwd-courses' === $post_type ) {
			return $step_id === $course_id;
		}

		$course_steps = $this->course_steps( $course_id, $user_id );
		if ( ! in_array( $step_id, $course_steps, true ) ) {
			return false;
		}

		try {
			if ( ! $this->access->is_step_released( $step_id, $course_id, $user_id ) ) {
				return false;
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		if ( $this->step_is_complete( $user_id, $step_id, $course_id, $post_type ) ) {
			return true;
		}

		if ( ! function_exists( 'learndash_lesson_progression_enabled' ) || ! learndash_lesson_progression_enabled( $course_id ) ) {
			return true;
		}

		try {
			$previous = function_exists( 'learndash_user_progress_get_previous_incomplete_step' )
				? learndash_user_progress_get_previous_incomplete_step( $user_id, $course_id, $step_id )
				: $step_id;
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		$previous_incomplete = is_scalar( $previous ) ? absint( $previous ) : $step_id;
		$accessible          = 0 === $previous_incomplete;

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this public compatibility hook.
			return (bool) apply_filters( 'learndash_previous_step_completed', $accessible, $step_id, $user_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private function course_is_complete( $user_id, $course_id ) {
		if ( ! function_exists( 'learndash_user_get_course_progress' ) ) {
			return false;
		}

		try {
			$progress = learndash_user_get_course_progress( $user_id, $course_id, 'legacy' );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		if ( ! is_array( $progress ) ) {
			return false;
		}

		if ( isset( $progress['status'] ) && is_scalar( $progress['status'] ) && 'completed' === strtolower( (string) $progress['status'] ) ) {
			return true;
		}

		$total     = isset( $progress['total'] ) && is_scalar( $progress['total'] ) ? absint( $progress['total'] ) : 0;
		$completed = isset( $progress['completed'] ) && is_scalar( $progress['completed'] ) ? absint( $progress['completed'] ) : 0;

		return $total > 0 && $completed >= $total;
	}

	/**
	 * Find the first accessible incomplete step in LearnDash's canonical course order.
	 *
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return int
	 */
	private function first_incomplete_step( $user_id, $course_id ) {
		foreach ( $this->course_steps( $course_id, $user_id ) as $step_id ) {
			$post_type = get_post_type( $step_id );
			if ( $this->destination_is_valid( $step_id, $course_id, $user_id ) && ! $this->step_is_complete( $user_id, $step_id, $course_id, $post_type ) ) {
				return $step_id;
			}
		}

		return 0;
	}

	/**
	 * @param int    $user_id User ID.
	 * @param int    $step_id Step ID.
	 * @param int    $course_id Course ID.
	 * @param string $post_type Step post type.
	 * @return bool
	 */
	private function step_is_complete( $user_id, $step_id, $course_id, $post_type ) {
		try {
			if ( 'sfwd-lessons' === $post_type && function_exists( 'learndash_is_lesson_complete' ) ) {
				return (bool) learndash_is_lesson_complete( $user_id, $step_id, $course_id );
			}
			if ( 'sfwd-topic' === $post_type && function_exists( 'learndash_is_topic_complete' ) ) {
				return (bool) learndash_is_topic_complete( $user_id, $step_id, $course_id );
			}
			if ( 'sfwd-quiz' === $post_type && function_exists( 'learndash_is_quiz_complete' ) ) {
				return (bool) learndash_is_quiz_complete( $user_id, $step_id, $course_id );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			return true;
		}

		return false;
	}

	/**
	 * Return the published steps visible to this learner in canonical course order.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return array<int>
	 */
	private function course_steps( $course_id, $user_id ) {
		$cache_key = $course_id . ':' . $user_id;
		if ( array_key_exists( $cache_key, $this->course_steps_cache ) ) {
			return $this->course_steps_cache[ $cache_key ];
		}

		$steps = array();
		try {
			if ( function_exists( 'learndash_course_get_linear_step_ids' ) ) {
				$steps = learndash_course_get_linear_step_ids( $course_id, $user_id );
			} elseif ( function_exists( 'learndash_get_course_steps' ) ) {
				$steps = learndash_get_course_steps( $course_id, array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			$steps = array();
		}

		$normalized = array();
		foreach ( is_array( $steps ) ? $steps : array() as $step_id ) {
			$step_id = $this->positive_id( $step_id );
			if ( $step_id > 0 && ! in_array( $step_id, $normalized, true ) ) {
				$normalized[] = $step_id;
			}
		}

		$this->course_steps_cache[ $cache_key ] = $normalized;

		return $normalized;
	}

	/**
	 * Normalize a potentially old or corrupted stored record into the bounded schema.
	 *
	 * @param mixed $stored Stored user-meta value.
	 * @return array{latest:array,courses:array}
	 */
	private function normalize_resume_data( $stored ) {
		$stored  = is_array( $stored ) ? $stored : array();
		$latest  = isset( $stored['latest'] ) ? $this->normalize_item( $stored['latest'] ) : array();
		$courses = array();
		$seen    = 0;

		if ( isset( $stored['courses'] ) && is_array( $stored['courses'] ) ) {
			foreach ( $stored['courses'] as $item ) {
				if ( ++$seen > self::MAX_COURSES * 2 ) {
					break;
				}

				$item = $this->normalize_item( $item );
				if ( ! empty( $item ) ) {
					$courses[ $item['course_id'] ] = $item;
				}
			}
		}

		return array(
			'latest'  => $latest,
			'courses' => $this->prune_courses( $courses ),
		);
	}

	/**
	 * @param mixed $item Candidate stored visit.
	 * @return array{step_id:int,course_id:int,visited_at:int}|array{}
	 */
	private function normalize_item( $item ) {
		if ( ! is_array( $item ) ) {
			return array();
		}

		$step_id   = isset( $item['step_id'] ) ? $this->positive_id( $item['step_id'] ) : 0;
		$course_id = isset( $item['course_id'] ) ? $this->positive_id( $item['course_id'] ) : 0;
		$visited   = isset( $item['visited_at'] ) ? $this->positive_id( $item['visited_at'] ) : 0;
		if ( $step_id <= 0 || $course_id <= 0 ) {
			return array();
		}

		return array(
			'step_id'    => $step_id,
			'course_id'  => $course_id,
			'visited_at' => min( $visited, time() ),
		);
	}

	/**
	 * Commit a record only if another request has not replaced its previous value.
	 *
	 * @param int   $user_id User ID.
	 * @param mixed $previous Previous raw user-meta value.
	 * @param array $data New normalized record.
	 * @return bool
	 */
	private function compare_and_swap_data( $user_id, $previous, array $data ) {
		if ( '' === $previous || null === $previous ) {
			if ( function_exists( 'add_user_meta' ) ) {
				return false !== add_user_meta( $user_id, self::meta_key(), $data, true );
			}

			return false !== update_user_meta( $user_id, self::meta_key(), $data );
		}

		return false !== update_user_meta( $user_id, self::meta_key(), $data, $previous );
	}

	/**
	 * Delete a record only if another request has not replaced it.
	 *
	 * @param int   $user_id User ID.
	 * @param mixed $previous Previous raw user-meta value.
	 * @return bool
	 */
	private function compare_and_delete_data( $user_id, $previous ) {
		if ( '' === $previous || null === $previous ) {
			return true;
		}

		return (bool) delete_user_meta( $user_id, self::meta_key(), $previous );
	}

	/**
	 * Resolve and filter one safe escaped destination URL.
	 *
	 * @param array{step_id:int,course_id:int} $destination Validated destination.
	 * @param int                              $user_id User ID.
	 * @return string
	 */
	private function destination_url( array $destination, $user_id ) {
		try {
			$url = function_exists( 'learndash_get_step_permalink' )
				? learndash_get_step_permalink( $destination['step_id'], $destination['course_id'] )
				: get_permalink( $destination['step_id'] );
			$url = apply_filters( 'lmscfp_resume_learning_url', $url, $destination, $user_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return '';
		}

		return is_scalar( $url ) ? esc_url_raw( (string) $url ) : '';
	}

	/**
	 * @param array  $settings Raw module settings.
	 * @param string $key Setting key.
	 * @param bool   $fallback Safe fallback.
	 * @return bool
	 */
	private function boolean_setting( array $settings, $key, $fallback ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return $fallback;
		}

		$value = $settings[ $key ];
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return $fallback;
		}

		$value = strtolower( trim( (string) $value ) );
		if ( in_array( $value, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( '', '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}

		return $fallback;
	}

	/**
	 * @param mixed $value Shortcode or block value.
	 * @return bool
	 */
	private function attribute_is_yes( $value ) {
		if ( true === $value || 1 === $value ) {
			return true;
		}

		return is_scalar( $value ) && in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * @param mixed $value Candidate identifier or timestamp.
	 * @return int
	 */
	private function positive_id( $value ) {
		return is_scalar( $value ) ? absint( $value ) : 0;
	}

	/**
	 * Keep direct construction and developer-filter output aligned with the schema.
	 *
	 * @param string $value Raw text.
	 * @param int    $maximum_length Character limit.
	 * @return string
	 */
	private function bounded_text( $value, $maximum_length ) {
		$value = trim( sanitize_text_field( $value ) );

		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, $maximum_length )
			: substr( $value, 0, $maximum_length );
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
	 * Whether the current singular post stores a Vital Addons Resume output.
	 *
	 * Runtime-injected output is covered independently in render_shortcode().
	 *
	 * @return bool
	 */
	private function current_request_renders_resume() {
		if ( $this->is_system_request() || ! is_singular() ) {
			return false;
		}

		$post = get_queried_object();
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return false;
		}

		$source = (string) $post->post_content;
		if ( '' === $source ) {
			return false;
		}

		$has_shortcode = function_exists( 'has_shortcode' )
			&& (
				( has_shortcode( $source, 'featurepack_resume' ) || has_shortcode( $source, 'vital_resume' ) )
				|| ( has_shortcode( $source, 'featurepack_course_resume' ) || has_shortcode( $source, 'vital_course_resume' ) )
			);
		$has_block     = function_exists( 'has_block' )
			&& has_block( 'lms-crafter-featurepack/resume-learning', $source );

		return $has_shortcode || $has_block;
	}

	/**
	 * Apply one request-local cache boundary without exposing learner identity.
	 *
	 * @param string $source Detection boundary used by cache integrations.
	 * @return bool Whether this request is protected from shared page caching.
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
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant consumed by supported cache products.
		}
		if ( function_exists( 'nocache_headers' ) && ( 'cli' === PHP_SAPI || ! headers_sent() ) ) {
			PrivateResponse::send_headers();
		}

		do_action(
			'lmscfp_resume_learning_private_response',
			array(
				'module_id'    => 'resume-learning-button',
				'personalized' => true,
				'source'       => in_array( $source, array( 'stored-content', 'runtime-output' ), true ) ? $source : 'runtime-output',
			)
		);

		return true;
	}

	/**
	 * @param array $courses Per-course items.
	 * @return array
	 */
	private function prune_courses( array $courses ) {
		uasort(
			$courses,
			static function ( $left, $right ) {
				$left_time  = is_array( $left ) && isset( $left['visited_at'] ) && is_scalar( $left['visited_at'] ) ? absint( $left['visited_at'] ) : 0;
				$right_time = is_array( $right ) && isset( $right['visited_at'] ) && is_scalar( $right['visited_at'] ) ? absint( $right['visited_at'] ) : 0;
				return $right_time <=> $left_time;
			}
		);

		return array_slice( $courses, 0, self::MAX_COURSES, true );
	}

	/**
	 * @param array $courses Per-course items.
	 * @return array
	 */
	private function latest_course_item( array $courses ) {
		$courses = $this->prune_courses( $courses );
		return empty( $courses ) ? array() : reset( $courses );
	}
}
