<?php
/**
 * Explicit private-response headers across supported WordPress versions.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class PrivateResponse {

	/**
	 * Preserve native cache-prevention headers and strengthen owned responses.
	 *
	 * @param mixed $headers Native headers, possibly filtered by another plugin.
	 * @return array<string,mixed>
	 */
	public static function headers( $headers ) {
		$headers                  = is_array( $headers ) ? $headers : array();
		$headers['Cache-Control'] = 'no-cache, must-revalidate, max-age=0, no-store, private';
		return $headers;
	}

	/**
	 * Apply the policy only during this owned response's native header call.
	 *
	 * @return void
	 */
	public static function send_headers() {
		if ( ! function_exists( 'nocache_headers' ) ) {
			return;
		}

		// A distinct closure preserves outer calls and pre-existing callbacks.
		$filter = static function ( $headers ) {
			return self::headers( $headers );
		};
		add_filter( 'nocache_headers', $filter, PHP_INT_MAX );
		try {
			nocache_headers();
		} finally {
			remove_filter( 'nocache_headers', $filter, PHP_INT_MAX );
		}
	}
}
