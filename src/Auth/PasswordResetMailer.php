<?php
/**
 * Front-end reset-link and message customization using WordPress-native keys.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Auth;

defined( 'ABSPATH' ) || exit;

final class PasswordResetMailer {
	private const MARKER = '<!-- lmscfp-password-reset -->';

	/** @var array<string,mixed> */
	private $settings;

	/** @var callable */
	private $login_page_url;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings, callable $login_page_url ) {
		$this->settings       = $settings;
		$this->login_page_url = $login_page_url;
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_filter( 'retrieve_password_title', array( $this, 'filter_title' ), 20, 3 );
		add_filter( 'retrieve_password_message', array( $this, 'filter_message' ), 20, 4 );
		add_filter( 'wp_mail', array( $this, 'set_html_content_type' ) );
	}

	/**
	 * @param string   $title Core subject.
	 * @param string   $user_login User login.
	 * @param \WP_User $user User object.
	 * @return string
	 */
	public function filter_title( $title, $user_login = '', $user = null ) {
		unset( $user_login, $user );
		if ( '' === $this->reset_page_url() ) {
			return $title;
		}

		return $this->text( 'reset_email_subject', __( 'Password Reset', 'vital-addons-for-learndash' ) );
	}

	/**
	 * @param string   $message Core message.
	 * @param string   $key WordPress reset key.
	 * @param string   $user_login User login.
	 * @param \WP_User $user User object.
	 * @return string
	 */
	public function filter_message( $message, $key, $user_login, $user = null ) {
		unset( $user );
		$login_page = $this->reset_page_url();
		if ( '' === $login_page ) {
			return $message;
		}

		// add_query_arg() does not encode new values. Encode them like core's own
		// reset link so logins containing "+", "&", "#" or "%" survive the trip.
		$reset_link = add_query_arg(
			array(
				'lmscfp_action' => 'reset',
				'key'           => rawurlencode( (string) $key ),
				'login'         => rawurlencode( (string) $user_login ),
			),
			$login_page
		);
		$body       = isset( $this->settings['reset_email_body'] ) ? (string) $this->settings['reset_email_body'] : '';
		$body       = str_ireplace(
			array( '%User Login%', '%Reset Link%' ),
			array( esc_html( $user_login ), esc_url( $reset_link ) ),
			$body
		);

		return self::MARKER . wp_kses_post( $body );
	}

	/**
	 * Add an HTML content type only to the message marked by this class.
	 *
	 * @param array $mail Mail arguments.
	 * @return array
	 */
	public function set_html_content_type( $mail ) {
		if ( ! is_array( $mail ) || empty( $mail['message'] ) || ! is_scalar( $mail['message'] ) || false === strpos( (string) $mail['message'], self::MARKER ) ) {
			return $mail;
		}

		$mail['message'] = str_replace( self::MARKER, '', (string) $mail['message'] );
		$headers         = isset( $mail['headers'] ) ? $mail['headers'] : array();
		if ( ! is_array( $headers ) ) {
			$headers = is_scalar( $headers )
				? preg_split( '/\r?\n/', (string) $headers, -1, PREG_SPLIT_NO_EMPTY )
				: array();
		}
		$clean_headers = array();
		foreach ( $headers as $header ) {
			if ( ! is_scalar( $header ) ) {
				continue;
			}
			$header = trim( (string) $header );
			if ( '' === $header || 0 === stripos( $header, 'Content-Type:' ) || preg_match( '/[\r\n]/', $header ) ) {
				continue;
			}
			$clean_headers[] = $header;
		}
		$clean_headers[] = 'Content-Type: text/html; charset=UTF-8';
		$mail['headers'] = array_values( array_unique( $clean_headers ) );
		return $mail;
	}

	/**
	 * @param string $key Setting key.
	 * @param string $fallback Fallback value.
	 * @return string
	 */
	private function text( $key, $fallback ) {
		return isset( $this->settings[ $key ] ) && '' !== trim( (string) $this->settings[ $key ] )
			? sanitize_text_field( (string) $this->settings[ $key ] )
			: $fallback;
	}

	/**
	 * Resolve the currently owned Vital Addons reset destination without coercing
	 * malformed callback results into a URL.
	 *
	 * @return string
	 */
	private function reset_page_url() {
		$value = call_user_func( $this->login_page_url );
		return is_string( $value ) ? trim( $value ) : '';
	}
}
