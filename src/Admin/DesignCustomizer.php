<?php
/**
 * Classic-theme Customizer mirror for the global Vital Addons Design system.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;

defined( 'ABSPATH' ) || exit;

final class DesignCustomizer {
	/** @var DesignRepository */
	private $repository;

	public function __construct( DesignRepository $repository ) {
		$this->repository = $repository;
	}

	/** @return void */
	public function register() {
		add_action( 'customize_register', array( $this, 'register_controls' ) );
		add_action( 'customize_save_after', array( $this, 'normalize_saved_design' ) );
	}

	/**
	 * Normalize and revision the option only when this Customizer request
	 * actually submitted at least one Vital Addons Design setting.
	 *
	 * @param \WP_Customize_Manager $manager Customizer manager.
	 * @return void
	 */
	public function normalize_saved_design( $manager ) {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'unsanitized_post_values' ) ) {
			return;
		}
		$values = $manager->unsanitized_post_values();
		if ( ! is_array( $values ) ) {
			return;
		}
		$prefix = DesignRepository::OPTION_NAME . '[settings][';
		foreach ( array_keys( $values ) as $setting_id ) {
			if ( is_string( $setting_id ) && 0 === strpos( $setting_id, $prefix ) ) {
				$this->repository->normalize_after_customizer_save();
				return;
			}
		}
	}

	/**
	 * @param \WP_Customize_Manager $manager Customizer manager.
	 * @return void
	 */
	public function register_controls( $manager ) {
		if ( ! current_user_can( 'manage_options' ) || $this->repository->has_newer_schema() || ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) ) {
			return;
		}

		$manager->add_panel(
			'lmscfp_featurepack',
			array(
				'title'    => __( 'LMS Crafter Vital Addons', 'vital-addons-for-learndash' ),
				'priority' => 160,
			)
		);
		$schema   = FrontendAppearance::settings_schema();
		$sections = array();
		foreach ( $schema as $key => $field ) {
			$section_label = (string) $field['section'];
			$section_id    = 'lmscfp_' . sanitize_key( $section_label );
			if ( ! isset( $sections[ $section_id ] ) ) {
				$sections[ $section_id ] = true;
				$manager->add_section(
					$section_id,
					array(
						'title' => $section_label,
						'panel' => 'lmscfp_featurepack',
					)
				);
			}

			$setting_id = DesignRepository::OPTION_NAME . '[settings][' . $key . ']';
			$manager->add_setting(
				$setting_id,
				array(
					'type'              => 'option',
					'default'           => $field['default'],
					'transport'         => 'refresh',
					'capability'        => 'manage_options',
					'sanitize_callback' => function ( $value ) use ( $key ) {
						return $this->repository->sanitize_setting( $key, $value );
					},
				)
			);

			$args = array(
				'label'       => $field['label'],
				'description' => $field['description'],
				'section'     => $section_id,
				'settings'    => array( 'default' => $setting_id ),
			);
			if ( 'color' === $field['type'] ) {
				$manager->add_control( new \WP_Customize_Color_Control( $manager, 'lmscfp_' . $key, $args ) );
			} else {
				$args['type']    = 'select';
				$args['choices'] = $field['options'];
				$manager->add_control( 'lmscfp_' . $key, $args );
			}
		}
	}
}
