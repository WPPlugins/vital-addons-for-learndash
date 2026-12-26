<?php
/**
 * Disable Video Autoplay on Mobile module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class DisableVideoAutoplayMobile implements ModuleInterface {
	/**
	 * Whether runtime hooks have already been registered.
	 *
	 * @var bool
	 */
	private $registered = false;

	/**
	 * Whether the LearnDash controller guard has already been attached.
	 *
	 * @var bool
	 */
	private $runtime_guard_attached = false;

	/**
	 * Register cache-neutral runtime hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		add_filter( 'learndash_lesson_video_data', array( $this, 'mark_video_data' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_guard_script' ), 20 );
		add_action( 'wp_footer', array( $this, 'attach_learndash_runtime_guard' ), 2 );
	}

	/**
	 * Add a device-neutral marker without changing LearnDash's server-rendered autoplay value.
	 *
	 * @param array $video_data LearnDash video-progression data.
	 * @param array $step_settings LearnDash step settings.
	 * @return array
	 */
	public function mark_video_data( $video_data, $step_settings ) {
		unset( $step_settings );

		if ( ! is_array( $video_data ) ) {
			return $video_data;
		}

		$video_data['lmscfp_disable_mobile_autoplay'] = true;

		return $video_data;
	}

	/**
	 * Load the early browser guard only on LearnDash lesson/topic screens.
	 *
	 * @return void
	 */
	public function enqueue_guard_script() {
		if ( ! is_singular( array( 'sfwd-lessons', 'sfwd-topic' ) ) ) {
			return;
		}

		wp_enqueue_script(
			'lmscfp-mobile-video-guard',
			LMSCFP_URL . 'assets/mobile-video-guard.js',
			array(),
			$this->asset_version(),
			false
		);
	}

	/**
	 * Mutate LearnDash's localized runtime flag before its video controller executes.
	 *
	 * @return void
	 */
	public function attach_learndash_runtime_guard() {
		if (
			$this->runtime_guard_attached
			||
			! wp_script_is( 'lmscfp-mobile-video-guard', 'enqueued' )
			|| ! wp_script_is( 'learndash_video_script_js', 'enqueued' )
		) {
			return;
		}

		$attached = wp_add_inline_script(
			'learndash_video_script_js',
			// Keep the footer handoff in sync with late viewport changes in mobile-video-guard.js.
			"if ( document.documentElement && document.documentElement.getAttribute( 'data-lmscfp-mobile-video-guard' ) === 'active' && typeof learndash_video_data === 'object' && learndash_video_data && learndash_video_data.lmscfp_disable_mobile_autoplay ) {
				if ( learndash_video_data.videos_found_provider === 'vimeo' && [ true, 1, '1' ].includes( learndash_video_data.videos_auto_start ) ) {
					learndash_video_data.videos_show_controls = '1';
				}
				learndash_video_data.videos_auto_start = false;
			}",
			'before'
		);

		if ( $attached ) {
			$this->runtime_guard_attached = true;
		}
	}

	/**
	 * Use a stable cache key that changes when the guard asset changes.
	 *
	 * @return string
	 */
	private function asset_version() {
		$asset_path = dirname( __DIR__, 3 ) . '/assets/mobile-video-guard.js';
		$modified   = is_readable( $asset_path ) ? filemtime( $asset_path ) : false;

		return false === $modified
			? LMSCFP_VERSION
			: LMSCFP_VERSION . '.' . (string) $modified;
	}
}
