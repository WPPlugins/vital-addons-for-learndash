<?php
/**
 * Secure module-settings save endpoint.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Admin;

use LMSCrafter\FeaturePack\Settings\Repository;

defined( 'ABSPATH' ) || exit;

final class SaveHandler {
	/** @var Repository */
	private $repository;

	public function __construct( Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Register the authenticated save route.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_lmscfp_save_settings', array( $this, 'handle' ) );
	}

	/**
	 * Validate and save an allowlisted settings snapshot.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to manage Vital Addons.', 'vital-addons-for-learndash' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( 'lmscfp_save_settings', 'lmscfp_nonce' );

		$revision = isset( $_POST['revision'] ) ? absint( $_POST['revision'] ) : 0;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Repository rebuilds this array from registry schemas and sanitizes every allowed field by type.
		$modules                  = isset( $_POST['modules'] ) && is_array( $_POST['modules'] ) ? wp_unslash( $_POST['modules'] ) : array();
		$delete_data_on_uninstall = isset( $_POST['lmscfp_delete_data_on_uninstall'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['lmscfp_delete_data_on_uninstall'] ) );
		$result                   = $this->repository->save( $modules, $revision, $delete_data_on_uninstall );
		$notice = $this->notice_code( $result );

		wp_safe_redirect(
			add_query_arg(
				'lmscfp_notice',
				$notice,
				admin_url( 'admin.php?page=vital-addons-for-learndash' )
			)
		);
		exit;
	}

	/**
	 * Select one fixed redirect notice for the completed save attempt.
	 *
	 * @param array|\WP_Error $result Repository result.
	 * @return string
	 */
	private function notice_code( $result ) {
		if ( is_wp_error( $result ) ) {
			if ( 'lmscfp_reset_link_missing' === $result->get_error_code() ) {
				return 'missing-reset-link';
			}
			return 'lmscfp_stale_revision' === $result->get_error_code() ? 'stale' : 'save-error';
		}

		$sample_warning   = $this->repository->last_save_tightened_sample_access();
		$redirect_warning = $this->repository->last_save_activated_not_enrolled_redirect();
		$resume_warning   = $this->repository->last_save_activated_resume_learning();

		if ( $resume_warning && ( $sample_warning || $redirect_warning ) ) {
			return 'saved-cache-boundaries';
		}

		if ( $sample_warning && $redirect_warning ) {
			return 'saved-access-cache';
		}

		if ( $sample_warning ) {
			return 'saved-sample-cache';
		}

		if ( $resume_warning ) {
			return 'saved-resume-cache';
		}

		return $redirect_warning ? 'saved-redirect-cache' : 'saved';
	}
}
