<?php
/**
 * Sample Lesson Controls module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

final class SampleLessonControls implements ModuleInterface {
	/** @var bool */
	private $require_login;

	/** @var string */
	private $label;
	/** @var FrontendAppearance */
	private $appearance;

	/**
	 * Modern title templates whose native sample shortcut can otherwise retain a guest link.
	 *
	 * @var string[]
	 */
	private $modern_title_templates = array(
		'modern/course/accordion/lessons/lesson/title',
		'modern/course/accordion/lessons/lesson/topics/topic/title',
		'modern/course/accordion/lessons/lesson/topics/topic/quizzes/quiz/title',
		'modern/course/accordion/lessons/lesson/quizzes/quiz/title',
		'modern/lesson/accordion/topics/topic/title',
		'modern/lesson/accordion/topics/topic/quizzes/quiz/title',
		'modern/lesson/accordion/quizzes/quiz/title',
		'modern/topic/accordion/quizzes/quiz/title',
	);

	public function __construct( array $settings ) {
		$require_login       = array_key_exists( 'require_login', $settings ) ? $settings['require_login'] : true;
		$this->require_login = is_scalar( $require_login ) ? ! empty( $require_login ) : true;
		$this->label         = isset( $settings['sample_label'] ) && is_scalar( $settings['sample_label'] )
			? trim( sanitize_text_field( (string) $settings['sample_label'] ) )
			: '';
		$this->label         = function_exists( 'mb_substr' )
			? mb_substr( $this->label, 0, 60 )
			: substr( $this->label, 0, 60 );
		$this->appearance    = new FrontendAppearance( $settings, 'sample-lesson-controls' );
	}

	/**
	 * Register current LearnDash hooks only for configured behavior.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->require_login ) {
			add_filter( 'learndash_lesson_sample_access', array( $this, 'filter_sample_access' ), 50, 4 );
			add_filter( 'sfwd_lms_has_access', array( $this, 'filter_guest_sample_step_access' ), 100, 3 );
			add_filter( 'learndash_model_lesson_is_content_visible', array( $this, 'filter_modern_content_visibility' ), 50, 3 );
			add_filter( 'learndash_model_topic_is_content_visible', array( $this, 'filter_modern_content_visibility' ), 50, 3 );
			add_filter( 'learndash_model_quiz_is_content_visible', array( $this, 'filter_modern_content_visibility' ), 50, 3 );
			add_filter( 'learndash_content_tabs', array( $this, 'filter_restricted_sample_tabs' ), 100, 4 );
			add_filter( 'learndash_quiz_shortcode_override_output', array( $this, 'override_restricted_sample_quiz' ), 100, 3 );
			add_filter( 'learndash_quiz_shortcode_output', array( $this, 'filter_restricted_sample_quiz_output' ), 100, 3 );
			add_action( 'template_redirect', array( $this, 'redirect_restricted_sample_request_action' ), 0 );

			$guest_quiz_ajax_actions = array(
				'ld_adv_quiz_pro_ajax',
				'wp_pro_quiz_admin_ajax',
				'wp_pro_quiz_admin_ajax_load_data',
				'wp_pro_quiz_completed_quiz',
				'wp_pro_quiz_check_lock',
				'wp_pro_quiz_add_toplist',
				'wp_pro_quiz_show_front_toplist',
				'wp_pro_quiz_load_quiz_data',
			);
			foreach ( $guest_quiz_ajax_actions as $ajax_action ) {
				add_action( 'wp_ajax_nopriv_' . $ajax_action, array( $this, 'guard_restricted_sample_quiz_ajax' ), 1 );
			}

			foreach ( $this->modern_title_templates as $template_name ) {
				add_filter( 'learndash_template_html:' . $template_name, array( $this, 'filter_modern_sample_title' ), 50, 6 );
			}
		}

		if ( '' !== $this->label ) {
			add_filter( 'learndash_course_step_attributes', array( $this, 'filter_course_step_attributes' ), 50, 4 );
			add_filter( 'learndash_template_html:modern/course/accordion/lessons/lesson/attributes/sample', array( $this, 'filter_modern_sample_label' ), 50, 6 );
			add_filter( 'learndash_template_html:modern/lesson/accordion/topics/topic/attributes/sample', array( $this, 'filter_modern_sample_label' ), 50, 6 );
		}
	}

	/**
	 * Deny the special sample-content access grant only to logged-out visitors.
	 *
	 * Course access remains authoritative. For example, an Open course remains open.
	 *
	 * @param bool $access Current sample access decision.
	 * @param int  $lesson_id Sample lesson ID.
	 * @param int  $course_id Course ID.
	 * @param int|null $user_id User ID, or null for WordPress's current user.
	 * @return bool
	 */
	public function filter_sample_access( $access, $lesson_id, $course_id, $user_id ) {
		$evaluated_user_id = null === $user_id
			? $this->normalize_id( get_current_user_id() )
			: $this->normalize_id( $user_id );
		if ( ! $access || $evaluated_user_id > 0 ) {
			return (bool) $access;
		}

		$lesson_id = $this->normalize_id( $lesson_id );
		$course_id = $this->resolve_course_context( $lesson_id, $this->normalize_id( $course_id ) );

		// LearnDash can supply its primary-course fallback here even when the
		// canonical Shared Step request did not choose a course explicitly.
		return $this->guest_sample_has_public_context( $lesson_id, $course_id, true );
	}

	/**
	 * Close LearnDash's raw sample shortcut in REST, AJAX, and theme contexts.
	 *
	 * LearnDash grants sample steps before evaluating the course type. Its
	 * Classic single-template bridge subsequently filters that decision, but the
	 * REST controller and several theme/AJAX paths do not pass through the bridge.
	 *
	 * @param bool     $access Current LearnDash access decision.
	 * @param int      $post_id Course or step ID.
	 * @param int|null $user_id Evaluated user; null means the current user.
	 * @return bool
	 */
	public function filter_guest_sample_step_access( $access, $post_id, $user_id = null ) {
		if ( ! $access ) {
			return false;
		}

		$evaluated_user_id = null === $user_id
			? $this->normalize_id( get_current_user_id() )
			: $this->normalize_id( $user_id );
		if ( $evaluated_user_id > 0 ) {
			return true;
		}

		$post_id = $this->normalize_id( $post_id );

		return ! $this->is_restricted_guest_sample_step( $post_id );
	}

	/**
	 * Close LearnDash Modern's direct sample-content visibility grant for guests.
	 *
	 * Modern Step models initialize content visibility to true for sample lessons
	 * and inherited sample topics/quizzes before consulting course access. The
	 * classic sample-access filter therefore cannot close this separate decision.
	 *
	 * @param bool  $is_visible Current Modern content-visibility decision.
	 * @param mixed $step LearnDash Lesson, Topic, or Quiz model.
	 * @param mixed $user Evaluated WP_User object or user ID.
	 * @return bool
	 */
	public function filter_modern_content_visibility( $is_visible, $step, $user ) {
		$user_id = is_object( $user ) && isset( $user->ID )
			? $this->normalize_id( $user->ID )
			: $this->normalize_id( $user );

		if (
			! $is_visible
			|| $user_id > 0
			|| ! is_object( $step )
			|| ! method_exists( $step, 'get_id' )
			|| ! method_exists( $step, 'is_sample' )
		) {
			return (bool) $is_visible;
		}

		try {
			if ( ! $step->is_sample() ) {
				return true;
			}
		} catch ( \Throwable $error ) {
			return false;
		}

		$step_id   = 0;
		$course_id = $this->resolve_step_course_context( $step, $step_id );

		return $this->guest_sample_has_public_context( $step_id, $course_id, true );
	}

	/**
	 * Validate LearnDash's supplied course context before using its public-access decision.
	 *
	 * Some template paths ask learndash_get_course_id() without a step and can retain a
	 * previous context. Shared steps must keep a valid explicit course when one is supplied.
	 *
	 * @param int $lesson_id Lesson ID.
	 * @param int $course_id Candidate course ID.
	 * @return int
	 */
	private function resolve_course_context( $lesson_id, $course_id ) {
		$lesson_id = $this->normalize_id( $lesson_id );
		$course_id = $this->normalize_id( $course_id );

		if ( $lesson_id <= 0 ) {
			return 0;
		}

		if ( $this->course_contains_step( $course_id, $lesson_id ) ) {
			return $course_id;
		}

		if ( 0 === $course_id ) {
			$context_candidates = array();
			if ( isset( $GLOBALS['course_id'] ) ) {
				$context_candidates[] = $this->normalize_id( $GLOBALS['course_id'] );
			}

			if ( function_exists( 'learndash_get_course_id' ) ) {
				try {
					$context_candidates[] = $this->normalize_id( learndash_get_course_id( $lesson_id ) );
				} catch ( \Throwable $error ) {
					$context_candidates[] = 0;
				}
			}

			foreach ( array_unique( $context_candidates ) as $context_course_id ) {
				if ( $this->course_contains_step( $context_course_id, $lesson_id ) ) {
					return $context_course_id;
				}
			}
		}

		if ( ! function_exists( 'learndash_get_course_id' ) ) {
			return 0;
		}

		try {
			// Bypass request-derived Shared Steps context; every fallback is
			// independently checked against the actual course graph below.
			$fallback_course_id = $this->normalize_id( learndash_get_course_id( $lesson_id, true ) );
		} catch ( \Throwable $error ) {
			return 0;
		}

		return $this->course_contains_step( $fallback_course_id, $lesson_id ) ? $fallback_course_id : 0;
	}

	/**
	 * Resolve and validate a Modern step model's exact course context.
	 *
	 * @param object $step LearnDash step model.
	 * @param int    $step_id Resolved step ID output.
	 * @return int
	 */
	private function resolve_step_course_context( $step, &$step_id = 0 ) {
		$step_id = 0;
		try {
			$step_id = $this->normalize_id( $step->get_id() );
		} catch ( \Throwable $error ) {
			return 0;
		}

		if ( $step_id <= 0 ) {
			return 0;
		}

		$course_id = 0;
		if ( method_exists( $step, 'get_course' ) ) {
			try {
				$course = $step->get_course();
				if ( is_object( $course ) && method_exists( $course, 'get_id' ) ) {
					$course_id = $this->normalize_id( $course->get_id() );
				}
			} catch ( \Throwable $error ) {
				$course_id = 0;
			}
		}

		return $this->resolve_course_context( $step_id, $course_id );
	}

	/**
	 * Confirm exact membership instead of trusting request-derived course IDs.
	 *
	 * @param int $course_id Candidate course ID.
	 * @param int $step_id Candidate step ID.
	 * @return bool
	 */
	private function course_contains_step( $course_id, $step_id ) {
		if (
			$course_id <= 0
			|| $step_id <= 0
			|| ! function_exists( 'learndash_get_post_type_slug' )
			|| learndash_get_post_type_slug( 'course' ) !== get_post_type( $course_id )
			|| ! function_exists( 'learndash_course_get_linear_step_ids' )
		) {
			return false;
		}

		try {
			$guest    = class_exists( '\\WP_User' ) ? new \WP_User( 0 ) : 0;
			$step_ids = array_map( 'absint', (array) learndash_course_get_linear_step_ids( $course_id, $guest ) );
		} catch ( \Throwable $error ) {
			return false;
		}

		return in_array( $step_id, $step_ids, true );
	}

	/**
	 * Decide whether a guest sample must be replaced by the login boundary.
	 *
	 * @param int       $step_id Course-step ID.
	 * @param mixed     $course_id Explicit candidate course ID, when available.
	 * @param bool|null $course_context_was_supplied Whether even a malformed course field was supplied.
	 * @return bool
	 */
	private function is_restricted_guest_sample_step( $step_id, $course_id = 0, $course_context_was_supplied = null ) {
		return $this->restricted_guest_sample_course_id( $step_id, $course_id, $course_context_was_supplied ) > 0;
	}

	/**
	 * Resolve the exact restricted course context for a guest sample step.
	 *
	 * @param int       $step_id Course-step ID.
	 * @param mixed     $course_id Explicit candidate course ID, when available.
	 * @param bool|null $course_context_was_supplied Whether even a malformed course field was supplied.
	 * @return int
	 */
	private function restricted_guest_sample_course_id( $step_id, $course_id = 0, $course_context_was_supplied = null ) {
		$step_id = $this->normalize_id( $step_id );
		if ( $step_id <= 0 ) {
			return 0;
		}

		$course_context_was_supplied = null === $course_context_was_supplied
			? $this->normalize_id( $course_id ) > 0
			: (bool) $course_context_was_supplied;
		$course_id                   = $this->resolve_course_context( $step_id, $this->normalize_id( $course_id ) );
		$course_id_is_derived        = ! $course_context_was_supplied;

		if ( $this->guest_sample_has_public_context( $step_id, $course_id, $course_id_is_derived, $course_context_was_supplied ) ) {
			return 0;
		}

		if ( $course_id > 0 ) {
			return $this->is_sample_step_in_course( $step_id, $course_id )
				? $course_id
				: 0;
		}

		$restricted_course_id = 0;
		foreach ( $this->course_ids_for_step( $step_id ) as $candidate_course_id ) {
			if ( ! $this->is_sample_step_in_course( $step_id, $candidate_course_id ) ) {
				continue;
			}

			if ( $this->guest_has_native_course_access( $candidate_course_id ) ) {
				if ( ! $this->has_explicit_course_context( $step_id, $course_id, true, $course_context_was_supplied ) ) {
					return 0;
				}

				continue;
			}

			if ( 0 === $restricted_course_id ) {
				$restricted_course_id = $candidate_course_id;
			}
		}

		return $restricted_course_id;
	}

	/**
	 * Whether the current request chose a specific Shared Steps course.
	 *
	 * Presence matters here even when a forged or malformed value normalizes to
	 * zero: such a request must not gain context-free Open-anywhere semantics.
	 *
	 * @param int   $step_id Course-step ID.
	 * @param mixed $course_id Resolved or supplied course candidate.
	 * @param bool  $course_id_is_derived Whether LearnDash derived this candidate.
	 * @param bool  $course_context_was_supplied Whether a caller field was present before normalization.
	 * @return bool
	 */
	private function has_explicit_course_context( $step_id, $course_id, $course_id_is_derived = false, $course_context_was_supplied = false ) {
		if ( $course_context_was_supplied ) {
			return true;
		}

		if ( isset( $GLOBALS['course_id'] ) && $this->course_context_value_is_present( $GLOBALS['course_id'] ) ) {
			return true;
		}

		if ( function_exists( 'get_query_var' ) ) {
			try {
				// LearnDash stores the course slug, not its numeric ID, in this query var.
				if ( $this->course_context_value_is_present( get_query_var( 'sfwd-courses' ) ) ) {
					return true;
				}
			} catch ( \Throwable $error ) {
				unset( $error );
				// Continue to the raw request-presence checks below.
			}
		}

		foreach ( array( 'course_id', 'course' ) as $request_key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only context detection; no state changes and the value is never trusted without graph validation.
			if ( array_key_exists( $request_key, $_GET ) ) {
				return true;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only context detection; no state changes and the value is never trusted without graph validation.
			if ( array_key_exists( $request_key, $_POST ) ) {
				return true;
			}
		}

		$step_id   = $this->normalize_id( $step_id );
		$course_id = $this->normalize_id( $course_id );
		if ( $course_id <= 0 ) {
			return false;
		}

		if ( ! $course_id_is_derived ) {
			return true;
		}

		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			return false;
		}

		$post = get_queried_object();
		return ! (
			$step_id > 0
			&& is_object( $post )
			&& isset( $post->ID, $post->post_type )
			&& $step_id === $this->normalize_id( $post->ID )
			&& is_singular( $post->post_type )
		);
	}

	/**
	 * Whether a context value is meaningfully present, including malformed data.
	 *
	 * @param mixed $value Candidate request/global value.
	 * @return bool
	 */
	private function course_context_value_is_present( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return true;
		}

		return is_scalar( $value ) && ! in_array( trim( (string) $value ), array( '', '0' ), true );
	}

	/**
	 * Whether the exact or truly context-free sample is public to a guest.
	 *
	 * @param int  $step_id Course-step ID.
	 * @param int  $course_id Validated resolved course ID.
	 * @param bool $course_id_is_derived Whether LearnDash derived this candidate.
	 * @param bool $course_context_was_supplied Whether a caller field was present before normalization.
	 * @return bool
	 */
	private function guest_sample_has_public_context( $step_id, $course_id, $course_id_is_derived = false, $course_context_was_supplied = false ) {
		if (
			$course_id > 0
			&& $this->is_sample_step_in_course( $step_id, $course_id )
			&& $this->guest_has_native_course_access( $course_id )
		) {
			return true;
		}

		return ! $this->has_explicit_course_context( $step_id, $course_id, $course_id_is_derived, $course_context_was_supplied )
			&& $this->sample_step_has_public_course( $step_id );
	}

	/**
	 * Whether an exact sample membership is public to an anonymous visitor.
	 *
	 * @param int $step_id Course-step ID.
	 * @return bool
	 */
	private function sample_step_has_public_course( $step_id ) {
		foreach ( $this->course_ids_for_step( $step_id ) as $candidate_course_id ) {
			if (
				$this->is_sample_step_in_course( $step_id, $candidate_course_id )
				&& $this->guest_has_native_course_access( $candidate_course_id )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Evaluate native anonymous course access without allowing LearnDash to
	 * replace an explicit user ID of zero with the current logged-in user.
	 *
	 * @param int $course_id Validated course ID.
	 * @return bool
	 */
	private function guest_has_native_course_access( $course_id ) {
		$course_id = $this->normalize_id( $course_id );
		if ( 0 >= $course_id || false === get_post_status( $course_id ) ) {
			return false;
		}

		if ( 0 === $this->normalize_id( get_current_user_id() ) && function_exists( 'sfwd_lms_has_access_fn' ) ) {
			return (bool) sfwd_lms_has_access_fn( $course_id, 0 );
		}

		if ( ! function_exists( 'learndash_get_setting' ) ) {
			return false;
		}

		try {
			$course_settings = (array) learndash_get_setting( $course_id );
		} catch ( \Throwable $error ) {
			return false;
		}

		if ( isset( $course_settings['course_price_type'] ) ) {
			if ( 'open' === $course_settings['course_price_type'] ) {
				return true;
			}

			if (
				'paynow' === $course_settings['course_price_type']
				&& ( ! isset( $course_settings['course_price'] ) || empty( $course_settings['course_price'] ) )
			) {
				return true;
			}
		}

		// The legacy course_join key only mattered for Buy Now courses, which are
		// handled above. It never makes a Closed, Free, or Recurring course public.
		return false;
	}

	/**
	 * Resolve native sample identity from an exact course graph rather than
	 * allowing forged Shared Steps request context to choose the parent lesson.
	 *
	 * @param int $step_id Course-step ID.
	 * @param int $course_id Validated course ID.
	 * @return bool
	 */
	private function is_sample_step_in_course( $step_id, $course_id ) {
		if (
			! $this->course_contains_step( $course_id, $step_id )
			|| ! function_exists( 'learndash_get_post_type_slug' )
		) {
			return false;
		}

		$lesson_post_type = learndash_get_post_type_slug( 'lesson' );
		$post_type        = get_post_type( $step_id );
		$lesson_id        = 0;

		if ( $lesson_post_type === $post_type ) {
			$lesson_id = $step_id;
		} elseif (
			in_array( $post_type, array( learndash_get_post_type_slug( 'topic' ), learndash_get_post_type_slug( 'quiz' ) ), true )
			&& function_exists( 'learndash_course_get_single_parent_step' )
		) {
			try {
				$lesson_id = $this->normalize_id(
					learndash_course_get_single_parent_step( $course_id, $step_id, $lesson_post_type )
				);
			} catch ( \Throwable $error ) {
				$lesson_id = 0;
			}
		}

		if (
			0 >= $lesson_id
			|| get_post_type( $lesson_id ) !== $lesson_post_type
			|| ! $this->course_contains_step( $course_id, $lesson_id )
		) {
			return false;
		}

		if ( function_exists( 'learndash_get_setting' ) ) {
			try {
				$sample_setting = learndash_get_setting( $lesson_id, 'sample_lesson' );
				if ( true === $sample_setting || 1 === $sample_setting || '1' === $sample_setting || 'on' === $sample_setting ) {
					return true;
				}
			} catch ( \Throwable $error ) {
				unset( $error );
				// Fall through to the canonical API when the raw setting is unavailable.
			}
		}

		if ( ! function_exists( 'learndash_is_sample' ) ) {
			return false;
		}

		try {
			return (bool) learndash_is_sample( $lesson_id );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Fail closed when no trustworthy current course exists but LearnDash can
	 * prove that the step inherits sample identity in at least one real course.
	 *
	 * @param int $step_id Course-step ID.
	 * @return int[]
	 */
	private function course_ids_for_step( $step_id ) {
		if ( ! function_exists( 'learndash_get_courses_for_step' ) ) {
			return array();
		}

		try {
			$courses = (array) learndash_get_courses_for_step( $step_id, true );
		} catch ( \Throwable $error ) {
			return array();
		}

		$course_ids = array();
		foreach ( $courses as $key => $course ) {
			if ( is_object( $course ) && isset( $course->ID ) ) {
				$course_id = $this->normalize_id( $course->ID );
			} else {
				$course_id = $this->normalize_id( $course );

				if ( $course_id <= 0 ) {
					$course_id = $this->normalize_id( $key );
				}
			}

			if ( $course_id > 0 ) {
				$course_ids[] = $course_id;
			}
		}

		return array_values( array_unique( $course_ids ) );
	}

	/**
	 * Normalize a trustworthy WordPress object ID without coercing objects,
	 * arrays, floats, booleans, or loosely numeric strings.
	 *
	 * @param mixed $value Candidate ID.
	 * @return int
	 */
	private function normalize_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
			return 0;
		}

		return absint( $value );
	}

	/**
	 * Replace BuddyBoss/LD30 tabs when a theme reopens denied sample content.
	 *
	 * @param array  $tabs Native/third-party tabs.
	 * @param string $context Lesson, topic, quiz, or another context.
	 * @param int    $context_id Legacy course ID or Modern rendered step ID.
	 * @param int    $user_id Evaluated user ID.
	 * @return array
	 */
	public function filter_restricted_sample_tabs( $tabs, $context, $context_id, $user_id ) {
		if ( $this->normalize_id( $user_id ) > 0 || ! in_array( $context, array( 'lesson', 'topic', 'quiz' ), true ) ) {
			return $tabs;
		}

		$context_id     = $this->normalize_id( $context_id );
		$step_post_type = function_exists( 'learndash_get_post_type_slug' )
			? learndash_get_post_type_slug( $context )
			: '';

		if ( $context_id > 0 && '' !== $step_post_type && get_post_type( $context_id ) === $step_post_type ) {
			$step_id   = $context_id;
			$course_id = 0;
		} else {
			$step_id   = $this->current_step_id_for_context( $context );
			$course_id = $context_id;
		}

		$restricted_course_id = $this->restricted_guest_sample_course_id( $step_id, $course_id, $course_id > 0 );
		if ( 0 >= $restricted_course_id ) {
			return $tabs;
		}

		return array(
			array(
				'id'      => 'lmscfp-sample-login-required',
				'icon'    => 'ld-icon-lock',
				'label'   => __( 'Login required', 'vital-addons-for-learndash' ),
				'content' => $this->login_required_html( $step_id, $restricted_course_id ),
			),
		);
	}

	/**
	 * Force the LearnDash quiz shortcode through its output filter when a
	 * restricted sample quiz is embedded outside its normal single template.
	 *
	 * @param bool  $override Existing override decision.
	 * @param array $atts Shortcode attributes.
	 * @param mixed $controller Optional current quiz controller.
	 * @return bool
	 */
	public function override_restricted_sample_quiz( $override, $atts, $controller = null ) {
		unset( $controller );

		return $override || $this->restricted_sample_quiz_from_atts( $atts ) > 0;
	}

	/**
	 * Replace only a restricted sample quiz's engine with a login prompt.
	 *
	 * @param string $output Existing shortcode output.
	 * @param array  $atts Shortcode attributes.
	 * @param mixed  $controller Optional current quiz controller.
	 * @return string
	 */
	public function filter_restricted_sample_quiz_output( $output, $atts, $controller = null ) {
		unset( $controller );

		$quiz_id                     = $this->restricted_sample_quiz_from_atts( $atts );
		$course_context_was_supplied = is_array( $atts )
			&& array_key_exists( 'course_id', $atts )
			&& $this->course_context_value_is_present( $atts['course_id'] );
		$course_id                   = is_array( $atts ) && isset( $atts['course_id'] )
			? $this->normalize_id( $atts['course_id'] )
			: 0;
		$restricted_course_id        = $this->restricted_guest_sample_course_id( $quiz_id, $course_id, $course_context_was_supplied );

		return $quiz_id > 0 ? $this->login_required_html( $quiz_id, $restricted_course_id ) : $output;
	}

	/**
	 * Stop stale guest quiz sessions before LearnDash processes their AJAX data.
	 *
	 * @return void
	 */
	public function guard_restricted_sample_quiz_ajax() {
		$request = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$action  = str_replace( 'wp_ajax_nopriv_', '', (string) current_action() );

		if ( 'wp_pro_quiz_show_front_toplist' === $action ) {
			$quiz_pro_ids = $this->allowed_guest_toplist_quiz_ids( $request );
			if ( null === $quiz_pro_ids ) {
				return;
			}

			$_POST['quizIds'] = $quiz_pro_ids; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce was verified above and only sanitized IDs are retained.
			if ( empty( $quiz_pro_ids ) ) {
				wp_send_json( new \stdClass(), 200 );
			}

			return;
		}

		if ( ! $this->should_block_restricted_sample_quiz_ajax( $action, $request ) ) {
			return;
		}

		wp_send_json_error(
			array(
				'message' => __( 'Log in to continue this quiz.', 'vital-addons-for-learndash' ),
			),
			403
		);
	}

	/**
	 * Decide whether a LearnDash guest AJAX request targets protected sample data.
	 *
	 * @param string $action Current WordPress AJAX action hook.
	 * @param array  $request Unslashed request payload.
	 * @return bool
	 */
	public function should_block_restricted_sample_quiz_ajax( $action, $request ) {
		if ( $this->normalize_id( get_current_user_id() ) > 0 || ! is_array( $request ) ) {
			return false;
		}

		$action = str_replace( 'wp_ajax_nopriv_', '', (string) $action );
		if ( 'wp_pro_quiz_show_front_toplist' === $action ) {
			return false;
		}

		$nested_actions = array(
			'ld_adv_quiz_pro_ajax',
			'wp_pro_quiz_admin_ajax',
			'wp_pro_quiz_admin_ajax_load_data',
		);
		if ( in_array( $action, $nested_actions, true ) ) {
			if ( 'wp_pro_quiz_admin_ajax' === $action && 'quizLoadData' !== ( $request['func'] ?? '' ) ) {
				return false;
			}

			$data = isset( $request['data'] ) && is_array( $request['data'] ) ? $request['data'] : array();
		} else {
			$data = $request;
		}
		if ( ! $this->guest_quiz_ajax_nonce_is_valid( $action, $request, $data ) ) {
			return false;
		}

		$quiz_atts = array(
			'quiz_id'     => $data['quiz'] ?? ( $request['quiz'] ?? 0 ),
			'quiz_pro_id' => $data['quizId'] ?? ( $request['quizId'] ?? 0 ),
		);
		if ( array_key_exists( 'course_id', $data ) ) {
			$quiz_atts['course_id'] = $data['course_id'];
		} elseif ( array_key_exists( 'course_id', $request ) ) {
			$quiz_atts['course_id'] = $request['course_id'];
		} elseif ( array_key_exists( 'course', $request ) ) {
			$quiz_atts['course_id'] = $request['course'];
		}

		return $this->restricted_sample_quiz_from_atts( $quiz_atts ) > 0;
	}

	/**
	 * Verify the same guest nonce that LearnDash checks downstream.
	 *
	 * Invalid requests are left for LearnDash to reject before Vital Addons does
	 * any course-graph or quiz-identity work.
	 *
	 * @param string $action Normalized AJAX action.
	 * @param array  $request Full request payload.
	 * @param array  $data Nested or top-level quiz payload.
	 * @return bool
	 */
	private function guest_quiz_ajax_nonce_is_valid( $action, $request, $data ) {
		if ( ! function_exists( 'wp_verify_nonce' ) ) {
			return false;
		}

		if ( 'wp_pro_quiz_admin_ajax' === $action ) {
			$nonce = isset( $request['nonce'] ) ? sanitize_text_field( (string) $request['nonce'] ) : '';
			if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wpProQuiz_nonce' ) ) {
				return false;
			}
		}

		$quiz_id     = $this->normalize_id( $data['quiz'] ?? ( $request['quiz'] ?? 0 ) );
		$quiz_pro_id = $this->normalize_id( $data['quizId'] ?? ( $request['quizId'] ?? 0 ) );
		$nonce       = $data['quiz_nonce'] ?? ( $request['quiz_nonce'] ?? '' );
		$nonce       = is_string( $nonce ) ? sanitize_text_field( $nonce ) : '';

		return $quiz_id > 0
			&& $quiz_pro_id > 0
			&& '' !== $nonce
			&& (bool) wp_verify_nonce( $nonce, 'sfwd-quiz-nonce-' . $quiz_id . '-' . $quiz_pro_id . '-0' );
	}

	/**
	 * Remove protected quiz IDs from a nonce-authorized guest leaderboard batch.
	 *
	 * @param array $request Unslashed request payload.
	 * @return int[]|null Sanitized allowed IDs, or null when LearnDash must reject the nonce.
	 */
	private function allowed_guest_toplist_quiz_ids( $request ) {
		$nonce = isset( $request['nonce'] ) ? sanitize_text_field( (string) $request['nonce'] ) : '';
		if (
			'' === $nonce
			|| ! function_exists( 'wp_verify_nonce' )
			|| ! wp_verify_nonce( $nonce, 'learndash-wpproquiz-toplist' )
		) {
			return null;
		}

		$quiz_pro_ids = isset( $request['quizIds'] ) ? (array) $request['quizIds'] : array();
		$quiz_pro_ids = array_slice( array_values( array_unique( array_map( array( $this, 'normalize_id' ), $quiz_pro_ids ) ) ), 0, 100 );
		$allowed_ids  = array();

		foreach ( $quiz_pro_ids as $quiz_pro_id ) {
			if (
				$quiz_pro_id > 0
				&& 0 >= $this->restricted_sample_quiz_from_atts( array( 'quiz_pro_id' => $quiz_pro_id ) )
			) {
				$allowed_ids[] = $quiz_pro_id;
			}
		}

		return $allowed_ids;
	}

	/**
	 * Redirect canonical restricted sample requests before a theme can reopen
	 * content after LearnDash's access/model decision.
	 *
	 * @return bool False when no redirect was sent or WordPress rejected it.
	 */
	public function redirect_restricted_sample_request() {
		if ( is_admin() || $this->normalize_id( get_current_user_id() ) > 0 ) {
			return false;
		}

		$step = get_queried_object();
		if ( ! is_object( $step ) || empty( $step->ID ) || empty( $step->post_type ) || ! is_singular( $step->post_type ) ) {
			return false;
		}

		$step_id              = $this->normalize_id( $step->ID );
		$restricted_course_id = $this->restricted_guest_sample_course_id( $step_id );
		if ( 0 >= $restricted_course_id ) {
			return false;
		}

		PrivateResponse::send_headers();
		$redirected = wp_safe_redirect( wp_login_url( $this->step_permalink( $step_id, $restricted_course_id ) ), 302, 'Vital Addons for LearnDash' );
		if ( $redirected ) {
			exit;
		}

		return false;
	}

	/**
	 * WordPress action adapter for the testable redirect decision.
	 *
	 * @return void
	 */
	public function redirect_restricted_sample_request_action() {
		$this->redirect_restricted_sample_request();
	}

	/**
	 * Resolve a restricted guest quiz from current shortcode attributes.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return int
	 */
	private function restricted_sample_quiz_from_atts( $atts ) {
		if ( $this->normalize_id( get_current_user_id() ) > 0 || ! is_array( $atts ) ) {
			return 0;
		}

		$quiz_id                     = isset( $atts['quiz_id'] ) ? $this->normalize_id( $atts['quiz_id'] ) : 0;
		$quiz_pro_id                 = isset( $atts['quiz_pro_id'] ) ? $this->normalize_id( $atts['quiz_pro_id'] ) : 0;
		$course_context_was_supplied = array_key_exists( 'course_id', $atts )
			&& $this->course_context_value_is_present( $atts['course_id'] );
		$course_id                   = isset( $atts['course_id'] ) ? $this->normalize_id( $atts['course_id'] ) : 0;

		if ( 0 >= $quiz_pro_id ) {
			return $quiz_id > 0 && $this->is_restricted_guest_sample_step( $quiz_id, $course_id, $course_context_was_supplied ) ? $quiz_id : 0;
		}

		$quiz_ids       = $this->quiz_post_ids_for_pro_quiz( $quiz_pro_id );
		$identity_match = 0 >= $quiz_id || in_array( $quiz_id, $quiz_ids, true );

		if ( ! $identity_match ) {
			return $quiz_id > 0 ? $quiz_id : ( isset( $quiz_ids[0] ) ? $quiz_ids[0] : 0 );
		}

		if ( $quiz_id > 0 ) {
			return $this->is_restricted_guest_sample_step( $quiz_id, $course_id, $course_context_was_supplied ) ? $quiz_id : 0;
		}

		$course_quiz_ids = array_values(
			array_filter(
				$quiz_ids,
				function ( $candidate_id ) use ( $course_id ) {
					return $course_id > 0 && $this->course_contains_step( $course_id, $candidate_id );
				}
			)
		);
		if ( ! empty( $course_quiz_ids ) ) {
			$quiz_ids = $course_quiz_ids;
		}

		foreach ( array_unique( $quiz_ids ) as $candidate_id ) {
			if ( $this->is_restricted_guest_sample_step( $candidate_id, $course_id, $course_context_was_supplied ) ) {
				return $candidate_id;
			}
		}

		return 0;
	}

	/**
	 * Resolve quiz posts from their WPProQuiz identity without trusting the
	 * current shortcode's declared WordPress quiz ID.
	 *
	 * @param int $quiz_pro_id WPProQuiz database ID.
	 * @return int[]
	 */
	private function quiz_post_ids_for_pro_quiz( $quiz_pro_id ) {
		if ( ! function_exists( 'learndash_get_quiz_post_ids' ) ) {
			return array();
		}

		try {
			$quiz_ids = (array) learndash_get_quiz_post_ids( $quiz_pro_id );
		} catch ( \Throwable $error ) {
			return array();
		}

		$validated_ids = array();
		foreach ( $quiz_ids as $quiz_id ) {
			$quiz_id = $this->normalize_id( $quiz_id );
			if (
				$quiz_id > 0
				&& function_exists( 'learndash_get_post_type_slug' )
				&& get_post_type( $quiz_id ) === learndash_get_post_type_slug( 'quiz' )
				&& function_exists( 'learndash_get_setting' )
				&& $this->normalize_id( learndash_get_setting( $quiz_id, 'quiz_pro' ) ) === $quiz_pro_id
			) {
				$validated_ids[] = $quiz_id;
			}
		}

		return array_values( array_unique( $validated_ids ) );
	}

	/**
	 * Resolve the exact current step used by the legacy/LD30 tabs API.
	 *
	 * @param string $context Expected template context.
	 * @return int
	 */
	private function current_step_id_for_context( $context ) {
		$post = get_queried_object();
		if ( ! is_object( $post ) || empty( $post->ID ) || empty( $post->post_type ) ) {
			$post = get_post( get_the_ID() );
		}
		if ( ! is_object( $post ) || empty( $post->ID ) || empty( $post->post_type ) ) {
			return 0;
		}

		return learndash_get_post_type_slug( $context ) === $post->post_type
			? $this->normalize_id( $post->ID )
			: 0;
	}

	/**
	 * Render a safe, focusable login path without exposing protected content.
	 *
	 * @param int $step_id Restricted step ID.
	 * @param int $course_id Validated course context.
	 * @return string
	 */
	private function login_required_html( $step_id, $course_id = 0 ) {
		FrontendAppearance::register_style();
		wp_register_style(
			'lmscfp-sample-lesson-controls',
			LMSCFP_URL . 'assets/sample-lesson-controls.css',
			array( FrontendAppearance::STYLE_HANDLE ),
			AssetVersion::for_file( 'assets/sample-lesson-controls.css' )
		);
		wp_enqueue_style( 'lmscfp-sample-lesson-controls' );

		return '<div ' . $this->appearance->attributes( 'lmscfp-sample-login-required' ) . ' role="note"><p>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
			. esc_html__( 'Log in to view this sample content.', 'vital-addons-for-learndash' )
			. '</p><p><a class="lmscfp-sample-login-required__link" href="'
			. esc_url( wp_login_url( $this->step_permalink( $step_id, $course_id ) ) )
			. '">'
			. esc_html__( 'Log in', 'vital-addons-for-learndash' )
			. '</a></p></div>';
	}

	/**
	 * Build a course-aware Shared Steps permalink with a safe core fallback.
	 *
	 * @param int $step_id Course-step ID.
	 * @param int $course_id Validated course ID.
	 * @return string
	 */
	private function step_permalink( $step_id, $course_id ) {
		if ( $course_id > 0 && function_exists( 'learndash_get_step_permalink' ) ) {
			try {
				$permalink = learndash_get_step_permalink( $step_id, $course_id );
				if ( is_string( $permalink ) && '' !== $permalink ) {
					return $permalink;
				}
			} catch ( \Throwable $error ) {
				unset( $error );
				// Fall back to the canonical WordPress permalink.
			}
		}

		return (string) get_permalink( $step_id );
	}

	/**
	 * Replace only the sample attribute produced by current Classic/LD30 templates.
	 *
	 * @param array $attributes Course-step attributes.
	 * @param int   $step_id Step ID.
	 * @param int   $course_id Course ID.
	 * @param int   $user_id User ID.
	 * @return array
	 */
	public function filter_course_step_attributes( $attributes, $step_id, $course_id, $user_id ) {
		unset( $course_id, $user_id );

		if (
			'' === $this->label
			|| ! is_array( $attributes )
			|| 'sfwd-lessons' !== get_post_type( absint( $step_id ) )
			|| ! function_exists( 'learndash_is_sample' )
			|| ! learndash_is_sample( absint( $step_id ) )
		) {
			return $attributes;
		}

		foreach ( $attributes as $index => $attribute ) {
			if ( ! is_array( $attribute ) ) {
				continue;
			}

			$icon  = isset( $attribute['icon'] ) ? (string) $attribute['icon'] : '';
			$class = isset( $attribute['class'] ) ? (string) $attribute['class'] : '';
			if ( 'ld-icon-unlocked' !== $icon || false === strpos( ' ' . $class . ' ', ' ld-status-unlocked ' ) ) {
				continue;
			}

			$attributes[ $index ]['label'] = $this->label;
			break;
		}

		return $attributes;
	}

	/**
	 * Replace the text inside a Modern sample-attribute template.
	 *
	 * @param string $html Template HTML.
	 * @param array  $args Template arguments.
	 * @param string $name Template name.
	 * @param string $file_path Template path.
	 * @param bool   $should_echo Whether LearnDash echoes the template.
	 * @param object $instance Template instance.
	 * @return string
	 */
	public function filter_modern_sample_label( $html, $args = array(), $name = '', $file_path = '', $should_echo = false, $instance = null ) {
		unset( $args, $name, $file_path, $should_echo, $instance );

		if ( '' === $this->label || '' === trim( (string) $html ) || ! class_exists( WP_HTML_Tag_Processor::class ) ) {
			return $html;
		}

		if ( 1 !== $this->count_matching_tags( (string) $html, 'SPAN', 'ld-accordion__item-attribute-label--sample' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( (string) $html );
		if ( ! $processor->next_tag(
			array(
				'tag_name'   => 'SPAN',
				'class_name' => 'ld-accordion__item-attribute-label--sample',
			)
		) ) {
			return $html;
		}

		if (
			! $processor->next_token()
			|| '#text' !== $processor->get_token_name()
			|| '' === trim( (string) $processor->get_modifiable_text() )
		) {
			return $html;
		}

		return $processor->set_modifiable_text( $this->label ) ? $processor->get_updated_html() : $html;
	}

	/**
	 * Remove Modern accordion links that bypass the restricted guest sample decision.
	 *
	 * @param string $html Template HTML.
	 * @param array  $args Template arguments.
	 * @param string $name Template name.
	 * @param string $file_path Template path.
	 * @param bool   $should_echo Whether LearnDash echoes the template.
	 * @param object $instance Template instance.
	 * @return string
	 */
	public function filter_modern_sample_title( $html, $args = array(), $name = '', $file_path = '', $should_echo = false, $instance = null ) {
		unset( $name, $file_path, $should_echo, $instance );

		if (
			! $this->require_login
			|| ! is_array( $args )
			|| ! class_exists( WP_HTML_Tag_Processor::class )
		) {
			return $html;
		}

		$user_id = array_key_exists( 'user', $args )
			? $this->user_id_from_value( $args['user'] )
			: $this->normalize_id( get_current_user_id() );
		if ( $user_id > 0 ) {
			return $html;
		}

		$step = $this->sample_step_from_args( $args );
		if ( ! $step ) {
			return $html;
		}

		$step_id   = 0;
		$course_id = $this->resolve_step_course_context( $step, $step_id );
		if ( $this->guest_sample_has_public_context( $step_id, $course_id, true ) ) {
			return $html;
		}

		if ( 1 !== $this->count_matching_tags( (string) $html, 'A', 'ld-accordion__item-title' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( (string) $html );
		if ( ! $processor->next_tag(
			array(
				'tag_name'   => 'A',
				'class_name' => 'ld-accordion__item-title',
			)
		) ) {
			return $html;
		}

		$processor->remove_attribute( 'href' );
		$processor->set_attribute( 'aria-disabled', 'true' );
		$processor->set_attribute( 'tabindex', '-1' );
		$processor->set_attribute( 'title', __( 'Log in to view sample content', 'vital-addons-for-learndash' ) );

		return $processor->get_updated_html();
	}

	/**
	 * @param array $args Modern template arguments.
	 * @return object|null
	 */
	private function sample_step_from_args( array $args ) {
		foreach ( array( 'lesson', 'topic', 'quiz' ) as $key ) {
			if ( ! isset( $args[ $key ] ) || ! is_object( $args[ $key ] ) || ! method_exists( $args[ $key ], 'is_sample' ) ) {
				continue;
			}

			try {
				if ( $args[ $key ]->is_sample() ) {
					return $args[ $key ];
				}
			} catch ( \Throwable $error ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * Resolve a template user without trusting the global login state.
	 *
	 * @param mixed $user WP_User-like object or scalar user ID.
	 * @return int
	 */
	private function user_id_from_value( $user ) {
		return is_object( $user ) && isset( $user->ID )
			? $this->normalize_id( $user->ID )
			: $this->normalize_id( $user );
	}

	/**
	 * Count exact parser-owned targets before changing third-party markup.
	 *
	 * @param string $html HTML fragment.
	 * @param string $tag_name Required tag name.
	 * @param string $class_name Required class name.
	 * @return int
	 */
	private function count_matching_tags( $html, $tag_name, $class_name ) {
		$count     = 0;
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag(
			array(
				'tag_name'   => $tag_name,
				'class_name' => $class_name,
			)
		) ) {
			++$count;
			if ( $count > 1 ) {
				break;
			}
		}

		return $count;
	}
}
