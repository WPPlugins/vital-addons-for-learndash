<?php
/**
 * Native Elementor Pro marker action for LearnDash step completion.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

defined( 'ABSPATH' ) || exit;

/**
 * Selecting this action opts an individual Elementor Pro Form into Vital Addons.
 * The module's final new-record listener owns completion so it runs after the
 * form action pipeline, with signed render-time lesson and course context.
 */
final class ElementorCompletionAction extends \ElementorPro\Modules\Forms\Classes\Action_Base {
	/**
	 * @return string
	 */
	public function get_name(): string {
		return 'lmscfp_complete_learndash_step';
	}

	/**
	 * @return string
	 */
	public function get_label(): string {
		return esc_html__( 'Complete LearnDash Step', 'vital-addons-for-learndash' );
	}

	/**
	 * No additional widget controls are needed; selecting the action is the
	 * per-form opt-in.
	 *
	 * @param object $widget Elementor Form widget.
	 * @return void
	 */
	public function register_settings_section( $widget ): void {
		unset( $widget );
	}

	/**
	 * Completion runs on elementor_pro/forms/new_record after the action stack.
	 *
	 * @param object $record Elementor form record.
	 * @param object $ajax_handler Elementor AJAX handler.
	 * @return void
	 */
	public function run( $record, $ajax_handler ): void {
		unset( $record, $ajax_handler );
	}

	/**
	 * The marker has no secret or environment-specific data to remove.
	 *
	 * @param array $element Exported element data.
	 * @return array
	 */
	public function on_export( $element ): array {
		return is_array( $element ) ? $element : array();
	}
}
