<?php
/**
 * Deliberate, visible interception of WordPress email delivery.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Settings\Repository;

defined( 'ABSPATH' ) || exit;

final class EmailSandbox implements ModuleInterface {
	const STATE_ACTIVE   = 'active';
	const STATE_EXPIRED  = 'expired';
	const STATE_BYPASSED = 'bypassed';

	/** @var array<string,mixed> */
	private $settings;

	/** @var string */
	private $recovery_marker;

	/** @var string */
	private $recovery_email_fingerprint = '';

	/** @var bool|null */
	private $wp_2fa_detected_override;

	/** @var bool */
	private $registered = false;

	/**
	 * @param array     $settings Module settings.
	 * @param bool|null $wp_2fa_detected_override Deterministic test override; null uses runtime detection.
	 */
	public function __construct( array $settings, $wp_2fa_detected_override = null ) {
		$this->settings                 = array(
			'auto_expire_minutes'       => $this->duration_setting( $settings ),
			'allow_recovery_mode_email' => $this->boolean_setting( $settings, 'allow_recovery_mode_email', true, false ),
		);
		$this->recovery_marker          = wp_generate_password( 32, false, false );
		$this->wp_2fa_detected_override = null === $wp_2fa_detected_override ? null : (bool) $wp_2fa_detected_override;
	}

	/** @return array<string,array<string,mixed>> */
	public static function settings_schema() {
		return array(
			'auto_expire_minutes'       => array(
				'type'        => 'select',
				'label'       => __( 'Automatically restore email delivery after', 'vital-addons-for-learndash' ),
				'description' => __( 'The timer starts when this module is enabled, when this duration changes, or when you choose to restart it below. Delivery resumes automatically when it expires.', 'vital-addons-for-learndash' ),
				'default'     => '60',
				'options'     => array(
					'15'   => __( '15 minutes', 'vital-addons-for-learndash' ),
					'60'   => __( '1 hour', 'vital-addons-for-learndash' ),
					'240'  => __( '4 hours', 'vital-addons-for-learndash' ),
					'1440' => __( '24 hours', 'vital-addons-for-learndash' ),
					'0'    => __( 'Only when manually disabled', 'vital-addons-for-learndash' ),
				),
			),
			'restart_timer'             => array(
				'type'        => 'boolean',
				'label'       => __( 'Restart the timer when I save', 'vital-addons-for-learndash' ),
				'description' => __( 'Starts a fresh timer with the selected duration on the next save, then turns itself off. Saving other modules never restarts an expired timer.', 'vital-addons-for-learndash' ),
				'default'     => false,
			),
			'allow_recovery_mode_email' => array(
				'type'        => 'boolean',
				'label'       => __( 'Allow WordPress fatal-error recovery emails', 'vital-addons-for-learndash' ),
				'description' => __( 'Recommended. Only WordPress core recovery-mode messages bypass the sandbox; password resets, store notices, and learner email remain paused.', 'vital-addons-for-learndash' ),
				'default'     => true,
			),
		);
	}

	/** @return void */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		$this->ensure_expiry_schedule();
		$intercepting = self::STATE_ACTIVE === $this->interception_state();

		if ( $intercepting ) {
			// Current WordPress provides a supported short-circuit before PHPMailer.
			add_filter( 'pre_wp_mail', array( $this, 'intercept_mail' ), PHP_INT_MAX, 2 );

			// Preserve Uncanny's useful routing coverage for these integrations.
			add_filter( 'bp_email_use_wp_mail', '__return_true' );
			add_filter( 'pre_option_dbem_rsvp_mail_send_method', array( $this, 'force_events_manager_wp_mail' ) );
			add_action( 'load-event_page_events-manager-options', array( $this, 'restore_events_manager_setting' ) );

			if ( ! empty( $this->settings['allow_recovery_mode_email'] ) ) {
				add_filter( 'recovery_mode_email', array( $this, 'mark_recovery_email' ), PHP_INT_MAX, 2 );
				add_filter( 'wp_mail', array( $this, 'prepare_mail_attributes' ), PHP_INT_MAX );
			}
		}

		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_warning' ), 999 );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_warning_style' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_warning_style' ) );
		add_filter( 'site_status_tests', array( $this, 'add_site_health_test' ) );
	}

	/**
	 * Return true so callers receive the same successful result as Uncanny's mail
	 * mock while no transport is invoked. Message bodies and recipients are never
	 * stored or logged.
	 *
	 * @param mixed $short_circuit Existing short-circuit result.
	 * @param mixed $attributes WordPress mail attributes.
	 * @return mixed
	 */
	public function intercept_mail( $short_circuit, $attributes ) {
		$expected_fingerprint             = $this->recovery_email_fingerprint;
		$this->recovery_email_fingerprint = '';

		if ( ! $this->is_active() || $this->emergency_bypass_enabled() ) {
			return $short_circuit;
		}
		if ( null !== $short_circuit ) {
			return $short_circuit;
		}

		$fingerprint = $this->mail_fingerprint( $attributes );
		if ( '' !== $expected_fingerprint && '' !== $fingerprint && hash_equals( $expected_fingerprint, $fingerprint ) ) {
			return $short_circuit;
		}

		$attributes  = is_array( $attributes ) ? $attributes : array();
		$recipients  = isset( $attributes['to'] ) ? $attributes['to'] : array();
		$attachments = isset( $attributes['attachments'] ) ? $attributes['attachments'] : array();

		do_action(
			'lmscfp_email_sandbox_intercepted',
			array(
				'recipient_count' => $this->count_nonempty_scalars( $recipients ),
				'has_attachments' => $this->count_nonempty_scalars( $attachments ) > 0,
			)
		);

		return true;
	}

	/**
	 * Add a request-local, unguessable marker to WordPress's own recovery email.
	 *
	 * @param array  $email Core recovery email attributes.
	 * @param string $recovery_url Recovery URL.
	 * @return array
	 */
	public function mark_recovery_email( $email, $recovery_url = '' ) {
		unset( $recovery_url );
		if ( ! is_array( $email ) ) {
			return $email;
		}

		$headers = isset( $email['headers'] ) ? $this->normalize_headers( $email['headers'] ) : array();
		if ( null === $headers ) {
			return $email;
		}

		$headers[]        = 'X-LMSCrafter-Vital Addons-Recovery: ' . $this->recovery_marker;
		$email['headers'] = array_values( array_filter( $headers ) );
		return $email;
	}

	/**
	 * Consume and remove the private recovery marker before PHPMailer sees it.
	 *
	 * @param array $attributes wp_mail attributes.
	 * @return array
	 */
	public function prepare_mail_attributes( $attributes ) {
		if ( ! is_array( $attributes ) ) {
			return $attributes;
		}

		$headers = isset( $attributes['headers'] ) ? $this->normalize_headers( $attributes['headers'] ) : array();
		if ( null === $headers ) {
			return $attributes;
		}

		$kept    = array();
		$prefix  = 'X-LMSCrafter-Vital Addons-Recovery:';
		$matched = false;
		foreach ( $headers as $header ) {
			if ( ! is_scalar( $header ) ) {
				continue;
			}

			$header = trim( (string) $header );
			if ( 0 === stripos( $header, $prefix ) ) {
				$value = trim( substr( $header, strlen( $prefix ) ) );
				if ( hash_equals( $this->recovery_marker, $value ) ) {
					$matched = true;
					continue;
				}
			}
			if ( '' !== $header ) {
				$kept[] = $header;
			}
		}
		$attributes['headers'] = $kept;
		if ( $matched ) {
			$this->recovery_email_fingerprint = $this->mail_fingerprint( $attributes );
		}
		return $attributes;
	}

	/** @param mixed $value Existing option result. @return string */
	public function force_events_manager_wp_mail( $value ) {
		unset( $value );
		return 'wp_mail';
	}

	/** @return void */
	public function restore_events_manager_setting() {
		remove_filter( 'pre_option_dbem_rsvp_mail_send_method', array( $this, 'force_events_manager_wp_mail' ) );
	}

	/**
	 * @param \WP_Admin_Bar $admin_bar WordPress toolbar.
	 * @return void
	 */
	public function add_admin_bar_warning( $admin_bar ) {
		if ( ! current_user_can( 'manage_options' ) || ! is_object( $admin_bar ) || ! method_exists( $admin_bar, 'add_node' ) ) {
			return;
		}

		$state = $this->interception_state();
		if ( self::STATE_ACTIVE === $state ) {
			$label = __( 'Email Sandbox Active', 'vital-addons-for-learndash' );
			$title = __( 'WordPress email delivery is currently paused by Vital Addons.', 'vital-addons-for-learndash' );
		} elseif ( self::STATE_BYPASSED === $state ) {
			$label = __( 'Email Sandbox Bypassed', 'vital-addons-for-learndash' );
			$title = __( 'The emergency code-level bypass is active, so WordPress email delivery is running.', 'vital-addons-for-learndash' );
		} else {
			$label = __( 'Email Sandbox Expired', 'vital-addons-for-learndash' );
			$title = __( 'The safety timer ended and WordPress email delivery has resumed.', 'vital-addons-for-learndash' );
		}

		$admin_bar->add_node(
			array(
				'id'     => 'lmscfp-email-sandbox',
				'parent' => 'top-secondary',
				'title'  => '<span class="ab-icon dashicons dashicons-warning" aria-hidden="true"></span><span class="ab-label">' . esc_html( $label ) . '</span>',
				'href'   => admin_url( 'admin.php?page=vital-addons-for-learndash#lmscfp-module-email-sandbox-mode' ),
				'meta'   => array(
					'class' => 'lmscfp-email-sandbox-toolbar lmscfp-email-sandbox-toolbar--' . $state,
					'title' => $title,
				),
			)
		);
	}

	/** @return void */
	public function enqueue_warning_style() {
		if ( ! current_user_can( 'manage_options' ) || ( ! is_admin() && ! is_admin_bar_showing() ) ) {
			return;
		}

		$asset_path = dirname( __DIR__, 3 ) . '/assets/email-sandbox-warning.css';
		$modified   = is_readable( $asset_path ) ? filemtime( $asset_path ) : false;
		$version    = false === $modified ? LMSCFP_VERSION : LMSCFP_VERSION . '.' . (string) $modified;
		wp_enqueue_style(
			'lmscfp-email-sandbox-warning',
			LMSCFP_URL . 'assets/email-sandbox-warning.css',
			array(),
			$version
		);
	}

	/** @return void */
	public function render_admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state           = $this->interception_state();
		$active          = self::STATE_ACTIVE === $state;
		$wp_2fa_conflict = $active && $this->wp_2fa_detected();
		$notice_class    = $active ? 'notice-error' : 'notice-warning';
		$notice_role     = $active ? 'alert' : 'status';

		if ( $active ) {
			$heading     = __( 'Vital Addons Email Sandbox is active', 'vital-addons-for-learndash' );
			$state_label = __( 'Delivery paused', 'vital-addons-for-learndash' );
			$message     = __( 'Messages sent through wp_mail() are intercepted and reported as successful. Password resets, store notices, learner emails, and other WordPress mail will not leave this site.', 'vital-addons-for-learndash' );
		} elseif ( self::STATE_BYPASSED === $state ) {
			$heading     = __( 'Email Sandbox emergency bypass is active', 'vital-addons-for-learndash' );
			$state_label = __( 'Delivery running', 'vital-addons-for-learndash' );
			$message     = __( 'LMSCFP_EMAIL_SANDBOX_BYPASS is enabled, so Vital Addons is not intercepting WordPress mail. Remove the code-level bypass only when it is safe to pause delivery again.', 'vital-addons-for-learndash' );
		} else {
			$heading     = __( 'Email Sandbox timer has expired', 'vital-addons-for-learndash' );
			$state_label = __( 'Delivery restored', 'vital-addons-for-learndash' );
			$message     = __( 'The safety window ended and normal WordPress email delivery has resumed. Save a new timer to restart the sandbox, or disable the module to remove this reminder.', 'vital-addons-for-learndash' );
		}
		?>
		<div class="notice <?php echo esc_attr( $notice_class ); ?> lmscfp-email-sandbox-notice lmscfp-email-sandbox-notice--<?php echo esc_attr( $state ); ?>" role="<?php echo esc_attr( $notice_role ); ?>">
			<div class="lmscfp-email-sandbox-notice__icon" aria-hidden="true">
				<span class="dashicons dashicons-email-alt"></span>
			</div>
			<div class="lmscfp-email-sandbox-notice__content">
				<div class="lmscfp-email-sandbox-notice__heading-row">
					<p class="lmscfp-email-sandbox-notice__title"><strong><?php echo esc_html( $heading ); ?></strong></p>
					<span class="lmscfp-email-sandbox-notice__state"><?php echo esc_html( $state_label ); ?></span>
				</div>
				<p class="lmscfp-email-sandbox-notice__message"><?php echo esc_html( $message ); ?></p>
				<?php if ( $active && ! empty( $this->settings['allow_recovery_mode_email'] ) ) : ?>
					<p class="lmscfp-email-sandbox-notice__detail"><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e( 'WordPress fatal-error recovery emails remain deliverable.', 'vital-addons-for-learndash' ); ?></p>
				<?php endif; ?>
				<?php if ( $wp_2fa_conflict ) : ?>
					<div class="lmscfp-email-sandbox-notice__risk">
						<strong><?php esc_html_e( 'WP 2FA email-code lockout risk', 'vital-addons-for-learndash' ); ?></strong>
						<span><?php esc_html_e( 'Email Sandbox also intercepts WP 2FA email codes while reporting successful delivery. Disable Email Sandbox before any learner uses email-based two-factor authentication.', 'vital-addons-for-learndash' ); ?></span>
					</div>
				<?php endif; ?>
				<p class="lmscfp-email-sandbox-notice__actions"><a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=vital-addons-for-learndash#lmscfp-module-email-sandbox-mode' ) ); ?>"><?php esc_html_e( 'Review Email Sandbox', 'vital-addons-for-learndash' ); ?></a></p>
			</div>
		</div>
		<?php
	}

	/** @param mixed $tests Site Health tests. @return mixed */
	public function add_site_health_test( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct']['lmscfp_email_sandbox'] = array(
			'label' => __( 'Vital Addons email delivery status', 'vital-addons-for-learndash' ),
			'test'  => array( $this, 'site_health_result' ),
		);
		return $tests;
	}

	/** @return array<string,mixed> */
	public function site_health_result() {
		$state           = $this->interception_state();
		$active          = self::STATE_ACTIVE === $state;
		$wp_2fa_conflict = $active && $this->wp_2fa_detected();
		if ( $wp_2fa_conflict ) {
			$label       = __( 'Email Sandbox can block WP 2FA email codes', 'vital-addons-for-learndash' );
			$status      = 'critical';
			$description = __( 'WP 2FA is detected while Email Sandbox is intercepting wp_mail() messages. Email-code users can be told a code was sent even though it was blocked. Disable Email Sandbox before using email-based two-factor authentication.', 'vital-addons-for-learndash' );
		} elseif ( $active ) {
			$label       = __( 'WordPress email delivery is paused', 'vital-addons-for-learndash' );
			$status      = 'recommended';
			$description = __( 'Email Sandbox is intentionally intercepting wp_mail() messages. Disable it before using this site for production email.', 'vital-addons-for-learndash' );
		} elseif ( self::STATE_BYPASSED === $state ) {
			$label       = __( 'Email Sandbox emergency bypass is active', 'vital-addons-for-learndash' );
			$status      = 'good';
			$description = __( 'The LMSCFP_EMAIL_SANDBOX_BYPASS constant is restoring normal WordPress mail delivery. Vital Addons is not intercepting messages.', 'vital-addons-for-learndash' );
		} else {
			$label       = __( 'WordPress email delivery has resumed', 'vital-addons-for-learndash' );
			$status      = 'good';
			$description = __( 'Email Sandbox is enabled, but its safety timer ended. Mail is not being intercepted.', 'vital-addons-for-learndash' );
		}
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Vital Addons', 'vital-addons-for-learndash' ),
				'color' => $active ? 'red' : 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=vital-addons-for-learndash#lmscfp-module-email-sandbox-mode' ) ) . '">' . esc_html__( 'Review Email Sandbox', 'vital-addons-for-learndash' ) . '</a></p>',
			'test'        => 'lmscfp_email_sandbox',
		);
	}

	/** @return bool */
	public function is_active() {
		$duration   = $this->settings['auto_expire_minutes'];
		$expires_at = get_option( Repository::EMAIL_SANDBOX_EXPIRY_OPTION, false );

		if ( $duration <= 0 ) {
			return true;
		}

		$expires_at = $this->normalize_nonnegative_integer( $expires_at );
		return $expires_at > time();
	}

	/**
	 * Describe the effective delivery state without conflating timer expiry with
	 * the administrator's explicit code-level emergency bypass.
	 *
	 * @return string
	 */
	private function interception_state() {
		if ( $this->emergency_bypass_enabled() ) {
			return self::STATE_BYPASSED;
		}

		return $this->is_active() ? self::STATE_ACTIVE : self::STATE_EXPIRED;
	}

	/** @return void */
	private function ensure_expiry_schedule() {
		if ( false !== get_option( Repository::EMAIL_SANDBOX_EXPIRY_OPTION, false ) ) {
			return;
		}

		$duration = $this->settings['auto_expire_minutes'];
		update_option(
			Repository::EMAIL_SANDBOX_EXPIRY_OPTION,
			$duration > 0 ? time() + ( $duration * MINUTE_IN_SECONDS ) : 0,
			false
		);
	}

	/** @return bool */
	private function emergency_bypass_enabled() {
		return defined( 'LMSCFP_EMAIL_SANDBOX_BYPASS' ) && true === LMSCFP_EMAIL_SANDBOX_BYPASS;
	}

	/** @return bool */
	private function wp_2fa_detected() {
		if ( null !== $this->wp_2fa_detected_override ) {
			return $this->wp_2fa_detected_override;
		}
		$detected = defined( 'WP_2FA_VERSION' ) || class_exists( '\WP2FA\Authenticator\Login' );
		return $detected || (bool) apply_filters( 'lmscfp_email_sandbox_wp_2fa_detected', false );
	}

	/**
	 * @param array<string,mixed> $settings Raw settings.
	 * @return int
	 */
	private function duration_setting( array $settings ) {
		if ( ! array_key_exists( 'auto_expire_minutes', $settings ) ) {
			return 60;
		}

		$value = $settings['auto_expire_minutes'];
		if ( is_int( $value ) ) {
			$duration = $value >= 0 ? $value : -1;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^[0-9]+$/', trim( $value ) ) ) {
			$duration = absint( trim( $value ) );
		} else {
			return 60;
		}

		return in_array( $duration, array( 0, 15, 60, 240, 1440 ), true ) ? $duration : 60;
	}

	/**
	 * @param array<string,mixed> $settings Raw settings.
	 * @param string              $key Setting key.
	 * @param bool                $fallback Missing-value fallback.
	 * @param bool                $malformed_fallback Invalid-value fallback.
	 * @return bool
	 */
	private function boolean_setting( array $settings, $key, $fallback, $malformed_fallback ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return $fallback;
		}

		$value = $settings[ $key ];
		if ( true === $value || 1 === $value || '1' === $value ) {
			return true;
		}
		if ( false === $value || 0 === $value || '0' === $value ) {
			return false;
		}

		return $malformed_fallback;
	}

	/**
	 * @param mixed $value Header collection.
	 * @return array<int,mixed>|null
	 */
	private function normalize_headers( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $header ) {
				if ( ! is_scalar( $header ) ) {
					return null;
				}
			}

			return array_values( $value );
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		return preg_split( '/\r?\n/', (string) $value );
	}

	/**
	 * Build a private, non-reversible identity for the exact prepared recovery
	 * message. Headers are deliberately excluded so later mail-format filters can
	 * add ordinary headers without invalidating the core recovery bypass.
	 *
	 * @param mixed $attributes Mail attributes.
	 * @return string
	 */
	private function mail_fingerprint( $attributes ) {
		if ( ! is_array( $attributes ) ) {
			return '';
		}

		$identity = array();
		foreach ( array( 'to', 'subject', 'message', 'attachments' ) as $key ) {
			$value = isset( $attributes[ $key ] ) ? $attributes[ $key ] : '';
			if ( ! $this->fingerprint_value_is_safe( $value ) ) {
				return '';
			}
			$identity[ $key ] = $value;
		}

		$encoded = wp_json_encode( $identity );
		return is_string( $encoded ) ? hash_hmac( 'sha256', $encoded, $this->recovery_marker ) : '';
	}

	/**
	 * @param mixed $value Fingerprint value.
	 * @param int   $depth Current nesting depth.
	 * @return bool
	 */
	private function fingerprint_value_is_safe( $value, $depth = 0 ) {
		if ( is_scalar( $value ) || null === $value ) {
			return true;
		}
		if ( ! is_array( $value ) || $depth >= 4 || count( $value ) > 1000 ) {
			return false;
		}

		foreach ( $value as $nested_value ) {
			if ( ! $this->fingerprint_value_is_safe( $nested_value, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param mixed $value Scalar or list value.
	 * @return int
	 */
	private function count_nonempty_scalars( $value ) {
		$values = is_array( $value ) ? $value : array( $value );
		$count  = 0;
		foreach ( $values as $item ) {
			if ( is_scalar( $item ) && '' !== trim( (string) $item ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * @param mixed $value Candidate nonnegative integer.
	 * @return int
	 */
	private function normalize_nonnegative_integer( $value ) {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : 0;
		}
		if ( ! is_string( $value ) ) {
			return 0;
		}

		$value = trim( $value );
		if ( '' === $value || 1 !== preg_match( '/^[0-9]+$/', $value ) ) {
			return 0;
		}

		return absint( $value );
	}
}
