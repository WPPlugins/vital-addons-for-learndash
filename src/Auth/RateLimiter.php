<?php
/**
 * Small privacy-preserving throttle for public authentication endpoints.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Auth;

defined( 'ABSPATH' ) || exit;

final class RateLimiter {
	private const WINDOW = 900;

	/**
	 * Whether another attempt is allowed for this visitor and, when given, for
	 * this account. Checking the account as well stops one account from being
	 * attacked from many addresses, and stops one address from resetting its
	 * own counter with an unrelated successful login.
	 *
	 * @param string $action Endpoint key.
	 * @param string $account Optional submitted username or email.
	 * @return bool
	 */
	public function allowed( $action, $account = '' ) {
		if ( ! $this->bucket_allowed( $action, $this->key( $action ), 'ip' ) ) {
			return false;
		}

		$account_key = $this->account_key( $action, $account );
		return '' === $account_key || $this->bucket_allowed( $action, $account_key, 'account' );
	}

	/**
	 * Count one attempt for the visitor and, when given, the account.
	 *
	 * @param string $action Endpoint key.
	 * @param string $account Optional submitted username or email.
	 * @return void
	 */
	public function hit( $action, $account = '' ) {
		$this->increment( $this->key( $action ), 1 );

		$account_key = $this->account_key( $action, $account );
		if ( '' !== $account_key ) {
			$this->increment( $account_key, 1 );
		}
	}

	/**
	 * Return one reserved visitor attempt after it succeeded. Attempts are
	 * reserved before authentication so parallel requests cannot all pass the
	 * check; successful ones are then refunded so a shared network address is
	 * not locked out by ordinary logins.
	 *
	 * @param string $action Endpoint key.
	 * @return void
	 */
	public function refund( $action ) {
		$this->increment( $this->key( $action ), -1 );
	}

	/**
	 * Clear one throttle. With an account, only that account's counter is
	 * cleared; the visitor's address counter is kept so a successful login to
	 * one account cannot erase failed guesses against another.
	 *
	 * @param string $action Endpoint key.
	 * @param string $account Optional username or email.
	 * @return void
	 */
	public function clear( $action, $account = '' ) {
		$account_key = $this->account_key( $action, $account );
		delete_transient( '' !== $account_key ? $account_key : $this->key( $action ) );
	}

	/**
	 * @param string $action Endpoint key.
	 * @param string $key Transient key.
	 * @param string $scope "ip" or "account".
	 * @return bool
	 */
	private function bucket_allowed( $action, $key, $scope ) {
		$default  = 'login' === $action ? 10 : 5;
		$filtered = apply_filters( 'lmscfp_frontend_login_rate_limit', $default, $action, $scope );
		$limit    = is_scalar( $filtered ) && is_numeric( $filtered ) ? (int) $filtered : $default;
		if ( $limit <= 0 ) {
			return true;
		}

		return $this->count( $key ) < $limit;
	}

	/**
	 * @param string $key Transient key.
	 * @return int
	 */
	private function count( $key ) {
		$current = get_transient( $key );
		return is_scalar( $current ) && is_numeric( $current ) ? max( 0, (int) $current ) : 0;
	}

	/**
	 * @param string $key Transient key.
	 * @param int    $delta Change.
	 * @return void
	 */
	private function increment( $key, $delta ) {
		$count = max( 0, $this->count( $key ) + (int) $delta );
		if ( 0 === $count ) {
			delete_transient( $key );
			return;
		}
		set_transient( $key, $count, self::WINDOW );
	}

	/**
	 * Hash request data so no plain IP address is stored in the database.
	 *
	 * @param string $action Endpoint key.
	 * @return string
	 */
	private function key( $action ) {
		$fingerprint = hash_hmac( 'sha256', $this->client_ip(), wp_salt( 'nonce' ) );
		return 'lmscfp_auth_' . sanitize_key( $action ) . '_' . substr( $fingerprint, 0, 24 );
	}

	/**
	 * Hash a normalized account identifier. Usernames and email addresses of
	 * the same account share one counter so an attacker cannot double the
	 * budget by alternating between them.
	 *
	 * @param string $action Endpoint key.
	 * @param mixed  $account Submitted username or email.
	 * @return string Empty when no usable identifier was supplied.
	 */
	private function account_key( $action, $account ) {
		$account = is_scalar( $account ) ? strtolower( trim( (string) $account ) ) : '';
		if ( '' === $account ) {
			return '';
		}

		if ( function_exists( 'is_email' ) && is_email( $account ) && function_exists( 'get_user_by' ) ) {
			$user = get_user_by( 'email', $account );
			if ( $user && isset( $user->user_login ) && '' !== (string) $user->user_login ) {
				$account = strtolower( (string) $user->user_login );
			}
		}

		$fingerprint = hash_hmac( 'sha256', 'account|' . $account, wp_salt( 'nonce' ) );
		return 'lmscfp_auth_' . sanitize_key( $action ) . '_u_' . substr( $fingerprint, 0, 22 );
	}

	/**
	 * Visitor address. Sites behind a reverse proxy or CDN can supply the real
	 * client address from a header they trust through the
	 * lmscfp_frontend_login_client_ip filter; otherwise every visitor would
	 * share the proxy's single counter. Forwarded headers are never trusted by
	 * default because any visitor can forge them.
	 *
	 * @return string
	 */
	private function client_ip() {
		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$filtered = apply_filters( 'lmscfp_frontend_login_client_ip', $ip );
		$ip       = is_string( $filtered ) ? trim( $filtered ) : $ip;
		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? 'unknown' : $ip;
	}
}
