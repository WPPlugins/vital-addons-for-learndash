<?php
/**
 * Admin Quiz Testing module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Quiz;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class AdminQuizTesting implements ModuleInterface {
	/**
	 * Whether this module has registered its runtime hook.
	 *
	 * @var bool
	 */
	private $registered = false;

	/**
	 * Register the attempt decision used by LearnDash's quiz renderer.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		add_filter( 'learndash_quiz_attempts', array( $this, 'allow_administrator_attempt' ), 20, 4 );
		add_filter( 'learndash_prerequities_bypass', array( $this, 'allow_administrator_attempt_submission' ), 20, 4 );
	}

	/**
	 * Give the evaluated administrator another attempt without changing quiz data.
	 *
	 * The explicit user ID supplied by LearnDash is authoritative. Using the
	 * current viewer here can accidentally grant another learner an attempt when
	 * an administrator renders or processes learner-specific content.
	 *
	 * @param bool|int $attempts_left Whether the user has an attempt remaining.
	 * @param int      $attempts_count Attempts already recorded by LearnDash.
	 * @param int      $user_id User whose attempt is being evaluated.
	 * @param int      $quiz_id LearnDash quiz ID.
	 * @return bool|int
	 */
	public function allow_administrator_attempt( $attempts_left, $attempts_count, $user_id, $quiz_id ) {
		unset( $attempts_count );

		$user_id = $this->normalize_id( $user_id );
		$quiz_id = $this->normalize_id( $quiz_id );

		if (
			$attempts_left
			|| $user_id <= 0
			|| $quiz_id <= 0
			|| ! function_exists( 'learndash_get_post_type_slug' )
			|| learndash_get_post_type_slug( 'quiz' ) !== get_post_type( $quiz_id )
			|| ! user_can( $user_id, 'manage_options' )
		) {
			return $attempts_left;
		}

		return 1;
	}

	/**
	 * Keep the matching administrator attempt valid when LearnDash rechecks the
	 * run-once limit during quiz completion.
	 *
	 * LearnDash uses this legacy filter in three places. The lesson/topic call
	 * supplies non-quiz content, so strict quiz validation keeps lesson and topic
	 * access, prerequisites, and progression unchanged. Its two quiz calls (the
	 * attempt render and the completion-time lock check) also carry LearnDash's
	 * quiz-page prerequisite and progression checks, so an administrator taking
	 * a quiz skips those on that quiz as well; learners are never affected.
	 *
	 * @param mixed $can_bypass Earlier bypass decision.
	 * @param int   $user_id Evaluated user ID.
	 * @param int   $context_id Course or step context supplied by LearnDash.
	 * @param mixed $quiz Quiz post object or ID supplied by LearnDash.
	 * @return mixed
	 */
	public function allow_administrator_attempt_submission( $can_bypass, $user_id, $context_id, $quiz ) {
		unset( $context_id );

		if ( $can_bypass ) {
			return $can_bypass;
		}

		$user_id = $this->normalize_id( $user_id );
		$quiz_id = is_a( $quiz, 'WP_Post' )
			? $this->normalize_id( $quiz->ID )
			: $this->normalize_id( $quiz );

		if (
			$user_id <= 0
			|| $quiz_id <= 0
			|| ! function_exists( 'learndash_get_post_type_slug' )
			|| learndash_get_post_type_slug( 'quiz' ) !== get_post_type( $quiz_id )
			|| ! user_can( $user_id, 'manage_options' )
		) {
			return $can_bypass;
		}

		return true;
	}

	/**
	 * Normalize an integer or digit-only string without coercing malformed input.
	 *
	 * LearnDash supplies integers to the filter. The extra validation keeps direct
	 * and third-party calls fail-closed instead of converting arrays, objects,
	 * booleans, decimal strings, or signed values into unrelated content IDs.
	 *
	 * @param mixed $value Candidate user or quiz ID.
	 * @return int
	 */
	private function normalize_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}

		if ( ! is_string( $value ) ) {
			return 0;
		}

		$value = trim( $value );
		if ( '' === $value || 1 !== preg_match( '/^[0-9]+$/', $value ) ) {
			return 0;
		}

		return absint( $value );
	}
}
