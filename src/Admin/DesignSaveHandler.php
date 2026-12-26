<?php
/**
 * Secure global design form handler.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

use LMSCrafter\FeaturePack\Settings\DesignRepository;

defined( 'ABSPATH' ) || exit;

final class DesignSaveHandler {
	/** @var DesignRepository */
	private $repository;

	public function __construct( DesignRepository $repository ) {
		$this->repository = $repository;
	}

	/** @return void */
	public function register() {
		add_action( 'admin_post_lmscfp_save_design', array( $this, 'handle' ) );
	}

	/** @return void */
	public function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change Vital Addons design settings.', 'vital-addons-for-learndash' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'lmscfp_save_design', 'lmscfp_design_nonce' );

		$revision = isset( $_POST['design_revision'] ) ? absint( $_POST['design_revision'] ) : 0;
		// The repository rebuilds this nonce-verified payload from the complete
		// typed Design allowlist and sanitizes each value before persistence.
		$settings = isset( $_POST['design'] ) && is_array( $_POST['design'] ) ? wp_unslash( $_POST['design'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized field-by-field by DesignRepository::save().
		$result   = $this->repository->save( $settings, $revision );
		$notice   = 'design-saved';
		if ( is_wp_error( $result ) ) {
			$notice = 'lmscfp_stale_design_revision' === $result->get_error_code() ? 'design-stale' : 'save-error';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => 'vital-addons-for-learndash',
					'view'          => 'design',
					'lmscfp_notice' => $notice,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
