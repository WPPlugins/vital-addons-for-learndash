<?php
/**
 * Continue After Failed Quiz module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Quiz;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class ContinueAfterFailedQuiz implements ModuleInterface {
	/**
	 * Browser asset handle.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'lmscfp-continue-after-failed-quiz';

	/**
	 * Whether this module has registered its hooks.
	 *
	 * @var bool
	 */
	private $registered = false;

	/**
	 * Register the truthful failed-result Continue adapter.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_script' ), 20 );
		add_filter( 'learndash_quiz_continue_link', array( $this, 'capture_continue_link' ), 20, 2 );
		add_filter( 'learndash_quiz_completed_result_settings', array( $this, 'preserve_continue_slot' ), 20, 2 );
	}

	/**
	 * Load the small event adapter on public pages where a quiz may be embedded.
	 *
	 * @return void
	 */
	public function enqueue_script() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			LMSCFP_URL . 'assets/continue-after-failed-quiz.js',
			array( 'jquery' ),
			LMSCFP_VERSION,
			true
		);
	}

	/**
	 * Retain LearnDash's exact native link for the matching rendered quiz.
	 *
	 * The link is copied into a per-quiz queue because Shared Course Steps can
	 * render the same quiz with different course-aware destinations on one page.
	 *
	 * @param mixed $link Native Continue anchor HTML.
	 * @param mixed $url Native course-aware Continue URL.
	 * @return mixed
	 */
	public function capture_continue_link( $link, $url ) {
		if ( ! is_string( $link ) || '' === $link || ! is_string( $url ) || '' === $url ) {
			return $link;
		}

		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( ! is_string( $query ) || '' === $query ) {
			return $link;
		}

		$query_args = array();
		wp_parse_str( $query, $query_args );
		$quiz_id = isset( $query_args['quiz_id'] ) ? $this->normalize_quiz_id( $query_args['quiz_id'] ) : 0;
		if ( ! $this->is_learndash_quiz( $quiz_id ) ) {
			return $link;
		}

		$quiz_key  = wp_json_encode( (string) $quiz_id );
		$link_json = wp_json_encode( $link, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( false === $quiz_key || false === $link_json ) {
			return $link;
		}

		$inline = 'window.lmscfpFailedQuizContinueLinks=window.lmscfpFailedQuizContinueLinks||{};'
			. 'window.lmscfpFailedQuizContinueLinks[' . $quiz_key . ']=window.lmscfpFailedQuizContinueLinks[' . $quiz_key . ']||[];'
			. 'window.lmscfpFailedQuizContinueLinks[' . $quiz_key . '].push(' . $link_json . ');';
		wp_add_inline_script( self::SCRIPT_HANDLE, $inline, 'after' );

		return $link;
	}

	/**
	 * Keep LearnDash's empty Continue slot after its completion AJAX response.
	 *
	 * @param mixed $settings LearnDash result presentation settings.
	 * @param mixed $quiz_data Completed quiz payload.
	 * @return mixed
	 */
	public function preserve_continue_slot( $settings, $quiz_data ) {
		if ( ! is_array( $settings ) || ! is_array( $quiz_data ) ) {
			return $settings;
		}

		$quiz_id = isset( $quiz_data['quiz'] ) ? $this->normalize_quiz_id( $quiz_data['quiz'] ) : 0;
		$failed  = array_key_exists( 'pass', $quiz_data )
			&& in_array( $quiz_data['pass'], array( 0, false, '0' ), true );
		if ( ! $failed || ! $this->is_learndash_quiz( $quiz_id ) ) {
			return $settings;
		}

		$settings['showContinueButton'] = 1;

		return $settings;
	}

	/**
	 * Validate one LearnDash quiz ID.
	 *
	 * @param int $quiz_id Candidate ID.
	 * @return bool
	 */
	private function is_learndash_quiz( $quiz_id ) {
		return $quiz_id > 0
			&& function_exists( 'learndash_get_post_type_slug' )
			&& learndash_get_post_type_slug( 'quiz' ) === get_post_type( $quiz_id );
	}

	/**
	 * Normalize LearnDash's integer or digit-only string quiz ID.
	 *
	 * @param mixed $value Candidate value.
	 * @return int
	 */
	private function normalize_quiz_id( $value ) {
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
