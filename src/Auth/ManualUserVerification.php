<?php
/**
 * Administrator-managed approval state for newly registered users.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Auth;

use LMSCrafter\FeaturePack\Support\SiteScopedUserMeta;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class ManualUserVerification {
	public const META_KEY                = '_lmscfp_account_verified';
	public const LEGACY_UNCANNY_META_KEY = 'uo_is_verified';

	/**
	 * Return the verification key owned by the current site.
	 *
	 * @return string
	 */
	public static function meta_key() {
		return SiteScopedUserMeta::key( self::META_KEY );
	}

	/** @var array<string,mixed> */
	private $settings;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->settings = array(
			'not_verified_message'       => $this->clean_text_setting( $settings, 'not_verified_message', __( 'Your account is not yet verified.', 'vital-addons-for-learndash' ) ),
			'disable_verification_email' => isset( $settings['disable_verification_email'] ) && in_array( $settings['disable_verification_email'], array( true, 1, '1' ), true ),
			'verification_email_subject' => $this->clean_text_setting( $settings, 'verification_email_subject', __( '%Site Name% - Account Verified', 'vital-addons-for-learndash' ) ),
			'verification_email_body'    => isset( $settings['verification_email_body'] ) && is_scalar( $settings['verification_email_body'] )
				? wp_kses_post( (string) $settings['verification_email_body'] )
				: '<p>' . esc_html__( 'Your account has been approved.', 'vital-addons-for-learndash' ) . '</p>',
		);
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_action( 'user_register', array( $this, 'mark_new_user_unverified' ), 10, 1 );
		// Run after WordPress has checked the password (core authenticates at
		// priority 20). The earlier wp_authenticate_user filter fires before the
		// password check, so any password would have revealed "not verified".
		add_filter( 'authenticate', array( $this, 'require_verification' ), 50, 1 );
		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_column' ), 10, 3 );
		// Verification is stored per site, so it is managed only from each site's
		// Users screen. Network Admin → Users has no single site to read or write.

		// Only another user's profile screen may show or save the approval state.
		// The own-profile hooks (show_user_profile / personal_options_update) are
		// deliberately not used: every user can edit their own profile, so they
		// would let an unverified account approve itself.
		add_action( 'edit_user_profile', array( $this, 'render_profile_field' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile_field' ) );
		add_filter( 'bulk_actions-users', array( $this, 'add_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-users', array( $this, 'handle_bulk_actions' ), 10, 3 );
	}

	/**
	 * Whether the current administrator may change another user's approval.
	 *
	 * A user can never change their own state: every account may edit its own
	 * profile, so allowing it would let an unverified user approve itself.
	 *
	 * @param int $user_id Target user ID.
	 * @return bool
	 */
	private function can_change_status( $user_id ) {
		$user_id = (int) $user_id;
		return $user_id > 0
			&& get_current_user_id() !== $user_id
			&& current_user_can( 'edit_user', $user_id );
	}

	/**
	 * Only users created while the module is active receive an explicit blocked state.
	 * Existing accounts with no metadata preserve Uncanny's allowed behavior.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function mark_new_user_unverified( $user_id ) {
		update_user_meta( (int) $user_id, self::meta_key(), '0' );
	}

	/**
	 * Block an unverified account only after its credentials were accepted, so
	 * the distinct "not verified" message never confirms an account to someone
	 * who does not know its password.
	 *
	 * @param mixed  $user Result of earlier authentication (WP_User only when the password was valid).
	 * @param string $password Unused; kept for backward-compatible direct calls.
	 * @return mixed
	 */
	public function require_verification( $user, $password = '' ) {
		unset( $password );
		if ( is_wp_error( $user ) || ! is_a( $user, 'WP_User' ) || user_can( $user, 'activate_plugins' ) ) {
			return $user;
		}

		return '0' === $this->verification_state( $user->ID )
			? new WP_Error( 'lmscfp_account_not_verified', $this->message( 'not_verified_message', __( 'Your account is not yet verified.', 'vital-addons-for-learndash' ) ) )
			: $user;
	}

	/**
	 * @param array $columns User-list columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns['lmscfp_verified'] = __( 'Verified', 'vital-addons-for-learndash' );
		return $columns;
	}

	/**
	 * @param string $output Existing cell output.
	 * @param string $column Column key.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public function render_column( $output, $column, $user_id ) {
		if ( 'lmscfp_verified' !== $column ) {
			return $output;
		}

		return '0' === $this->verification_state( (int) $user_id )
			? __( 'Not verified', 'vital-addons-for-learndash' )
			: __( 'Verified', 'vital-addons-for-learndash' );
	}

	/**
	 * @param \WP_User $user Edited user.
	 * @return void
	 */
	public function render_profile_field( $user ) {
		if ( ! $user instanceof \WP_User || ! $this->can_change_status( $user->ID ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Vital Addons account verification', 'vital-addons-for-learndash' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="lmscfp-account-verified"><?php esc_html_e( 'Verification status', 'vital-addons-for-learndash' ); ?></label></th>
				<td>
					<?php wp_nonce_field( 'lmscfp_verify_user_' . $user->ID, 'lmscfp_verify_user_nonce' ); ?>
					<label><input id="lmscfp-account-verified" type="checkbox" name="lmscfp_account_verified" value="1" <?php checked( '0' !== $this->verification_state( $user->ID ) ); ?>> <?php esc_html_e( 'Allow this user to sign in', 'vital-addons-for-learndash' ); ?></label>
					<p class="description"><?php esc_html_e( 'Clearing this checkbox blocks password-based sign-in. Administrators always bypass this check.', 'vital-addons-for-learndash' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * @param int $user_id Edited user ID.
	 * @return void
	 */
	public function save_profile_field( $user_id ) {
		if (
			! $this->can_change_status( (int) $user_id )
			|| empty( $_POST['lmscfp_verify_user_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lmscfp_verify_user_nonce'] ) ), 'lmscfp_verify_user_' . (int) $user_id )
		) {
			return;
		}

		$this->set_status( (int) $user_id, ! empty( $_POST['lmscfp_account_verified'] ) );
	}

	/**
	 * @param array $actions Bulk-action choices.
	 * @return array
	 */
	public function add_bulk_actions( $actions ) {
		$actions['lmscfp_verify']   = __( 'Verify', 'vital-addons-for-learndash' );
		$actions['lmscfp_unverify'] = __( 'Unverify', 'vital-addons-for-learndash' );
		return $actions;
	}

	/**
	 * @param string $redirect_url Return URL.
	 * @param string $action Bulk action.
	 * @param array  $user_ids Selected user IDs.
	 * @return string
	 */
	public function handle_bulk_actions( $redirect_url, $action, $user_ids ) {
		if ( ! in_array( $action, array( 'lmscfp_verify', 'lmscfp_unverify' ), true ) ) {
			return $redirect_url;
		}

		// WordPress core does not verify a nonce before dispatching custom Users
		// bulk actions, so a forged GET link could otherwise approve or block
		// accounts through a logged-in administrator. The list table always
		// submits the "bulk-users" nonce.
		check_admin_referer( 'bulk-users' );

		$verified = 'lmscfp_verify' === $action;
		$changed  = 0;
		foreach ( array_map( 'absint', (array) $user_ids ) as $user_id ) {
			if ( $this->can_change_status( $user_id ) ) {
				$this->set_status( $user_id, $verified );
				++$changed;
			}
		}

		return add_query_arg( 'lmscfp_verification_updated', $changed, $redirect_url );
	}

	/**
	 * @param int  $user_id User ID.
	 * @param bool $verified Desired state.
	 * @return void
	 */
	private function set_status( $user_id, $verified ) {
		$previous = $this->verification_state( $user_id );
		$next     = $verified ? '1' : '0';
		update_user_meta( $user_id, self::meta_key(), $next );

		// Unverifying must also end sessions that are already signed in;
		// otherwise a blocked account keeps using its existing login cookie.
		if ( '0' === $next && '0' !== $previous && class_exists( 'WP_Session_Tokens' ) ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		}

		if ( '1' === $next && '1' !== $previous && empty( $this->settings['disable_verification_email'] ) ) {
			$this->send_verified_email( $user_id );
		}
	}

	/**
	 * Resolve Vital Addons state first, then honor Uncanny Toolkit's established
	 * manual-verification metadata when a site switches plugins. This is a
	 * read-through compatibility boundary: Vital Addons never rewrites or removes
	 * another plugin's metadata, and an explicit Vital Addons decision always wins.
	 *
	 * @param int $user_id User ID.
	 * @return string "0" for blocked or "1" for allowed.
	 */
	private function verification_state( $user_id ) {
		$current = (string) get_user_meta( (int) $user_id, self::meta_key(), true );
		if ( in_array( $current, array( '0', '1' ), true ) ) {
			return $current;
		}

		$legacy = (string) get_user_meta( (int) $user_id, self::LEGACY_UNCANNY_META_KEY, true );
		return '0' === $legacy ? '0' : '1';
	}

	/**
	 * @param int $user_id User ID.
	 * @return void
	 */
	private function send_verified_email( $user_id ) {
		$user = get_user_by( 'id', (int) $user_id );
		if ( ! $user || empty( $user->user_email ) ) {
			return;
		}

		$site_name    = wp_specialchars_decode( get_option( 'blogname', '' ), ENT_QUOTES );
		$subject      = str_ireplace( '%Site Name%', $site_name, $this->message( 'verification_email_subject', '%Site Name% - Account Verified' ) );
		$replacements = array(
			'%Display Name%' => esc_html( $user->display_name ),
			'%First Name%'   => esc_html( $user->first_name ),
			'%Last Name%'    => esc_html( $user->last_name ),
			'%Home Url%'     => esc_url( home_url( '/' ) ),
		);
		$body         = str_ireplace( array_keys( $replacements ), array_values( $replacements ), $this->message( 'verification_email_body', '<p>Your account has been approved.</p>' ) );

		wp_mail(
			$user->user_email,
			wp_specialchars_decode( $subject ),
			wp_kses_post( $body ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}

	/**
	 * @param string $key Setting key.
	 * @param string $fallback Fallback text.
	 * @return string
	 */
	private function message( $key, $fallback ) {
		return isset( $this->settings[ $key ] ) && is_scalar( $this->settings[ $key ] ) && '' !== trim( (string) $this->settings[ $key ] ) ? (string) $this->settings[ $key ] : $fallback;
	}

	/**
	 * @param array  $settings Raw settings.
	 * @param string $key Setting key.
	 * @param string $fallback Fallback value.
	 * @return string
	 */
	private function clean_text_setting( array $settings, $key, $fallback ) {
		if ( ! isset( $settings[ $key ] ) || ! is_scalar( $settings[ $key ] ) ) {
			return $fallback;
		}
		$value = sanitize_text_field( (string) $settings[ $key ] );
		return '' !== trim( $value ) ? $value : $fallback;
	}
}
