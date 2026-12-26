<?php
/**
 * Versioned storage for the global learner-facing design system.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Settings;

use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class DesignRepository {
	public const OPTION_NAME    = 'lmscfp_design';
	public const SCHEMA_VERSION = 1;

	/** @var SchemaValidator */
	private $validator;

	/** @var array<string,mixed>|null */
	private $cache;

	public function __construct( SchemaValidator $validator ) {
		$this->validator = $validator;
	}

	/** @return array<string,mixed> */
	public function defaults() {
		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'revision'       => 1,
			'settings'       => FrontendAppearance::defaults(),
		);
	}

	/** @return array<string,mixed> */
	public function all() {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$stored = get_option( self::OPTION_NAME, false );
		if ( ! is_array( $stored ) ) {
			$this->cache = $this->legacy_record();
			return $this->cache;
		}

		$this->cache = $this->normalize_record( $stored );
		return $this->cache;
	}

	/** @return array<string,mixed> */
	public function settings() {
		$data = $this->all();
		return $data['settings'];
	}

	/**
	 * Persist the read-only legacy fallback during an administrator request so a
	 * later module save cannot discard the old per-module appearance choices.
	 *
	 * @return void
	 */
	public function maybe_migrate_legacy() {
		if ( ! current_user_can( 'manage_options' ) || false !== get_option( self::OPTION_NAME, false ) ) {
			return;
		}
		$record = $this->all();
		add_option( self::OPTION_NAME, $record, '', false );
	}

	/**
	 * @param array<string,mixed> $submitted Submitted global design settings.
	 * @param int                 $expected_revision Rendered revision.
	 * @return array<string,mixed>|WP_Error
	 */
	public function save( array $submitted, $expected_revision ) {
		$key = WriteLock::acquire( self::OPTION_NAME );
		if ( '' === $key ) {
			return WriteLock::error();
		}

		try {
			$this->cache = null;
			return $this->save_locked( $submitted, $expected_revision );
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
			return new WP_Error( 'lmscfp_future_design_schema', __( 'These design settings were created by a newer Vital Addons version and cannot be safely changed by this version.', 'vital-addons-for-learndash' ) );
		}
		if ( (int) $expected_revision !== (int) $current['revision'] ) {
			return new WP_Error( 'lmscfp_stale_design_revision', __( 'These design settings changed in another tab. Reload the page and try again.', 'vital-addons-for-learndash' ) );
		}

		$next = array(
			'schema_version' => self::SCHEMA_VERSION,
			'revision'       => (int) $current['revision'] + 1,
			'settings'       => $this->validator->sanitize( FrontendAppearance::settings_schema(), $submitted ),
		);
		if ( ! WriteLock::persist( self::OPTION_NAME, $next ) ) {
			$this->cache = null;
			return WriteLock::error();
		}
		$this->cache = $next;
		return $next;
	}

	/**
	 * Sanitize a single Customizer value with the canonical schema.
	 *
	 * @param string $key Field key.
	 * @param mixed  $value Candidate value.
	 * @return mixed
	 */
	public function sanitize_setting( $key, $value ) {
		if ( $this->has_newer_schema() ) {
			return null;
		}
		$schema = FrontendAppearance::settings_schema();
		if ( ! isset( $schema[ $key ] ) ) {
			return null;
		}
		$clean = $this->validator->sanitize( array( $key => $schema[ $key ] ), array( $key => $value ) );
		return $clean[ $key ];
	}

	/**
	 * Normalize a Customizer-written option and advance its revision exactly once.
	 *
	 * @return void
	 */
	public function normalize_after_customizer_save() {
		$key = WriteLock::acquire( self::OPTION_NAME );
		if ( '' === $key ) {
			return;
		}

		try {
			$this->cache = null;
			if ( $this->has_newer_schema() ) {
				return;
			}
			$stored = get_option( self::OPTION_NAME, array() );
			$raw    = isset( $stored['settings'] ) && is_array( $stored['settings'] ) ? $stored['settings'] : array();
			$next   = array(
				'schema_version' => self::SCHEMA_VERSION,
				'revision'       => (int) $this->all()['revision'] + 1,
				'settings'       => $this->validator->sanitize( FrontendAppearance::settings_schema(), $raw ),
			);
			$this->cache = WriteLock::persist( self::OPTION_NAME, $next ) ? $next : null;
		} finally {
			WriteLock::release( $key );
		}
	}

	/** @return bool Read the stored schema even if this request has a cached design. */
	public function has_newer_schema() {
		$stored = get_option( self::OPTION_NAME, array() );
		return is_array( $stored ) && (int) ( $stored['schema_version'] ?? 0 ) > self::SCHEMA_VERSION;
	}

	/** @return array<string,mixed> */
	private function normalize_record( array $stored ) {
		$defaults = $this->defaults();
		$settings = isset( $stored['settings'] ) && is_array( $stored['settings'] ) ? $stored['settings'] : array();
		return array(
			'schema_version' => isset( $stored['schema_version'] ) ? max( 1, (int) $stored['schema_version'] ) : self::SCHEMA_VERSION,
			'revision'       => isset( $stored['revision'] ) ? max( 1, (int) $stored['revision'] ) : 1,
			'settings'       => $this->validator->sanitize( FrontendAppearance::settings_schema(), $settings + $defaults['settings'] ),
		);
	}

	/**
	 * Read the previously shipped per-module appearance once, without writing on
	 * a frontend request. The first global Design save persists the chosen values.
	 *
	 * @return array<string,mixed>
	 */
	private function legacy_record() {
		$record = $this->defaults();
		$stored = get_option( Repository::OPTION_NAME, array() );
		if ( ! is_array( $stored ) || empty( $stored['modules'] ) || ! is_array( $stored['modules'] ) ) {
			return $record;
		}

		$candidates = array();
		foreach ( $stored['modules'] as $module_id => $module ) {
			$settings = isset( $module['settings'] ) && is_array( $module['settings'] ) ? $module['settings'] : array();
			if ( 'front-end-login' === $module_id && isset( $settings['appearance_preset'] ) ) {
				$candidates[] = array(
					'preset'           => $settings['appearance_preset'],
					'accent_color'     => isset( $settings['primary_color'] ) ? $settings['primary_color'] : '#fb4365',
					'action_color'     => isset( $settings['primary_color'] ) ? $settings['primary_color'] : '#d52d4d',
					'text_color'       => isset( $settings['text_color'] ) ? $settings['text_color'] : '#202638',
					'muted_text_color' => '#596276',
					'surface_color'    => isset( $settings['background_color'] ) ? $settings['background_color'] : '#ffffff',
					'border_color'     => isset( $settings['border_color'] ) ? $settings['border_color'] : '#e3e8f1',
					'font'             => isset( $settings['appearance_font'] ) ? $settings['appearance_font'] : 'inherit',
					'component_radius' => isset( $settings['appearance_radius'] ) ? $settings['appearance_radius'] : 'theme',
					'button_radius'    => isset( $settings['appearance_radius'] ) ? $settings['appearance_radius'] : 'theme',
					'shadow'           => isset( $settings['appearance_shadow'] ) ? $settings['appearance_shadow'] : 'theme',
				);
			} elseif ( isset( $settings['appearance_preset'] ) ) {
				$candidates[] = array(
					'preset'           => $settings['appearance_preset'],
					'accent_color'     => isset( $settings['appearance_accent_color'] ) ? $settings['appearance_accent_color'] : '#fb4365',
					'action_color'     => isset( $settings['appearance_accent_color'] ) ? $settings['appearance_accent_color'] : '#d52d4d',
					'text_color'       => isset( $settings['appearance_text_color'] ) ? $settings['appearance_text_color'] : '#202638',
					'muted_text_color' => '#596276',
					'surface_color'    => isset( $settings['appearance_surface_color'] ) ? $settings['appearance_surface_color'] : '#ffffff',
					'border_color'     => isset( $settings['appearance_border_color'] ) ? $settings['appearance_border_color'] : '#e3e8f1',
					'font'             => isset( $settings['appearance_font'] ) ? $settings['appearance_font'] : 'inherit',
					'component_radius' => isset( $settings['appearance_radius'] ) ? $settings['appearance_radius'] : 'theme',
					'button_radius'    => isset( $settings['appearance_radius'] ) ? $settings['appearance_radius'] : 'theme',
					'shadow'           => isset( $settings['appearance_shadow'] ) ? $settings['appearance_shadow'] : 'theme',
				);
			}
		}

		foreach ( array( 'custom', 'brand', 'theme' ) as $preferred ) {
			foreach ( $candidates as $candidate ) {
				if ( $preferred === $candidate['preset'] ) {
					$record['settings'] = $this->validator->sanitize( FrontendAppearance::settings_schema(), $candidate + $record['settings'] );
					return $record;
				}
			}
		}
		return $record;
	}
}
