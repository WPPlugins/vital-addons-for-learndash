<?php
/**
 * Serialize cooperating Vital Addons progress writers for one learner.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class ProgressWriteGuard {
	/** @var array<string,bool> Request-local recursion protection. */
	private static $active = array();

	/**
	 * Recheck eligibility and write under one connection-owned database lock.
	 *
	 * LearnDash stores multiple courses in one user-meta value, so locking only
	 * a course/step would still allow lost updates. No persistent lock option or
	 * lease is created. A timeout/error never falls through to an unlocked write.
	 * Other plugins and native LearnDash writers do not participate in this lock.
	 *
	 * @param int      $user_id Learner ID.
	 * @param callable $operation Eligibility checks and native completion call.
	 * @return bool Whether the operation completed a step.
	 */
	public static function run( $user_id, callable $operation ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id <= 0 || ! is_object( $wpdb ) || empty( $wpdb->usermeta ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}

		$database = defined( 'DB_NAME' ) ? DB_NAME : '';
		$key      = 'lmscfp_progress_' . sha1( $database . ':' . $wpdb->usermeta . ':' . $user_id );
		if ( isset( self::$active[ $key ] ) ) {
			return false;
		}

		// These connection-owned synchronization queries must not use object cache.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic cross-request synchronization, not content storage.
		if ( '1' !== (string) $acquired ) {
			return false;
		}

		self::$active[ $key ] = true;
		try {
			// A waiting request may have read both caches before the other writer.
			wp_cache_delete( $user_id, 'user_meta' );
			foreach ( array( 'course_progress', 'quiz_progress' ) as $method ) {
				if ( is_callable( array( '\\LDLMS_Factory_User', $method ) ) ) {
					$model = call_user_func( array( '\\LDLMS_Factory_User', $method ), $user_id );
					if ( is_object( $model ) && method_exists( $model, 'set_progress_unloaded' ) ) {
						$model->set_progress_unloaded();
					}
				}
			}
			return (bool) $operation();
		} finally {
			unset( self::$active[ $key ] );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the exact connection-owned lock even after an exception.
		}
	}
}
