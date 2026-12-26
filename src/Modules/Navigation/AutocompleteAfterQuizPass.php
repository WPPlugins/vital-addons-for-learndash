<?php
/**
 * Guardedly complete a quiz's parent after a finalized passing result.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\ProgressWriteGuard;
use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;

defined( 'ABSPATH' ) || exit;

final class AutocompleteAfterQuizPass implements ModuleInterface {
	/** @var bool */
	private $registered = false;

	/**
	 * Register after LearnDash has stored the quiz result and attempted native progression.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		add_action( 'learndash_quiz_completed', array( $this, 'handle_quiz_completed_action' ), 30, 2 );
		$this->registered = true;
	}

	/**
	 * LearnDash action adapter for the testable quiz-result decision.
	 *
	 * @param array  $quiz_data LearnDash quiz result data.
	 * @param object $user Learner object.
	 * @return void
	 */
	public function handle_quiz_completed_action( $quiz_data, $user ) {
		$this->handle_quiz_completed( $quiz_data, $user );
	}

	/**
	 * Complete the exact parent when a finalized passing quiz left it incomplete.
	 *
	 * @param array  $quiz_data LearnDash quiz result data.
	 * @param object $user Learner object.
	 * @return bool Whether this call completed the parent step.
	 */
	public function handle_quiz_completed( $quiz_data, $user ) {
		if ( ! is_array( $quiz_data ) || ! is_a( $user, 'WP_User' ) || empty( $user->ID ) || ! $this->is_passing_result( isset( $quiz_data['pass'] ) ? $quiz_data['pass'] : null ) ) {
			return false;
		}

		if ( ! $this->manual_items_are_final( $quiz_data ) ) {
			return false;
		}

		$user_id = absint( $user->ID );
		return ProgressWriteGuard::run(
			$user_id,
			function () use ( $quiz_data, $user_id ) {
				return $this->complete_locked_parent( $quiz_data, $user_id );
			}
		);
	}

	/**
	 * Recheck stored completion and access after acquiring the learner write lock.
	 *
	 * @param array $quiz_data Finalized event data.
	 * @param int   $user_id Learner ID.
	 * @return bool
	 */
	private function complete_locked_parent( array $quiz_data, $user_id ) {
		$quiz_id   = $this->object_or_id( isset( $quiz_data['quiz'] ) ? $quiz_data['quiz'] : 0 );
		$course_id = $this->object_or_id( isset( $quiz_data['course'] ) ? $quiz_data['course'] : 0 );
		$quiz      = get_post( $quiz_id );
		$course    = get_post( $course_id );
		if (
			$user_id <= 0
			|| $quiz_id <= 0
			|| $course_id <= 0
			|| ! is_a( $quiz, 'WP_Post' )
			|| 'sfwd-quiz' !== $quiz->post_type
			|| 'publish' !== $quiz->post_status
			|| ! is_a( $course, 'WP_Post' )
			|| 'sfwd-courses' !== $course->post_type
			|| 'publish' !== $course->post_status
			|| ! function_exists( 'sfwd_lms_has_access' )
			|| ! sfwd_lms_has_access( $course_id, $user_id )
			|| ! function_exists( 'learndash_is_quiz_complete' )
			|| ! learndash_is_quiz_complete( $user_id, $quiz_id, $course_id )
			|| ! function_exists( 'learndash_course_get_single_parent_step' )
			|| ! function_exists( 'learndash_get_course_steps' )
		) {
			return false;
		}

		$course_steps = array_map(
			'absint',
			(array) learndash_get_course_steps( $course_id, array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) )
		);
		if ( ! in_array( $quiz_id, $course_steps, true ) ) {
			return false;
		}

		$parent_id   = absint( learndash_course_get_single_parent_step( $course_id, $quiz_id ) );
		$parent      = get_post( $parent_id );
		$parent_type = is_a( $parent, 'WP_Post' ) ? $parent->post_type : '';
		if (
			$parent_id <= 0
			|| ! is_a( $parent, 'WP_Post' )
			|| 'publish' !== $parent->post_status
			|| ! in_array( $parent_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
			|| ! in_array( $parent_id, $course_steps, true )
		) {
			return false;
		}

		// Release dates and prerequisites can change after submission. Check
		// the quiz and its full parent path in the attempt's course under lock.
		$access = new ReadOnlyCourseAccess();
		if ( ! $access->is_step_released( $quiz_id, $course_id, $user_id ) || ! $access->prerequisites_met( $course_id, $user_id ) ) {
			return false;
		}

		// Compatible result integrations can persist the passing attempt after
		// LearnDash's request-local course-progress model has already loaded. The
		// quiz meta is then current while the native parent guard still sees a
		// stale child state. Reload only that model; the public non-forced API
		// below remains the sole completion authority.
		$this->refresh_course_progress_model( $user_id );

		if ( $this->parent_is_complete( $parent_id, $parent_type, $user_id, $course_id ) || ! $this->all_parent_quizzes_complete( $parent_id, $user_id, $course_id ) ) {
			return false;
		}

		return function_exists( 'learndash_process_mark_complete' )
			? (bool) learndash_process_mark_complete( $user_id, $parent_id, false, $course_id )
			: false;
	}

	/**
	 * Defer essay-bearing quizzes until every manual item has a final grade.
	 *
	 * @param array $quiz_data Quiz data.
	 * @return bool
	 */
	private function manual_items_are_final( array $quiz_data ) {
		if ( empty( $quiz_data['has_graded'] ) ) {
			return true;
		}

		if ( empty( $quiz_data['graded'] ) || ! is_array( $quiz_data['graded'] ) ) {
			return false;
		}

		foreach ( $quiz_data['graded'] as $item ) {
			if ( ! is_array( $item ) || 'graded' !== ( isset( $item['status'] ) ? $item['status'] : '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Accept only LearnDash's documented scalar passing states.
	 *
	 * @param mixed $value Quiz result pass value.
	 * @return bool
	 */
	private function is_passing_result( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * Refresh LearnDash's request-local course-progress view after quiz storage.
	 *
	 * @param int $user_id Learner ID.
	 * @return void
	 */
	private function refresh_course_progress_model( $user_id ) {
		if ( ! class_exists( '\\LDLMS_Factory_User' ) ) {
			return;
		}

		try {
			$progress = call_user_func( array( '\\LDLMS_Factory_User', 'course_progress' ), absint( $user_id ) );
			if ( is_object( $progress ) && method_exists( $progress, 'set_progress_unloaded' ) ) {
				$progress->set_progress_unloaded();
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * @param mixed $value WP_Post-like object or numeric ID.
	 * @return int
	 */
	private function object_or_id( $value ) {
		return is_object( $value ) && isset( $value->ID ) ? absint( $value->ID ) : absint( $value );
	}

	/**
	 * Require all quizzes under the same parent to be complete.
	 *
	 * @param int $parent_id Parent lesson/topic ID.
	 * @param int $user_id Learner ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private function all_parent_quizzes_complete( $parent_id, $user_id, $course_id ) {
		if ( ! function_exists( 'learndash_get_lesson_quiz_list' ) ) {
			return false;
		}

		$quizzes = learndash_get_lesson_quiz_list( $parent_id, $user_id, $course_id );
		if ( ! is_array( $quizzes ) ) {
			return false;
		}

		foreach ( $quizzes as $quiz ) {
			if ( ! is_array( $quiz ) || 'completed' !== ( isset( $quiz['status'] ) ? $quiz['status'] : '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param int    $parent_id Parent ID.
	 * @param string $parent_type Parent post type.
	 * @param int    $user_id Learner ID.
	 * @param int    $course_id Course ID.
	 * @return bool
	 */
	private function parent_is_complete( $parent_id, $parent_type, $user_id, $course_id ) {
		if ( 'sfwd-lessons' === $parent_type && function_exists( 'learndash_is_lesson_complete' ) ) {
			return (bool) learndash_is_lesson_complete( $user_id, $parent_id, $course_id );
		}

		if ( 'sfwd-topic' === $parent_type && function_exists( 'learndash_is_topic_complete' ) ) {
			return (bool) learndash_is_topic_complete( $user_id, $parent_id, $course_id );
		}

		return false;
	}
}
