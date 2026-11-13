<?php
/**
 * Versioned presentation-only extension contract. Module registries stay separate.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

defined( 'ABSPATH' ) || exit;

final class ExtensionTabs {

	const API_VERSION = 1;

	/** @return array<string,array> Validated tabs supplied by installed PHP code. */
	public static function all() {
		$tabs  = apply_filters( 'lmscfp_admin_extension_tabs', array(), self::API_VERSION );
		$clean = array();
		if ( ! is_array( $tabs ) ) {
			return $clean;
		}
		foreach ( $tabs as $id => $tab ) {
			if ( ! is_string( $id ) || sanitize_key( $id ) !== $id || '' === $id || in_array( $id, array( 'modules', 'design' ), true ) || ! is_array( $tab ) ) {
				continue;
			}
			if ( ! isset( $tab['label'], $tab['render'] ) || ! is_string( $tab['label'] ) || ! is_callable( $tab['render'] ) ) {
				continue;
			}
			$clean[ $id ] = array(
				'label'        => sanitize_text_field( $tab['label'] ),
				'render'       => $tab['render'],
				'product_name' => isset( $tab['product_name'] ) && is_string( $tab['product_name'] ) ? sanitize_text_field( $tab['product_name'] ) : '',
				'description'  => isset( $tab['description'] ) && is_string( $tab['description'] ) ? sanitize_text_field( $tab['description'] ) : '',
				'version'      => isset( $tab['version'] ) && is_string( $tab['version'] ) ? sanitize_text_field( $tab['version'] ) : '',
				'active'       => isset( $tab['active'] ) && is_numeric( $tab['active'] ) ? max( 0, (int) $tab['active'] ) : 0,
				'total'        => isset( $tab['total'] ) && is_numeric( $tab['total'] ) ? max( 0, (int) $tab['total'] ) : 0,
			);
		}
		return $clean;
	}
}
