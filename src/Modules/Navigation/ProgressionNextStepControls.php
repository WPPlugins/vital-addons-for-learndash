<?php
/**
 * Safe, non-persistent controls for LearnDash next-step navigation.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;

defined( 'ABSPATH' ) || exit;

final class ProgressionNextStepControls implements ModuleInterface {
	/** @var string */
	const STYLE_HANDLE = 'lmscfp-next-step-controls';

	/** @var array<string,mixed> */
	private $settings;

	/** @var ReadOnlyCourseAccess */
	private $access;

	public function __construct( array $settings ) {
		$visibility = isset( $settings['next_link_visibility'] ) && is_string( $settings['next_link_visibility'] )
			? sanitize_key( $settings['next_link_visibility'] )
			: 'native';

		$this->settings = array(
			'next_link_visibility'       => in_array( $visibility, array( 'native', 'hide', 'administrators', 'enrolled' ), true ) ? $visibility : 'native',
			'final_topic_to_lesson_quiz' => $this->boolean_setting( $settings, 'final_topic_to_lesson_quiz', true ),
			'quiz_to_next_step'          => $this->boolean_setting( $settings, 'quiz_to_next_step', true ),
			'administrator_override'     => $this->boolean_setting( $settings, 'administrator_override', false ),
		);
		$this->access   = new ReadOnlyCourseAccess();
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( 'native' !== $this->settings['next_link_visibility'] ) {
			add_filter( 'learndash_show_next_link', array( $this, 'filter_classic_next_link' ), 50, 3 );
			add_filter( 'learndash_template_progression_step_next_url', array( $this, 'filter_modern_next_url' ), 50, 3 );
		}

		if ( 'hide' === $this->settings['next_link_visibility'] ) {
			add_filter( 'body_class', array( $this, 'add_hide_marker_class' ), 20, 1 );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_hide_bridge_style' ), 20 );
		}

		if ( $this->settings['administrator_override'] ) {
			add_filter( 'learndash_course_progression_enabled', array( $this, 'filter_progression_enabled' ), 50, 2 );
		}

		if ( $this->settings['final_topic_to_lesson_quiz'] || $this->settings['quiz_to_next_step'] ) {
			add_filter( 'learndash_course_step_completion_url', array( $this, 'filter_completion_url' ), 50, 3 );
		}
	}

	/**
	 * Mark only real public LearnDash step pages that need the theme bridge.
	 *
	 * LearnDash's stock Classic, LD30, and Modern templates honor the native
	 * visibility filters above. BuddyBoss 2.x can still print its separate
	 * header-level Next anchor for Free form courses after those filters return
	 * false. The namespaced marker keeps the narrow fallback isolated from every
	 * unrelated theme header or navigation element.
	 *
	 * @param mixed $classes Existing body classes.
	 * @return mixed
	 */
	public function add_hide_marker_class( $classes ) {
		if ( ! is_array( $classes ) || ! $this->is_public_step_page() ) {
			return $classes;
		}

		if ( ! in_array( 'lmscfp-next-step-hide', $classes, true ) ) {
			$classes[] = 'lmscfp-next-step-hide';
		}

		return $classes;
	}

	/**
	 * Load the exact theme-override bridge only on a managed step request.
	 *
	 * @return void
	 */
	public function enqueue_hide_bridge_style() {
		if ( ! $this->is_public_step_page() ) {
			return;
		}

		wp_register_style(
			self::STYLE_HANDLE,
			LMSCFP_URL . 'assets/next-step-controls.css',
			array(),
			AssetVersion::for_file( 'assets/next-step-controls.css' )
		);
		wp_enqueue_style( self::STYLE_HANDLE );
	}

	/**
	 * Control the Classic/LD30 next-link flag without producing a broken destination.
	 *
	 * @param bool $show Whether LearnDash would show the link.
	 * @param int  $user_id User ID.
	 * @param int  $step_id Current step ID.
	 * @return bool
	 */
	public function filter_classic_next_link( $show, $user_id, $step_id ) {
		if ( 'hide' === $this->settings['next_link_visibility'] ) {
			return false;
		}

		$show = $this->boolean_value( $show );
		if ( $show || 'native' === $this->settings['next_link_visibility'] ) {
			return $show;
		}

		$user_id = is_scalar( $user_id ) ? absint( $user_id ) : 0;
		$step_id = is_scalar( $step_id ) ? absint( $step_id ) : 0;
		try {
			$course = function_exists( 'learndash_get_course_id' ) ? learndash_get_course_id( $step_id ) : 0;
		} catch ( \Throwable $error ) {
			unset( $error );
			$course = 0;
		}
		$course_id = is_scalar( $course ) ? absint( $course ) : 0;
		if ( ! $this->audience_matches( $this->settings['next_link_visibility'], $user_id, $course_id ) ) {
			return false;
		}

		return '' !== $this->resolve_next_step_url( $step_id, $course_id, $user_id, true );
	}

	/**
	 * Control the LearnDash Modern next URL. An empty URL is its visibility switch.
	 *
	 * @param string $url Native next URL.
	 * @param object $step_model LearnDash step model.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public function filter_modern_next_url( $url, $step_model, $user_id ) {
		if ( 'hide' === $this->settings['next_link_visibility'] ) {
			return '';
		}

		$url = is_string( $url ) ? $url : '';
		if ( '' !== $url || 'native' === $this->settings['next_link_visibility'] ) {
			return $url;
		}

		$user_id   = is_scalar( $user_id ) ? absint( $user_id ) : 0;
		$step_id   = $this->model_id( $step_model );
		$course    = $this->model_course( $step_model );
		$course_id = $this->model_id( $course );
		if ( $course_id <= 0 && function_exists( 'learndash_get_course_id' ) ) {
			try {
				$resolved  = learndash_get_course_id( $step_id );
				$course_id = is_scalar( $resolved ) ? absint( $resolved ) : 0;
			} catch ( \Throwable $error ) {
				unset( $error );
				$course_id = 0;
			}
		}

		if ( ! $this->audience_matches( $this->settings['next_link_visibility'], $user_id, $course_id ) ) {
			return '';
		}

		return $this->resolve_next_step_url( $step_id, $course_id, $user_id, true );
	}

	/**
	 * Disable only the current request's progression check for an access-authorized administrator.
	 *
	 * This never writes the course's stored progression setting.
	 *
	 * @param bool $enabled Whether linear progression is enabled.
	 * @param int  $course_id Course ID.
	 * @return bool
	 */
	public function filter_progression_enabled( $enabled, $course_id ) {
		$enabled   = $this->boolean_value( $enabled );
		$course_id = is_scalar( $course_id ) ? absint( $course_id ) : 0;
		if ( ! $enabled || $course_id <= 0 || $this->is_system_request() ) {
			return $enabled;
		}

		$user_id = get_current_user_id();
		if (
			$user_id > 0
			&& ( user_can( $user_id, 'manage_options' ) || is_super_admin( $user_id ) )
			&& $this->course_is_accessible( $course_id, $user_id, $course_id )
		) {
			return false;
		}

		return $enabled;
	}

	/**
	 * Repair only an empty LearnDash completion destination.
	 *
	 * Current LearnDash versions already calculate parent requirements, the next valid
	 * step, and course completion correctly. A non-empty native URL is authoritative.
	 *
	 * @param string $url Native completion URL.
	 * @param int    $step_id Completed step ID.
	 * @param int    $course_id Course ID.
	 * @return string
	 */
	public function filter_completion_url( $url, $step_id, $course_id ) {
		$url       = is_string( $url ) ? $url : '';
		$step_id   = is_scalar( $step_id ) ? absint( $step_id ) : 0;
		$course_id = is_scalar( $course_id ) ? absint( $course_id ) : 0;

		if ( '' !== $url || ! $this->valid_step_context( $step_id, $course_id ) ) {
			return $url;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! $this->course_is_accessible( $course_id, $user_id, $step_id ) ) {
			return $url;
		}

		$step_type = get_post_type( $step_id );
		if ( 'sfwd-topic' === $step_type && $this->settings['final_topic_to_lesson_quiz'] ) {
			if ( ! $this->step_is_complete( $step_id, $course_id, $user_id ) ) {
				return $url;
			}

			$next_id = $this->next_incomplete_lesson_quiz_id( $step_id, $course_id, $user_id );
			if ( $next_id > 0 ) {
				return $this->validated_step_url( $next_id, $step_id, $course_id, $user_id, true );
			}
		}

		if ( 'sfwd-quiz' === $step_type && $this->settings['quiz_to_next_step'] && $this->step_is_complete( $step_id, $course_id, $user_id ) ) {
			return $this->resolve_next_step_url( $step_id, $course_id, $user_id, true );
		}

		return $url;
	}

	/**
	 * Resolve the next structurally visible step in one explicit course context.
	 *
	 * Public for deterministic integration coverage. This method never writes progress.
	 *
	 * @param int  $step_id Current step ID.
	 * @param int  $course_id Course ID.
	 * @param int  $user_id User ID.
	 * @param bool $require_accessible Require the target content to be currently accessible.
	 * @return string
	 */
	public function resolve_next_step_url( $step_id, $course_id, $user_id, $require_accessible = true ) {
		$next_id = $this->next_step_id( $step_id, $course_id, $user_id );
		return $this->validated_step_url( $next_id, $step_id, $course_id, $user_id, $require_accessible );
	}

	/**
	 * @param int $step_id Current step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function next_step_id( $step_id, $course_id, $user_id ) {
		if ( ! $this->valid_step_context( $step_id, $course_id ) ) {
			return 0;
		}

		$steps    = $this->linear_step_ids( $course_id, $user_id );
		$position = array_search( absint( $step_id ), $steps, true );
		if ( false === $position || ! isset( $steps[ $position + 1 ] ) ) {
			return 0;
		}

		return absint( $steps[ $position + 1 ] );
	}

	/**
	 * @param int  $step_id Target step ID.
	 * @param int  $current_id Originating step ID.
	 * @param int  $course_id Course ID.
	 * @param int  $user_id User ID.
	 * @param bool $require_accessible Require current content access.
	 * @return string
	 */
	private function validated_step_url( $step_id, $current_id, $course_id, $user_id, $require_accessible ) {
		// WordPress treats get_post( 0 ) as a request for the global post.
		if ( $step_id <= 0 || $step_id === absint( $current_id ) ) {
			return '';
		}

		$step = get_post( $step_id );
		if (
			! is_a( $step, 'WP_Post' )
			|| 'publish' !== $step->post_status
			|| ! in_array( $step->post_type, array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ), true )
			|| ! $this->valid_step_context( $step->ID, $course_id )
			|| ( $require_accessible && ! $this->target_is_accessible( $step->ID, $course_id, $user_id ) )
		) {
			return '';
		}

		try {
			if ( function_exists( 'learndash_get_step_permalink' ) ) {
				$url         = learndash_get_step_permalink( $step->ID, $course_id );
				$current_url = learndash_get_step_permalink( $current_id, $course_id );
			} else {
				$url         = get_permalink( $step->ID );
				$current_url = get_permalink( $current_id );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			return '';
		}

		return is_string( $url ) && $url !== $current_url ? $url : '';
	}

	/**
	 * Mirror LearnDash's explicit-course access, drip, and progression guards.
	 *
	 * @param int $step_id Target step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function target_is_accessible( $step_id, $course_id, $user_id ) {
		if ( ! $this->course_is_accessible( $course_id, $user_id, $step_id ) ) {
			return false;
		}

		if ( ! $this->access->is_step_released( $step_id, $course_id, $user_id ) ) {
			return false;
		}

		if ( $this->step_is_complete( $step_id, $course_id, $user_id ) ) {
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
			$previous = $step_id;
		}
		$previous_incomplete = is_scalar( $previous ) ? absint( $previous ) : $step_id;
		$accessible          = 0 === $previous_incomplete;

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this public compatibility hook.
		return (bool) apply_filters( 'learndash_previous_step_completed', $accessible, $step_id, $user_id );
	}

	/**
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function step_is_complete( $step_id, $course_id, $user_id ) {
		try {
			if ( function_exists( 'learndash_user_progress_is_step_complete' ) ) {
				return (bool) learndash_user_progress_is_step_complete( $user_id, $course_id, $step_id );
			}

			switch ( get_post_type( $step_id ) ) {
				case 'sfwd-lessons':
					return function_exists( 'learndash_is_lesson_complete' ) && learndash_is_lesson_complete( $user_id, $step_id, $course_id );
				case 'sfwd-topic':
					return function_exists( 'learndash_is_topic_complete' ) && learndash_is_topic_complete( $user_id, $step_id, $course_id );
				case 'sfwd-quiz':
					return function_exists( 'learndash_is_quiz_complete' ) && learndash_is_quiz_complete( $user_id, $step_id, $course_id );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}

		return false;
	}

	/**
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private function valid_step_context( $step_id, $course_id ) {
		$course = get_post( $course_id );
		$step   = get_post( $step_id );
		if (
			! is_a( $course, 'WP_Post' )
			|| 'sfwd-courses' !== $course->post_type
			|| 'publish' !== $course->post_status
			|| ! is_a( $step, 'WP_Post' )
			|| 'publish' !== $step->post_status
			|| ! function_exists( 'learndash_course_get_linear_step_ids' )
		) {
			return false;
		}

		return in_array( absint( $step_id ), $this->linear_step_ids( $course_id, 0 ), true );
	}

	/**
	 * Find the first incomplete quiz attached to the completed topic's lesson.
	 *
	 * PowerPack's useful behavior is to skip already-passed lesson quizzes. This
	 * implementation retains that outcome while using the explicit course graph,
	 * current access, release dates, and progression rules.
	 *
	 * @param int $topic_id Completed topic ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function next_incomplete_lesson_quiz_id( $topic_id, $course_id, $user_id ) {
		$lesson_id = $this->parent_step_id( $course_id, $topic_id );
		if ( $lesson_id <= 0 ) {
			return 0;
		}

		$steps    = $this->linear_step_ids( $course_id, $user_id );
		$position = array_search( absint( $topic_id ), $steps, true );
		if ( false === $position ) {
			return 0;
		}

		foreach ( array_slice( $steps, $position + 1 ) as $candidate_id ) {
			$type = get_post_type( $candidate_id );
			if ( 'sfwd-quiz' !== $type ) {
				return 0;
			}

			if ( $lesson_id !== $this->parent_step_id( $course_id, $candidate_id ) ) {
				return 0;
			}

			if ( ! $this->step_is_complete( $candidate_id, $course_id, $user_id ) ) {
				return $candidate_id;
			}
		}

		return 0;
	}

	/**
	 * Resolve one parent in an explicit course context.
	 *
	 * @param int $course_id Course ID.
	 * @param int $step_id Step ID.
	 * @return int
	 */
	private function parent_step_id( $course_id, $step_id ) {
		if ( ! function_exists( 'learndash_course_get_single_parent_step' ) ) {
			return 0;
		}

		try {
			$parent = learndash_course_get_single_parent_step( $course_id, $step_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return 0;
		}

		return is_scalar( $parent ) ? absint( $parent ) : 0;
	}

	/**
	 * Read a normalized, visibility-aware course sequence.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID, or zero to use LearnDash's current context.
	 * @return array<int>
	 */
	private function linear_step_ids( $course_id, $user_id ) {
		if ( ! function_exists( 'learndash_course_get_linear_step_ids' ) ) {
			return array();
		}

		try {
			$raw_steps = learndash_course_get_linear_step_ids( absint( $course_id ), absint( $user_id ) );
		} catch ( \Throwable $error ) {
			unset( $error );
			return array();
		}
		if ( ! is_array( $raw_steps ) ) {
			return array();
		}

		$steps = array();
		foreach ( $raw_steps as $raw_step ) {
			if ( is_scalar( $raw_step ) && absint( $raw_step ) > 0 ) {
				$steps[] = absint( $raw_step );
			}
		}

		return array_values( array_unique( $steps ) );
	}

	/**
	 * Safely read an ID from a LearnDash model-like object.
	 *
	 * @param mixed $model Candidate model.
	 * @return int
	 */
	private function model_id( $model ) {
		if ( ! is_object( $model ) || ! is_callable( array( $model, 'get_id' ) ) ) {
			return 0;
		}

		try {
			$id = $model->get_id();
		} catch ( \Throwable $error ) {
			unset( $error );
			return 0;
		}

		return is_scalar( $id ) ? absint( $id ) : 0;
	}

	/**
	 * Safely read the course model from a LearnDash step model.
	 *
	 * @param mixed $model Candidate step model.
	 * @return object|null
	 */
	private function model_course( $model ) {
		if ( ! is_object( $model ) || ! is_callable( array( $model, 'get_course' ) ) ) {
			return null;
		}

		try {
			$course = $model->get_course();
		} catch ( \Throwable $error ) {
			unset( $error );
			return null;
		}

		return is_object( $course ) ? $course : null;
	}

	/**
	 * Parse a stored checkbox without accepting arbitrary truthy values.
	 *
	 * @param array<string,mixed> $settings Settings array.
	 * @param string              $key Setting key.
	 * @param bool                $fallback Default when the key is absent.
	 * @return bool
	 */
	private function boolean_setting( array $settings, $key, $fallback ) {
		return array_key_exists( $key, $settings )
			? $this->boolean_value( $settings[ $key ] )
			: (bool) $fallback;
	}

	/**
	 * Accept only canonical checkbox values.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	private function boolean_value( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * @param string $audience Audience setting.
	 * @param int    $user_id User ID.
	 * @param int    $course_id Course ID.
	 * @return bool
	 */
	private function audience_matches( $audience, $user_id, $course_id ) {
		$user_id   = absint( $user_id );
		$course_id = absint( $course_id );
		if ( $user_id <= 0 || $course_id <= 0 || ! $this->course_is_accessible( $course_id, $user_id, $course_id ) ) {
			return false;
		}

		if ( 'administrators' === $audience ) {
			return user_can( $user_id, 'manage_options' ) || is_super_admin( $user_id );
		}

		return 'enrolled' === $audience && $this->access->is_enrolled( $course_id, $user_id );
	}

	/**
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @param int $resource_id Course or step ID supplied to LearnDash's access filter.
	 * @return bool
	 */
	private function course_is_accessible( $course_id, $user_id, $resource_id ) {
		return $this->access->has_access( $course_id, $user_id, $resource_id );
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
	 * Whether the current request is a real public LearnDash step page.
	 *
	 * @return bool
	 */
	private function is_public_step_page() {
		return ! is_admin()
			&& function_exists( 'is_singular' )
			&& is_singular( array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) );
	}
}
