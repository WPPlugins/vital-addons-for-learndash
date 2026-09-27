<?php
/**
 * Typed module-setting validation.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Settings;

use LMSCrafter\FeaturePack\Support\RedirectPolicy;

defined( 'ABSPATH' ) || exit;

final class SchemaValidator {
	/**
	 * Sanitize one module's settings against its registry schema.
	 *
	 * @param array $schema Approved field schema.
	 * @param array $values Submitted values.
	 * @return array
	 */
	public function sanitize( array $schema, array $values ) {
		$clean = array();

		foreach ( $schema as $key => $field ) {
			$value        = array_key_exists( $key, $values ) ? $values[ $key ] : $field['default'];
			$type         = isset( $field['type'] ) ? $field['type'] : 'text';
			$scalar_value = is_scalar( $value ) || null === $value ? (string) $value : '';

			switch ( $type ) {
				case 'boolean':
					$clean[ $key ] = is_scalar( $value ) && ! empty( $value );
					break;

				case 'bounded_integer':
					$minimum       = isset( $field['minimum'] ) ? (int) $field['minimum'] : 0;
					$maximum       = isset( $field['maximum'] ) ? (int) $field['maximum'] : PHP_INT_MAX;
					$integer_value = is_scalar( $value ) ? (int) $value : (int) $field['default'];
					$clean[ $key ] = max( $minimum, min( $maximum, $integer_value ) );
					break;

				case 'safe_html':
					$clean[ $key ] = wp_kses_post( $scalar_value );
					break;

				case 'color':
					$color         = sanitize_hex_color( $scalar_value );
					$default_color = sanitize_hex_color( (string) $field['default'] );
					$clean[ $key ] = $color ? $color : ( $default_color ? $default_color : '' );
					// Store six-digit colors only; the color picker and contrast
					// math cannot read the #rgb shorthand.
					$clean[ $key ] = \LMSCrafter\FeaturePack\Support\FrontendAppearance::expand_hex( $clean[ $key ] );
					break;

				case 'secret':
					$clean[ $key ] = sanitize_text_field( $scalar_value );
					break;

				case 'url':
					$clean[ $key ] = esc_url_raw( $scalar_value );
					break;

				case 'email':
					$clean[ $key ] = \LMSCrafter\FeaturePack\Modules\WordPress\ProPanelEmailSender::email( $scalar_value );
					break;

				case 'internal_url':
					$clean[ $key ] = ( new RedirectPolicy() )->normalize( $scalar_value );
					break;

				case 'redirect_url':
					$policy        = new RedirectPolicy();
					$destination   = $policy->normalize( $scalar_value );
					$clean[ $key ] = '' !== $destination && ! $policy->is_authentication_loop( $destination ) ? $destination : '';
					break;

				case 'page_id':
					$page_id       = is_scalar( $value ) ? absint( $value ) : 0;
					$clean[ $key ] = $page_id > 0 && 'page' === get_post_type( $page_id ) && 'publish' === get_post_status( $page_id ) ? $page_id : 0;
					break;

				case 'select':
					$options       = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
					$option_keys   = array_map( 'strval', array_keys( $options ) );
					$value         = sanitize_key( $scalar_value );
					$default       = sanitize_key( (string) $field['default'] );
					$clean[ $key ] = in_array( $value, $option_keys, true ) ? $value : ( in_array( $default, $option_keys, true ) ? $default : '' );
					break;

				case 'text':
				default:
					$clean[ $key ] = sanitize_text_field( $scalar_value );
					break;
			}

			if ( is_string( $clean[ $key ] ) && isset( $field['maximum_length'] ) ) {
				$maximum_length = max( 0, (int) $field['maximum_length'] );
				if ( $maximum_length > 0 ) {
					$clean[ $key ] = function_exists( 'mb_substr' )
						? mb_substr( $clean[ $key ], 0, $maximum_length )
						: substr( $clean[ $key ], 0, $maximum_length );
				}
			}
		}

		return $clean;
	}
}
