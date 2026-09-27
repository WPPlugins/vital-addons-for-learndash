<?php
/**
 * Versioned migrations for the Vital Addons settings record.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Settings;

defined( 'ABSPATH' ) || exit;

final class Migrator {
	/**
	 * Read a defensively bounded schema version from stored data.
	 *
	 * Records created before schema versioning are version zero.
	 *
	 * @param array $stored Raw stored settings.
	 * @return int
	 */
	public function stored_version( array $stored ) {
		if ( ! isset( $stored['schema_version'] ) || ! is_numeric( $stored['schema_version'] ) ) {
			return 0;
		}

		return max( 0, (int) $stored['schema_version'] );
	}

	/**
	 * Apply each known migration in order.
	 *
	 * A record from a newer plugin is returned untouched. The repository treats
	 * that version as read-only so an older rollback cannot downgrade it.
	 *
	 * @param array $stored         Raw stored settings.
	 * @param int   $target_version Current supported schema version.
	 * @return array
	 */
	public function migrate( array $stored, $target_version ) {
		$target_version = max( 0, (int) $target_version );
		$version        = $this->stored_version( $stored );

		if ( $version > $target_version ) {
			return $stored;
		}

		while ( $version < $target_version ) {
			switch ( $version ) {
				case 0:
					$stored  = $this->migrate_zero_to_one( $stored );
					$version = 1;
					break;

				default:
					// Never guess at an unknown migration step.
					return $stored;
			}
		}

		return $stored;
	}

	/**
	 * Normalize the unversioned alpha record into the first public schema.
	 *
	 * The alpha used both a modules container and, briefly, module records at
	 * the option root. Unknown module IDs are retained only until Repository
	 * applies the registry allowlist immediately after this migration.
	 *
	 * @param array $stored Unversioned record.
	 * @return array
	 */
	private function migrate_zero_to_one( array $stored ) {
		$modules = isset( $stored['modules'] ) && is_array( $stored['modules'] )
			? $stored['modules']
			: array();

		if ( empty( $modules ) ) {
			foreach ( $stored as $key => $value ) {
				if ( ! is_string( $key ) || ! is_array( $value ) ) {
					continue;
				}

				if ( array_key_exists( 'enabled', $value ) || isset( $value['settings'] ) ) {
					$modules[ $key ] = $value;
				}
			}
		}

		return array(
			'schema_version' => 1,
			'revision'       => isset( $stored['revision'] ) ? max( 1, (int) $stored['revision'] ) : 1,
			'modules'        => $modules,
		);
	}
}
