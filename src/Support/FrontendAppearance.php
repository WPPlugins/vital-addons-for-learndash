<?php
/**
 * Central, theme-aware presentation system for Vital Addons-owned public UI.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

final class FrontendAppearance {
	/** Shared public stylesheet handle. */
	const STYLE_HANDLE = 'lmscfp-frontend-appearance';

	/** @var string */
	private $component;

	/** @var array<string,string> */
	private $settings;

	/**
	 * @param array<string,mixed> $settings Central design settings.
	 * @param string              $component Stable module/component identifier.
	 */
	/** @var bool */
	private $preview_synced = false;

	public function __construct( array $settings, $component ) {
		$this->component = sanitize_key( is_scalar( $component ) ? (string) $component : '' );
		$this->settings  = $this->normalize( $settings );
	}

	/**
	 * Complete schema for the global Vital Addons Design panel.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function settings_schema() {
		$presets    = __( 'Preset', 'vital-addons-for-learndash' );
		$colors     = __( 'Colors', 'vital-addons-for-learndash' );
		$typography = __( 'Typography', 'vital-addons-for-learndash' );
		$shape      = __( 'Shape and spacing', 'vital-addons-for-learndash' );
		$messages   = __( 'Buttons and messages', 'vital-addons-for-learndash' );

		return array(
			'preset'           => self::select_field(
				__( 'Visual preset', 'vital-addons-for-learndash' ),
				__( 'Use the active site theme, the LMS Crafter visual system, or a custom palette.', 'vital-addons-for-learndash' ),
				'theme',
				$presets,
				array(
					'theme'  => __( 'Site Theme', 'vital-addons-for-learndash' ),
					'brand'  => __( 'LMS Crafter', 'vital-addons-for-learndash' ),
					'custom' => __( 'Custom', 'vital-addons-for-learndash' ),
				)
			),
			'accent_color'     => self::custom_color_field( __( 'Accent color', 'vital-addons-for-learndash' ), __( 'Used for links, icons, and focus indicators.', 'vital-addons-for-learndash' ), '#fb4365', $colors ),
			'action_color'     => self::custom_color_field( __( 'Button color', 'vital-addons-for-learndash' ), __( 'Used for primary learner-facing actions. Vital Addons chooses readable button text automatically.', 'vital-addons-for-learndash' ), '#d52d4d', $colors ),
			'text_color'       => self::custom_color_field( __( 'Text color', 'vital-addons-for-learndash' ), __( 'Used for headings and primary component copy.', 'vital-addons-for-learndash' ), '#202638', $colors ),
			'muted_text_color' => self::custom_color_field( __( 'Muted text color', 'vital-addons-for-learndash' ), __( 'Used for descriptions and supporting information.', 'vital-addons-for-learndash' ), '#596276', $colors ),
			'surface_color'    => self::custom_color_field( __( 'Surface color', 'vital-addons-for-learndash' ), __( 'Used for Vital Addons cards, forms, and messages.', 'vital-addons-for-learndash' ), '#ffffff', $colors ),
			'border_color'     => self::custom_color_field( __( 'Border color', 'vital-addons-for-learndash' ), __( 'Used for component borders and quiet dividers.', 'vital-addons-for-learndash' ), '#e3e8f1', $colors ),
			'font'             => self::select_field(
				__( 'Font family', 'vital-addons-for-learndash' ),
				__( 'Inherit the active theme, use bundled Outfit, or use the visitor’s system interface font.', 'vital-addons-for-learndash' ),
				'inherit',
				$typography,
				array(
					'inherit' => __( 'Inherit site theme', 'vital-addons-for-learndash' ),
					'outfit'  => __( 'Outfit', 'vital-addons-for-learndash' ),
					'system'  => __( 'System interface font', 'vital-addons-for-learndash' ),
				)
			),
			'body_size'        => self::size_field( __( 'Body text size', 'vital-addons-for-learndash' ), '16', $typography ),
			'heading_size'     => self::size_field( __( 'Heading size', 'vital-addons-for-learndash' ), '30', $typography, array( '22', '26', '30', '36', '42' ) ),
			'button_size'      => self::size_field( __( 'Button text size', 'vital-addons-for-learndash' ), '14', $typography, array( '13', '14', '15', '16', '18' ) ),
			'body_weight'      => self::select_field(
				__( 'Body text weight', 'vital-addons-for-learndash' ),
				'',
				'400',
				$typography,
				array(
					'inherit' => __( 'Inherit', 'vital-addons-for-learndash' ),
					'400'     => '400',
					'500'     => '500',
				)
			),
			'heading_weight'   => self::select_field(
				__( 'Heading weight', 'vital-addons-for-learndash' ),
				'',
				'600',
				$typography,
				array(
					'inherit' => __( 'Inherit', 'vital-addons-for-learndash' ),
					'600'     => '600',
					'700'     => '700',
				)
			),
			'button_weight'    => self::select_field(
				__( 'Button weight', 'vital-addons-for-learndash' ),
				'',
				'600',
				$typography,
				array(
					'inherit' => __( 'Inherit', 'vital-addons-for-learndash' ),
					'600'     => '600',
					'700'     => '700',
				)
			),
			'line_height'      => self::select_field(
				__( 'Line height', 'vital-addons-for-learndash' ),
				'',
				'comfortable',
				$typography,
				array(
					'inherit'     => __( 'Inherit', 'vital-addons-for-learndash' ),
					'compact'     => __( 'Compact', 'vital-addons-for-learndash' ),
					'comfortable' => __( 'Comfortable', 'vital-addons-for-learndash' ),
					'relaxed'     => __( 'Relaxed', 'vital-addons-for-learndash' ),
				)
			),
			'component_radius' => self::radius_field( __( 'Component corners', 'vital-addons-for-learndash' ), $shape, false ),
			'button_radius'    => self::radius_field( __( 'Button corners', 'vital-addons-for-learndash' ), $shape, true ),
			'spacing'          => self::select_field(
				__( 'Component spacing', 'vital-addons-for-learndash' ),
				'',
				'standard',
				$shape,
				array(
					'compact'  => __( 'Compact', 'vital-addons-for-learndash' ),
					'standard' => __( 'Standard', 'vital-addons-for-learndash' ),
					'roomy'    => __( 'Roomy', 'vital-addons-for-learndash' ),
				)
			),
			'shadow'           => self::select_field(
				__( 'Component shadow', 'vital-addons-for-learndash' ),
				'',
				'theme',
				$shape,
				array(
					'theme'    => __( 'Use theme default', 'vital-addons-for-learndash' ),
					'none'     => __( 'None', 'vital-addons-for-learndash' ),
					'subtle'   => __( 'Subtle', 'vital-addons-for-learndash' ),
					'elevated' => __( 'Elevated', 'vital-addons-for-learndash' ),
				)
			),
			'button_style'     => self::select_field(
				__( 'Button style', 'vital-addons-for-learndash' ),
				'',
				'solid',
				$messages,
				array(
					'solid'   => __( 'Solid', 'vital-addons-for-learndash' ),
					'outline' => __( 'Outline', 'vital-addons-for-learndash' ),
					'soft'    => __( 'Soft', 'vital-addons-for-learndash' ),
				)
			),
			'notice_style'     => self::select_field(
				__( 'Notice style', 'vital-addons-for-learndash' ),
				'',
				'accent-edge',
				$messages,
				array(
					'accent-edge' => __( 'Accent edge', 'vital-addons-for-learndash' ),
					'soft'        => __( 'Soft fill', 'vital-addons-for-learndash' ),
					'minimal'     => __( 'Minimal', 'vital-addons-for-learndash' ),
				)
			),
		);
	}

	/** @return array<string,mixed> */
	public static function defaults() {
		$defaults = array();
		foreach ( self::settings_schema() as $key => $field ) {
			$defaults[ $key ] = $field['default'];
		}
		return $defaults;
	}

	/** Register the shared appearance foundation. */
	public static function register_style() {
		wp_register_style(
			self::STYLE_HANDLE,
			LMSCFP_URL . 'assets/frontend-appearance.css',
			array(),
			AssetVersion::for_file( 'assets/frontend-appearance.css' )
		);
	}

	/**
	 * In the Customizer preview, re-read the design option once rendering has
	 * started. Modules are built at init, but WordPress applies the unsaved
	 * Customizer values later (at wp_loaded), so without this the preview kept
	 * showing the last saved design until Publish.
	 *
	 * @return void
	 */
	private function sync_customizer_preview() {
		if ( $this->preview_synced || ! function_exists( 'is_customize_preview' ) || ! is_customize_preview() || ! did_action( 'wp_loaded' ) ) {
			return;
		}
		$this->preview_synced = true;

		$stored = get_option( \LMSCrafter\FeaturePack\Settings\DesignRepository::OPTION_NAME, false );
		if ( is_array( $stored ) && isset( $stored['settings'] ) && is_array( $stored['settings'] ) ) {
			$this->settings = $this->normalize( $stored['settings'] );
		}
	}

	/** @return string */
	public function classes() {
		$this->sync_customizer_preview();
		$map = array(
			'lmscfp-appearance',
			'lmscfp-appearance--' . $this->settings['preset'],
			'lmscfp-appearance--font-' . $this->settings['font'],
			'lmscfp-appearance--body-' . $this->settings['body_size'],
			'lmscfp-appearance--heading-' . $this->settings['heading_size'],
			'lmscfp-appearance--button-' . $this->settings['button_size'],
			'lmscfp-appearance--body-weight-' . $this->settings['body_weight'],
			'lmscfp-appearance--heading-weight-' . $this->settings['heading_weight'],
			'lmscfp-appearance--button-weight-' . $this->settings['button_weight'],
			'lmscfp-appearance--line-' . $this->settings['line_height'],
			'lmscfp-appearance--radius-' . $this->settings['component_radius'],
			'lmscfp-appearance--button-radius-' . $this->settings['button_radius'],
			'lmscfp-appearance--spacing-' . $this->settings['spacing'],
			'lmscfp-appearance--shadow-' . $this->settings['shadow'],
			'lmscfp-appearance--button-style-' . $this->settings['button_style'],
			'lmscfp-appearance--notice-style-' . $this->settings['notice_style'],
		);
		return implode( ' ', $map );
	}

	/**
	 * @param string $base_classes Existing component classes.
	 * @return string
	 */
	public function attributes( $base_classes ) {
		$attributes = array();
		foreach ( $this->attribute_values( $base_classes ) as $name => $value ) {
			$attributes[] = esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return implode( ' ', $attributes );
	}

	/**
	 * Raw attribute values for templates that escape directly at the output boundary.
	 *
	 * @param string $base_classes Component classes.
	 * @return array<string,string>
	 */
	public function attribute_values( $base_classes ) {
		$attributes = array(
			'class'                 => trim( (string) $base_classes . ' ' . $this->classes() ),
			'data-lmscfp-component' => '' !== $this->component ? $this->component : 'component',
		);
		$style      = $this->style();
		if ( '' !== $style ) {
			$attributes['style'] = $style;
		}
		return $attributes;
	}

	/** @return string Empty outside the Custom preset. */
	public function style() {
		$this->sync_customizer_preview();
		if ( 'custom' !== $this->settings['preset'] ) {
			return '';
		}

		$surface     = $this->settings['surface_color'];
		$accent      = $this->ensure_contrast( $this->settings['accent_color'], $surface, 4.5 );
		$action      = $this->settings['action_color'];
		$action_text = $this->best_action_text( $action );
		$text        = $this->ensure_contrast( $this->settings['text_color'], $surface, 4.5 );
		$muted       = $this->ensure_contrast( $this->settings['muted_text_color'], $surface, 4.5 );
		$border      = $this->ensure_contrast( $this->settings['border_color'], $surface, 3.0 );
		$link_hover  = $this->ensure_contrast( $this->darken( $accent, 18 ), $surface, 4.5 );
		$outline     = $this->ensure_contrast( $action, $surface, 4.5 );
		$variables   = array(
			'--lmscfp-ui-accent'          => $accent,
			'--lmscfp-ui-accent-dark'     => $link_hover,
			'--lmscfp-ui-action'          => $action,
			'--lmscfp-ui-action-contrast' => $outline,
			'--lmscfp-ui-action-hover'    => $this->action_hover( $action, $action_text ),
			'--lmscfp-ui-action-text'     => $action_text,
			'--lmscfp-ui-text'            => $text,
			'--lmscfp-ui-muted'           => $muted,
			'--lmscfp-ui-surface'         => $surface,
			'--lmscfp-ui-soft'            => $this->soft_surface( $surface, $accent, array( $text, $muted, $accent, $link_hover, $outline ) ),
			'--lmscfp-ui-border'          => $border,
		);

		$declarations = array();
		foreach ( $variables as $name => $value ) {
			$declarations[] = $name . ':' . $value;
		}
		return implode( ';', $declarations ) . ';';
	}

	/** @return string[] */
	public function contrast_warnings() {
		$this->sync_customizer_preview();
		if ( 'custom' !== $this->settings['preset'] ) {
			return array();
		}

		$surface  = $this->settings['surface_color'];
		$checks   = array(
			'accent_color'     => array( 4.5, __( 'Accent color', 'vital-addons-for-learndash' ) ),
			'action_color'     => array( 4.5, __( 'Button color', 'vital-addons-for-learndash' ) ),
			'text_color'       => array( 4.5, __( 'Text color', 'vital-addons-for-learndash' ) ),
			'muted_text_color' => array( 4.5, __( 'Muted text color', 'vital-addons-for-learndash' ) ),
			'border_color'     => array( 3.0, __( 'Border color', 'vital-addons-for-learndash' ) ),
		);
		$warnings = array();
		foreach ( $checks as $key => $check ) {
			if ( $this->contrast_ratio( $this->settings[ $key ], $surface ) < $check[0] ) {
				/* translators: %s: design control label, such as Accent color. */
				$warnings[] = sprintf( __( '%s needed a contrast-safe fallback in the preview and on the frontend.', 'vital-addons-for-learndash' ), $check[1] );
			}
		}
		return $warnings;
	}

	/** @return array<string,string> */
	private function normalize( array $settings ) {
		$normalized = array();
		foreach ( self::settings_schema() as $key => $field ) {
			$normalized[ $key ] = 'color' === $field['type']
				? $this->color( $settings, $key, $field['default'] )
				: $this->choice( $settings, $key, array_keys( $field['options'] ), $field['default'] );
		}

		try {
			$filtered = apply_filters( 'lmscfp_frontend_appearance', $normalized, $this->component );
		} catch ( \Throwable $error ) {
			unset( $error );
			$filtered = $normalized;
		}
		if ( ! is_array( $filtered ) ) {
			return $normalized;
		}

		foreach ( self::settings_schema() as $key => $field ) {
			$normalized[ $key ] = 'color' === $field['type']
				? $this->filtered_color( $filtered, $key, $normalized[ $key ] )
				: $this->filtered_choice( $filtered, $key, array_keys( $field['options'] ), $normalized[ $key ] );
		}
		return $normalized;
	}

	/** @return array<string,mixed> */
	private static function select_field( $label, $description, $default_value, $section, array $options ) {
		return array(
			'type'        => 'select',
			'label'       => $label,
			'description' => $description,
			'default'     => $default_value,
			'section'     => $section,
			'options'     => $options,
		);
	}

	/** @return array<string,mixed> */
	private static function custom_color_field( $label, $description, $fallback, $section ) {
		return array(
			'type'        => 'color',
			'label'       => $label,
			'description' => $description,
			'default'     => $fallback,
			'section'     => $section,
			'show_if'     => array( 'preset' => 'custom' ),
		);
	}

	/** @return array<string,mixed> */
	private static function size_field( $label, $default_value, $section, array $sizes = array( '14', '16', '18', '20' ) ) {
		$options = array( 'inherit' => __( 'Inherit', 'vital-addons-for-learndash' ) );
		foreach ( $sizes as $size ) {
			$options[ $size ] = $size . 'px';
		}
		return self::select_field( $label, '', $default_value, $section, $options );
	}

	/** @return array<string,mixed> */
	private static function radius_field( $label, $section, $allow_pill ) {
		$options = array(
			'theme'   => __( 'Use theme radius', 'vital-addons-for-learndash' ),
			'square'  => __( 'Square', 'vital-addons-for-learndash' ),
			'soft'    => __( 'Soft — 8px', 'vital-addons-for-learndash' ),
			'rounded' => __( 'Rounded — 16px', 'vital-addons-for-learndash' ),
			'extra'   => __( 'Extra rounded — 24px', 'vital-addons-for-learndash' ),
		);
		if ( $allow_pill ) {
			$options['pill'] = __( 'Pill', 'vital-addons-for-learndash' );
		}
		return self::select_field( $label, '', 'theme', $section, $options );
	}

	/** @return string */
	private function choice( array $settings, $key, array $allowed, $fallback ) {
		$value          = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? sanitize_key( (string) $settings[ $key ] ) : '';
		$allowed_values = array_map( 'strval', $allowed );
		return in_array( $value, $allowed_values, true ) ? $value : (string) $fallback;
	}

	/** @return string */
	private function color( array $settings, $key, $fallback ) {
		$value = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? sanitize_hex_color( (string) $settings[ $key ] ) : '';
		return is_string( $value ) && '' !== $value ? self::expand_hex( strtolower( $value ) ) : $fallback;
	}

	/**
	 * Expand shorthand #rgb to #rrggbb. sanitize_hex_color() accepts both, but
	 * every calculation here (and <input type="color">) needs six digits:
	 * "#fff" read as pairs would become rgb(255, 15, 0).
	 *
	 * @param string $color Hex color.
	 * @return string
	 */
	public static function expand_hex( $color ) {
		$color = (string) $color;
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', $color, $parts ) ) {
			return strtolower( '#' . $parts[1] . $parts[1] . $parts[2] . $parts[2] . $parts[3] . $parts[3] );
		}
		return $color;
	}

	/** @return string */
	private function filtered_choice( array $settings, $key, array $allowed, $fallback ) {
		return $this->choice( $settings, $key, $allowed, $fallback );
	}

	/** @return string */
	private function filtered_color( array $settings, $key, $fallback ) {
		return $this->color( $settings, $key, $fallback );
	}

	/** @return string */
	private function contrast_endpoint( $background ) {
		return $this->contrast_ratio( $background, '#ffffff' ) >= $this->contrast_ratio( $background, '#000000' )
			? '#ffffff' : '#000000';
	}

	/** @return string */
	private function best_action_text( $background ) {
		// Keep the existing dark label when readable, otherwise use the
		// strongest endpoint. Some midtones require true black.
		return $this->contrast_ratio( $background, '#111827' ) >= 4.5
			? '#111827' : $this->contrast_endpoint( $background );
	}

	/**
	 * Muted notices and soft buttons use the same text colors as the main
	 * surface. Reduce the tint if it would undo their contrast correction.
	 *
	 * @param string   $surface Base surface.
	 * @param string   $accent  Tint color.
	 * @param string[] $colors Text and link colors.
	 * @return string
	 */
	private function soft_surface( $surface, $accent, array $colors ) {
		for ( $weight = 8; $weight > 0; $weight -= 2 ) {
			$soft = $this->mix( $accent, $surface, $weight );
			foreach ( $colors as $color ) {
				if ( $this->contrast_ratio( $color, $soft ) < 4.5 ) {
					continue 2;
				}
			}
			return $soft;
		}
		return $surface;
	}

	/** @return string */
	private function action_hover( $background, $text ) {
		$darkened = $this->darken( $background, 18 );
		if ( $this->contrast_ratio( $text, $darkened ) >= 4.5 ) {
			return $darkened;
		}

		$target = $this->contrast_endpoint( $text );
		for ( $background_weight = 95; $background_weight >= 0; $background_weight -= 5 ) {
			$candidate = $this->mix( $background, $target, $background_weight );
			if ( $this->contrast_ratio( $text, $candidate ) >= 4.5 ) {
				return $candidate;
			}
		}

		return $background;
	}

	/** @return string */
	private function ensure_contrast( $foreground, $background, $minimum ) {
		if ( $this->contrast_ratio( $foreground, $background ) >= $minimum ) {
			return $foreground;
		}
		$target = $this->contrast_endpoint( $background );
		for ( $foreground_weight = 95; $foreground_weight >= 0; $foreground_weight -= 5 ) {
			$candidate = $this->mix( $foreground, $target, $foreground_weight );
			if ( $this->contrast_ratio( $candidate, $background ) >= $minimum ) {
				return $candidate;
			}
		}
		return $target;
	}

	/** @return float */
	private function contrast_ratio( $first, $second ) {
		$first_luminance  = $this->luminance( $first );
		$second_luminance = $this->luminance( $second );
		$light            = max( $first_luminance, $second_luminance );
		$dark             = min( $first_luminance, $second_luminance );
		return ( $light + 0.05 ) / ( $dark + 0.05 );
	}

	/** @return float */
	private function luminance( $color ) {
		$rgb = $this->rgb( $color );
		foreach ( $rgb as $index => $channel ) {
			$value         = $channel / 255;
			$rgb[ $index ] = $value <= 0.04045 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
		}
		return ( 0.2126 * $rgb[0] ) + ( 0.7152 * $rgb[1] ) + ( 0.0722 * $rgb[2] );
	}

	/** @return array<int,int> */
	private function rgb( $color ) {
		$hex = ltrim( self::expand_hex( (string) $color ), '#' );
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/** @return string */
	private function darken( $color, $percent ) {
		$rgb    = $this->rgb( $color );
		$factor = max( 0, min( 100, 100 - (int) $percent ) ) / 100;
		return sprintf( '#%02x%02x%02x', (int) round( $rgb[0] * $factor ), (int) round( $rgb[1] * $factor ), (int) round( $rgb[2] * $factor ) );
	}

	/** @return string */
	private function mix( $first, $second, $first_percent ) {
		$first_rgb  = $this->rgb( $first );
		$second_rgb = $this->rgb( $second );
		$weight     = max( 0, min( 100, (int) $first_percent ) ) / 100;
		return sprintf( '#%02x%02x%02x', (int) round( ( $first_rgb[0] * $weight ) + ( $second_rgb[0] * ( 1 - $weight ) ) ), (int) round( ( $first_rgb[1] * $weight ) + ( $second_rgb[1] * ( 1 - $weight ) ) ), (int) round( ( $first_rgb[2] * $weight ) + ( $second_rgb[2] * ( 1 - $weight ) ) ) );
	}
}
