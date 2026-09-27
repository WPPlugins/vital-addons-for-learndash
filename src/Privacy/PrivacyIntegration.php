<?php
/**
 * WordPress privacy-tool integration for Vital Addons learner data.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Privacy;

use LMSCrafter\FeaturePack\Auth\ManualUserVerification;
use LMSCrafter\FeaturePack\Modules\Navigation\ResumeLearning;
use LMSCrafter\FeaturePack\Modules\Course\CompletedStepAccess;
use LMSCrafter\FeaturePack\Modules\Course\BulkCourseAccess;

defined( 'ABSPATH' ) || exit;

final class PrivacyIntegration {
	private const MAX_RESUME_COURSES = 50;

	/**
	 * Register privacy exporters, erasers, and policy guidance independently of
	 * module state because retained data may outlive a disabled module.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	/**
	 * @param array $exporters Existing WordPress exporters.
	 * @return array
	 */
	public function register_exporter( $exporters ) {
		$exporters['lmscfp-learner-data'] = array(
			'exporter_friendly_name' => __( 'Vital Addons learner data', 'vital-addons-for-learndash' ),
			'callback'               => array( $this, 'export_user_data' ),
		);
		return $exporters;
	}

	/**
	 * @param array $erasers Existing WordPress erasers.
	 * @return array
	 */
	public function register_eraser( $erasers ) {
		$erasers['lmscfp-learner-data'] = array(
			'eraser_friendly_name' => __( 'Vital Addons learner data', 'vital-addons-for-learndash' ),
			'callback'             => array( $this, 'erase_user_data' ),
		);
		return $erasers;
	}

	/**
	 * Export resume history and explicit manual-verification state.
	 *
	 * @param string $email_address User email address.
	 * @param int    $page Export page, unused because records are bounded per user.
	 * @return array
	 */
	public function export_user_data( $email_address, $page = 1 ) {
		unset( $page );
		$user = get_user_by( 'email', sanitize_email( $email_address ) );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$data         = array();
		$verification = get_user_meta( $user->ID, ManualUserVerification::meta_key(), true );
		$resume       = get_user_meta( $user->ID, ResumeLearning::meta_key(), true );
		$fields       = array();
		$review       = get_user_meta( $user->ID, CompletedStepAccess::meta_key(), true );
		if ( is_array( $review ) ) {
			foreach ( array_slice( $review, 0, 100, true ) as $course_id => $record ) {
				if ( is_array( $record ) && isset( $record['expired_at'] ) ) {
					$fields[] = array(
						'name'  => __( 'Completed-step review permission', 'vital-addons-for-learndash' ),
						'value' => sprintf( 'Course #%d; expiry timestamp %d', $course_id, $record['expired_at'] ),
					);
				}
			}
		}
		$bulk = get_user_meta( $user->ID, BulkCourseAccess::meta_key(), true );
		if ( is_array( $bulk ) ) {
			unset( $bulk['token'] );
			$fields[] = array(
				'name'  => __( 'Administrator bulk access operation', 'vital-addons-for-learndash' ),
				'value' => wp_json_encode( $bulk ),
			);
		}

		if ( is_scalar( $verification ) && '' !== (string) $verification ) {
			$fields[] = array(
				'name'  => __( 'Manual account verification status', 'vital-addons-for-learndash' ),
				'value' => '0' === (string) $verification ? __( 'Not verified', 'vital-addons-for-learndash' ) : __( 'Verified', 'vital-addons-for-learndash' ),
			);
		}

		if ( is_array( $resume ) ) {
			foreach ( $this->resume_items( $resume ) as $item ) {
				$fields[] = array(
					'name'  => __( 'Resume Learning visit', 'vital-addons-for-learndash' ),
					'value' => $this->format_resume_item( $item ),
				);
			}
		}

		if ( ! empty( $fields ) ) {
			$data[] = array(
				'group_id'    => 'lmscfp-learner-data',
				'group_label' => __( 'Vital Addons learner data', 'vital-addons-for-learndash' ),
				'item_id'     => 'lmscfp-user-' . (int) $user->ID,
				'data'        => $fields,
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Remove Vital Addons user metadata approved through WordPress's eraser flow.
	 * Authentication rate-limit fingerprints cannot be mapped back to an email
	 * address and expire automatically after fifteen minutes.
	 *
	 * @param string $email_address User email address.
	 * @param int    $page Erasure page, unused because both records are bounded.
	 * @return array
	 */
	public function erase_user_data( $email_address, $page = 1 ) {
		unset( $page );
		$user = get_user_by( 'email', sanitize_email( $email_address ) );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$resume       = get_user_meta( $user->ID, ResumeLearning::meta_key(), true );
		$verification = get_user_meta( $user->ID, ManualUserVerification::meta_key(), true );
		$had_resume   = ! empty( $resume );
		$had_extra    = (bool) get_user_meta( $user->ID, CompletedStepAccess::meta_key(), true ) || (bool) get_user_meta( $user->ID, BulkCourseAccess::meta_key(), true );
		delete_user_meta( $user->ID, CompletedStepAccess::meta_key() );
		delete_user_meta( $user->ID, BulkCourseAccess::meta_key() );
		$had_verification = is_scalar( $verification ) && '' !== (string) $verification;
		delete_user_meta( $user->ID, ResumeLearning::meta_key() );
		delete_user_meta( $user->ID, ManualUserVerification::meta_key() );

		$messages = array();
		if ( $had_verification ) {
			$messages[] = __( 'The manual-verification state was removed. If verification is enabled, an account without this state follows the existing-account policy and is allowed to authenticate.', 'vital-addons-for-learndash' );
		}

		return array(
			'items_removed'  => $had_resume || $had_verification || $had_extra,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Supply copy that site owners can adapt in WordPress's Privacy Policy Guide.
	 *
	 * @return void
	 */
	public function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<p>' . esc_html__( 'When Resume Learning is enabled, Vital Addons stores the user, course and last visited course-step identifiers plus the visit time in user metadata. When manual account verification is enabled, Vital Addons stores whether the account was explicitly verified. These records are available to WordPress personal-data export and erasure tools.', 'vital-addons-for-learndash' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Front End Login rate limiting stores one-way, site-salted fingerprints of the visitor IP address and of the submitted username or email, each with an attempt count, for up to 15 minutes. Vital Addons does not store the plain IP address or login in those records. If an external bot-protection provider is configured, that provider receives the challenge token and request data described in its own privacy policy.', 'vital-addons-for-learndash' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Completed-Step Access retains up to 100 course-expiry review records per learner. Bulk Course Access retains one operation journal per administrator per site, containing selected course IDs, before/after access modes and timestamps. These records are retained until cleared, erased through WordPress privacy tools, or removed by the optional uninstall cleanup. Erasing a bulk journal removes rollback history but does not reverse its course changes. ProPanel Email Sender only adjusts configured mail headers and does not log message content.', 'vital-addons-for-learndash' ) . '</p>';

		wp_add_privacy_policy_content( __( 'Vital Addons for LearnDash', 'vital-addons-for-learndash' ), wp_kses_post( $content ) );
	}

	/**
	 * De-duplicate latest/course records while retaining the bounded chronology.
	 *
	 * @param array $resume Stored resume record.
	 * @return array<int,array<string,int>>
	 */
	private function resume_items( array $resume ) {
		$items = array();
		if ( isset( $resume['latest'] ) && is_array( $resume['latest'] ) ) {
			$items[] = $resume['latest'];
		}
		if ( isset( $resume['courses'] ) && is_array( $resume['courses'] ) ) {
			$count = 0;
			foreach ( $resume['courses'] as $item ) {
				if ( ++$count > self::MAX_RESUME_COURSES ) {
					break;
				}
				if ( is_array( $item ) ) {
					$items[] = $item;
				}
			}
		}

		$unique = array();
		foreach ( $items as $item ) {
			$step_id   = isset( $item['step_id'] ) && is_scalar( $item['step_id'] ) ? absint( $item['step_id'] ) : 0;
			$course_id = isset( $item['course_id'] ) && is_scalar( $item['course_id'] ) ? absint( $item['course_id'] ) : 0;
			$visited   = isset( $item['visited_at'] ) && is_scalar( $item['visited_at'] ) ? absint( $item['visited_at'] ) : 0;
			if ( $step_id > 0 && $course_id > 0 ) {
				$unique[ $course_id . ':' . $step_id ] = array(
					'step_id'    => $step_id,
					'course_id'  => $course_id,
					'visited_at' => $visited,
				);
			}
		}

		return array_values( $unique );
	}

	/**
	 * @param array<string,int> $item Resume item.
	 * @return string
	 */
	private function format_resume_item( array $item ) {
		$course_title = get_the_title( $item['course_id'] );
		$step_title   = get_the_title( $item['step_id'] );
		$course_title = is_scalar( $course_title ) ? (string) $course_title : '';
		$step_title   = is_scalar( $step_title ) ? (string) $step_title : '';
		$visited      = $item['visited_at'] > 0 ? gmdate( 'c', $item['visited_at'] ) : __( 'Unknown', 'vital-addons-for-learndash' );

		return sprintf(
			/* translators: 1: course title/ID, 2: step title/ID, 3: ISO-8601 visit time. */
			__( 'Course: %1$s; step: %2$s; visited: %3$s', 'vital-addons-for-learndash' ),
			'' !== $course_title ? $course_title . ' (#' . $item['course_id'] . ')' : '#' . $item['course_id'],
			'' !== $step_title ? $step_title . ' (#' . $item['step_id'] . ')' : '#' . $item['step_id'],
			$visited
		);
	}
}
