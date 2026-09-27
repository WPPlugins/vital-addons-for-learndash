<?php
/**
 * HTML output contract for nested block and shortcode content.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class RenderedContentHtml {
	/**
	 * Preserve post markup and declarative forms without executable inline HTML.
	 * Nested integrations must enqueue scripts through the WordPress script API.
	 *
	 * @return array<string,array<string,bool|array>>
	 */
	public static function allowed_html() {
		$allowed = wp_kses_allowed_html( 'post' );
		$common  = array(
			'id'               => true,
			'class'            => true,
			'title'            => true,
			'role'             => true,
			'lang'             => true,
			'dir'              => true,
			'hidden'           => true,
			'tabindex'         => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
			'aria-hidden'      => true,
			'aria-required'    => true,
			'aria-invalid'     => true,
			'aria-expanded'    => true,
			'aria-controls'    => true,
			'aria-live'        => true,
			'aria-atomic'      => true,
			'aria-pressed'     => true,
			'aria-disabled'    => true,
			'data-*'           => true,
			'style'            => true,
		);
		$forms   = array(
			'form'     => array( 'action', 'method', 'enctype', 'accept-charset', 'autocomplete', 'name', 'novalidate' ),
			'input'    => array( 'type', 'name', 'value', 'placeholder', 'autocomplete', 'required', 'disabled', 'readonly', 'checked', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'size', 'multiple', 'accept', 'inputmode', 'list' ),
			'button'   => array( 'type', 'name', 'value', 'disabled' ),
			'label'    => array( 'for' ),
			'textarea' => array( 'name', 'rows', 'cols', 'placeholder', 'autocomplete', 'required', 'disabled', 'readonly', 'minlength', 'maxlength', 'wrap' ),
			'select'   => array( 'name', 'required', 'disabled', 'multiple', 'size', 'autocomplete' ),
			'option'   => array( 'value', 'selected', 'disabled', 'label' ),
			'optgroup' => array( 'label', 'disabled' ),
			'fieldset' => array( 'name', 'disabled' ),
			'legend'   => array(),
			'datalist' => array(),
			'output'   => array( 'name', 'for' ),
			'dialog'   => array( 'open' ),
			'noscript' => array(),
		);
		foreach ( $forms as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( $common, array_fill_keys( $attributes, true ) );
		}

		// Executable and embedded-document tags are outside this output contract.
		foreach ( array( 'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math' ) as $tag ) {
			unset( $allowed[ $tag ] );
		}

		return $allowed;
	}
}
