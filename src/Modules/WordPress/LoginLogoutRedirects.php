<?php
/**
 * Safe login and logout destinations for non-administrator users.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\RedirectPolicy;

defined( 'ABSPATH' ) || exit;

final class LoginLogoutRedirects implements ModuleInterface {
	/** @var array<string,mixed> */
	private $settings;

	/** @var RedirectPolicy */
	private $policy;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->policy   = new RedirectPolicy();
		$this->settings = array(
			'login_destination'           => $this->safe_auth_destination( isset( $settings['login_destination'] ) ? $settings['login_destination'] : '' ),
			'logout_destination'          => $this->safe_auth_destination( isset( $settings['logout_destination'] ) ? $settings['logout_destination'] : '' ),
			'preserve_requested_redirect' => ! array_key_exists( 'preserve_requested_redirect', $settings ) || ! empty( $settings['preserve_requested_redirect'] ),
		);
	}

	/**
	 * Register only the redirect direction that has a usable destination.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		if ( '' !== $this->settings['login_destination'] ) {
			add_filter( 'login_redirect', array( $this, 'filter_login_redirect' ), 999, 3 );
		}

		if ( '' !== $this->settings['logout_destination'] ) {
			add_filter( 'logout_redirect', array( $this, 'filter_logout_redirect' ), 999, 3 );
		}
	}

	/**
	 * @param string         $redirect_to Core-validated destination.
	 * @param string         $requested_redirect_to Explicit requested destination.
	 * @param \WP_User|mixed $user Authenticated user or an authentication error.
	 * @return string
	 */
	public function filter_login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! $this->should_apply( $user, 'login', $redirect_to, $requested_redirect_to ) ) {
			return $redirect_to;
		}

		$requested_destination = $this->preserved_requested_destination( $requested_redirect_to );
		if ( '' !== $requested_destination ) {
			return $requested_destination;
		}

		$destination = apply_filters( 'lmscfp_login_redirect_url', $this->settings['login_destination'], $user, $redirect_to );

		return $this->validated_destination_or_fallback( $destination, $redirect_to );
	}

	/**
	 * @param string         $redirect_to Core destination.
	 * @param string         $requested_redirect_to Explicit requested destination.
	 * @param \WP_User|mixed $user User being logged out.
	 * @return string
	 */
	public function filter_logout_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! $this->should_apply( $user, 'logout', $redirect_to, $requested_redirect_to ) ) {
			return $redirect_to;
		}

		$requested_destination = $this->preserved_requested_destination( $requested_redirect_to );
		if ( '' !== $requested_destination ) {
			return $requested_destination;
		}

		$destination = apply_filters( 'lmscfp_logout_redirect_url', $this->settings['logout_destination'], $user, $redirect_to );

		return $this->validated_destination_or_fallback( $destination, $redirect_to );
	}

	/**
	 * @param mixed  $user User value.
	 * @param string $direction login or logout.
	 * @param string $redirect_to Core destination.
	 * @param string $requested_redirect_to Requested destination.
	 * @return bool
	 */
	private function should_apply( $user, $direction, $redirect_to, $requested_redirect_to ) {
		if (
			! is_a( $user, 'WP_User' )
			|| $this->is_restricted_request()
			|| user_can( $user, 'manage_options' )
			|| ( function_exists( 'is_super_admin' ) && is_super_admin( $user->ID ) )
		) {
			return false;
		}

		return (bool) apply_filters(
			'lmscfp_' . $direction . '_redirect_should_apply',
			true,
			$user,
			$redirect_to,
			$requested_redirect_to
		);
	}

	/**
	 * @param mixed $requested_redirect_to Requested destination.
	 * @return string
	 */
	private function preserved_requested_destination( $requested_redirect_to ) {
		if ( ! $this->settings['preserve_requested_redirect'] ) {
			return '';
		}

		return $this->safe_auth_destination( $requested_redirect_to );
	}

	/**
	 * @param string $destination Candidate destination.
	 * @param string $fallback Existing WordPress destination.
	 * @return string
	 */
	private function validated_destination_or_fallback( $destination, $fallback ) {
		$destination = $this->safe_auth_destination( $destination );
		if ( '' !== $destination ) {
			return $destination;
		}

		$fallback = $this->safe_auth_destination( $fallback );

		return '' !== $fallback ? $fallback : home_url( '/' );
	}

	/**
	 * @param string $destination Candidate destination.
	 * @return string
	 */
	private function safe_auth_destination( $destination ) {
		$destination = $this->policy->normalize( $destination );
		if ( '' === $destination || $this->policy->is_authentication_loop( $destination ) ) {
			return '';
		}

		// Core loop detection deliberately uses the unfiltered wp-login.php path.
		// Redirect settings need one additional boundary: a custom login page from
		// Front End Login or another login_url adapter is also recursive after a
		// successful authentication. Ignore an external/malformed filtered URL.
		$custom_login_url = $this->policy->normalize( wp_login_url() );
		if ( '' !== $custom_login_url && $this->same_login_resource( $destination, $custom_login_url ) ) {
			return '';
		}

		return $destination;
	}

	/**
	 * Compare a destination with the current filtered login resource.
	 *
	 * Query-only login endpoints on the home page compare their identifying
	 * query arguments so a legitimate post-login home destination is not
	 * rejected while extra query arguments cannot disguise the login route.
	 *
	 * @param string $destination Validated same-site destination.
	 * @param string $login_url Validated filtered login URL.
	 * @return bool
	 */
	private function same_login_resource( $destination, $login_url ) {
		$destination_path = $this->normalized_path( $destination );
		$login_path       = $this->normalized_path( $login_url );
		if ( '' === $destination_path || $destination_path !== $login_path ) {
			return false;
		}

		if ( '/' !== $login_path ) {
			return true;
		}

		$login_query = wp_parse_url( $login_url, PHP_URL_QUERY );
		if ( ! is_string( $login_query ) || '' === trim( $login_query ) ) {
			// A filtered login URL that owns the bare home resource also owns that
			// resource when a fragment or unrelated query string is appended.
			return true;
		}

		$destination_query = wp_parse_url( $destination, PHP_URL_QUERY );
		if ( ! is_string( $destination_query ) || '' === trim( $destination_query ) ) {
			return false;
		}

		$login_arguments       = array();
		$destination_arguments = array();
		wp_parse_str( $login_query, $login_arguments );
		wp_parse_str( $destination_query, $destination_arguments );
		if ( empty( $login_arguments ) ) {
			return true;
		}

		foreach ( $login_arguments as $key => $value ) {
			if ( ! array_key_exists( $key, $destination_arguments ) || $destination_arguments[ $key ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param string $url Validated URL.
	 * @return string
	 */
	private function normalized_path( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return is_string( $path ) ? '/' . trim( $path, '/' ) : '';
	}

	/**
	 * @return bool
	 */
	private function is_restricted_request() {
		return ( wp_doing_ajax() && ! $this->is_featurepack_ajax_login() )
			|| wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() );
	}

	/**
	 * Vital Addons's own Front End Login form submits through admin-ajax.php when
	 * its AJAX option is on. That is an interactive learner login, not a
	 * background integration request, so the configured destination applies.
	 *
	 * @return bool
	 */
	private function is_featurepack_ajax_login() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification; the login handler verifies its own nonce.
		$action = isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		return 'lmscfp_frontend_login' === $action;
	}
}
