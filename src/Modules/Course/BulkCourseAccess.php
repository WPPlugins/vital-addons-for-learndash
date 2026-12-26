<?php
/**
 * Explicit, bounded Open-to-Closed course conversion with reversible snapshots.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Modules\Registry;
use LMSCrafter\FeaturePack\Compatibility\CompatibilityEvaluator;
use LMSCrafter\FeaturePack\Settings\Repository;
use LMSCrafter\FeaturePack\Settings\SchemaValidator;
use LMSCrafter\FeaturePack\Support\SiteScopedUserMeta;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class BulkCourseAccess implements ModuleInterface {
	private const BATCH_SIZE = 10;

	/**
	 * Per-course marker written when this tool closes a course. Any later
	 * access-mode change removes it, so rollback can tell "closed by this
	 * operation" from "re-closed by someone else" and report a conflict.
	 */
	public const MARKER_META = '_lmscfp_bulk_access_token';

	/** @var bool Whether this class is performing its own access-mode write. */
	private static $writing = false;

	/** @var bool */
	private static $watching = false;

	/**
	 * Watch access-mode index changes for courses this tool closed. Registered
	 * from the bootstrap (not only when the module is enabled) so a change made
	 * while the module is off still invalidates a later rollback.
	 *
	 * @return void
	 */
	public static function register_change_watch() {
		if ( self::$watching ) {
			return;
		}
		self::$watching = true;
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget_marker_on_access_change' ), 10, 3 );
		}
	}

	/**
	 * @param mixed  $meta_id Meta ID(s).
	 * @param int    $object_id Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public static function forget_marker_on_access_change( $meta_id, $object_id, $meta_key ) {
		unset( $meta_id );
		if ( self::$writing || '_ld_price_type' !== $meta_key ) {
			return;
		}
		$object_id = absint( $object_id );
		if ( $object_id > 0 && '' !== (string) get_post_meta( $object_id, self::MARKER_META, true ) ) {
			delete_post_meta( $object_id, self::MARKER_META );
		}
	}

	public function __construct( array $settings = array() ) {
		unset( $settings );
	}

	/** @return string */
	public static function meta_key() {
		return SiteScopedUserMeta::key( '_lmscfp_bulk_access_job' );
	}

	public function register() {
		add_action( 'wp_ajax_lmscfp_bulk_access', array( $this, 'ajax' ) );
	}

	/** @return void */
	public function ajax() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'lmscfp_bulk_access', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission or security check failed. Refresh the page.', 'vital-addons-for-learndash' ) ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$input  = wp_unslash( $_POST );
		$action = isset( $input['operation'] ) && is_string( $input['operation'] ) ? $input['operation'] : '';
		$result = $this->execute( $action, $input );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Testable command boundary; all state is server-owned and scoped to the admin.
	 * HTTP callers additionally require the nonce checked by ajax().
	 *
	 * @param string $operation Command.
	 * @param array $input Untrusted command arguments.
	 * @return array|WP_Error
	 */
	public function execute( $operation, array $input = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'forbidden', __( 'Administrator access is required.', 'vital-addons-for-learndash' ) );
		}
		$registry = new Registry();
		$repo     = new Repository( $registry, new SchemaValidator() );
		$ready    = ( new CompatibilityEvaluator() )->evaluate( $registry->get( 'bulk-course-access' ) );
		if ( ! $repo->is_enabled( 'bulk-course-access' ) || ! $ready['available'] ) {
			return new WP_Error( 'disabled', __( 'Enable and save Bulk Course Access first, and resolve any dependency conflicts.', 'vital-addons-for-learndash' ) );
		}
		global $wpdb;
		$lock = 'lmscfp_bulk_' . sha1( $wpdb->usermeta . ':' . get_current_blog_id() . ':' . get_current_user_id() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connection-owned serialization of one administrator's journal.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
			return new WP_Error( 'busy', __( 'Another bulk request is running. Try again shortly.', 'vital-addons-for-learndash' ) );
		}
		try {
			wp_cache_delete( get_current_user_id(), 'user_meta' );
			return $this->command( $operation, $input );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Always release the same connection's lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** @param string $operation Command. @param array $input Input. @return array|WP_Error */
	private function command( $operation, array $input ) {
		$job = get_user_meta( get_current_user_id(), self::meta_key(), true );
		$job = is_array( $job ) ? $job : array();
		if ( 'status' === $operation ) {
			return $this->public_job( $job );
		}
		if ( 'preview' === $operation ) {
			if ( ! empty( $job ) ) {
				return new WP_Error( 'journal_exists', __( 'Review or roll back your previous operation, then explicitly clear its history before creating another preview.', 'vital-addons-for-learndash' ) );
			}
			$ids = CompletedStepAccess::course_ids( isset( $input['course_ids'] ) ? $input['course_ids'] : '' );
			if ( ! $ids ) {
				return new WP_Error( 'selection', __( 'Enter between 1 and 100 course IDs, separated by commas.', 'vital-addons-for-learndash' ) );
			}
			$job = array(
				'token'      => wp_generate_uuid4(),
				'created_at' => time(),
				'items'      => array(),
			);
			foreach ( $ids as $id ) {
				$snapshot = $this->snapshot( $id );
				if ( ! $this->editable_course( $id ) || 'open' !== $snapshot['mode'] || ! $snapshot['valid'] ) {
					return new WP_Error( 'selection', __( 'Every selected ID must be an editable published Open course with consistent settings. No courses were changed.', 'vital-addons-for-learndash' ) );
				}
				$job['items'][ $id ] = array(
					'before'     => $snapshot,
					'state'      => 'pending',
					'changed_at' => 0,
				);
			}
			if ( get_user_meta( get_current_user_id(), self::meta_key(), true ) !== $job && ! update_user_meta( get_current_user_id(), self::meta_key(), $job ) ) {
				return new WP_Error( 'storage', __( 'Could not save the preview. Nothing was changed.', 'vital-addons-for-learndash' ) );
			}
			return $this->public_job( $job );
		}
		if ( empty( $job['token'] ) || ! isset( $input['token'] ) || ! is_string( $input['token'] ) || ! hash_equals( $job['token'], $input['token'] ) ) {
			return new WP_Error( 'stale', __( 'This preview is stale or belongs to another session. Reload the operation.', 'vital-addons-for-learndash' ) );
		}
		if ( ! isset( $input['confirm'] ) || 'yes' !== $input['confirm'] ) {
			return new WP_Error( 'confirm', __( 'Explicit confirmation is required.', 'vital-addons-for-learndash' ) );
		}
		if ( 'clear' === $operation ) {
			$this->remove_markers( $job );
			delete_user_meta( get_current_user_id(), self::meta_key() );
			return $this->public_job( array() );
		}
		if ( ! in_array( $operation, array( 'apply', 'rollback' ), true ) ) {
			return new WP_Error( 'command', __( 'Unknown operation.', 'vital-addons-for-learndash' ) );
		}
		if ( ! $this->transactional_storage() ) {
			return new WP_Error( 'storage', __( 'This tool requires InnoDB post and user metadata tables for atomic changes and rollback.', 'vital-addons-for-learndash' ) );
		}
		foreach ( $this->next_batch( $job, $operation ) as $id ) {
			$result = $this->change_one( $job, (int) $id, $operation );
			if ( is_wp_error( $result ) ) {
				// Record the failed course so the next batch moves past it instead
				// of retrying the same course (and blocking all later ones) forever.
				$this->record_failure( $job, (int) $id, $operation );
				return $result;
			}
			$job = $result;
		}
		return $this->public_job( $job );
	}

	/**
	 * Choose up to one batch of course IDs.
	 *
	 * Rollback restores every still-applied course before it re-checks earlier
	 * conflicts, and re-checks conflicts oldest-first. Previously a block of ten
	 * or more conflicts at the start of the journal filled every batch, so the
	 * remaining applied courses could never be rolled back.
	 *
	 * @param array  $job Journal.
	 * @param string $operation apply or rollback.
	 * @return array<int>
	 */
	private function next_batch( array $job, $operation ) {
		$states = array( 'pending' );
		if ( 'rollback' === $operation ) {
			$states = array( 'rollback-conflict' );
			foreach ( $job['items'] as $item ) {
				if ( 'applied' === $item['state'] ) {
					$states = array( 'applied' );
					break;
				}
			}
		}

		$candidates = array();
		foreach ( $job['items'] as $id => $item ) {
			if ( in_array( $item['state'], $states, true ) ) {
				$candidates[ (int) $id ] = isset( $item['changed_at'] ) ? (int) $item['changed_at'] : 0;
			}
		}
		if ( array( 'rollback-conflict' ) === $states ) {
			asort( $candidates );
		}

		return array_slice( array_keys( $candidates ), 0, self::BATCH_SIZE );
	}

	/**
	 * Persist a failed item's safe state outside the rolled-back transaction.
	 * A failed apply leaves the course Open (skipped); a failed rollback leaves
	 * it Closed (conflict, retried after the remaining courses).
	 *
	 * @param array  $job Journal before the failed item.
	 * @param int    $id Course ID.
	 * @param string $operation apply or rollback.
	 * @return void
	 */
	private function record_failure( array $job, $id, $operation ) {
		if ( ! isset( $job['items'][ $id ] ) ) {
			return;
		}
		$job['items'][ $id ]['state']      = 'apply' === $operation ? 'skipped' : 'rollback-conflict';
		$job['items'][ $id ]['changed_at'] = time();
		wp_cache_delete( get_current_user_id(), 'user_meta' );
		update_user_meta( get_current_user_id(), self::meta_key(), $job );
	}

	/**
	 * Remove this operation's markers when its history is cleared.
	 *
	 * @param array $job Journal.
	 * @return void
	 */
	private function remove_markers( array $job ) {
		if ( empty( $job['token'] ) || empty( $job['items'] ) || ! is_array( $job['items'] ) ) {
			return;
		}
		foreach ( array_keys( $job['items'] ) as $id ) {
			if ( (string) get_post_meta( (int) $id, self::MARKER_META, true ) === (string) $job['token'] ) {
				self::$writing = true;
				try {
					delete_post_meta( (int) $id, self::MARKER_META );
				} finally {
					self::$writing = false;
				}
			}
		}
	}

	/** @param int $id Course. @return bool */
	private function editable_course( $id ) {
		return 'sfwd-courses' === get_post_type( $id ) && 'publish' === get_post_status( $id ) && current_user_can( 'edit_post', $id );
	}

	/**
	 * @param int   $id   Course ID.
	 * @param array $main Full settings for this transaction only, never persisted in the journal.
	 * @return array
	 */
	private function snapshot( $id, &$main = array() ) {
		$main_rows  = get_post_meta( $id, '_sfwd-courses', false );
		$index_rows = get_post_meta( $id, '_ld_price_type', false );
		$main       = count( $main_rows ) === 1 && is_array( $main_rows[0] ) ? $main_rows[0] : array();
		$mode       = isset( $main['sfwd-courses_course_price_type'] ) ? $main['sfwd-courses_course_price_type'] : '';
		return array(
			'mode'         => $mode,
			'index_exists' => count( $index_rows ) > 0,
			'index'        => count( $index_rows ) === 1 ? $index_rows[0] : '',
			'valid'        => count( $main_rows ) === 1 && count( $index_rows ) <= 1 && is_string( $mode ) && ( ! $index_rows || $index_rows[0] === $mode ),
		);
	}

	/**
	 * LearnDash rewrites the entire settings row on a mode change. Its writer
	 * reads unslashed values, but WordPress unslashes them again on update.
	 * Supply a slashed copy for just that first read. Subsequent reads, including
	 * those in update hooks, must see the actual database values.
	 *
	 * @param int    $id       Locked course ID.
	 * @param array $settings Current settings, including edits since preview.
	 * @return callable|null
	 */
	private function slashed_settings_filter( $id, array $settings ) {
		$slashed = wp_slash( $settings );
		if ( $slashed === $settings ) {
			return null;
		}

		$used = false;
		return static function ( $value, $post_id, $key, $single ) use ( $id, $slashed, &$used ) {
			if ( $used || $id !== (int) $post_id || '_sfwd-courses' !== $key || ! $single ) {
				return $value;
			}
			$used = true;
			// Respect any earlier metadata override. Verification below rejects drift.
			return null === $value ? array( $slashed ) : $value;
		};
	}

	/** @return bool */
	private function transactional_storage() {
		global $wpdb;
		foreach ( array( $wpdb->postmeta, $wpdb->usermeta ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify transaction support before any content write.
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
			if ( ! is_array( $status ) || ! isset( $status['Engine'] ) || 'innodb' !== strtolower( $status['Engine'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** @param array $job Journal. @param int $id Course. @param string $operation Direction. @return array|WP_Error */
	private function change_one( array $job, $id, $operation ) {
		if ( ! function_exists( 'learndash_update_setting' ) ) {
			return new WP_Error( 'dependency', __( 'The LearnDash settings API is unavailable.', 'vital-addons-for-learndash' ) );
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Row locks and the native write plus journal commit must share a transaction.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'transaction', __( 'Could not start a safe database transaction.', 'vital-addons-for-learndash' ) );
		}
		try {
			if ( false === $wpdb->query( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $id ) ) ) {
				throw new \RuntimeException( 'lock' );
			}
			wp_cache_delete( $id, 'post_meta' );
			clean_post_cache( $id );
			$current  = $this->snapshot( $id, $settings );
			$before   = $job['items'][ $id ]['before'];
			$expected = 'apply' === $operation ? $before : array(
				'mode'         => 'closed',
				'index_exists' => true,
				'index'        => 'closed',
				'valid'        => true,
			);
			// A course closed by this operation carries its token. If anyone
			// changed the access mode since (even back to Closed), the marker is
			// gone and rollback reports a conflict instead of overwriting it.
			// Journals written before markers existed skip this check.
			$marker_intact = 'apply' === $operation
				|| empty( $job['items'][ $id ]['marker'] )
				|| (string) get_post_meta( $id, self::MARKER_META, true ) === (string) $job['token'];
			if ( ! $this->editable_course( $id ) || $current !== $expected || ! $marker_intact ) {
				$job['items'][ $id ]['state'] = 'apply' === $operation ? 'skipped' : 'rollback-conflict';
			} else {
				$target        = 'apply' === $operation ? 'closed' : 'open';
				$read          = $this->slashed_settings_filter( $id, $settings );
				self::$writing = true;
				try {
					if ( null !== $read ) {
						add_filter( 'get_post_metadata', $read, PHP_INT_MAX, 4 );
					}
					learndash_update_setting( $id, 'course_price_type', $target );
					if ( 'rollback' === $operation && ! $before['index_exists'] ) {
						delete_post_meta( $id, '_ld_price_type' );
					}
					if ( 'apply' === $operation ) {
						update_post_meta( $id, self::MARKER_META, (string) $job['token'] );
					} else {
						delete_post_meta( $id, self::MARKER_META );
					}
				} finally {
					self::$writing = false;
					if ( null !== $read ) {
						remove_filter( 'get_post_metadata', $read, PHP_INT_MAX );
					}
				}
				wp_cache_delete( $id, 'post_meta' );
				$after = $this->snapshot( $id, $saved );
				$want  = 'apply' === $operation ? array(
					'mode'         => 'closed',
					'index_exists' => true,
					'index'        => 'closed',
					'valid'        => true,
				) : $before;
				$settings['sfwd-courses_course_price_type'] = $target;
				$expected_marker = 'apply' === $operation ? (string) $job['token'] : '';
				if ( $after !== $want || $saved !== $settings || get_post_meta( $id, self::MARKER_META, true ) !== $expected_marker ) {
					throw new \RuntimeException( 'verification' );
				}
				$job['items'][ $id ]['state'] = 'apply' === $operation ? 'applied' : 'rolled-back';
				if ( 'apply' === $operation ) {
					$job['items'][ $id ]['marker'] = true;
				}
			}
			$job['items'][ $id ]['changed_at'] = time();
			if ( get_user_meta( get_current_user_id(), self::meta_key(), true ) !== $job && ! update_user_meta( get_current_user_id(), self::meta_key(), $job ) ) {
				throw new \RuntimeException( 'journal' );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'commit' );
			}
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			unset( $error );
			return new WP_Error( 'write_failed', __( 'A write could not be verified. This batch item was rolled back. Reload the journal before continuing.', 'vital-addons-for-learndash' ) );
		} finally {
			clean_post_cache( $id );
			wp_cache_delete( get_current_user_id(), 'user_meta' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $job;
	}

	/** @param array $job Stored journal. @return array */
	private function public_job( array $job ) {
		$rows = array();
		foreach ( isset( $job['items'] ) ? $job['items'] : array() as $id => $item ) {
			$rows[] = array(
				'id'         => (int) $id,
				'title'      => get_the_title( $id ),
				'from'       => 'open',
				'to'         => 'closed',
				'state'      => $item['state'],
				'changed_at' => $item['changed_at'],
			);
		}
		return array(
			'token'      => isset( $job['token'] ) ? $job['token'] : '',
			'created_at' => isset( $job['created_at'] ) ? $job['created_at'] : 0,
			'items'      => $rows,
		);
	}

	/** Render inside the existing settings modal, never as a nested form. @return void */
	public static function render_tool() {
		?>
		<div class="lmscfp-bulk-access" data-bulk-access data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'lmscfp_bulk_access' ) ); ?>">
			<p class="lmscfp-settings-callout lmscfp-settings-callout--warning"><?php esc_html_e( 'Enable and save this module first. This tool changes selected Open courses to Closed, which can remove public access. Each request processes at most 10 courses. Preview does not change courses. Bulk actions are immediate: the page’s Undo button does not reverse them. Use Roll back here instead.', 'vital-addons-for-learndash' ); ?></p>
			<div class="lmscfp-field"><label for="lmscfp-bulk-course-ids"><?php esc_html_e( 'Course IDs', 'vital-addons-for-learndash' ); ?></label><input id="lmscfp-bulk-course-ids" type="text" data-bulk-ids placeholder="123, 456" maxlength="1200"><p class="description"><?php esc_html_e( 'Choose 1–100 published Open courses. Find IDs in the course editor URL. No automatic all-course selection.', 'vital-addons-for-learndash' ); ?></p></div>
			<p><button type="button" class="button" data-bulk-operation="preview"><?php esc_html_e( 'Preview changes', 'vital-addons-for-learndash' ); ?></button> <button type="button" class="button" data-bulk-operation="status"><?php esc_html_e( 'Load saved operation', 'vital-addons-for-learndash' ); ?></button></p>
			<p data-bulk-status role="status" aria-live="polite"></p>
			<div data-bulk-results tabindex="0" aria-label="<?php esc_attr_e( 'Operation results', 'vital-addons-for-learndash' ); ?>"></div>
			<label><input type="checkbox" data-bulk-confirm> <?php esc_html_e( 'I have reviewed the courses and confirm the action selected below.', 'vital-addons-for-learndash' ); ?></label>
			<p><button type="button" class="button button-primary" data-bulk-operation="apply" disabled><?php esc_html_e( 'Apply next batch', 'vital-addons-for-learndash' ); ?></button> <button type="button" class="button" data-bulk-operation="rollback" disabled><?php esc_html_e( 'Roll back next batch', 'vital-addons-for-learndash' ); ?></button></p>
			<p><?php esc_html_e( 'Rollback restores only this operation’s access-mode changes and skips courses whose access settings changed afterwards. Other course settings are preserved. Purge page caches after applying or rolling back.', 'vital-addons-for-learndash' ); ?></p>
			<p><button type="button" class="button" data-bulk-operation="clear" disabled><?php esc_html_e( 'Clear history and lose rollback', 'vital-addons-for-learndash' ); ?></button></p>
		</div>
		<?php
	}
}
