<?php
/**
 * Shared internal redirect validation and loop protection.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class RedirectPolicy {
	/**
	 * Normalize a same-site HTTP(S) destination to an absolute URL.
	 *
	 * @param string $candidate Raw destination.
	 * @return string Empty when the destination is malformed or external.
	 */
	public function normalize( $candidate ) {
		// Stored options and third-party filters are not guaranteed to retain the
		// expected scalar shape. Fail closed before casting so a corrupted array,
		// object, resource, or Stringable value cannot fatal on a front-end request.
		if ( ! is_string( $candidate ) ) {
			return '';
		}

		$candidate = trim( wp_strip_all_tags( $candidate ) );
		if ( '' === $candidate || 0 === strpos( $candidate, '//' ) || false !== strpos( $candidate, '\\' ) ) {
			return '';
		}

		if ( 0 === strpos( $candidate, '/' ) ) {
			$candidate = home_url( $candidate );
		} elseif ( ! preg_match( '#^https?://#i', $candidate ) ) {
			return '';
		}

		$candidate = esc_url_raw( $candidate );
		$validated = wp_validate_redirect( $candidate, '' );
		if ( '' === $validated ) {
			return '';
		}

		$home_parts        = wp_parse_url( home_url( '/' ) );
		$destination_parts = wp_parse_url( $validated );
		if (
			! is_array( $home_parts )
			|| ! is_array( $destination_parts )
			|| empty( $destination_parts['scheme'] )
			|| ! in_array( strtolower( $destination_parts['scheme'] ), array( 'http', 'https' ), true )
			|| empty( $destination_parts['host'] )
			|| empty( $home_parts['host'] )
			|| strtolower( $destination_parts['scheme'] ) !== strtolower( $home_parts['scheme'] )
				|| strtolower( $destination_parts['host'] ) !== strtolower( $home_parts['host'] )
				|| $this->effective_port( $destination_parts ) !== $this->effective_port( $home_parts )
				|| ! $this->path_is_within_home( $home_parts, $destination_parts )
				|| isset( $destination_parts['user'] )
				|| isset( $destination_parts['pass'] )
		) {
			return '';
		}

		return $validated;
	}

	/**
	 * Keep same-origin redirects inside the current WordPress site's home path.
	 * This distinction matters on subdirectory multisite networks, where every
	 * site shares a host but owns a different path prefix.
	 *
	 * @param array $home_parts Parsed current-site home URL.
	 * @param array $destination_parts Parsed redirect URL.
	 * @return bool
	 */
	private function path_is_within_home( array $home_parts, array $destination_parts ) {
		$home_path        = $this->canonical_path( isset( $home_parts['path'] ) ? $home_parts['path'] : '/' );
		$destination_path = $this->canonical_path( isset( $destination_parts['path'] ) ? $destination_parts['path'] : '/' );
		if ( '' === $home_path || '' === $destination_path ) {
			return false;
		}

		$home_boundary = rtrim( $home_path, '/' );
		if ( '' === $home_boundary ) {
			return true;
		}

		return $destination_path === $home_boundary
			|| 0 === strpos( $destination_path, $home_boundary . '/' );
	}

	/**
	 * Resolve encoded separators and dot segments before comparing URL paths.
	 * Invalid upward traversal and control characters fail closed.
	 *
	 * @param mixed $path Candidate URL path.
	 * @return string
	 */
	private function canonical_path( $path ) {
		$path = is_string( $path ) ? $path : '/';
		for ( $pass = 0; $pass < 3; ++$pass ) {
			$decoded = rawurldecode( $path );
			if ( $decoded === $path ) {
				break;
			}
			$path = $decoded;
		}
		if ( false !== strpos( $path, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			return '';
		}

		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( empty( $segments ) ) {
					return '';
				}
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		return '/' . implode( '/', $segments );
	}

	/**
	 * Whether a destination points back into WordPress's authentication script.
	 *
	 * @param string $candidate Destination URL.
	 * @return bool
	 */
	public function is_authentication_loop( $candidate ) {
		$candidate = $this->normalize( $candidate );
		if ( '' === $candidate ) {
			return false;
		}

		$candidate_path = $this->normalized_path( $candidate );
		// Do not use wp_login_url() here. Front-end authentication modules are
		// expected to filter that URL, which could otherwise make their own safe
		// login page look like a recursive wp-login.php destination.
		$login_path = $this->normalized_path( site_url( 'wp-login.php', 'login' ) );

		return '' !== $candidate_path && $candidate_path === $login_path;
	}

	/**
	 * @param array $parts Parsed URL parts.
	 * @return int
	 */
	private function effective_port( array $parts ) {
		if ( isset( $parts['port'] ) ) {
			return (int) $parts['port'];
		}

		return isset( $parts['scheme'] ) && 'https' === strtolower( $parts['scheme'] ) ? 443 : 80;
	}

	/**
	 * @param string $url URL.
	 * @return string
	 */
	private function normalized_path( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return '/' . ltrim( rtrim( (string) $path, '/' ), '/' );
	}
}
