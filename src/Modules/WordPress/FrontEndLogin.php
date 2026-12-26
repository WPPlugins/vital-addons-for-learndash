<?php
/**
 * Secure front-end authentication forms and account-verification controls.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Support\RenderedContentHtml;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Auth\ManualUserVerification;
use LMSCrafter\FeaturePack\Auth\PasswordResetMailer;
use LMSCrafter\FeaturePack\Auth\RateLimiter;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Settings\SchemaValidator;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use LMSCrafter\FeaturePack\Support\RedirectPolicy;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class FrontEndLogin implements ModuleInterface {
	/** @var array<string,mixed> */
	private $settings;

	/** @var FrontendAppearance */
	private $appearance;

	/** @var RedirectPolicy */
	private $redirect_policy;

	/** @var string */
	private $request_return_url = '';

	/**
	 * Reset-link base chosen for the recovery request being handled. Null means
	 * no Vital Addons recovery request is in progress; an empty string means the
	 * native WordPress reset link must be kept.
	 *
	 * @var string|null
	 */
	private $reset_link_base = null;

	/** @var RateLimiter */
	private $rate_limiter;

	/** @var bool|null */
	private $wp_2fa_ready_override;

	/** @var bool */
	private $registered = false;

	/** @var bool */
	private $outputs_registered = false;

	/** @var bool */
	private $private_response_marked = false;

	/** @var bool */
	private $login_attempt_released = false;

	/** @var int */
	private static $form_counter = 0;

	/**
	 * @param array     $settings Module settings.
	 * @param bool|null           $wp_2fa_ready_override Deterministic test override; null uses runtime detection.
	 * @param array<string,mixed> $design_settings Global Vital Addons Design settings.
	 */
	public function __construct( array $settings, $wp_2fa_ready_override = null, array $design_settings = array() ) {
		$this->settings              = ( new SchemaValidator() )->sanitize( self::settings_schema(), array_merge( self::setting_defaults(), $settings ) );
		$this->appearance            = new FrontendAppearance( $design_settings, 'front-end-login' );
		$this->redirect_policy       = new RedirectPolicy();
		$this->rate_limiter          = new RateLimiter();
		$this->wp_2fa_ready_override = null === $wp_2fa_ready_override ? null : (bool) $wp_2fa_ready_override;
	}

	/**
	 * Exact visible-control parity map, organized for Vital Addons's modal.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function settings_schema() {
		$general                = __( 'General', 'vital-addons-for-learndash' );
		$verification           = __( 'User verification email', 'vital-addons-for-learndash' );
		$login                  = __( 'Login form', 'vital-addons-for-learndash' );
		$modal                  = __( 'Modal login', 'vital-addons-for-learndash' );
		$bot                    = __( 'Bot protection', 'vital-addons-for-learndash' );
		$forgot                 = __( 'Forgot password form', 'vital-addons-for-learndash' );
		$forgot_email           = __( 'Forgot password email', 'vital-addons-for-learndash' );
		$reset                  = __( 'Reset password form', 'vital-addons-for-learndash' );
		$verification_variables = sprintf(
			/* translators: 1: display-name token, 2: first-name token, 3: last-name token, 4: home-URL token. */
			__( 'Available variables: %1$s, %2$s, %3$s, and %4$s.', 'vital-addons-for-learndash' ),
			'%Display Name%',
			'%First Name%',
			'%Last Name%',
			'%Home Url%'
		);
		$verification_body = '<p>' . __( 'Your account has been approved! Please visit', 'vital-addons-for-learndash' ) . ' <a href="%Home Url%">%Home Url%</a> ' . __( 'to log in.', 'vital-addons-for-learndash' ) . '</p>';
		$reset_variables   = sprintf(
			/* translators: 1: user-login token, 2: password-reset-link token. */
			__( 'Include %2$s as visible text or as the link destination. Use %1$s to include the username.', 'vital-addons-for-learndash' ),
			'%User Login%',
			'%Reset Link%'
		);
		$reset_email_body = '<p>' . __( 'Someone requested a password reset for', 'vital-addons-for-learndash' ) . ' %User Login%.</p><p><a href="%Reset Link%">' . __( 'Reset Password', 'vital-addons-for-learndash' ) . '</a></p><p>' . __( 'If you did not request this, you may safely ignore this email.', 'vital-addons-for-learndash' ) . '</p>';

		return array(
			'ajax_enabled'                   => self::field( 'boolean', __( 'Enable AJAX', 'vital-addons-for-learndash' ), __( 'Submit Vital Addons forms without a page reload. Vital Addons automatically preserves the normal WordPress flow when WP 2FA owns the challenge.', 'vital-addons-for-learndash' ), false, $general ),
			'template'                       => array(
				'type'        => 'select',
				'label'       => __( 'Select template', 'vital-addons-for-learndash' ),
				'description' => __( 'Choose the visual treatment used by all Vital Addons authentication forms.', 'vital-addons-for-learndash' ),
				'default'     => 'default',
				'section'     => $general,
				'options'     => array(
					'default' => __( 'Default', 'vital-addons-for-learndash' ),
					'boxed'   => __( 'Boxed with shadow', 'vital-addons-for-learndash' ),
					'modern'  => __( 'Modern', 'vital-addons-for-learndash' ),
				),
			),
			'login_page'                     => self::field( 'page_id', __( 'Login page', 'vital-addons-for-learndash' ), __( 'Optional public, published page containing the Vital Addons Login UI block or shortcode. Password-protected pages are rejected to prevent learner lockout.', 'vital-addons-for-learndash' ), 0, $general ),
			'manual_verification'            => self::field( 'boolean', __( 'Manual user verification', 'vital-addons-for-learndash' ), __( 'New users must be approved by an administrator before they can sign in. Existing users without verification metadata remain allowed.', 'vital-addons-for-learndash' ), false, $general ),

			'disable_verification_email'     => self::conditional_field( 'boolean', __( 'Disable user verification email', 'vital-addons-for-learndash' ), __( 'Do not email a user when an administrator changes the account to verified.', 'vital-addons-for-learndash' ), false, $verification, 'manual_verification', '1' ),
			'verification_email_subject'     => self::conditional_field( 'text', __( 'Subject', 'vital-addons-for-learndash' ), __( 'Available variable: %Site Name%.', 'vital-addons-for-learndash' ), __( '%Site Name% - Account Verified', 'vital-addons-for-learndash' ), $verification, 'manual_verification', '1' ),
			'verification_email_body'        => self::conditional_field( 'safe_html', __( 'Body', 'vital-addons-for-learndash' ), $verification_variables, $verification_body, $verification, 'manual_verification', '1' ),

			'login_title'                    => self::field( 'text', __( 'Title', 'vital-addons-for-learndash' ), __( 'Heading shown above the login form.', 'vital-addons-for-learndash' ), __( 'Login', 'vital-addons-for-learndash' ), $login ),
			'hide_login_title'               => self::field( 'boolean', __( 'Hide the title', 'vital-addons-for-learndash' ), __( 'Remove the login heading while keeping an accessible form label.', 'vital-addons-for-learndash' ), false, $login ),
			'login_description'              => self::field( 'text', __( 'Description', 'vital-addons-for-learndash' ), __( 'Introductory text shown above the fields.', 'vital-addons-for-learndash' ), __( 'Log in below to access your courses.', 'vital-addons-for-learndash' ), $login ),
			'hide_login_description'         => self::field( 'boolean', __( 'Hide the description', 'vital-addons-for-learndash' ), __( 'Remove the introductory login text.', 'vital-addons-for-learndash' ), false, $login ),
			'username_label'                 => self::field( 'text', __( 'Login field label', 'vital-addons-for-learndash' ), __( 'Label for the username or email field.', 'vital-addons-for-learndash' ), __( 'Username or Email Address', 'vital-addons-for-learndash' ), $login ),
			'password_label'                 => self::field( 'text', __( 'Password field label', 'vital-addons-for-learndash' ), __( 'Label for the password field.', 'vital-addons-for-learndash' ), __( 'Password', 'vital-addons-for-learndash' ), $login ),
			'disable_remember_me'            => self::field( 'boolean', __( 'Disable Remember Me checkbox', 'vital-addons-for-learndash' ), __( 'Hide WordPress’s persistent-login choice.', 'vital-addons-for-learndash' ), false, $login ),
			'remember_me_label'              => self::field( 'text', __( 'Remember Me checkbox label', 'vital-addons-for-learndash' ), __( 'Text beside the persistent-login checkbox.', 'vital-addons-for-learndash' ), __( 'Remember Me', 'vital-addons-for-learndash' ), $login ),
			'return_to_login_label'          => self::field( 'text', __( 'Return to login link', 'vital-addons-for-learndash' ), __( 'Link used on password-recovery and reset views.', 'vital-addons-for-learndash' ), __( 'Return to login', 'vital-addons-for-learndash' ), $login ),
			'forgot_password_label'          => self::field( 'text', __( 'Forgot Password link text', 'vital-addons-for-learndash' ), __( 'Link that opens the password-recovery form.', 'vital-addons-for-learndash' ), __( 'Forgot Password?', 'vital-addons-for-learndash' ), $login ),
			'login_button_label'             => self::field( 'text', __( 'Button label', 'vital-addons-for-learndash' ), __( 'Login form submit-button text.', 'vital-addons-for-learndash' ), __( 'Log In', 'vital-addons-for-learndash' ), $login ),
			'register_link_text'             => self::field( 'text', __( 'Register link text', 'vital-addons-for-learndash' ), __( 'Registration link text when WordPress registration is enabled.', 'vital-addons-for-learndash' ), __( 'Register', 'vital-addons-for-learndash' ), $login ),
			'register_link_url'              => self::field( 'url', __( 'Register link', 'vital-addons-for-learndash' ), __( 'Optional registration URL. Blank uses WordPress’s registration URL.', 'vital-addons-for-learndash' ), '', $login ),
			'show_register_link'             => self::field( 'boolean', __( 'Show Register link', 'vital-addons-for-learndash' ), __( 'Show registration only when site registration is also enabled.', 'vital-addons-for-learndash' ), false, $login ),
			'invalid_credentials_message'    => self::field( 'text', __( 'Invalid credentials message', 'vital-addons-for-learndash' ), __( 'Generic message for empty or incorrect credentials; no raw WordPress authentication errors are exposed.', 'vital-addons-for-learndash' ), __( 'Invalid username and/or password.', 'vital-addons-for-learndash' ), $login ),
			'not_verified_message'           => self::field( 'text', __( 'Account not verified message', 'vital-addons-for-learndash' ), __( 'Shown only after otherwise valid credentials are rejected by manual verification.', 'vital-addons-for-learndash' ), __( 'Your account is not yet verified.', 'vital-addons-for-learndash' ), $login ),
			'logged_out_message'             => self::field( 'text', __( 'Logged out message', 'vital-addons-for-learndash' ), __( 'Confirmation shown after a successful logout.', 'vital-addons-for-learndash' ), __( 'You are logged out.', 'vital-addons-for-learndash' ), $login ),
			'logout_link_text'               => self::field( 'text', __( 'Log Out link text', 'vital-addons-for-learndash' ), __( 'Link text shown to authenticated users.', 'vital-addons-for-learndash' ), __( 'Log Out', 'vital-addons-for-learndash' ), $login ),
			'hide_logged_in_ui'              => self::field( 'boolean', __( 'Hide all for logged-in users', 'vital-addons-for-learndash' ), __( 'Return no form or message when the visitor is already signed in.', 'vital-addons-for-learndash' ), false, $login ),
			'logged_in_message'              => self::field( 'safe_html', __( 'Message for logged-in users', 'vital-addons-for-learndash' ), __( 'Safe formatted content shown before the logout link.', 'vital-addons-for-learndash' ), '<p>' . __( 'You are logged in.', 'vital-addons-for-learndash' ) . '</p>', $login ),

			'modal_button_label'             => self::field( 'text', __( 'Modal login button label [vital_login_modal]', 'vital-addons-for-learndash' ), __( 'Text on the trigger that opens the accessible login dialog.', 'vital-addons-for-learndash' ), __( 'Log In', 'vital-addons-for-learndash' ), $modal ),
			'modal_undimmed'                 => self::field( 'boolean', __( 'Do not dim the background', 'vital-addons-for-learndash' ), __( 'Keep the page backdrop visually undimmed while still preventing interaction behind the dialog.', 'vital-addons-for-learndash' ), false, $modal ),
			'modal_ignore_redirect'          => self::field( 'boolean', __( 'Ignore login redirect for modal login', 'vital-addons-for-learndash' ), __( 'Reload the current page after modal login instead of using the standard requested destination.', 'vital-addons-for-learndash' ), false, $modal ),

			'captcha_provider'               => array(
				'type'        => 'select',
				'label'       => __( 'Provider', 'vital-addons-for-learndash' ),
				'description' => __( 'Choose one provider so visitors never receive two simultaneous challenges.', 'vital-addons-for-learndash' ),
				'default'     => 'none',
				'section'     => $bot,
				'options'     => array(
					'none'      => __( 'None', 'vital-addons-for-learndash' ),
					'google'    => __( 'Google reCAPTCHA v2', 'vital-addons-for-learndash' ),
					'turnstile' => __( 'Cloudflare Turnstile', 'vital-addons-for-learndash' ),
				),
			),
			'recaptcha_site_key'             => self::conditional_field( 'text', __( 'Google site key', 'vital-addons-for-learndash' ), __( 'Public reCAPTCHA v2 checkbox key.', 'vital-addons-for-learndash' ), '', $bot, 'captcha_provider', 'google' ),
			'recaptcha_secret_key'           => self::conditional_field( 'secret', __( 'Google secret key', 'vital-addons-for-learndash' ), __( 'Stored server-side and never printed in front-end markup or diagnostics.', 'vital-addons-for-learndash' ), '', $bot, 'captcha_provider', 'google' ),
			'recaptcha_empty_message'        => self::conditional_field( 'text', __( 'reCAPTCHA not checked message', 'vital-addons-for-learndash' ), __( 'Shown when the checkbox token is missing.', 'vital-addons-for-learndash' ), __( 'Please verify that you are not a robot.', 'vital-addons-for-learndash' ), $bot, 'captcha_provider', 'google' ),
			'recaptcha_error_message'        => self::conditional_field( 'text', __( 'reCAPTCHA error message', 'vital-addons-for-learndash' ), __( 'Shown when server-side validation fails or times out.', 'vital-addons-for-learndash' ), __( 'There was an error validating the form. Please contact the site administrator.', 'vital-addons-for-learndash' ), $bot, 'captcha_provider', 'google' ),
			'turnstile_site_key'             => self::conditional_field( 'text', __( 'Turnstile site key', 'vital-addons-for-learndash' ), __( 'Public Cloudflare Turnstile widget key.', 'vital-addons-for-learndash' ), '', $bot, 'captcha_provider', 'turnstile' ),
			'turnstile_secret_key'           => self::conditional_field( 'secret', __( 'Turnstile secret key', 'vital-addons-for-learndash' ), __( 'Stored server-side and never printed in front-end markup or diagnostics.', 'vital-addons-for-learndash' ), '', $bot, 'captcha_provider', 'turnstile' ),
			'turnstile_empty_message'        => self::conditional_field( 'text', __( 'Turnstile not checked message', 'vital-addons-for-learndash' ), __( 'Shown when the challenge token is missing.', 'vital-addons-for-learndash' ), __( 'Verify you are human.', 'vital-addons-for-learndash' ), $bot, 'captcha_provider', 'turnstile' ),
			'turnstile_error_message'        => self::conditional_field( 'text', __( 'Turnstile error message', 'vital-addons-for-learndash' ), __( 'Shown when server-side validation fails or times out.', 'vital-addons-for-learndash' ), __( 'There was an error validating the form. Please contact the site administrator.', 'vital-addons-for-learndash' ), $bot, 'captcha_provider', 'turnstile' ),
			'turnstile_render_error_message' => self::conditional_field( 'text', __( 'Turnstile render error message', 'vital-addons-for-learndash' ), __( 'Accessible status text shown if the widget cannot render.', 'vital-addons-for-learndash' ), __( 'An error has occurred while displaying Turnstile. Please contact the site administrator.', 'vital-addons-for-learndash' ), $bot, 'captcha_provider', 'turnstile' ),

			'forgot_title'                   => self::field( 'text', __( 'Title', 'vital-addons-for-learndash' ), __( 'Heading above the password-recovery form.', 'vital-addons-for-learndash' ), __( 'Forgot Password', 'vital-addons-for-learndash' ), $forgot ),
			'forgot_description'             => self::field( 'text', __( 'Description', 'vital-addons-for-learndash' ), __( 'Instructions above the recovery field.', 'vital-addons-for-learndash' ), __( 'Enter your email address or username and we’ll send you instructions to reset your password.', 'vital-addons-for-learndash' ), $forgot ),
			'forgot_field_label'             => self::field( 'text', __( 'Field label', 'vital-addons-for-learndash' ), __( 'Label for the recovery username/email field.', 'vital-addons-for-learndash' ), __( 'Username or Email Address', 'vital-addons-for-learndash' ), $forgot ),
			'forgot_button_label'            => self::field( 'text', __( 'Button label', 'vital-addons-for-learndash' ), __( 'Recovery form submit-button text.', 'vital-addons-for-learndash' ), __( 'Recover Account', 'vital-addons-for-learndash' ), $forgot ),
			'forgot_invalid_message'         => self::field( 'text', __( 'Invalid credentials message', 'vital-addons-for-learndash' ), __( 'Not shown to visitors: to prevent account enumeration, recovery requests always receive the generic success message. Kept only so imported Uncanny settings are preserved.', 'vital-addons-for-learndash' ), __( 'That is not a registered username or email address.', 'vital-addons-for-learndash' ), $forgot ),
			'forgot_email_failed_message'    => self::field( 'text', __( 'Email failed message', 'vital-addons-for-learndash' ), __( 'Passed to the lmscfp_frontend_login_reset_delivery_error hook for logging or alerts; public requests always receive the generic success message.', 'vital-addons-for-learndash' ), __( 'Password reset email failed to send.', 'vital-addons-for-learndash' ), $forgot ),
			'forgot_email_success_message'   => self::field( 'text', __( 'Email success message', 'vital-addons-for-learndash' ), __( 'Always used as the public response whether or not an account matched.', 'vital-addons-for-learndash' ), __( 'Check your email for a password reset link.', 'vital-addons-for-learndash' ), $forgot ),

			'reset_email_subject'            => self::field( 'text', __( 'Subject', 'vital-addons-for-learndash' ), __( 'Password-recovery email subject.', 'vital-addons-for-learndash' ), __( 'Password Reset', 'vital-addons-for-learndash' ), $forgot_email ),
			'reset_email_body'               => self::field( 'safe_html', __( 'Body', 'vital-addons-for-learndash' ), $reset_variables, $reset_email_body, $forgot_email ),

			'require_strong_password'        => self::field( 'boolean', __( 'Require strong password', 'vital-addons-for-learndash' ), __( 'Minimum 8 characters with 1 uppercase letter, 1 lowercase letter, and 1 number.', 'vital-addons-for-learndash' ), false, $reset ),
			'reset_title'                    => self::field( 'text', __( 'Title', 'vital-addons-for-learndash' ), __( 'Heading above the reset-password form.', 'vital-addons-for-learndash' ), __( 'Reset Password', 'vital-addons-for-learndash' ), $reset ),
			'reset_description'              => self::field( 'text', __( 'Description', 'vital-addons-for-learndash' ), __( 'Instructions shown above the new-password fields.', 'vital-addons-for-learndash' ), __( 'Enter a new password below.', 'vital-addons-for-learndash' ), $reset ),
			'reset_password_label'           => self::field( 'text', __( 'Password field label', 'vital-addons-for-learndash' ), __( 'Label for the new password.', 'vital-addons-for-learndash' ), __( 'New Password', 'vital-addons-for-learndash' ), $reset ),
			'reset_confirm_label'            => self::field( 'text', __( 'Confirm password field label', 'vital-addons-for-learndash' ), __( 'Label for the confirmation field.', 'vital-addons-for-learndash' ), __( 'Confirm New Password', 'vital-addons-for-learndash' ), $reset ),
			'reset_button_label'             => self::field( 'text', __( 'Button label', 'vital-addons-for-learndash' ), __( 'Reset form submit-button text.', 'vital-addons-for-learndash' ), __( 'Reset Password', 'vital-addons-for-learndash' ), $reset ),
			'password_mismatch_message'      => self::field( 'text', __( 'Passwords do not match message', 'vital-addons-for-learndash' ), __( 'Shown when the two password fields differ.', 'vital-addons-for-learndash' ), __( 'The passwords you entered do not match.', 'vital-addons-for-learndash' ), $reset ),
			'password_weak_message'          => self::field( 'text', __( 'Password is not strong message', 'vital-addons-for-learndash' ), __( 'Shown when strong-password enforcement fails.', 'vital-addons-for-learndash' ), __( 'The password must contain at least 8 characters, including uppercase, lowercase, and a number.', 'vital-addons-for-learndash' ), $reset ),
			'invalid_reset_link_message'     => self::field( 'text', __( 'Invalid reset link message', 'vital-addons-for-learndash' ), __( 'Shown for invalid or expired WordPress reset keys.', 'vital-addons-for-learndash' ), __( 'Invalid password reset link.', 'vital-addons-for-learndash' ), $reset ),
			'reset_success_message'          => self::field( 'text', __( 'Password reset successful message', 'vital-addons-for-learndash' ), __( 'Confirmation displayed after WordPress updates the password.', 'vital-addons-for-learndash' ), __( 'Your password was successfully reset. Please log in.', 'vital-addons-for-learndash' ), $reset ),
		);
	}

	/**
	 * Register public forms, WordPress-native authentication handlers, redirects,
	 * and dependency-aware verification hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		$this->register_outputs();
		add_action( 'template_redirect', array( $this, 'send_private_login_headers' ), 0 );
		add_action( 'template_redirect', array( $this, 'move_reset_key_to_cookie' ), 1 );

		add_action( 'admin_post_nopriv_lmscfp_frontend_login', array( $this, 'handle_login' ) );
		add_action( 'admin_post_lmscfp_frontend_login', array( $this, 'handle_login' ) );
		add_action( 'wp_ajax_nopriv_lmscfp_frontend_login', array( $this, 'handle_login' ) );
		add_action( 'wp_ajax_lmscfp_frontend_login', array( $this, 'handle_login' ) );
		add_action( 'admin_post_nopriv_lmscfp_frontend_forgot', array( $this, 'handle_forgot_password' ) );
		add_action( 'admin_post_lmscfp_frontend_forgot', array( $this, 'handle_forgot_password' ) );
		add_action( 'wp_ajax_nopriv_lmscfp_frontend_forgot', array( $this, 'handle_forgot_password' ) );
		add_action( 'wp_ajax_lmscfp_frontend_forgot', array( $this, 'handle_forgot_password' ) );
		add_action( 'admin_post_nopriv_lmscfp_frontend_reset', array( $this, 'handle_reset_password' ) );
		add_action( 'admin_post_lmscfp_frontend_reset', array( $this, 'handle_reset_password' ) );
		add_action( 'wp_ajax_nopriv_lmscfp_frontend_reset', array( $this, 'handle_reset_password' ) );
		add_action( 'wp_ajax_lmscfp_frontend_reset', array( $this, 'handle_reset_password' ) );
		if ( $this->wp_2fa_is_ready() ) {
			// WP 2FA owns the second-factor challenge at priority 20. Clear only
			// Vital Addons's first-factor throttle immediately before that handoff;
			// WP 2FA retains ownership of its own challenge-attempt limits.
			add_action( 'wp_login', array( $this, 'clear_first_factor_rate_limit' ), 1, 2 );
		}

		if ( ! empty( $this->settings['manual_verification'] ) ) {
			( new ManualUserVerification( $this->settings ) )->register();
		}

		( new PasswordResetMailer( $this->settings, array( $this, 'password_reset_link_base' ) ) )->register();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only marker; core verifies the logout nonce itself.
		if ( ! empty( $_REQUEST['lmscfp_logout'] ) ) {
			add_filter( 'logout_redirect', array( $this, 'filter_default_logout_redirect' ), 10, 3 );
		}

		if ( $this->login_page_id() > 0 ) {
			add_filter( 'login_url', array( $this, 'filter_login_url' ), 20, 3 );
			add_filter( 'lostpassword_url', array( $this, 'filter_lostpassword_url' ), 20, 2 );
			add_filter( 'logout_redirect', array( $this, 'filter_logout_redirect' ), 20, 3 );
			add_action( 'wp_login_failed', array( $this, 'redirect_failed_core_login' ), 20, 2 );
			add_action( 'init', array( $this, 'redirect_core_login_page' ), 100 );
			add_filter( 'the_content', array( $this, 'append_missing_login_ui' ), 20 );
		}
	}

	/**
	 * Register shortcodes, dynamic block, and lazily enqueued assets.
	 *
	 * @return void
	 */
	public function register_outputs() {
		if ( $this->outputs_registered ) {
			return;
		}
		$this->outputs_registered = true;

		add_shortcode( 'featurepack_login', array( $this, 'render_login_shortcode' ) );
		add_shortcode( 'vital_login', array( $this, 'render_login_shortcode' ) );
		add_shortcode( 'featurepack_login_ui', array( $this, 'render_login_ui_shortcode' ) );
		add_shortcode( 'vital_login_ui', array( $this, 'render_login_ui_shortcode' ) );
		add_shortcode( 'featurepack_login_modal', array( $this, 'render_modal_shortcode' ) );
		add_shortcode( 'vital_login_modal', array( $this, 'render_modal_shortcode' ) );

		FrontendAppearance::register_style();
		wp_register_style( 'lmscfp-front-end-login', LMSCFP_URL . 'assets/front-end-login.css', array( FrontendAppearance::STYLE_HANDLE ), AssetVersion::for_file( 'assets/front-end-login.css' ) );
		wp_register_script( 'lmscfp-front-end-login', LMSCFP_URL . 'assets/front-end-login.js', array(), AssetVersion::for_file( 'assets/front-end-login.js' ), true );
		wp_register_script(
			'lmscfp-front-end-login-block',
			LMSCFP_URL . 'assets/front-end-login-block.js',
			array( 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-element', 'wp-i18n' ),
			LMSCFP_VERSION,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'lmscfp-front-end-login-block', 'vital-addons-for-learndash', LMSCFP_PATH . 'languages' );
		}
		wp_localize_script(
			'lmscfp-front-end-login',
			'LMSCFPFrontEndLogin',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'ajaxEnabled'  => $this->ajax_is_available(),
				'workingLabel' => __( 'Please wait…', 'vital-addons-for-learndash' ),
				'genericError' => __( 'The request could not be completed. Please try again.', 'vital-addons-for-learndash' ),
			)
		);

		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		register_block_type(
			'lms-crafter-featurepack/front-end-login',
			array(
				'api_version'     => 3,
				'editor_script'   => 'lmscfp-front-end-login-block',
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => array(
					'redirect' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'supports'        => array(
					'html' => false,
				),
			)
		);
	}

	/**
	 * @param array  $attributes Shortcode attributes.
	 * @param string $content Optional logged-in content.
	 * @return string
	 */
	public function render_login_shortcode( $attributes = array(), $content = '' ) {
		// A page that only contains [featurepack_login] must still be able to show
		// the recovery and reset views its own "Forgot Password?" link and reset
		// emails point to; otherwise those links land on a login-only form.
		if ( ! is_user_logged_in() && in_array( $this->requested_view(), array( 'forgot', 'reset' ), true ) ) {
			return $this->render_current_view( (array) $attributes );
		}
		return $this->render_login_view( (array) $attributes, (string) $content, false );
	}

	/**
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_login_ui_shortcode( $attributes = array() ) {
		$attributes = shortcode_atts( array( 'redirect' => '' ), (array) $attributes, 'featurepack_login_ui' );
		return $this->render_current_view( $attributes );
	}

	/**
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public function render_block( $attributes = array() ) {
		return $this->render_current_view( shortcode_atts( array( 'redirect' => '' ), (array) $attributes ) );
	}

	/**
	 * @param array $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_modal_shortcode( $attributes = array() ) {
		if ( is_user_logged_in() ) {
			return '';
		}

		$attributes         = shortcode_atts( array( 'redirect' => '' ), (array) $attributes, 'featurepack_login_modal' );
		$requested_redirect = $this->requested_view_redirect( $attributes, true );
		$owned_login_page   = $this->password_reset_email_page_url();
		$fallback_url       = '' !== $owned_login_page ? $owned_login_page : $this->current_page_url();
		if ( '' !== $requested_redirect ) {
			$fallback_url = $this->url_with_args( array( 'redirect_to' => $requested_redirect ), $fallback_url );
		}
		$id                = 'lmscfp-login-dialog-' . $this->next_form_id();
		$classes           = 'lmscfp-login-dialog' . ( ! empty( $this->settings['modal_undimmed'] ) ? ' lmscfp-login-dialog--undimmed' : '' );
		$login_title       = $this->text( 'login_title', __( 'Login', 'vital-addons-for-learndash' ) );
		$login_heading_id  = empty( $this->settings['hide_login_title'] ) ? $id . '-title' : '';
		$forgot_heading_id = $id . '-forgot-title';
		$dialog_label      = '' !== $login_heading_id
			? ' aria-labelledby="' . esc_attr( $login_heading_id ) . '"'
			: ' aria-label="' . esc_attr( $login_title ) . '"';
		$output            = '<a href="' . esc_url( $fallback_url ) . '" ' . $this->appearance->attributes( 'lmscfp-login-modal-trigger' ) . ' data-lmscfp-login-open aria-haspopup="dialog" aria-controls="' . esc_attr( $id ) . '">' . esc_html( $this->text( 'modal_button_label', __( 'Log In', 'vital-addons-for-learndash' ) ) ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
		$output           .= '<dialog id="' . esc_attr( $id ) . '" ' . $this->appearance->attributes( $classes ) . ' data-lmscfp-login-dialog data-lmscfp-login-heading="' . esc_attr( $login_heading_id ) . '" data-lmscfp-login-label="' . esc_attr( $login_title ) . '" data-lmscfp-forgot-heading="' . esc_attr( $forgot_heading_id ) . '"' . $dialog_label . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
		$output           .= '<div class="lmscfp-login-dialog__surface"><button type="button" class="lmscfp-login-dialog__close" data-lmscfp-login-close aria-label="' . esc_attr__( 'Close login', 'vital-addons-for-learndash' ) . '">×</button>';
		$output           .= '<div data-lmscfp-login-panel>' . $this->render_login_view( $attributes, '', true, $login_heading_id ) . '</div>';
		// The page hosting the dialog cannot render the reset form, so a reset
		// email requested here must point at the owned Login page or, when none
		// is configured, keep WordPress's native (always working) reset link.
		$output .= '<div data-lmscfp-forgot-panel hidden>' . $this->render_forgot_view( $attributes, $forgot_heading_id, $owned_login_page ) . '</div>';
		$output .= '</div></dialog>';
		if ( '' === $owned_login_page ) {
			$previous_return_url      = $this->request_return_url;
			$this->request_return_url = $this->current_page_url();
			$output                  .= '<noscript><div class="lmscfp-login-modal-fallback">' . $this->render_current_view( $attributes, true ) . '</div></noscript>';
			$this->request_return_url = $previous_return_url;
		}
		return $output;
	}

	/**
	 * Keep nonce-bearing and user-specific login views out of shared page caches.
	 *
	 * @return void
	 */
	public function send_private_login_headers() {
		if ( $this->private_response_marked || is_admin() || $this->restricted_request() || ! $this->current_request_renders_login() ) {
			return;
		}

		$this->private_response_marked = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant consumed by supported cache products.
		}

		PrivateResponse::send_headers();
		do_action( 'lmscfp_frontend_login_private_response', get_queried_object() );
	}

	/**
	 * Move a password-reset key out of the address bar, as wp-login.php does.
	 *
	 * The emailed link carries the key in its query string. Leaving it there
	 * exposes it to analytics, browser history, and third-party scripts on a
	 * normal theme page, so it is stored in a short-lived HttpOnly cookie
	 * scoped to this page and the visitor is redirected to the clean URL.
	 *
	 * @return void
	 */
	public function move_reset_key_to_cookie() {
		if ( is_admin() || $this->restricted_request() || 'reset' !== $this->requested_view() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The reset key itself is the credential and is validated before use.
		if ( empty( $_GET['key'] ) || empty( $_GET['login'] ) || ! is_scalar( $_GET['key'] ) || ! is_scalar( $_GET['login'] ) ) {
			return;
		}
		$login = sanitize_user( wp_unslash( $_GET['login'] ) );
		$key   = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $login || '' === $key || headers_sent() ) {
			return;
		}

		$clean = remove_query_arg( array( 'key', 'login' ), $this->current_page_url() );
		// current_page_url() drops lmscfp_notice; keep a failed-reset message.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted notice key.
		$notice = isset( $_GET['lmscfp_notice'] ) && is_scalar( $_GET['lmscfp_notice'] ) ? sanitize_key( wp_unslash( $_GET['lmscfp_notice'] ) ) : '';
		if ( '' !== $notice ) {
			$clean = add_query_arg( 'lmscfp_notice', $notice, $clean );
		}
		$path = wp_parse_url( $clean, PHP_URL_PATH );
		setcookie( $this->reset_cookie_name(), $login . ':' . $key, 0, is_string( $path ) && '' !== $path ? $path : '/', defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '', is_ssl(), true );
		wp_safe_redirect( $clean, 302 );
		exit;
	}

	/**
	 * @return string
	 */
	private function reset_cookie_name() {
		return 'lmscfp-resetpass-' . ( defined( 'COOKIEHASH' ) ? COOKIEHASH : md5( home_url( '/' ) ) );
	}

	/**
	 * Reset login and key from the URL, or from the cookie set by
	 * move_reset_key_to_cookie().
	 *
	 * @return array{0:string,1:string}
	 */
	private function reset_credentials() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The reset key itself is the credential and is validated before use.
		$login = isset( $_GET['login'] ) && is_scalar( $_GET['login'] ) ? sanitize_user( wp_unslash( $_GET['login'] ) ) : '';
		$key   = isset( $_GET['key'] ) && is_scalar( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$cookie = $this->reset_cookie_name();
		if ( ( '' === $login || '' === $key ) && isset( $_COOKIE[ $cookie ] ) && is_string( $_COOKIE[ $cookie ] ) ) {
			$parts = explode( ':', sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ), 2 );
			if ( 2 === count( $parts ) ) {
				$login = sanitize_user( $parts[0] );
				$key   = $parts[1];
			}
		}
		return array( $login, $key );
	}

	/**
	 * @return void
	 */
	private function clear_reset_cookie() {
		$cookie = $this->reset_cookie_name();
		if ( ! isset( $_COOKIE[ $cookie ] ) || headers_sent() ) {
			return;
		}
		$path = wp_parse_url( $this->posted_reset_view_base(), PHP_URL_PATH );
		setcookie( $cookie, ' ', time() - YEAR_IN_SECONDS, is_string( $path ) && '' !== $path ? $path : '/', defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '', is_ssl(), true );
	}

	/**
	 * Authenticate with WordPress and return only configured generic errors.
	 * WP 2FA's own wp_login hook remains authoritative and can redirect before
	 * this handler completes; AJAX is automatically disabled when it is active.
	 *
	 * @return void
	 */
	public function handle_login() {
		if ( ! $this->valid_post_nonce( 'lmscfp_frontend_login' ) ) {
			$this->respond( false, __( 'Security check failed. Refresh the page and try again.', 'vital-addons-for-learndash' ), '', 'security' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified at method entry.
		$username = isset( $_POST['log'] ) ? sanitize_user( wp_unslash( $_POST['log'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; passwords must retain their exact bytes for WordPress authentication.
		$password = isset( $_POST['pwd'] ) ? (string) wp_unslash( $_POST['pwd'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified at method entry.
		$remember = ! empty( $_POST['rememberme'] );
		if ( ! $this->rate_limiter->allowed( 'login', $username ) ) {
			$this->respond( false, __( 'Too many login attempts. Wait a few minutes and try again.', 'vital-addons-for-learndash' ), '', 'rate_limited' );
		}
		// Reserve the attempt before authenticating so parallel requests cannot
		// all pass the check; a successful login refunds it below.
		$this->rate_limiter->hit( 'login', $username );
		if ( '' === $username || '' === $password ) {
			$this->respond( false, $this->text( 'invalid_credentials_message', __( 'Invalid username and/or password.', 'vital-addons-for-learndash' ) ), '', 'invalid' );
		}
		$captcha = $this->verify_captcha_extension();
		if ( is_wp_error( $captcha ) ) {
			$this->respond( false, $captcha->get_error_message(), '', $this->captcha_notice_code( $captcha ) );
		}

		$requested        = $this->posted_redirect_url();
		$default          = home_url( '/' );
		$request_snapshot = $this->publish_standard_login_redirect( '' !== $requested ? $requested : $default );

		$user = wp_signon(
			array(
				'user_login'    => $username,
				'user_password' => $password,
				'remember'      => $remember,
			),
			is_ssl()
		);
		$this->restore_standard_login_redirect( $request_snapshot );
		if ( is_wp_error( $user ) ) {
			$is_unverified = 'lmscfp_account_not_verified' === $user->get_error_code();
			$this->respond(
				false,
				$is_unverified ? $this->text( 'not_verified_message', __( 'Your account is not yet verified.', 'vital-addons-for-learndash' ) ) : $this->text( 'invalid_credentials_message', __( 'Invalid username and/or password.', 'vital-addons-for-learndash' ) ),
				'',
				$is_unverified ? 'not_verified' : 'invalid'
			);
		}

		$this->release_login_attempt( $username );
		// Mirror wp-login.php: the second argument is only what was explicitly
		// requested, so redirect modules can tell a real request from the default.
		$redirect = apply_filters( 'login_redirect', '' !== $requested ? $requested : $default, $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Applies WordPress's documented authentication filter.
		$redirect = $this->safe_destination( $redirect, $default );
		$this->respond( true, '', $redirect, 'success' );
	}

	/**
	 * Clear only the completed password-stage throttle before WP 2FA takes over.
	 *
	 * @param string   $user_login Authenticated login name.
	 * @param \WP_User $user Authenticated user.
	 * @return void
	 */
	public function clear_first_factor_rate_limit( $user_login, $user ) {
		unset( $user );
		if ( $this->is_our_form_submission() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only; the login handler verified its nonce before WordPress fired wp_login.
			$submitted = isset( $_POST['log'] ) && is_scalar( $_POST['log'] ) ? sanitize_user( wp_unslash( $_POST['log'] ) ) : (string) $user_login;
			$this->release_login_attempt( $submitted );
		}
	}

	/**
	 * After a valid password: refund the reserved address attempt and clear the
	 * account's own counter. The address counter itself is kept, so logging in
	 * to one account never erases failed guesses made against another.
	 *
	 * @param string $username Submitted login identifier.
	 * @return void
	 */
	private function release_login_attempt( $username ) {
		if ( $this->login_attempt_released ) {
			return;
		}
		$this->login_attempt_released = true;
		$this->rate_limiter->refund( 'login' );
		$this->rate_limiter->clear( 'login', (string) $username );
	}

	/**
	 * Use core retrieve_password() while returning the same public response for
	 * matching and non-matching identifiers.
	 *
	 * @return void
	 */
	public function handle_forgot_password() {
		if ( ! $this->valid_post_nonce( 'lmscfp_frontend_forgot' ) ) {
			$this->respond( false, __( 'Security check failed. Refresh the page and try again.', 'vital-addons-for-learndash' ), '', 'security' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified at method entry.
		$identifier = isset( $_POST['user_login'] ) ? sanitize_text_field( wp_unslash( $_POST['user_login'] ) ) : '';
		if ( ! $this->rate_limiter->allowed( 'forgot', $identifier ) ) {
			$this->respond( false, __( 'Too many recovery requests. Wait a few minutes and try again.', 'vital-addons-for-learndash' ), '', 'rate_limited' );
		}
		$this->rate_limiter->hit( 'forgot', $identifier );

		$captcha = $this->verify_captcha_extension();
		if ( is_wp_error( $captcha ) ) {
			$this->respond( false, $captcha->get_error_message(), '', $this->captcha_notice_code( $captcha ) );
		}

		$this->request_return_url = $this->posted_return_url();
		$this->reset_link_base    = $this->posted_reset_page();
		$result                   = retrieve_password( $identifier );
		$this->reset_link_base    = null;
		if ( is_wp_error( $result ) ) {
			// Public visitors always see the generic success message (no account
			// enumeration). The configured failure text goes to logging hooks.
			do_action( 'lmscfp_frontend_login_reset_delivery_error', $result->get_error_code(), $this->text( 'forgot_email_failed_message', __( 'Password reset email failed to send.', 'vital-addons-for-learndash' ) ) );
		}

		$this->respond( true, $this->text( 'forgot_email_success_message', __( 'Check your email for a password reset link.', 'vital-addons-for-learndash' ) ), '', 'email_sent' );
	}

	/**
	 * Validate WordPress's reset key again at submission and let core invalidate
	 * it as part of reset_password().
	 *
	 * @return void
	 */
	public function handle_reset_password() {
		if ( ! $this->valid_post_nonce( 'lmscfp_frontend_reset' ) ) {
			$this->respond( false, __( 'Security check failed. Refresh the page and try again.', 'vital-addons-for-learndash' ), '', 'security' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified at method entry.
		$login = isset( $_POST['rp_login'] ) ? sanitize_user( wp_unslash( $_POST['rp_login'] ) ) : '';
		if ( ! $this->rate_limiter->allowed( 'reset', $login ) ) {
			$this->respond( false, __( 'Too many reset attempts. Request a new link or wait a few minutes.', 'vital-addons-for-learndash' ), '', 'rate_limited' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified at method entry.
		$key                      = isset( $_POST['rp_key'] ) ? sanitize_text_field( wp_unslash( $_POST['rp_key'] ) ) : '';
		$reset_base               = $this->posted_reset_view_base();
		$this->request_return_url = $this->reset_retry_url( $login, $key, $reset_base );

		$captcha = $this->verify_captcha_extension();
		if ( is_wp_error( $captcha ) ) {
			$this->rate_limiter->hit( 'reset', $login );
			$this->respond( false, $captcha->get_error_message(), '', $this->captcha_notice_code( $captcha ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; password reset must retain exact bytes.
		$password = isset( $_POST['pass1'] ) ? (string) wp_unslash( $_POST['pass1'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; password reset must retain exact bytes.
		$confirm = isset( $_POST['pass2'] ) ? (string) wp_unslash( $_POST['pass2'] ) : '';
		$user    = check_password_reset_key( $key, $login );
		if ( is_wp_error( $user ) ) {
			$this->rate_limiter->hit( 'reset', $login );
			$this->respond( false, $this->text( 'invalid_reset_link_message', __( 'Invalid password reset link.', 'vital-addons-for-learndash' ) ), '', 'invalid_reset' );
		}
		if ( '' === $password || ! hash_equals( $password, $confirm ) ) {
			$this->rate_limiter->hit( 'reset', $login );
			$this->respond( false, $this->text( 'password_mismatch_message', __( 'The passwords you entered do not match.', 'vital-addons-for-learndash' ) ), '', 'mismatch' );
		}
		if ( ! empty( $this->settings['require_strong_password'] ) && ! $this->is_strong_password( $password ) ) {
			$this->rate_limiter->hit( 'reset', $login );
			$this->respond( false, $this->text( 'password_weak_message', __( 'The password is not strong enough.', 'vital-addons-for-learndash' ) ), '', 'weak' );
		}

		// Give password-policy plugins the same chance to reject the new password
		// that WordPress's own reset screen gives them (wp-login.php fires this
		// action before calling reset_password()).
		$policy_errors = new WP_Error();
		do_action( 'validate_password_reset', $policy_errors, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Fires WordPress core's documented reset-validation action.
		if ( '' !== (string) $policy_errors->get_error_code() ) {
			$this->rate_limiter->hit( 'reset', $login );
			$policy_message = wp_strip_all_tags( (string) $policy_errors->get_error_message() );
			$this->respond( false, '' !== trim( $policy_message ) ? $policy_message : __( 'The new password does not meet this site’s password requirements.', 'vital-addons-for-learndash' ), '', 'password_policy' );
		}

		reset_password( $user, $password );
		$this->clear_reset_cookie();
		$this->rate_limiter->clear( 'reset' );
		$this->rate_limiter->clear( 'reset', $login );
		// The retry URL contains the now-consumed reset key. Clear it before
		// resolving the success destination so the learner returns to login.
		$this->request_return_url = '';
		$this->respond( true, $this->text( 'reset_success_message', __( 'Your password was successfully reset. Please log in.', 'vital-addons-for-learndash' ) ), $reset_base, 'reset_success' );
	}

	/**
	 * @param string $login_url Core URL.
	 * @param string $redirect Requested destination.
	 * @param bool   $force_reauth Force reauthentication flag.
	 * @return string
	 */
	public function filter_login_url( $login_url, $redirect = '', $force_reauth = false ) {
		// Only core prompts for credentials when an existing session is present.
		if ( $force_reauth ) {
			return $login_url;
		}
		$url      = $this->password_reset_page_url();
		$redirect = $this->redirect_policy->normalize( $redirect );
		if ( '' !== $redirect ) {
			$url = $this->url_with_args( array( 'redirect_to' => $redirect ), $url );
		}
		return $url;
	}

	/**
	 * @param string $lostpassword_url Core URL.
	 * @param string $redirect Requested destination.
	 * @return string
	 */
	public function filter_lostpassword_url( $lostpassword_url, $redirect = '' ) {
		unset( $lostpassword_url );
		$url      = add_query_arg( 'lmscfp_action', 'forgot', $this->password_reset_page_url() );
		$redirect = $this->redirect_policy->normalize( $redirect );
		return '' !== $redirect ? $this->url_with_args( array( 'redirect_to' => $redirect ), $url ) : $url;
	}

	/**
	 * @param string   $redirect_to Core destination.
	 * @param string   $requested Requested destination.
	 * @param \WP_User $user Logged-out user.
	 * @return string
	 */
	public function filter_logout_redirect( $redirect_to, $requested = '', $user = null ) {
		unset( $redirect_to, $user );
		// An explicit same-site destination (for example [featurepack_logout
		// redirect="/bye/"] or a plugin's wp_logout_url( $url )) is honored for
		// everyone; only the WordPress default is replaced by the Login page.
		$requested = is_string( $requested ) ? $this->redirect_policy->normalize( $requested ) : '';
		$login     = $this->password_reset_page_url();
		if ( '' !== $requested && ! $this->redirect_policy->is_authentication_loop( $requested ) && ! $this->same_page( $requested, $login ) ) {
			return $requested;
		}
		return add_query_arg( 'lmscfp_notice', 'logged_out', $login );
	}

	/**
	 * Send Vital Addons's own logout link to the home page when neither a Login
	 * page nor a redirect module chooses a destination, instead of WordPress's
	 * wp-login.php "logged out" screen. The link carries no requested
	 * destination, so Login/Logout Redirects can still apply its own setting.
	 *
	 * @param string   $redirect_to Current destination.
	 * @param string   $requested Explicitly requested destination.
	 * @param \WP_User $user Logged-out user.
	 * @return string
	 */
	public function filter_default_logout_redirect( $redirect_to, $requested = '', $user = null ) {
		unset( $user );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only marker on a logout request already verified by core.
		if ( '' !== (string) $requested || empty( $_REQUEST['lmscfp_logout'] ) ) {
			return $redirect_to;
		}
		return home_url( '/' );
	}

	/**
	 * Whether a requested logout destination is the selected login page.
	 *
	 * @param string $first First URL.
	 * @param string $second Second URL.
	 * @return bool
	 */
	private function same_page( $first, $second ) {
		$first_path  = wp_parse_url( (string) $first, PHP_URL_PATH );
		$second_path = wp_parse_url( (string) $second, PHP_URL_PATH );
		if ( trim( (string) $first_path, '/' ) !== trim( (string) $second_path, '/' ) ) {
			return false;
		}

		// With Plain permalinks all pages, including home, share one path.
		// A notice or other extra parameter on the login page is still a loop.
		wp_parse_str( (string) wp_parse_url( $second, PHP_URL_QUERY ), $login_args );
		if ( ! isset( $login_args['page_id'] ) ) {
			return true;
		}
		wp_parse_str( (string) wp_parse_url( $first, PHP_URL_QUERY ), $requested_args );
		return isset( $requested_args['page_id'] ) && $requested_args['page_id'] === $login_args['page_id'];
	}

	/**
	 * @param string   $username Submitted login.
	 * @param WP_Error $error Authentication error.
	 * @return void
	 */
	public function redirect_failed_core_login( $username, $error = null ) {
		unset( $username );
		if ( ! $this->owns_failed_core_login_request() ) {
			return;
		}
		wp_safe_redirect( $this->failed_core_login_destination( $error ), 302 );
		exit;
	}

	/**
	 * @param WP_Error|null $error Authentication error.
	 * @return string
	 */
	private function failed_core_login_destination( $error = null ) {
		$notice = $error instanceof WP_Error && 'lmscfp_account_not_verified' === $error->get_error_code() ? 'not_verified' : 'invalid';
		$url    = add_query_arg( 'lmscfp_notice', $notice, $this->password_reset_page_url() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core login destination, normalized to this site below.
		$requested = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core login destination, normalized to this site below.
			? $this->redirect_policy->normalize( wp_unslash( $_REQUEST['redirect_to'] ) )
			: '';
		if ( '' !== $requested && ! $this->redirect_policy->is_authentication_loop( $requested ) ) {
			$url = $this->url_with_args( array( 'redirect_to' => $requested ), $url );
		}
		return $url;
	}

	/**
	 * Redirect only ordinary GET login/lost-password views. OAuth, logout, reset,
	 * confirmation, post-password, and user-switching actions remain native.
	 *
	 * @return void
	 */
	public function redirect_core_login_page() {
		global $pagenow;
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'wp-login.php' !== $pagenow || 'GET' !== $request_method ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only OAuth request classification.
		if ( isset( $_GET['code'], $_GET['state'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core/SSO request classification.
		if ( ! empty( $_GET['interim-login'] ) || ! empty( $_GET['reauth'] ) || isset( $_GET['wp-auth-id'] ) || isset( $_GET['wp-auth-nonce'] ) ) {
			return;
		}

		$action = $this->current_core_login_action();
		if ( ! in_array( $action, array( 'login', 'lostpassword' ), true ) ) {
			return;
		}

		$url = 'lostpassword' === $action
			? add_query_arg( 'lmscfp_action', 'forgot', $this->password_reset_page_url() )
			: $this->password_reset_page_url();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect, constrained by RedirectPolicy.
		if ( isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect, sanitized and constrained below.
			$redirect = $this->redirect_policy->normalize( wp_unslash( $_GET['redirect_to'] ) );
			if ( '' !== $redirect ) {
				$url = $this->url_with_args( array( 'redirect_to' => $redirect ), $url );
			}
		}
		wp_safe_redirect( $url, 302 );
		exit;
	}

	/**
	 * Add a usable UI when the selected page does not contain the shortcode or block.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function append_missing_login_ui( $content ) {
		if ( ! is_singular( 'page' ) || get_queried_object_id() !== $this->login_page_id() ) {
			return $content;
		}

		// This filter runs after core shortcode expansion. Inspect the stored source
		// instead of the already-rendered HTML so an existing login shortcode is not
		// mistaken for missing and appended a second time.
		$page   = get_post( get_queried_object_id() );
		$source = is_a( $page, 'WP_Post' ) ? (string) $page->post_content : (string) $content;
		if ( ( has_shortcode( $source, 'featurepack_login_ui' ) || has_shortcode( $source, 'vital_login_ui' ) ) || ( has_shortcode( $source, 'featurepack_login' ) || has_shortcode( $source, 'vital_login' ) ) || has_block( 'lms-crafter-featurepack/front-end-login', $source ) ) {
			return $content;
		}
		return $content . do_shortcode( '[vital_login_ui]' );
	}

	/**
	 * URL used by reset messages. A safe submitting-page URL takes priority.
	 *
	 * @return string
	 */
	public function password_reset_page_url() {
		$email_page = $this->password_reset_email_page_url();
		return '' !== $email_page ? $email_page : home_url( '/' );
	}

	/**
	 * Return a reset destination only when Vital Addons owns the recovery request
	 * or an administrator explicitly selected a Vital Addons login page. An empty
	 * result tells the mail adapter to preserve native or third-party reset mail.
	 *
	 * @return string
	 */
	public function password_reset_email_page_url() {
		if ( '' !== $this->request_return_url ) {
			return $this->request_return_url;
		}

		$page_id = $this->login_page_id();
		if ( $page_id <= 0 ) {
			return '';
		}

		$permalink = get_permalink( $page_id );
		return is_string( $permalink ) ? $this->redirect_policy->normalize( $permalink ) : '';
	}

	/**
	 * Base URL for the reset link in WordPress's password-reset email.
	 *
	 * During a Vital Addons recovery request this is the validated page that can
	 * render the reset form, or an empty string when only WordPress's native
	 * reset screen is guaranteed to work (for example a modal-only page). Outside
	 * such a request it is the configured Login page, if any.
	 *
	 * @return string
	 */
	public function password_reset_link_base() {
		if ( null !== $this->reset_link_base ) {
			return $this->reset_link_base;
		}

		return $this->owned_login_page_url();
	}

	/**
	 * Permalink of the configured, public Login page, or an empty string.
	 *
	 * @return string
	 */
	private function owned_login_page_url() {
		$page_id = $this->login_page_id();
		if ( $page_id <= 0 ) {
			return '';
		}

		$permalink = get_permalink( $page_id );
		return is_string( $permalink ) ? $this->redirect_policy->normalize( $permalink ) : '';
	}

	/**
	 * Page that hosts the routed login/forgot/reset views for links rendered in
	 * the current view: the configured Login page, otherwise the current page.
	 * Unlike password_reset_page_url() this never falls back to the home page,
	 * which usually cannot render a Vital Addons form.
	 *
	 * @return string
	 */
	private function view_base_url() {
		$owned = $this->password_reset_email_page_url();
		if ( '' !== $owned ) {
			return $owned;
		}

		return remove_query_arg( array( 'lmscfp_action', 'lmscfp_notice', 'key', 'login' ), $this->current_page_url() );
	}

	/**
	 * Read-only view routing key from the current URL.
	 *
	 * @return string
	 */
	private function requested_view() {
		return isset( $_GET['lmscfp_action'] ) && is_scalar( $_GET['lmscfp_action'] ) ? sanitize_key( wp_unslash( $_GET['lmscfp_action'] ) ) : 'login'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form routing.
	}

	/**
	 * @param array $attributes View attributes.
	 * @param bool  $modal_fallback Whether this is the modal's no-JavaScript fallback.
	 * @return string
	 */
	private function render_current_view( array $attributes, $modal_fallback = false ) {
		$action = $this->requested_view();
		if ( 'forgot' === $action ) {
			// The modal's host page cannot be trusted to render the reset form for
			// JavaScript-enabled visitors, so its fallback keeps the native link.
			return $this->render_forgot_view( $attributes, '', $modal_fallback ? $this->owned_login_page_url() : null );
		}
		if ( 'reset' === $action ) {
			return $this->render_reset_view( $attributes );
		}
		return $this->render_login_view( $attributes );
	}

	/**
	 * @param array  $attributes View attributes.
	 * @param string $logged_in_content Optional authenticated content.
	 * @param bool   $modal Whether rendered inside the modal.
	 * @param string $heading_id Optional heading ID.
	 * @return string
	 */
	private function render_login_view( array $attributes, $logged_in_content = '', $modal = false, $heading_id = '' ) {
		if ( is_user_logged_in() ) {
			if ( ! empty( $this->settings['hide_logged_in_ui'] ) ) {
				return '';
			}
			$this->enqueue_assets();
			$message = '' !== trim( $logged_in_content ) ? do_shortcode( $logged_in_content ) : wp_kses_post( (string) $this->settings['logged_in_message'] );
			return '<div ' . $this->appearance->attributes( 'lmscfp-login-logged-in' ) . '>' . wp_kses( $message, RenderedContentHtml::allowed_html() ) . ' <a href="' . esc_url( add_query_arg( 'lmscfp_logout', '1', wp_logout_url() ) ) . '">' . esc_html( $this->text( 'logout_link_text', __( 'Log Out', 'vital-addons-for-learndash' ) ) ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
		}

		// Only an explicit destination (block/shortcode attribute, redirect_to query,
		// or the modal reload option) is posted. Posting the home page as if it had
		// been requested would override Login/Logout Redirects' "After login".
		$redirect         = $this->requested_view_redirect( $attributes, $modal );
		$owned_login_page = $this->password_reset_email_page_url();
		$failure_return   = $modal && '' !== $owned_login_page
			? $owned_login_page
			: $this->current_page_url();

		$id     = 'lmscfp-login-' . $this->next_form_id();
		$notice = $this->notice_markup();
		$output = $this->view_open( 'login' );
		if ( empty( $this->settings['hide_login_title'] ) ) {
			$output .= '<h2' . ( '' !== $heading_id ? ' id="' . esc_attr( $heading_id ) . '"' : '' ) . '>' . esc_html( $this->text( 'login_title', __( 'Login', 'vital-addons-for-learndash' ) ) ) . '</h2>';
		}
		if ( empty( $this->settings['hide_login_description'] ) ) {
			$output .= '<p class="lmscfp-login-description">' . esc_html( $this->text( 'login_description', __( 'Log in below to access your courses.', 'vital-addons-for-learndash' ) ) ) . '</p>';
		}
		$output .= $notice;
		$output .= '<form id="' . esc_attr( $id ) . '" class="lmscfp-auth-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post" data-lmscfp-auth-form="login" data-ajax="' . ( $this->ajax_is_available() ? 'true' : 'false' ) . '">';
		$output .= '<input type="hidden" name="action" value="lmscfp_frontend_login"><input type="hidden" name="return_url" value="' . esc_attr( $failure_return ) . '"><input type="hidden" name="redirect_to" value="' . esc_attr( $redirect ) . '">';
		$output .= $this->nonce_markup( 'lmscfp_frontend_login' );
		$output .= '<p><label for="' . esc_attr( $id . '-user' ) . '">' . esc_html( $this->text( 'username_label', __( 'Username or Email Address', 'vital-addons-for-learndash' ) ) ) . '</label><input id="' . esc_attr( $id . '-user' ) . '" type="text" name="log" autocomplete="username" required></p>';
		$output .= '<p><label for="' . esc_attr( $id . '-password' ) . '">' . esc_html( $this->text( 'password_label', __( 'Password', 'vital-addons-for-learndash' ) ) ) . '</label><input id="' . esc_attr( $id . '-password' ) . '" type="password" name="pwd" autocomplete="current-password" required></p>';
		if ( empty( $this->settings['disable_remember_me'] ) ) {
			$output .= '<p class="lmscfp-auth-form__remember"><label><input type="checkbox" name="rememberme" value="forever"> ' . esc_html( $this->text( 'remember_me_label', __( 'Remember Me', 'vital-addons-for-learndash' ) ) ) . '</label></p>';
		}
		$output .= $this->captcha_placeholder();
		$output .= '<div class="lmscfp-auth-form__status" role="status" aria-live="polite" tabindex="-1" data-lmscfp-auth-status></div>';
		$output .= '<p class="lmscfp-auth-form__submit"><button type="submit">' . esc_html( $this->text( 'login_button_label', __( 'Log In', 'vital-addons-for-learndash' ) ) ) . '</button></p>';
		$output .= '<div class="lmscfp-auth-form__links"><a href="' . esc_url( add_query_arg( 'lmscfp_action', 'forgot', $this->view_base_url() ) ) . '" data-lmscfp-show-forgot>' . esc_html( $this->text( 'forgot_password_label', __( 'Forgot Password?', 'vital-addons-for-learndash' ) ) ) . '</a>';
		if ( ! empty( $this->settings['show_register_link'] ) && get_option( 'users_can_register' ) ) {
			$registration_url = '' !== trim( (string) $this->settings['register_link_url'] ) ? $this->settings['register_link_url'] : wp_registration_url();
			$output          .= '<a href="' . esc_url( $registration_url ) . '">' . esc_html( $this->text( 'register_link_text', __( 'Register', 'vital-addons-for-learndash' ) ) ) . '</a>';
		}
		$output .= '</div></form>' . $this->view_close();
		$this->enqueue_assets();
		return $output;
	}

	/**
	 * @param array       $attributes View attributes.
	 * @param string      $heading_id Optional heading ID.
	 * @param string|null $reset_page Page that can render the reset form; null uses
	 *                                this view's own page, '' keeps the native link.
	 * @return string
	 */
	private function render_forgot_view( array $attributes, $heading_id = '', $reset_page = null ) {
		if ( is_user_logged_in() ) {
			return $this->render_login_view( $attributes );
		}
		$id         = 'lmscfp-forgot-' . $this->next_form_id();
		$return     = $this->current_page_url();
		$reset_page = null === $reset_page ? $this->view_base_url() : (string) $reset_page;
		$output     = $this->view_open( 'forgot' );
		$output    .= '<h2' . ( '' !== $heading_id ? ' id="' . esc_attr( $heading_id ) . '"' : '' ) . '>' . esc_html( $this->text( 'forgot_title', __( 'Forgot Password', 'vital-addons-for-learndash' ) ) ) . '</h2>';
		$output    .= '<p class="lmscfp-login-description">' . esc_html( $this->text( 'forgot_description', __( 'Enter your username or email address.', 'vital-addons-for-learndash' ) ) ) . '</p>' . $this->notice_markup();
		$output    .= '<form id="' . esc_attr( $id ) . '" class="lmscfp-auth-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post" data-lmscfp-auth-form="forgot" data-ajax="' . ( $this->ajax_is_available() ? 'true' : 'false' ) . '">';
		$output    .= '<input type="hidden" name="action" value="lmscfp_frontend_forgot"><input type="hidden" name="return_url" value="' . esc_attr( $return ) . '"><input type="hidden" name="reset_page" value="' . esc_attr( $reset_page ) . '">' . $this->nonce_markup( 'lmscfp_frontend_forgot' );
		$output    .= '<p><label for="' . esc_attr( $id . '-user' ) . '">' . esc_html( $this->text( 'forgot_field_label', __( 'Username or Email Address', 'vital-addons-for-learndash' ) ) ) . '</label><input id="' . esc_attr( $id . '-user' ) . '" type="text" name="user_login" autocomplete="username" required></p>';
		$output    .= $this->captcha_placeholder( 'forgot' );
		$output    .= '<div class="lmscfp-auth-form__status" role="status" aria-live="polite" tabindex="-1" data-lmscfp-auth-status></div><p class="lmscfp-auth-form__submit"><button type="submit">' . esc_html( $this->text( 'forgot_button_label', __( 'Recover Account', 'vital-addons-for-learndash' ) ) ) . '</button></p>';
		$output    .= '<div class="lmscfp-auth-form__links"><a href="' . esc_url( $this->view_base_url() ) . '" data-lmscfp-show-login>' . esc_html( $this->text( 'return_to_login_label', __( 'Return to login', 'vital-addons-for-learndash' ) ) ) . '</a></div></form>' . $this->view_close();
		$this->enqueue_assets();
		return $output;
	}

	/**
	 * @param array $attributes View attributes.
	 * @return string
	 */
	private function render_reset_view( array $attributes ) {
		unset( $attributes );
		list( $login, $key ) = $this->reset_credentials();
		$user                = '' !== $login && '' !== $key ? check_password_reset_key( $key, $login ) : new WP_Error( 'invalid_key', '' );
		$output              = $this->view_open( 'reset' );
		$output             .= '<h2>' . esc_html( $this->text( 'reset_title', __( 'Reset Password', 'vital-addons-for-learndash' ) ) ) . '</h2>';
		if ( is_wp_error( $user ) ) {
			$output .= '<div class="lmscfp-auth-notice lmscfp-auth-notice--error" role="alert">' . esc_html( $this->text( 'invalid_reset_link_message', __( 'Invalid password reset link.', 'vital-addons-for-learndash' ) ) ) . '</div><div class="lmscfp-auth-form__links"><a href="' . esc_url( add_query_arg( 'lmscfp_action', 'forgot', $this->view_base_url() ) ) . '">' . esc_html( $this->text( 'forgot_password_label', __( 'Forgot Password?', 'vital-addons-for-learndash' ) ) ) . '</a></div>';
			return $output . $this->view_close();
		}

		$id      = 'lmscfp-reset-' . $this->next_form_id();
		$output .= '<p class="lmscfp-login-description">' . esc_html( $this->text( 'reset_description', __( 'Enter a new password below.', 'vital-addons-for-learndash' ) ) ) . '</p>' . $this->notice_markup();
		$output .= '<form id="' . esc_attr( $id ) . '" class="lmscfp-auth-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post" data-lmscfp-auth-form="reset" data-ajax="' . ( $this->ajax_is_available() ? 'true' : 'false' ) . '">';
		$output .= '<input type="hidden" name="action" value="lmscfp_frontend_reset"><input type="hidden" name="return_url" value="' . esc_attr( $this->reset_retry_url( $login, $key, $this->view_base_url() ) ) . '"><input type="hidden" name="rp_login" value="' . esc_attr( $login ) . '"><input type="hidden" name="rp_key" value="' . esc_attr( $key ) . '">' . $this->nonce_markup( 'lmscfp_frontend_reset' );
		$output .= '<p><label for="' . esc_attr( $id . '-pass1' ) . '">' . esc_html( $this->text( 'reset_password_label', __( 'New Password', 'vital-addons-for-learndash' ) ) ) . '</label><input id="' . esc_attr( $id . '-pass1' ) . '" type="password" name="pass1" autocomplete="new-password" required></p>';
		$output .= '<p><label for="' . esc_attr( $id . '-pass2' ) . '">' . esc_html( $this->text( 'reset_confirm_label', __( 'Confirm New Password', 'vital-addons-for-learndash' ) ) ) . '</label><input id="' . esc_attr( $id . '-pass2' ) . '" type="password" name="pass2" autocomplete="new-password" required></p>';
		$output .= $this->captcha_placeholder( 'reset' );
		$output .= '<div class="lmscfp-auth-form__status" role="status" aria-live="polite" tabindex="-1" data-lmscfp-auth-status></div><p class="lmscfp-auth-form__submit"><button type="submit">' . esc_html( $this->text( 'reset_button_label', __( 'Reset Password', 'vital-addons-for-learndash' ) ) ) . '</button></p></form>' . $this->view_close();
		$this->enqueue_assets();
		return $output;
	}

	/**
	 * Render provider widget markup through a restricted HTML allowlist.
	 * Adapters must enqueue provider scripts through the WordPress script API.
	 *
	 * @return string
	 */
	private function captcha_placeholder( $context = 'login' ) {
		$provider = sanitize_key( (string) $this->settings['captcha_provider'] );
		if ( 'none' === $provider ) {
			return '';
		}
		$public_settings = array(
			'site_key'             => 'turnstile' === $provider ? (string) $this->settings['turnstile_site_key'] : (string) $this->settings['recaptcha_site_key'],
			'render_error_message' => (string) $this->settings['turnstile_render_error_message'],
			'context'              => sanitize_key( (string) $context ),
			'widget_id'            => 'lmscfp-captcha-' . $this->next_form_id(),
		);
		$markup          = apply_filters( 'lmscfp_frontend_login_captcha_markup', '', $provider, $public_settings );
		$common          = array(
			'id'       => true,
			'class'    => true,
			'role'     => true,
			'tabindex' => true,
			'aria-*'   => true,
			'data-*'   => true,
		);
		$allowed         = array(
			'div'      => $common,
			'span'     => $common,
			'p'        => $common,
			'label'    => array_merge( $common, array( 'for' => true ) ),
			'input'    => array_merge(
				$common,
				array(
					'type'         => true,
					'name'         => true,
					'value'        => true,
					'required'     => true,
					'disabled'     => true,
					'checked'      => true,
					'autocomplete' => true,
				)
			),
			'textarea' => array_merge(
				$common,
				array(
					'name'     => true,
					'rows'     => true,
					'cols'     => true,
					'hidden'   => true,
					'readonly' => true,
				)
			),
		);
		return wp_kses( is_string( $markup ) ? $markup : '', $allowed );
	}

	/**
	 * Validate a configured provider through a deliberately explicit extension
	 * boundary. Until a provider verifier is installed, configured protection
	 * fails closed instead of silently allowing authentication.
	 *
	 * @return true|WP_Error
	 */
	private function verify_captcha_extension() {
		$provider = sanitize_key( (string) $this->settings['captcha_provider'] );
		if ( 'none' === $provider ) {
			return true;
		}

		$tokens    = array(
			'g-recaptcha-response'  => isset( $_POST['g-recaptcha-response'] ) ? sanitize_text_field( wp_unslash( $_POST['g-recaptcha-response'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Form nonce is checked before this method runs.
			'cf-turnstile-response' => isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Form nonce is checked before this method runs.
		);
		$token_key = 'turnstile' === $provider ? 'cf-turnstile-response' : 'g-recaptcha-response';
		if ( '' === $tokens[ $token_key ] ) {
			$message_key = 'turnstile' === $provider ? 'turnstile_empty_message' : 'recaptcha_empty_message';
			return new WP_Error( 'lmscfp_captcha_missing', $this->text( $message_key, __( 'Please complete the verification challenge.', 'vital-addons-for-learndash' ) ) );
		}
		// The stored secret key is handed to the verifying integration, so the
		// "secret key" setting is actually usable by a provider adapter.
		$secret = 'turnstile' === $provider ? (string) $this->settings['turnstile_secret_key'] : (string) $this->settings['recaptcha_secret_key'];
		$result = apply_filters( 'lmscfp_frontend_login_captcha_verify', null, $provider, $tokens, $secret );
		if ( true === $result ) {
			return true;
		}

		$message_key = 'turnstile' === $provider ? 'turnstile_error_message' : 'recaptcha_error_message';
		$error_code  = is_wp_error( $result ) ? 'lmscfp_captcha_failed' : 'lmscfp_captcha_unavailable';
		return new WP_Error( $error_code, $this->text( $message_key, __( 'There was an error validating the form. Please contact the site administrator.', 'vital-addons-for-learndash' ) ) );
	}

	/**
	 * Preserve the configured missing-token message across normal redirects while
	 * keeping provider and connectivity failures on the configured generic error.
	 *
	 * @param WP_Error $error CAPTCHA error.
	 * @return string
	 */
	private function captcha_notice_code( WP_Error $error ) {
		return 'lmscfp_captcha_missing' === $error->get_error_code() ? 'captcha_missing' : 'captcha';
	}

	/**
	 * @param string $view View key.
	 * @return string
	 */
	private function view_open( $view ) {
		$template = in_array( $this->settings['template'], array( 'default', 'boxed', 'modern' ), true ) ? $this->settings['template'] : 'default';
		return '<div ' . $this->appearance->attributes( 'lmscfp-login lmscfp-login--' . $template . ' lmscfp-login--' . $view ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
	}

	/** @return string */
	private function view_close() {
		return '</div>';
	}

	/**
	 * @return string
	 */
	private function notice_markup() {
		$notice   = isset( $_GET['lmscfp_notice'] ) ? sanitize_key( wp_unslash( $_GET['lmscfp_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted notice.
		$messages = array(
			'invalid'         => $this->text( 'invalid_credentials_message', __( 'Invalid username and/or password.', 'vital-addons-for-learndash' ) ),
			'not_verified'    => $this->text( 'not_verified_message', __( 'Your account is not yet verified.', 'vital-addons-for-learndash' ) ),
			'logged_out'      => $this->text( 'logged_out_message', __( 'You are logged out.', 'vital-addons-for-learndash' ) ),
			'email_sent'      => $this->text( 'forgot_email_success_message', __( 'Check your email for a password reset link.', 'vital-addons-for-learndash' ) ),
			'reset_success'   => $this->text( 'reset_success_message', __( 'Your password was successfully reset. Please log in.', 'vital-addons-for-learndash' ) ),
			'invalid_reset'   => $this->text( 'invalid_reset_link_message', __( 'Invalid password reset link.', 'vital-addons-for-learndash' ) ),
			'mismatch'        => $this->text( 'password_mismatch_message', __( 'The passwords you entered do not match.', 'vital-addons-for-learndash' ) ),
			'weak'            => $this->text( 'password_weak_message', __( 'The password is not strong enough.', 'vital-addons-for-learndash' ) ),
			'password_policy' => __( 'The new password does not meet this site’s password requirements.', 'vital-addons-for-learndash' ),
			'captcha_missing' => $this->text( 'turnstile' === sanitize_key( (string) $this->settings['captcha_provider'] ) ? 'turnstile_empty_message' : 'recaptcha_empty_message', __( 'Please complete the verification challenge.', 'vital-addons-for-learndash' ) ),
			'captcha'         => $this->text( 'turnstile' === sanitize_key( (string) $this->settings['captcha_provider'] ) ? 'turnstile_error_message' : 'recaptcha_error_message', __( 'There was an error validating the form. Please contact the site administrator.', 'vital-addons-for-learndash' ) ),
			'rate_limited'    => __( 'Too many attempts. Wait a few minutes and try again.', 'vital-addons-for-learndash' ),
			'security'        => __( 'Security check failed. Refresh the page and try again.', 'vital-addons-for-learndash' ),
		);
		if ( ! isset( $messages[ $notice ] ) ) {
			return '';
		}
		$success = in_array( $notice, array( 'logged_out', 'email_sent', 'reset_success' ), true );
		return '<div class="lmscfp-auth-notice lmscfp-auth-notice--' . ( $success ? 'success' : 'error' ) . '" role="' . ( $success ? 'status' : 'alert' ) . '">' . esc_html( $messages[ $notice ] ) . '</div>';
	}

	/**
	 * @param string $action Nonce action.
	 * @return string
	 */
	private function nonce_markup( $action ) {
		ob_start();
		wp_nonce_field( $action, 'lmscfp_auth_nonce' );
		return ob_get_clean();
	}

	/**
	 * @param string $action Expected nonce action.
	 * @return bool
	 */
	private function valid_post_nonce( $action ) {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		return 'POST' === $request_method
			&& ! empty( $_POST['lmscfp_auth_nonce'] )
			&& (bool) wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lmscfp_auth_nonce'] ) ), $action );
	}

	/**
	 * @return string
	 */
	private function posted_return_url() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller verifies the matching form nonce before using this value.
		$url = isset( $_POST['return_url'] ) && is_string( $_POST['return_url'] ) ? $this->redirect_policy->normalize( wp_unslash( $_POST['return_url'] ) ) : '';
		return '' !== $url && ! $this->redirect_policy->is_authentication_loop( $url ) ? $url : $this->password_reset_page_url();
	}

	/**
	 * Return the validated post-authentication destination independently from the
	 * submitting form URL. Keeping these values separate ensures a failed
	 * no-JavaScript login returns to the form while a successful login still
	 * reaches the learner's requested page.
	 *
	 * @return string
	 */
	private function posted_redirect_url() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The login handler verifies its action-specific nonce before calling this method.
		$url = isset( $_POST['redirect_to'] ) && is_string( $_POST['redirect_to'] ) ? $this->redirect_policy->normalize( wp_unslash( $_POST['redirect_to'] ) ) : '';
		return '' !== $url && ! $this->redirect_policy->is_authentication_loop( $url ) ? $url : '';
	}

	/**
	 * @param bool   $success Success state.
	 * @param string $message Public message.
	 * @param string $redirect Safe success redirect.
	 * @param string $notice Allowlisted notice code.
	 * @return void
	 */
	private function respond( $success, $message, $redirect, $notice ) {
		if ( $success && '' !== $message && '' !== $redirect ) {
			$redirect = add_query_arg( 'lmscfp_notice', sanitize_key( $notice ), $redirect );
		}
		if ( wp_doing_ajax() ) {
			$data = array(
				'message'  => $message,
				'redirect' => '' !== $redirect ? $this->safe_destination( $redirect, '' ) : '',
			);
			if ( $success ) {
				wp_send_json_success( $data );
			}
			wp_send_json_error( $data, 400 );
		}

		$destination = '' !== $redirect
			? $this->safe_destination( $redirect, $this->password_reset_page_url() )
			: add_query_arg( 'lmscfp_notice', sanitize_key( $notice ), $this->posted_return_url() );
		wp_safe_redirect( $destination, 302 );
		exit;
	}

	/**
	 * @param string $candidate Candidate URL.
	 * @param string $fallback Fallback URL.
	 * @return string
	 */
	private function safe_destination( $candidate, $fallback ) {
		$candidate = $this->redirect_policy->normalize( $candidate );
		if ( '' !== $candidate && ! $this->redirect_policy->is_authentication_loop( $candidate ) ) {
			return $candidate;
		}
		$fallback = $this->redirect_policy->normalize( $fallback );
		return '' !== $fallback ? $fallback : home_url( '/' );
	}

	/** @return int */
	private function login_page_id() {
		$page_id = absint( $this->settings['login_page'] );
		if ( $page_id <= 0 ) {
			return 0;
		}

		$page = get_post( $page_id );
		if ( ! is_a( $page, 'WP_Post' ) || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			return 0;
		}

		return '' === $page->post_password ? $page_id : 0;
	}

	/** @return bool */
	private function ajax_is_available() {
		return ! empty( $this->settings['ajax_enabled'] ) && ! $this->wp_2fa_is_ready();
	}

	/** @return bool */
	private function wp_2fa_is_ready() {
		if ( null !== $this->wp_2fa_ready_override ) {
			return $this->wp_2fa_ready_override;
		}
		$detected = defined( 'WP_2FA_VERSION' ) || class_exists( '\WP2FA\Authenticator\Login' );
		return $detected || (bool) apply_filters( 'lmscfp_frontend_login_wp_2fa_ready', false );
	}

	/**
	 * Whether the current singular page is known to render a Vital Addons login
	 * form before WordPress sends response headers.
	 *
	 * @return bool
	 */
	private function current_request_renders_login() {
		// Any singular view can host the shortcode or block (posts, LearnDash
		// courses and lessons, custom post types), not only Pages.
		if ( ! is_singular() ) {
			return false;
		}

		$page = get_queried_object();
		if ( ! is_a( $page, 'WP_Post' ) ) {
			return false;
		}

		if ( $this->login_page_id() > 0 && (int) $page->ID === $this->login_page_id() ) {
			return true;
		}

		$source = $page->post_content;
		if ( '' === $source ) {
			return false;
		}

		$has_shortcode = function_exists( 'has_shortcode' )
			&& ( ( has_shortcode( $source, 'featurepack_login' ) || has_shortcode( $source, 'vital_login' ) ) || ( has_shortcode( $source, 'featurepack_login_ui' ) || has_shortcode( $source, 'vital_login_ui' ) ) || ( has_shortcode( $source, 'featurepack_login_modal' ) || has_shortcode( $source, 'vital_login_modal' ) ) );
		$has_block     = function_exists( 'has_block' ) && has_block( 'lms-crafter-featurepack/front-end-login', $source );

		return $has_shortcode || $has_block;
	}

	/**
	 * Resolve a safe explicit destination shared by ordinary and modal views.
	 * An empty result means the form should use its normal home-page fallback.
	 *
	 * @param array $attributes View attributes.
	 * @param bool  $modal Whether the view appears inside the modal.
	 * @return string
	 */
	private function requested_view_redirect( array $attributes, $modal = false ) {
		$redirect = isset( $attributes['redirect'] ) ? $this->redirect_policy->normalize( $attributes['redirect'] ) : '';
		if ( isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only safe destination.
			$query_redirect = $this->redirect_policy->normalize( wp_unslash( $_GET['redirect_to'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$redirect       = '' !== $query_redirect ? $query_redirect : $redirect;
		}
		if ( $modal && ! empty( $this->settings['modal_ignore_redirect'] ) ) {
			$redirect = $this->current_page_url();
		}

		return '' !== $redirect && ! $this->redirect_policy->is_authentication_loop( $redirect ) ? $redirect : '';
	}

	/** @return bool */
	private function restricted_request() {
		return wp_doing_ajax()
			|| wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}

	/** @return bool */
	private function is_our_form_submission() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification.
		return 0 === strpos( $action, 'lmscfp_frontend_' );
	}

	/**
	 * Publish Vital Addons's validated destination under WordPress's standard
	 * request key before authentication hooks run. WP 2FA reads redirect_to when
	 * it creates the second-factor challenge; overwriting the submitted value here
	 * prevents a forged external destination from reaching that integration.
	 *
	 * @param string $redirect Validated Vital Addons destination.
	 * @return array{post_exists:bool,post_value:mixed,request_exists:bool,request_value:mixed}
	 */
	private function publish_standard_login_redirect( $redirect ) {
		$snapshot                = array(
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Snapshot only; the Vital Addons login nonce was verified before this handoff.
			'post_exists'    => array_key_exists( 'redirect_to', $_POST ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the opaque request value exactly so another authentication integration sees no mutation after wp_signon returns.
			'post_value'     => isset( $_POST['redirect_to'] ) ? $_POST['redirect_to'] : null,
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Snapshot only; the Vital Addons login nonce was verified before this handoff.
			'request_exists' => array_key_exists( 'redirect_to', $_REQUEST ),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the opaque request value exactly so another authentication integration sees no mutation after wp_signon returns.
			'request_value'  => isset( $_REQUEST['redirect_to'] ) ? $_REQUEST['redirect_to'] : null,
		);
		$redirect                = $this->safe_destination( $redirect, $this->password_reset_page_url() );
		$_POST['redirect_to']    = $redirect;
		$_REQUEST['redirect_to'] = $redirect;
		return $snapshot;
	}

	/**
	 * Restore the request when authentication returns normally. WP 2FA exits
	 * inside its challenge handoff, so that request ends without needing cleanup.
	 *
	 * @param array $snapshot Original redirect_to values.
	 * @return void
	 */
	private function restore_standard_login_redirect( array $snapshot ) {
		if ( ! empty( $snapshot['post_exists'] ) ) {
			$_POST['redirect_to'] = $snapshot['post_value'];
		} else {
			unset( $_POST['redirect_to'] );
		}
		if ( ! empty( $snapshot['request_exists'] ) ) {
			$_REQUEST['redirect_to'] = $snapshot['request_value'];
		} else {
			unset( $_REQUEST['redirect_to'] );
		}
	}

	/**
	 * Positively identify only an ordinary core password-login failure. WP 2FA,
	 * SSO, reauthentication, interim-login, and future plugin actions stay native.
	 *
	 * @return bool
	 */
	private function owns_failed_core_login_request() {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $request_method || $this->restricted_request() || $this->is_our_form_submission() || 'login' !== $this->current_core_login_action() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core/SSO request classification; no state changes are authorized from this flag.
		return empty( $_REQUEST['interim-login'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core/SSO request classification; no state changes are authorized from this flag.
			&& empty( $_REQUEST['reauth'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core/SSO request classification; no state changes are authorized from this flag.
			&& ! isset( $_REQUEST['wp-auth-id'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core/SSO request classification; no state changes are authorized from this flag.
			&& ! isset( $_REQUEST['wp-auth-nonce'] );
	}

	/**
	 * Return the current wp-login action without treating third-party actions as
	 * ordinary login screens. Unknown actions deliberately stay native.
	 *
	 * @return string
	 */
	private function current_core_login_action() {
		global $pagenow;
		if ( 'wp-login.php' !== $pagenow ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		return '' === $action ? 'login' : $action;
	}

	/** @return string */
	private function current_page_url() {
		$scheme = is_ssl() ? 'https://' : 'http://';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$url    = $this->redirect_policy->normalize( $scheme . $host . $uri );
		return '' !== $url ? remove_query_arg( array( 'lmscfp_notice' ), $url ) : $this->password_reset_page_url();
	}

	/**
	 * Build the same-site retry destination for a still-valid reset request.
	 *
	 * @param string $login WordPress user login.
	 * @param string $key WordPress password-reset key.
	 * @param string $base Page that renders the reset view; blank uses the owned page.
	 * @return string
	 */
	private function reset_retry_url( $login, $key, $base = '' ) {
		$base = '' !== $base ? $base : $this->password_reset_page_url();
		if ( '' === $login || '' === $key ) {
			return $base;
		}

		return $this->url_with_args(
			array(
				'lmscfp_action' => 'reset',
				'key'           => (string) $key,
				'login'         => (string) $login,
			),
			$base
		);
	}

	/**
	 * Append query arguments with every value URL-encoded, as WordPress core
	 * does for redirect_to, key, and login. add_query_arg() never encodes new
	 * values, so a raw URL containing "&" or a login such as "a+b@example.com"
	 * would otherwise be split or decoded differently on the next request.
	 *
	 * @param array<string,string> $args Raw argument values.
	 * @param string               $url Base URL.
	 * @return string
	 */
	private function url_with_args( array $args, $url ) {
		$encoded = array();
		foreach ( $args as $name => $value ) {
			$encoded[ $name ] = rawurlencode( (string) $value );
		}
		return add_query_arg( $encoded, $url );
	}

	/**
	 * Validate the page a recovery form asked its reset link to open.
	 *
	 * The configured Login page always wins. Otherwise the posted page is only
	 * accepted when it is a published, public post whose content renders the
	 * Vital Addons reset view; anything else keeps WordPress's native reset link
	 * so an emailed key never lands on a page that cannot use it.
	 *
	 * @return string
	 */
	private function posted_reset_page() {
		$owned = $this->owned_login_page_url();
		if ( '' !== $owned ) {
			return $owned;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The recovery handler verifies its nonce before calling this method.
		$url = isset( $_POST['reset_page'] ) && is_string( $_POST['reset_page'] ) ? $this->redirect_policy->normalize( wp_unslash( $_POST['reset_page'] ) ) : '';
		if ( '' === $url || $this->redirect_policy->is_authentication_loop( $url ) ) {
			return '';
		}

		$url     = remove_query_arg( array( 'lmscfp_action', 'lmscfp_notice', 'key', 'login', 'redirect_to' ), $url );
		$post_id = function_exists( 'url_to_postid' ) ? absint( url_to_postid( $url ) ) : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if (
			! is_a( $post, 'WP_Post' )
			|| 'publish' !== $post->post_status
			|| '' !== (string) $post->post_password
			|| ! $this->content_renders_reset_view( (string) $post->post_content )
		) {
			return '';
		}

		return $url;
	}

	/**
	 * The page a submitted reset form came from, without its one-time key, so a
	 * retry or success redirect returns to a page that renders the form.
	 *
	 * @return string
	 */
	private function posted_reset_view_base() {
		$owned = $this->owned_login_page_url();
		if ( '' !== $owned ) {
			return $owned;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The reset handler verifies its nonce before calling this method.
		$url = isset( $_POST['return_url'] ) && is_string( $_POST['return_url'] ) ? $this->redirect_policy->normalize( wp_unslash( $_POST['return_url'] ) ) : '';
		if ( '' === $url || $this->redirect_policy->is_authentication_loop( $url ) ) {
			return $this->password_reset_page_url();
		}

		return remove_query_arg( array( 'lmscfp_action', 'lmscfp_notice', 'key', 'login' ), $url );
	}

	/**
	 * Whether stored post content renders Vital Addons's routed reset view.
	 *
	 * @param string $source Raw post content.
	 * @return bool
	 */
	private function content_renders_reset_view( $source ) {
		if ( '' === $source ) {
			return false;
		}

		$has_shortcode = function_exists( 'has_shortcode' )
			&& ( has_shortcode( $source, 'featurepack_login' ) || has_shortcode( $source, 'featurepack_login_ui' ) || has_shortcode( $source, 'vital_login' ) || has_shortcode( $source, 'vital_login_ui' ) );
		$has_block     = function_exists( 'has_block' ) && has_block( 'lms-crafter-featurepack/front-end-login', $source );

		return $has_shortcode || $has_block;
	}

	/** @return bool */
	private function is_strong_password( $password ) {
		return strlen( (string) $password ) >= 8
			&& preg_match( '/[A-Z]/', $password )
			&& preg_match( '/[a-z]/', $password )
			&& preg_match( '/\d/', $password );
	}

	/** @return int */
	private function next_form_id() {
		++self::$form_counter;
		return self::$form_counter;
	}

	/** @return void */
	private function enqueue_assets() {
		wp_enqueue_style( 'lmscfp-front-end-login' );
		wp_enqueue_script( 'lmscfp-front-end-login' );
		$this->mark_rendered_response_private();
	}

	/**
	 * Every rendered Vital Addons form carries a nonce, so the page must not be
	 * stored in a shared page cache even when the form sits in a widget, a
	 * template, a header modal, or post content that was not detectable before
	 * headers were sent. DONOTCACHEPAGE is read by supported cache plugins at
	 * the end of the request; headers are added too when still possible.
	 *
	 * @return void
	 */
	private function mark_rendered_response_private() {
		if ( $this->private_response_marked || is_admin() || $this->restricted_request() ) {
			return;
		}

		$this->private_response_marked = true;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant consumed by supported cache products.
		}
		if ( ! headers_sent() ) {
			PrivateResponse::send_headers();
		}
		do_action( 'lmscfp_frontend_login_private_response', get_queried_object() );
	}

	/**
	 * @param string $key Setting key.
	 * @param string $fallback Fallback text.
	 * @return string
	 */
	private function text( $key, $fallback ) {
		return isset( $this->settings[ $key ] ) && '' !== trim( (string) $this->settings[ $key ] )
			? sanitize_text_field( (string) $this->settings[ $key ] )
			: $fallback;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function setting_defaults() {
		$defaults = array();
		foreach ( self::settings_schema() as $key => $field ) {
			$defaults[ $key ] = $field['default'];
		}
		return $defaults;
	}

	/**
	 * @param string $type Field type.
	 * @param string $label Label.
	 * @param string $description Description.
	 * @param mixed  $default_value Default value.
	 * @param string $section Section label.
	 * @return array<string,mixed>
	 */
	private static function field( $type, $label, $description, $default_value, $section ) {
		return array(
			'type'        => $type,
			'label'       => $label,
			'description' => $description,
			'default'     => $default_value,
			'section'     => $section,
		);
	}

	/**
	 * @param string $type Field type.
	 * @param string $label Label.
	 * @param string $description Description.
	 * @param mixed  $default_value Default value.
	 * @param string $section Section label.
	 * @param string $controller Controlling setting key.
	 * @param string $expected Expected value.
	 * @return array<string,mixed>
	 */
	private static function conditional_field( $type, $label, $description, $default_value, $section, $controller, $expected ) {
		$field            = self::field( $type, $label, $description, $default_value, $section );
		$field['show_if'] = array( $controller => $expected );
		return $field;
	}
}
