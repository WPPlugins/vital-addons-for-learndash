<?php
/**
 * Guardedly complete a quiz's parent after final manual essay grading.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\ProgressWriteGuard;
use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;

defined( 'ABSPATH' ) || exit;

final class AutocompleteAfterQuizGrading implements ModuleInterface {
	/** @var bool */
	private $registered = false;

	/**
	 * Register the current LearnDash post-grading lifecycle action.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		add_action( 'learndash_essay_all_quiz_data_updated', array( $this, 'handle_graded_essay_action' ), 20, 4 );
		$this->registered = true;
	}

	/**
	 * LearnDash action adapter for the testable grading decision.
	 *
	 * @param int      $pro_quiz_id LearnDash ProQuiz ID.
	 * @param int      $question_id ProQuiz question ID.
	 * @param array    $updated_scoring Updated score data.
	 * @param \WP_Post $essay Essay post.
	 * @return void
	 */
	public function handle_graded_essay_action( $pro_quiz_id, $question_id, $updated_scoring, $essay ) {
		$this->handle_graded_essay( $pro_quiz_id, $question_id, $updated_scoring, $essay );
	}

	/**
	 * Resolve the exact graded attempt and complete its parent step when eligible.
	 *
	 * @param int      $pro_quiz_id LearnDash ProQuiz ID.
	 * @param int      $question_id ProQuiz question ID.
	 * @param array    $updated_scoring Updated score data.
	 * @param \WP_Post $essay Essay post.
	 * @return bool Whether this call completed the parent step.
	 */
	public function handle_graded_essay( $pro_quiz_id, $question_id, $updated_scoring, $essay ) {
		unset( $updated_scoring );

		$question_id = absint( $question_id );
		if ( ! is_a( $essay, 'WP_Post' ) || 'sfwd-essays' !== $essay->post_type || empty( $essay->post_author ) || $question_id <= 0 ) {
			return false;
		}

		$user_id = absint( $essay->post_author );
		return ProgressWriteGuard::run(
			$user_id,
			function () use ( $user_id, $pro_quiz_id, $question_id, $essay ) {
				// Read the exact persisted attempt only after any preceding writer finishes.
				$attempt = $this->find_attempt( $user_id, absint( $pro_quiz_id ), $question_id, absint( $essay->ID ) );
				if ( empty( $attempt ) || ! $this->attempt_is_fully_graded_and_passed( $attempt ) ) {
					return false;
				}

				return $this->complete_locked_parent( $attempt, $user_id );
			}
		);
	}

	/**
	 * Complete the quiz and its lesson/topic parent through LearnDash's public API.
	 *
	 * Current LearnDash may already have completed the eligible parent before its
	 * final grading action runs. The early completion check makes that standard
	 * path an explicit no-write exit while retaining a fallback for compatible
	 * grading integrations that leave the final stored attempt incomplete.
	 *
	 * Public for rollback-only integration coverage of the progress-writing boundary.
	 *
	 * @param array $attempt Final LearnDash quiz-attempt data.
	 * @param int   $user_id Learner ID.
	 * @return bool Whether this call completed the parent step.
	 */
	public function complete_parent_from_attempt( array $attempt, $user_id ) {
		$user_id = absint( $user_id );
		return ProgressWriteGuard::run(
			$user_id,
			function () use ( $attempt, $user_id ) {
				return $this->complete_locked_parent( $attempt, $user_id );
			}
		);
	}

	/**
	 * Hold one learner lock across the native quiz and parent completion checks.
	 *
	 * @param array $attempt Final LearnDash quiz-attempt data.
	 * @param int   $user_id Learner ID.
	 * @return bool
	 */
	private function complete_locked_parent( array $attempt, $user_id ) {
		$quiz_id   = isset( $attempt['quiz'] ) ? absint( $attempt['quiz'] ) : 0;
		$course_id = isset( $attempt['course'] ) ? absint( $attempt['course'] ) : 0;

		$quiz   = get_post( $quiz_id );
		$course = get_post( $course_id );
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

		// LearnDash rebuilds this model from both course progress and quiz attempts.
		// A grading integration can update `_sfwd-quizzes` after the model was read
		// earlier in the same request, leaving the quiz list current but the native
		// parent-completion guard stale. Reload only the request-local model; every
		// subsequent completion decision still runs through LearnDash's public API.
		$this->refresh_course_progress_model( $user_id );
		if ( $this->parent_is_complete( $parent_id, $parent_type, $user_id, $course_id ) ) {
			return false;
		}

		if ( ! $this->quiz_is_complete( $user_id, $quiz_id, $course_id ) ) {
			if ( ! function_exists( 'learndash_process_mark_complete' ) ) {
				return false;
			}

			learndash_process_mark_complete( $user_id, $quiz_id, false, $course_id );
			if ( ! $this->quiz_is_complete( $user_id, $quiz_id, $course_id ) ) {
				return false;
			}

			$this->refresh_course_progress_model( $user_id );

			// LearnDash 5.x may complete the parent automatically while completing the quiz.
			if ( $this->parent_is_complete( $parent_id, $parent_type, $user_id, $course_id ) ) {
				return true;
			}
		}

		if ( ! $this->all_parent_quizzes_complete( $parent_id, $user_id, $course_id ) ) {
			return false;
		}

		return function_exists( 'learndash_process_mark_complete' )
			? (bool) learndash_process_mark_complete( $user_id, $parent_id, false, $course_id )
			: false;
	}

	/**
	 * Refresh LearnDash's request-local course model after an attempt changes.
	 *
	 * The model method is public in current LearnDash, but feature detection keeps
	 * older compatible runtimes fail-safe. This clears no persistent cache and
	 * writes no progress.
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
	 * Match the essay to one exact user quiz attempt, including repeat attempts.
	 *
	 * @param int $user_id Learner ID.
	 * @param int $pro_quiz_id ProQuiz ID.
	 * @param int $question_id ProQuiz question ID.
	 * @param int $essay_id Essay post ID.
	 * @return array
	 */
	private function find_attempt( $user_id, $pro_quiz_id, $question_id, $essay_id ) {
		$attempts = get_user_meta( $user_id, '_sfwd-quizzes', true );
		if ( ! is_array( $attempts ) ) {
			return array();
		}

		$essay_time = absint( get_post_meta( $essay_id, 'quiz_time', true ) );
		foreach ( $attempts as $attempt ) {
			if ( ! is_array( $attempt ) || absint( isset( $attempt['pro_quizid'] ) ? $attempt['pro_quizid'] : 0 ) !== $pro_quiz_id ) {
				continue;
			}

			if ( $essay_time > 0 && absint( isset( $attempt['time'] ) ? $attempt['time'] : 0 ) !== $essay_time ) {
				continue;
			}

			$graded = isset( $attempt['graded'] ) && is_array( $attempt['graded'] ) ? $attempt['graded'] : array();
			$item   = isset( $graded[ $question_id ] ) && is_array( $graded[ $question_id ] ) ? $graded[ $question_id ] : array();
			if ( absint( isset( $item['post_id'] ) ? $item['post_id'] : 0 ) === $essay_id ) {
				return $attempt;
			}
		}

		return array();
	}

	/**
	 * Require every manual item to be final and the recalculated attempt to pass.
	 *
	 * @param array $attempt Quiz attempt.
	 * @return bool
	 */
	private function attempt_is_fully_graded_and_passed( array $attempt ) {
		if ( empty( $attempt['has_graded'] ) || empty( $attempt['pass'] ) || empty( $attempt['graded'] ) || ! is_array( $attempt['graded'] ) ) {
			return false;
		}

		foreach ( $attempt['graded'] as $item ) {
			if ( ! is_array( $item ) || 'graded' !== ( isset( $item['status'] ) ? $item['status'] : '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check whether every quiz attached to the same parent step is complete.
	 *
	 * @param int $parent_id Parent lesson/topic ID.
	 * @param int $user_id Learner ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 * @phpstan-impure Reads completion state that may change after LearnDash writes progress.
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
	 * @param int $user_id Learner ID.
	 * @param int $quiz_id Quiz ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 * @phpstan-impure Reads completion state that may change after LearnDash writes progress.
	 */
	private function quiz_is_complete( $user_id, $quiz_id, $course_id ) {
		return function_exists( 'learndash_is_quiz_complete' )
			&& learndash_is_quiz_complete( $user_id, $quiz_id, $course_id );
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
