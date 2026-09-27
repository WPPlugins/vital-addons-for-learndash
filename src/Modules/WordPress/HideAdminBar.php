<?php
/**
 * Role-based front-end WordPress toolbar visibility.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\WordPress;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class HideAdminBar implements ModuleInterface {
	/** @var array<string,mixed> */
	private $settings;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->settings = array();
		foreach ( $settings as $key => $value ) {
			if ( ! is_string( $key ) || 0 !== strpos( $key, 'hide_role_' ) ) {
				continue;
			}
			$this->settings[ sanitize_key( $key ) ] = in_array( $value, array( true, 1, '1' ), true );
		}
	}

	/**
	 * Build one checkbox for every installed non-administrator role, matching the
	 * established Uncanny Toolkit control while supporting custom roles.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function settings_schema() {
		$roles  = self::available_roles();
		$fields = array();

		foreach ( $roles as $role_slug => $role ) {
			if ( ! is_array( $role ) ) {
				continue;
			}
			$capabilities = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? $role['capabilities'] : array();
			if ( isset( $capabilities['manage_options'] ) && in_array( $capabilities['manage_options'], array( true, 1, '1' ), true ) ) {
				continue;
			}

			$label = isset( $role['name'] ) && is_scalar( $role['name'] ) ? sanitize_text_field( (string) $role['name'] ) : '';
			$label = '' !== $label ? $label : (string) $role_slug;
			if ( function_exists( 'translate_user_role' ) ) {
				$label = translate_user_role( $label );
			}

			$fields[ self::setting_key( $role_slug ) ] = array(
				'type'        => 'boolean',
				'label'       => $label,
				'description' => sprintf(
					/* translators: %s: WordPress role name. */
					__( 'Hide the front-end WordPress admin bar for users with the %s role.', 'vital-addons-for-learndash' ),
					$label
				),
				'default'     => false,
			);
		}

		return $fields;
	}

	/**
	 * Register the same front-end decision filter used by Uncanny Toolkit.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;

		add_filter( 'show_admin_bar', array( $this, 'filter_show_admin_bar' ), 11 );
	}

	/**
	 * @param bool $show Whether WordPress currently intends to show the toolbar.
	 * @return bool
	 */
	public function filter_show_admin_bar( $show ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$user = wp_get_current_user();
		if ( ! is_a( $user, 'WP_User' ) || user_can( $user, 'manage_options' ) || ( function_exists( 'is_super_admin' ) && is_super_admin( $user->ID ) ) ) {
			return (bool) $show;
		}

		foreach ( $this->user_roles( $user ) as $role_slug ) {
			if ( ! empty( $this->settings[ self::setting_key( $role_slug ) ] ) ) {
				return false;
			}
		}

		return (bool) $show;
	}

	/**
	 * Preserve Uncanny's multisite fallback for users with no role on the current
	 * subsite but a role on the main site.
	 *
	 * @param \WP_User $user Current user.
	 * @return string[]
	 */
	private function user_roles( $user ) {
		$roles = $this->normalize_roles( $user->roles );
		if ( ! empty( $roles ) || ! is_multisite() || ! class_exists( 'WP_User' ) ) {
			return $roles;
		}

		$main_site_id = function_exists( 'get_main_site_id' ) ? absint( get_main_site_id() ) : 1;
		if ( $main_site_id <= 0 ) {
			return array();
		}
		$main_user = new \WP_User( $user->ID, '', $main_site_id );
		return $this->normalize_roles( $main_user->roles );
	}

	/**
	 * @param mixed $roles Candidate role list.
	 * @return string[]
	 */
	private function normalize_roles( $roles ) {
		if ( ! is_array( $roles ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $roles as $role ) {
			if ( ! is_scalar( $role ) ) {
				continue;
			}
			$role = sanitize_key( (string) $role );
			if ( '' !== $role ) {
				$normalized[ $role ] = $role;
			}
		}
		return array_values( $normalized );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private static function available_roles() {
		if ( function_exists( 'wp_roles' ) ) {
			$roles = wp_roles();
			if ( is_object( $roles ) && is_array( $roles->roles ) ) {
				return $roles->roles;
			}
		}

		return array(
			'subscriber' => array(
				'name'         => __( 'Subscriber', 'vital-addons-for-learndash' ),
				'capabilities' => array(),
			),
		);
	}

	/**
	 * @param string $role_slug WordPress role slug.
	 * @return string
	 */
	private static function setting_key( $role_slug ) {
		return 'hide_role_' . sanitize_key( $role_slug );
	}
}
