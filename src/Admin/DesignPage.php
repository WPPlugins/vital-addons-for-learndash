<?php
/**
 * Global Vital Addons Design form and live responsive preview.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;

defined( 'ABSPATH' ) || exit;

final class DesignPage {
	/** @var DesignRepository */
	private $repository;

	public function __construct( DesignRepository $repository ) {
		$this->repository = $repository;
	}

	/** @return void */
	public function render() {
		$config     = $this->repository->all();
		$settings   = $config['settings'];
		$schema     = FrontendAppearance::settings_schema();
		$defaults   = FrontendAppearance::defaults();
		$appearance = new FrontendAppearance( $settings, 'design-preview' );
		$sections   = array();

		foreach ( $schema as $key => $field ) {
			$section = (string) $field['section'];
			if ( ! isset( $sections[ $section ] ) ) {
				$sections[ $section ] = array();
			}
			$sections[ $section ][ $key ] = $field;
		}

		/* translators: %d: number of unsaved design settings. */
		$many_changes = __( '%d unsaved design changes', 'vital-addons-for-learndash' );
		/* translators: %s: design control label, such as Accent color. */
		$contrast_warning = __( '%s needed a contrast-safe fallback in the preview and on the frontend.', 'vital-addons-for-learndash' );
		?>
		<form
			class="lmscfp-design-form"
			method="post"
			action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-design-form
			data-design-defaults="<?php echo esc_attr( wp_json_encode( $defaults ) ); ?>"
			data-design-no-changes="<?php echo esc_attr__( 'No unsaved design changes', 'vital-addons-for-learndash' ); ?>"
			data-design-one-change="<?php echo esc_attr__( '1 unsaved design change', 'vital-addons-for-learndash' ); ?>"
			data-design-many-changes="<?php echo esc_attr( $many_changes ); ?>"
			data-design-contrast-warning="<?php echo esc_attr( $contrast_warning ); ?>"
		>
			<input type="hidden" name="action" value="lmscfp_save_design">
			<input type="hidden" name="design_revision" value="<?php echo esc_attr( (string) $config['revision'] ); ?>">
			<?php wp_nonce_field( 'lmscfp_save_design', 'lmscfp_design_nonce' ); ?>

			<div class="lmscfp-design-intro">
				<div>
					<p class="lmscfp-eyebrow"><?php esc_html_e( 'Learner-facing design system', 'vital-addons-for-learndash' ); ?></p>
					<h2><?php esc_html_e( 'One visual system for every Vital Addons component', 'vital-addons-for-learndash' ); ?></h2>
					<p><?php esc_html_e( 'Module popups control behaviour and content. These global settings control presentation everywhere Vital Addons owns the frontend markup.', 'vital-addons-for-learndash' ); ?></p>
				</div>
				<div class="lmscfp-design-intro__actions">
					<?php if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( 'autofocus[panel]', 'lmscfp_featurepack', admin_url( 'customize.php' ) ) ); ?>"><?php esc_html_e( 'Open in Customizer', 'vital-addons-for-learndash' ); ?></a>
					<?php endif; ?>
					<button class="button" type="button" data-design-reset-all><?php esc_html_e( 'Restore all defaults', 'vital-addons-for-learndash' ); ?></button>
				</div>
			</div>

			<div class="lmscfp-design-workspace">
				<div class="lmscfp-design-controls">
					<?php foreach ( $sections as $section_label => $fields ) : ?>
						<section class="lmscfp-design-section" data-design-section>
							<header><h3><?php echo esc_html( $section_label ); ?></h3><button type="button" data-design-reset-section><?php esc_html_e( 'Reset section', 'vital-addons-for-learndash' ); ?></button></header>
							<div class="lmscfp-design-section__fields">
								<?php foreach ( $fields as $key => $field ) : ?>
									<?php $this->render_field( $key, $field, $settings[ $key ] ); ?>
								<?php endforeach; ?>
							</div>
						</section>
					<?php endforeach; ?>
				</div>

				<aside class="lmscfp-design-preview-panel" aria-label="<?php echo esc_attr__( 'Responsive design preview', 'vital-addons-for-learndash' ); ?>">
					<div class="lmscfp-preview-toolbar">
						<strong><?php esc_html_e( 'Preview', 'vital-addons-for-learndash' ); ?></strong>
						<div role="group" aria-label="<?php echo esc_attr__( 'Preview width', 'vital-addons-for-learndash' ); ?>">
							<button type="button" data-preview-width="desktop" aria-pressed="true"><?php esc_html_e( 'Desktop', 'vital-addons-for-learndash' ); ?></button>
							<button type="button" data-preview-width="tablet" aria-pressed="false"><?php esc_html_e( 'Tablet', 'vital-addons-for-learndash' ); ?></button>
							<button type="button" data-preview-width="mobile" aria-pressed="false"><?php esc_html_e( 'Mobile', 'vital-addons-for-learndash' ); ?></button>
						</div>
					</div>
					<div class="lmscfp-preview-stage" data-preview-stage data-preview-width-state="desktop">
						<div id="lmscfp-design-preview" 
						<?php
						foreach ( $appearance->attribute_values( 'lmscfp-design-preview' ) as $attribute_name => $attribute_value ) :
							?>
							<?php echo esc_attr( $attribute_name ); ?>="<?php echo esc_attr( $attribute_value ); ?>"<?php endforeach; ?> data-design-preview-root>
							<span class="lmscfp-design-preview__icon" aria-hidden="true">✓</span>
							<h3><?php esc_html_e( 'Course complete', 'vital-addons-for-learndash' ); ?></h3>
							<p><?php esc_html_e( 'Excellent work. Your learner-facing Vital Addons components now share this visual system.', 'vital-addons-for-learndash' ); ?></p>
							<a href="#lmscfp-design-preview"><?php esc_html_e( 'Continue learning', 'vital-addons-for-learndash' ); ?></a>
						</div>
					</div>
					<div class="lmscfp-design-warnings" data-design-warnings aria-live="polite">
						<?php
						foreach ( $appearance->contrast_warnings() as $warning ) :
							?>
							<p><?php echo esc_html( $warning ); ?></p><?php endforeach; ?>
					</div>
				</aside>
			</div>

			<div class="lmscfp-savebar lmscfp-design-savebar" data-dirty="false">
				<div><span class="lmscfp-save-dot" aria-hidden="true"></span><strong data-design-change-count><?php esc_html_e( 'No unsaved design changes', 'vital-addons-for-learndash' ); ?></strong><span><?php esc_html_e( 'Changes apply to learner-facing Vital Addons components after saving.', 'vital-addons-for-learndash' ); ?></span></div>
				<div class="lmscfp-save-actions"><button class="button" type="reset"><?php esc_html_e( 'Undo changes', 'vital-addons-for-learndash' ); ?></button><button class="button button-primary" type="submit"><?php esc_html_e( 'Save design', 'vital-addons-for-learndash' ); ?></button></div>
			</div>
		</form>
		<?php
	}

	/** @param array<string,mixed> $field Field schema. */
	private function render_field( $key, array $field, $value ) {
		$field_id   = 'lmscfp-design-' . $key;
		$show_if    = isset( $field['show_if'] ) && is_array( $field['show_if'] ) ? $field['show_if'] : array();
		$show_key   = empty( $show_if ) ? '' : (string) array_key_first( $show_if );
		$show_value = '' === $show_key ? '' : (string) $show_if[ $show_key ];
		?>
		<div class="lmscfp-design-field" data-design-field-wrap data-design-key="<?php echo esc_attr( $key ); ?>" 
		<?php
		if ( '' !== $show_key ) :
			?>
			data-show-if-key="<?php echo esc_attr( $show_key ); ?>" data-show-if-value="<?php echo esc_attr( $show_value ); ?>"<?php endif; ?>>
			<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
			<?php if ( 'color' === $field['type'] ) : ?>
				<div class="lmscfp-design-color"><input id="<?php echo esc_attr( $field_id ); ?>" type="color" name="design[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" data-design-input><output><?php echo esc_html( strtoupper( (string) $value ) ); ?></output></div>
			<?php else : ?>
				<select id="<?php echo esc_attr( $field_id ); ?>" name="design[<?php echo esc_attr( $key ); ?>]" data-design-input>
					<?php
					foreach ( $field['options'] as $option_value => $option_label ) :
						?>
						<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( (string) $value, (string) $option_value ); ?>><?php echo esc_html( $option_label ); ?></option><?php endforeach; ?>
				</select>
			<?php endif; ?>
			<?php
			if ( '' !== (string) $field['description'] ) :
				?>
				<p class="description"><?php echo esc_html( $field['description'] ); ?></p><?php endif; ?>
		</div>
		<?php
	}
}
