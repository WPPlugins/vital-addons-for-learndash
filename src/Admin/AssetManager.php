<?php
/**
 * Conditional admin asset loading.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

defined( 'ABSPATH' ) || exit;

final class AssetManager {
	/** @var string */
	private $screen_hook = '';

	/**
	 * Register the admin enqueue listener.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Remember the exact hook returned by add_submenu_page().
	 *
	 * @param string $screen_hook Screen hook suffix.
	 * @return void
	 */
	public function set_screen_hook( $screen_hook ) {
		$this->screen_hook = (string) $screen_hook;
	}

	/**
	 * Load assets only on Vital Addons's control page.
	 *
	 * @param string $screen_hook Current screen hook.
	 * @return void
	 */
	public function enqueue( $screen_hook ) {
		if ( '' === $this->screen_hook || $screen_hook !== $this->screen_hook ) {
			return;
		}

		wp_enqueue_style(
			'lmscfp-frontend-appearance',
			LMSCFP_URL . 'assets/frontend-appearance.css',
			array(),
			$this->asset_version( 'assets/frontend-appearance.css' )
		);

		wp_enqueue_style(
			'lmscfp-admin',
			LMSCFP_URL . 'assets/admin.css',
			array( 'lmscfp-frontend-appearance' ),
			$this->asset_version( 'assets/admin.css' )
		);

		wp_enqueue_script(
			'lmscfp-admin',
			LMSCFP_URL . 'assets/admin.js',
			array(),
			$this->asset_version( 'assets/admin.js' ),
			true
		);
		wp_enqueue_script( 'lmscfp-bulk-access', LMSCFP_URL . 'assets/bulk-access.js', array( 'wp-i18n' ), $this->asset_version( 'assets/bulk-access.js' ), true );
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-bulk-access', 'vital-addons-for-learndash', dirname( __DIR__, 2 ) . '/languages' );
		}
	}

	/**
	 * Build a stable cache key that changes only when the packaged asset changes.
	 *
	 * @param string $relative_path Plugin-relative asset path.
	 * @return string
	 */
	private function asset_version( $relative_path ) {
		$asset_path = dirname( __DIR__, 2 ) . '/' . ltrim( (string) $relative_path, '/' );
		$modified   = is_readable( $asset_path ) ? filemtime( $asset_path ) : false;

		return false === $modified
			? LMSCFP_VERSION
			: LMSCFP_VERSION . '.' . (string) $modified;
	}
}
