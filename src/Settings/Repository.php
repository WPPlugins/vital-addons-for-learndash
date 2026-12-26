<?php
/**
 * Versioned, allowlisted settings repository.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Settings;

use LMSCrafter\FeaturePack\Auth\PasswordResetMailer;
use LMSCrafter\FeaturePack\Modules\Registry;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Repository {
	public const OPTION_NAME                 = 'lmscfp_settings';
	public const REWRITE_FLUSH_OPTION        = 'lmscfp_flush_rewrite_rules';
	public const EMAIL_SANDBOX_EXPIRY_OPTION = 'lmscfp_email_sandbox_expires_at';
	public const DELETE_DATA_OPTION          = 'lmscfp_delete_data_on_uninstall';
	public const SCHEMA_VERSION              = 1;

	/** @var Registry */
	private $registry;
	/** @var SchemaValidator */
	private $validator;
	/** @var Migrator */
	private $migrator;
	/** @var array|null */
	private $cache;
	/** @var bool */
	private $last_save_tightened_sample_access = false;
	/** @var bool */
	private $last_save_activated_not_enrolled_redirect = false;
	/** @var bool */
	private $last_save_activated_resume_learning = false;

	public function __construct( Registry $registry, SchemaValidator $validator, ?Migrator $migrator = null ) {
		$this->registry  = $registry;
		$this->validator = $validator;
		$this->migrator  = null === $migrator ? new Migrator() : $migrator;
	}

	/**
	 * Generate the complete default record.
	 *
	 * @return array
	 */
	public function defaults() {
		$data = array(
			'schema_version' => self::SCHEMA_VERSION,
			'revision'       => 1,
			'modules'        => array(),
		);

		foreach ( $this->registry->all() as $definition ) {
			$settings = array();

			foreach ( $definition->settings_schema() as $key => $field ) {
				$settings[ $key ] = $field['default'];
			}

			$data['modules'][ $definition->id() ] = array(
				'enabled'  => false,
				'settings' => $settings,
			);
		}

		return $data;
	}

	/**
	 * Read and normalize settings once per request.
	 *
	 * @return array
	 */
	public function all() {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$defaults = $this->defaults();
		$stored   = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $stored ) ) {
			$this->cache = $defaults;
			return $this->cache;
		}

		$stored_version       = $this->migrator->stored_version( $stored );
		$needs_migration      = $stored_version < self::SCHEMA_VERSION;
		$pre_migration_routes = isset( $stored['modules']['learndash-taxonomy-archives'] )
			? $this->taxonomy_routing_signature( $stored['modules']['learndash-taxonomy-archives'] )
			: 'native';

		if ( $needs_migration ) {
			$stored = $this->migrator->migrate( $stored, self::SCHEMA_VERSION );
		}

		$data             = $defaults;
		$data['revision'] = isset( $stored['revision'] ) ? max( 1, (int) $stored['revision'] ) : 1;
		if ( $stored_version > self::SCHEMA_VERSION ) {
			$data['schema_version'] = $stored_version;
		}

		foreach ( $this->registry->all() as $definition ) {
			$id       = $definition->id();
			$raw      = isset( $stored['modules'][ $id ] ) && is_array( $stored['modules'][ $id ] ) ? $stored['modules'][ $id ] : array();
			$settings = isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : array();

			$data['modules'][ $id ] = array(
				'enabled'  => $definition->is_implemented() && $this->canonical_boolean( isset( $raw['enabled'] ) ? $raw['enabled'] : false ),
				'settings' => $this->validator->sanitize( $definition->settings_schema(), $settings ),
			);
		}

		if ( $needs_migration ) {
			// Persist only the normalized, registry-allowlisted record. This write
			// happens once; subsequent reads already carry the current version.
			update_option( self::OPTION_NAME, $data, false );
			if ( $pre_migration_routes !== $this->taxonomy_routing_signature( $data['modules']['learndash-taxonomy-archives'] ) ) {
				update_option( self::REWRITE_FLUSH_OPTION, 1, false );
			}
		}

		$this->cache = $data;
		return $this->cache;
	}

	/**
	 * Whether an approved module is enabled.
	 *
	 * @param string $module_id Stable module ID.
	 * @return bool
	 */
	public function is_enabled( $module_id ) {
		$data = $this->all();

		return isset( $data['modules'][ $module_id ] )
			&& $this->canonical_boolean( $data['modules'][ $module_id ]['enabled'] );
	}

	/**
	 * Get clean settings for one approved module.
	 *
	 * @param string $module_id Stable module ID.
	 * @return array
	 */
	public function module_settings( $module_id ) {
		$data = $this->all();

		return isset( $data['modules'][ $module_id ]['settings'] ) ? $data['modules'][ $module_id ]['settings'] : array();
	}

	/**
	 * Whether the administrator explicitly chose destructive uninstall cleanup.
	 *
	 * Missing and malformed values always fail closed to data preservation.
	 *
	 * @return bool
	 */
	public function delete_data_on_uninstall() {
		return $this->canonical_boolean( get_option( self::DELETE_DATA_OPTION, false ) );
	}

	/**
	 * Save the separate uninstall preference without adding it to module state.
	 *
	 * The false/default state is represented by no option. The opt-in row is
	 * explicitly non-autoloaded because it is needed only on the admin screen
	 * and during uninstall.
	 *
	 * @param mixed $enabled Submitted checkbox value.
	 * @return void
	 */
	public function save_delete_data_on_uninstall( $enabled ) {
		if ( ! $this->canonical_boolean( $enabled ) ) {
			delete_option( self::DELETE_DATA_OPTION );
			return;
		}

		if ( false === get_option( self::DELETE_DATA_OPTION, false ) ) {
			add_option( self::DELETE_DATA_OPTION, 1, '', false );
			return;
		}

		update_option( self::DELETE_DATA_OPTION, 1, false );
	}

	/**
	 * Save a complete allowlisted snapshot using optimistic revision locking.
	 *
	 * @param array $submitted Submitted module data.
	 * @param int   $expected_revision Revision from the rendered form.
	 * @param bool|null $delete_data Uninstall preference from the same form, if present.
	 * @return array|WP_Error
	 */
	public function save( array $submitted, $expected_revision, $delete_data = null ) {
		$this->last_save_tightened_sample_access         = false;
		$this->last_save_activated_not_enrolled_redirect = false;
		$this->last_save_activated_resume_learning       = false;

		$key = WriteLock::acquire( self::OPTION_NAME );
		if ( '' === $key ) {
			return WriteLock::error();
		}

		try {
			$this->cache = null;
			$result = $this->save_locked( $submitted, $expected_revision );
			if ( ! is_wp_error( $result ) && null !== $delete_data ) {
				$this->save_delete_data_on_uninstall( $delete_data );
			}
			return $result;
		} finally {
			WriteLock::release( $key );
		}
	}

	/**
	 * @param array $submitted Submitted settings.
	 * @param int   $expected_revision Revision shown on the form.
	 * @return array|WP_Error
	 */
	private function save_locked( array $submitted, $expected_revision ) {
		$current = $this->all();

		if ( (int) $current['schema_version'] > self::SCHEMA_VERSION ) {
			return new WP_Error(
				'lmscfp_future_schema',
				__( 'These settings were created by a newer Vital Addons version and cannot be safely changed by this version.', 'vital-addons-for-learndash' )
			);
		}

		if ( (int) $expected_revision !== (int) $current['revision'] ) {
			return new WP_Error(
				'lmscfp_stale_revision',
				__( 'These settings changed in another tab. Reload the page and try again.', 'vital-addons-for-learndash' )
			);
		}

		$next             = $this->defaults();
		$next['revision'] = (int) $current['revision'] + 1;

		foreach ( $this->registry->all() as $definition ) {
			$id       = $definition->id();
			$raw      = isset( $submitted[ $id ] ) && is_array( $submitted[ $id ] ) ? $submitted[ $id ] : array();
			$settings = isset( $raw['settings'] ) && is_array( $raw['settings'] ) ? $raw['settings'] : array();

			// Existing secrets are never echoed into the settings form. A blank
			// password field therefore means “keep”, while the explicit companion
			// checkbox is the only way to remove a stored credential.
			foreach ( $definition->settings_schema() as $key => $field ) {
				if ( 'secret' !== ( isset( $field['type'] ) ? $field['type'] : '' ) ) {
					continue;
				}

				$clear_key = $key . '__clear';
				if ( ! empty( $settings[ $clear_key ] ) ) {
					$settings[ $key ] = '';
				} elseif ( ! isset( $settings[ $key ] ) || '' === trim( (string) $settings[ $key ] ) ) {
					$settings[ $key ] = isset( $current['modules'][ $id ]['settings'][ $key ] )
						? $current['modules'][ $id ]['settings'][ $key ]
						: '';
				}
			}

			$next['modules'][ $id ] = array(
				'enabled'  => $definition->is_implemented() && $this->canonical_boolean( isset( $raw['enabled'] ) ? $raw['enabled'] : false ),
				'settings' => $this->validator->sanitize( $definition->settings_schema(), $settings ),
			);
		}

		// Legacy templates with no link fall back to core at send time. An
		// unrelated change must remain possible without editing a dormant form.
		$login  = $next['modules']['front-end-login'];
		$before = $current['modules']['front-end-login'];
		$body   = $login['settings']['reset_email_body'];
		if (
			( $body !== $before['settings']['reset_email_body'] || ( $login['enabled'] && ! $before['enabled'] ) )
			&& ! PasswordResetMailer::has_usable_reset_link( $body )
		) {
			return new WP_Error( 'lmscfp_reset_link_missing', __( 'Include %Reset Link% in the password reset email body.', 'vital-addons-for-learndash' ) );
		}

		// "Restart the timer" is a one-shot request, never a stored preference.
		$sandbox_restart = ! empty( $next['modules']['email-sandbox-mode']['settings']['restart_timer'] );
		if ( isset( $next['modules']['email-sandbox-mode']['settings']['restart_timer'] ) ) {
			$next['modules']['email-sandbox-mode']['settings']['restart_timer'] = false;
		}

		if ( ! WriteLock::persist( self::OPTION_NAME, $next ) ) {
			$this->cache = null;
			return WriteLock::error();
		}

		WriteLock::refresh( self::EMAIL_SANDBOX_EXPIRY_OPTION );
		$current_sandbox  = $current['modules']['email-sandbox-mode'];
		$next_sandbox     = $next['modules']['email-sandbox-mode'];
		$current_duration = isset( $current_sandbox['settings']['auto_expire_minutes'] ) ? (int) $current_sandbox['settings']['auto_expire_minutes'] : 60;
		$next_duration    = isset( $next_sandbox['settings']['auto_expire_minutes'] ) ? (int) $next_sandbox['settings']['auto_expire_minutes'] : 60;
		$existing_expiry  = get_option( self::EMAIL_SANDBOX_EXPIRY_OPTION, false );
		// The page saves every module at once, so an expired timer must not be
		// re-armed by an unrelated edit: that would silently pause all site email
		// again. It restarts only when the sandbox is newly enabled, its duration
		// changes, or the administrator explicitly asks. Missing is expired.
		$timer_needs_reset = $sandbox_restart
			|| ( $next_duration <= 0 && 0 !== (int) $existing_expiry );

		if ( ! empty( $next_sandbox['enabled'] ) && ( empty( $current_sandbox['enabled'] ) || $current_duration !== $next_duration || $timer_needs_reset ) ) {
			update_option(
				self::EMAIL_SANDBOX_EXPIRY_OPTION,
				$next_duration > 0 ? time() + ( $next_duration * MINUTE_IN_SECONDS ) : 0,
				false
			);
		} elseif ( empty( $next_sandbox['enabled'] ) ) {
			delete_option( self::EMAIL_SANDBOX_EXPIRY_OPTION );
		}

		if (
			$this->taxonomy_routing_signature( $current['modules']['learndash-taxonomy-archives'] )
			!== $this->taxonomy_routing_signature( $next['modules']['learndash-taxonomy-archives'] )
		) {
			update_option( self::REWRITE_FLUSH_OPTION, 1, false );
		}

		$this->cache = $next;

		$current_requires_sample_login = $this->sample_access_requires_login( $current );
		$next_requires_sample_login    = $this->sample_access_requires_login( $next );
		if ( $current_requires_sample_login !== $next_requires_sample_login ) {
			$this->last_save_tightened_sample_access = ! $current_requires_sample_login && $next_requires_sample_login;

			do_action(
				'lmscfp_sample_access_policy_changed',
				array(
					'module_id'               => 'sample-lesson-controls',
					'previous_requires_login' => $current_requires_sample_login,
					'requires_login'          => $next_requires_sample_login,
					'previous_revision'       => (int) $current['revision'],
					'revision'                => (int) $next['revision'],
				)
			);
		}

		$current_not_enrolled_redirect = $this->module_is_enabled( $current, 'redirect-non-enrolled-visitors' );
		$next_not_enrolled_redirect    = $this->module_is_enabled( $next, 'redirect-non-enrolled-visitors' );
		if ( $current_not_enrolled_redirect !== $next_not_enrolled_redirect ) {
			$this->last_save_activated_not_enrolled_redirect = ! $current_not_enrolled_redirect && $next_not_enrolled_redirect;

			do_action(
				'lmscfp_not_enrolled_redirect_policy_changed',
				array(
					'module_id'         => 'redirect-non-enrolled-visitors',
					'previous_enabled'  => $current_not_enrolled_redirect,
					'enabled'           => $next_not_enrolled_redirect,
					'previous_revision' => (int) $current['revision'],
					'revision'          => (int) $next['revision'],
				)
			);
		}

		$current_resume_learning = $this->module_is_enabled( $current, 'resume-learning-button' );
		$next_resume_learning    = $this->module_is_enabled( $next, 'resume-learning-button' );
		if ( $current_resume_learning !== $next_resume_learning ) {
			$this->last_save_activated_resume_learning = ! $current_resume_learning && $next_resume_learning;

			do_action(
				'lmscfp_resume_learning_policy_changed',
				array(
					'module_id'         => 'resume-learning-button',
					'previous_enabled'  => $current_resume_learning,
					'enabled'           => $next_resume_learning,
					'previous_revision' => (int) $current['revision'],
					'revision'          => (int) $next['revision'],
				)
			);
		}

		return $next;
	}

	/**
	 * Whether the latest successful save made sample login protection effective.
	 *
	 * This request-local signal lets the save endpoint show an honest cache
	 * warning without persisting another option or implying a CDN was purged.
	 *
	 * @return bool
	 */
	public function last_save_tightened_sample_access() {
		return $this->last_save_tightened_sample_access;
	}

	/**
	 * Whether the latest successful save activated per-course access redirects.
	 *
	 * @return bool
	 */
	public function last_save_activated_not_enrolled_redirect() {
		return $this->last_save_activated_not_enrolled_redirect;
	}

	/**
	 * Whether the latest successful save activated personalized Resume Learning output.
	 *
	 * @return bool
	 */
	public function last_save_activated_resume_learning() {
		return $this->last_save_activated_resume_learning;
	}

	/**
	 * Accept only canonical stored booleans and WordPress checkbox values.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	private function canonical_boolean( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * Whether the normalized snapshot actively requires login for sample content.
	 *
	 * @param mixed $snapshot Complete settings snapshot.
	 * @return bool
	 */
	private function sample_access_requires_login( $snapshot ) {
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['modules']['sample-lesson-controls'] ) ) {
			return false;
		}

		$module   = $snapshot['modules']['sample-lesson-controls'];
		$settings = isset( $module['settings'] ) && is_array( $module['settings'] ) ? $module['settings'] : array();

		return $this->canonical_boolean( isset( $module['enabled'] ) ? $module['enabled'] : false )
			&& $this->canonical_boolean( isset( $settings['require_login'] ) ? $settings['require_login'] : false );
	}

	/**
	 * Read one normalized module's effective enabled state.
	 *
	 * @param mixed  $snapshot Complete settings snapshot.
	 * @param string $module_id Stable module ID.
	 * @return bool
	 */
	private function module_is_enabled( $snapshot, $module_id ) {
		return is_array( $snapshot )
			&& isset( $snapshot['modules'][ $module_id ] )
			&& is_array( $snapshot['modules'][ $module_id ] )
			&& $this->canonical_boolean(
				isset( $snapshot['modules'][ $module_id ]['enabled'] )
					? $snapshot['modules'][ $module_id ]['enabled']
					: false
			);
	}

	/**
	 * Build the routing-only signature that decides whether rewrites changed.
	 *
	 * @param mixed $module Module settings record.
	 * @return string
	 */
	private function taxonomy_routing_signature( $module ) {
		if ( ! is_array( $module ) || ! $this->canonical_boolean( isset( $module['enabled'] ) ? $module['enabled'] : false ) ) {
			return 'native';
		}

		$settings = isset( $module['settings'] ) && is_array( $module['settings'] ) ? $module['settings'] : array();
		$fields   = array(
			'course_category_mode',
			'course_tag_mode',
			'lesson_category_mode',
			'lesson_tag_mode',
			'topic_category_mode',
			'topic_tag_mode',
			'quiz_category_mode',
			'quiz_tag_mode',
		);
		$modes    = array();

		foreach ( $fields as $field ) {
			$value   = isset( $settings[ $field ] ) && is_scalar( $settings[ $field ] ) ? sanitize_key( (string) $settings[ $field ] ) : 'native';
			$modes[] = in_array( $value, array( 'native', 'enabled', 'disabled' ), true ) ? $value : 'native';
		}

		return 1 === count( array_unique( $modes ) ) && 'native' === reset( $modes )
			? 'native'
			: implode( '|', $modes );
	}
}
