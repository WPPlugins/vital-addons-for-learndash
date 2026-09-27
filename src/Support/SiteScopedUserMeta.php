<?php
/**
 * Resolve Vital Addons user-meta keys without leaking per-site state across a network.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class SiteScopedUserMeta {
	/**
	 * Keep the original key on single sites and the network's main site for
	 * backward compatibility. Subsites receive their own deterministic suffix
	 * because WordPress user metadata is otherwise shared across the network.
	 *
	 * @param string $base_key Unsuffixed plugin-owned metadata key.
	 * @return string
	 */
	public static function key( $base_key ) {
		$base_key = is_string( $base_key ) ? trim( $base_key ) : '';
		if ( '' === $base_key || ! is_multisite() || ! function_exists( 'get_current_blog_id' ) ) {
			return $base_key;
		}

		$site_id = absint( get_current_blog_id() );
		$main_id = function_exists( 'get_main_site_id' ) ? absint( get_main_site_id() ) : 0;
		if ( $site_id <= 0 || $main_id <= 0 || $site_id === $main_id ) {
			return $base_key;
		}

		return $base_key . '_' . $site_id;
	}
}
