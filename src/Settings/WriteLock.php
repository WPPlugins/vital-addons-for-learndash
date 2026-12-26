<?php
/**
 * Serialize whole-record saves without replacing WordPress's option API.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Settings;

defined( 'ABSPATH' ) || exit;

final class WriteLock {
	/** @var array<string,bool> Prevent recursive acquisition on the same connection. */
	private static $held = array();

	/**
	 * Wait briefly for a cooperating writer, then discard the request's old snapshot.
	 *
	 * @param string $option Site option name.
	 * @return string Lock token, or an empty string on contention or failure.
	 */
	public static function acquire( $option ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return '';
		}

		$database = defined( 'DB_NAME' ) ? DB_NAME : '';
		$key      = 'lmscfp_save_' . sha1( $database . ':' . $wpdb->options . ':' . $option );
		if ( isset( self::$held[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connection-scoped mutex, never cached.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $key ) ) ) {
			return '';
		}

		self::$held[ $key ] = true;
		self::refresh( $option );
		return $key;
	}

	/**
	 * These records normally do not autoload. Handle legacy autoloaded rows too.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public static function refresh( $option ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( function_exists( 'wp_load_alloptions' ) && isset( wp_load_alloptions()[ $option ] ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * @param string $key Lock token from acquire().
	 * @return void
	 */
	public static function release( $key ) {
		global $wpdb;
		if ( isset( self::$held[ $key ] ) ) {
			unset( self::$held[ $key ] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release only this connection's named lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}

	/**
	 * Called only for a changed revision. A skipped or filtered write is not a save.
	 *
	 * @param string $option Option name.
	 * @param array  $next New record.
	 * @return bool
	 */
	public static function persist( $option, array $next ) {
		if ( ! update_option( $option, $next, false ) ) {
			return false;
		}
		self::refresh( $option );
		return get_option( $option ) === $next;
	}

	/** @return \WP_Error */
	public static function error() {
		return new \WP_Error( 'lmscfp_write_failed', __( 'The save could not be confirmed. Reload this page and try again.', 'vital-addons-for-learndash' ) );
	}
}
