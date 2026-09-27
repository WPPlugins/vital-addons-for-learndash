<?php
/**
 * Read-only review of completed steps after a witnessed native course expiry.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Support\SiteScopedUserMeta;

defined( 'ABSPATH' ) || exit;

final class CompletedStepAccess implements ModuleInterface {
	public const EPOCH_OPTION = 'lmscfp_review_epoch';
	/** @var array */
	private $settings;

	public function __construct( array $settings = array() ) {
		$this->settings = $settings;
	}

	/** @return string */
	public static function meta_key() {
		return SiteScopedUserMeta::key( '_lmscfp_expired_review' );
	}

	/** @return array */
	public static function settings_schema() {
		return array(
			'course_ids' => array(
				'type'           => 'text',
				'label'          => __( 'Courses allowed for review', 'vital-addons-for-learndash' ),
				'description'    => __( 'Comma-separated course IDs (up to 100). Blank allows none. Applies to native expiries observed after enabling this module; historical expiry or removed enrollment is not sufficient. Keep LearnDash’s “delete progress on expiry” off for these courses.', 'vital-addons-for-learndash' ),
				'maximum_length' => 1200,
				'default'        => '',
			),
		);
	}

	/** @param mixed $input IDs. @return array */
	public static function course_ids( $input ) {
		if ( ! is_string( $input ) || ! preg_match( '/^\s*[0-9]+(?:\s*,\s*[0-9]+)*\s*$/D', $input ) ) {
			return array();
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $input ) ) ) ) );
		return count( $ids ) <= 100 ? $ids : array();
	}

	public function register() {
		add_action( 'learndash_user_course_access_expired', array( $this, 'record_expiry' ), 100, 2 );
		// Run before ordinary membership filters so their later denials win.
		add_filter( 'sfwd_lms_has_access', array( $this, 'filter_access' ), 1, 3 );
	}

	/**
	 * Retained authorization must be revoked even while the module is disabled.
	 * These core housekeeping listeners never grant access or register UI.
	 *
	 * @return void
	 */
	public static function register_revocation_hooks() {
		add_action( 'learndash_update_course_access', array( self::class, 'revoke' ), 100, 2 );
		add_action( 'ld_added_group_access', array( self::class, 'revoke_all' ), 100, 1 );
		add_action( 'ld_removed_group_access', array( self::class, 'revoke_all' ), 100, 1 );
		add_filter( 'pre_update_option_lmscfp_settings', array( self::class, 'invalidate_on_settings_change' ), 10, 2 );
	}

		/** @param mixed $settings Settings. @param mixed $old Settings. @return mixed */
	public static function invalidate_on_settings_change( $settings, $old ) {
		$before = is_array( $old ) && isset( $old['modules']['completed-step-access'] ) ? $old['modules']['completed-step-access'] : null;
		$after  = is_array( $settings ) && isset( $settings['modules']['completed-step-access'] ) ? $settings['modules']['completed-step-access'] : null;
		if ( $before !== $after ) {
			delete_option( self::EPOCH_OPTION );
		}
		return $settings;
	}

	/** @param int $user_id Learner. @param int $course_id Course. @return void */
	public static function revoke( $user_id, $course_id ) {
		$records = get_user_meta( $user_id, self::meta_key(), true );
		if ( is_array( $records ) && isset( $records[ $course_id ] ) ) {
			unset( $records[ $course_id ] );
			if ( $records ) {
				update_user_meta( $user_id, self::meta_key(), $records );
			} else {
				delete_user_meta( $user_id, self::meta_key() );
			}
		}
	}

	/** @param int $user_id Learner. @return void */
	public static function revoke_all( $user_id ) {
		delete_user_meta( $user_id, self::meta_key() );
	}

	/** @param int $user_id Learner. @param int $course_id Course. @return void */
	public function record_expiry( $user_id, $course_id ) {
		if ( $user_id <= 0 || ! $this->course_enabled( $course_id ) ) {
			return;
		}
		$expired = get_user_meta( $user_id, 'learndash_course_expired_' . $course_id, true );
		if ( ! is_numeric( $expired ) || (int) $expired < 2 || (int) $expired > time() ) {
			return;
		}
		$epoch = get_option( self::EPOCH_OPTION, '' );
		if ( ! is_string( $epoch ) || '' === $epoch ) {
			add_option( self::EPOCH_OPTION, wp_generate_uuid4(), '', false );
			$epoch = get_option( self::EPOCH_OPTION, '' );
		}
		$records               = get_user_meta( $user_id, self::meta_key(), true );
		$records               = is_array( $records ) ? $records : array();
		$records[ $course_id ] = array(
			'expired_at' => (int) $expired,
			'epoch'      => $epoch,
		);
		// Bound retained state. Older review grants safely expire when evicted.
		update_user_meta( $user_id, self::meta_key(), array_slice( $records, -100, null, true ) );
	}

	/** @param int $id Course. @return bool */
	private function course_enabled( $id ) {
		return in_array( (int) $id, self::course_ids( isset( $this->settings['course_ids'] ) ? $this->settings['course_ids'] : '' ), true )
			&& 'sfwd-courses' === get_post_type( $id ) && 'publish' === get_post_status( $id )
			&& ! learndash_get_setting( $id, 'expire_access_delete_progress' );
	}

	/** @param bool $access Native decision. @param int $resource_id Resource. @param int|null $user_id Learner. @return bool */
	public function filter_access( $access, $resource_id, $user_id = null ) {
		if ( ! function_exists( 'learndash_course_get_steps_by_type' ) || ! function_exists( 'learndash_is_lesson_complete' ) || ! function_exists( 'learndash_is_topic_complete' ) ) {
			return $access;
		}
		$user_id = null === $user_id ? get_current_user_id() : absint( $user_id );
		if ( $access || $user_id <= 0 || get_current_user_id() !== $user_id || is_admin() || wp_doing_ajax() || wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! is_singular( array( 'sfwd-lessons', 'sfwd-topic' ) )
			|| ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] || is_preview() ) {
			return $access;
		}
		$step_id   = get_queried_object_id();
		$course_id = absint( learndash_get_course_id( $step_id ) );
		if ( ! $this->course_enabled( $course_id ) || ! in_array( (int) $resource_id, array( $step_id, $course_id ), true ) || 'publish' !== get_post_status( $step_id ) ) {
			return $access;
		}
		// Require the canonical course graph; shared steps may not borrow a grant
		// or completion from another course.
		$steps = learndash_course_get_steps_by_type( $course_id, get_post_type( $step_id ) );
		if ( ! is_array( $steps ) || ! in_array( $step_id, array_map( 'absint', $steps ), true ) ) {
			return $access;
		}
		$records = get_user_meta( $user_id, self::meta_key(), true );
		$record  = is_array( $records ) && isset( $records[ $course_id ] ) ? $records[ $course_id ] : array();
		$epoch   = get_option( self::EPOCH_OPTION, '' );
		if ( ! is_array( $record ) || empty( $record['epoch'] ) || $record['epoch'] !== $epoch || empty( $record['expired_at'] )
				|| (int) get_user_meta( $user_id, 'learndash_course_expired_' . $course_id, true ) !== (int) $record['expired_at'] ) {
			return $access;
		}
		$completed = 'sfwd-lessons' === get_post_type( $step_id )
			? learndash_is_lesson_complete( $user_id, $step_id, $course_id )
			: learndash_is_topic_complete( $user_id, $step_id, $course_id );
		if ( ! $completed ) {
			return $access;
		}
		PrivateResponse::send_headers();
		return true;
	}
}
