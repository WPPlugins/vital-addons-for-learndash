<?php
/**
 * Stable cache versions for committed Vital Addons assets.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class AssetVersion {
	/**
	 * Return a cache key that changes whenever the packaged asset changes.
	 *
	 * Paths are supplied only by Vital Addons source code. Reject traversal anyway
	 * so this helper can never become a filesystem probe if reused incorrectly.
	 *
	 * @param string $relative_path Plugin-relative asset path.
	 * @return string
	 */
	public static function for_file( $relative_path ) {
		$relative_path = str_replace( '\\', '/', (string) $relative_path );
		$relative_path = ltrim( $relative_path, '/' );

		if ( '' === $relative_path || false !== strpos( $relative_path, '../' ) ) {
			return LMSCFP_VERSION;
		}

		$asset_path = dirname( __DIR__, 2 ) . '/' . $relative_path;
		$modified   = is_readable( $asset_path ) ? filemtime( $asset_path ) : false;

		return false === $modified
			? LMSCFP_VERSION
			: LMSCFP_VERSION . '.' . (string) $modified;
	}
}
