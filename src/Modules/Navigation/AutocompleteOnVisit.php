<?php
/**
 * Autocomplete lessons and topics on an eligible front-end visit.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\ProgressWriteGuard;
use LMSCrafter\FeaturePack\Support\ReadOnlyCourseAccess;

defined( 'ABSPATH' ) || exit;

final class AutocompleteOnVisit implements ModuleInterface {
	private const META_KEY     = '_lmscfp_autocomplete_on_visit';
	private const NONCE_ACTION = 'lmscfp_autocomplete_on_visit_override';
	private const NONCE_NAME   = 'lmscfp_autocomplete_on_visit_nonce';

	/** @var array<string,bool> */
	private $settings;
	/** @var bool */
	private $registered = false;
	/** @var ReadOnlyCourseAccess */
	private $access;

	public function __construct( array $settings, ?ReadOnlyCourseAccess $access = null ) {
		$this->settings = array(
			'autocomplete_lessons' => ! empty( $settings['autocomplete_lessons'] ),
			'autocomplete_topics'  => ! empty( $settings['autocomplete_topics'] ),
		);
		$this->access   = null !== $access ? $access : new ReadOnlyCourseAccess();
	}

	/**
	 * Register narrowly scoped runtime and editor hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		add_action( 'wp', array( $this, 'process_frontend_visit_action' ), 20 );
		add_filter( 'learndash_mark_complete', array( $this, 'hide_mark_complete' ), 20, 2 );
		add_action( 'add_meta_boxes_sfwd-lessons', array( $this, 'add_override_meta_box' ) );
		add_action( 'add_meta_boxes_sfwd-topic', array( $this, 'add_override_meta_box' ) );
		add_action( 'save_post_sfwd-lessons', array( $this, 'save_override' ), 10, 2 );
		add_action( 'save_post_sfwd-topic', array( $this, 'save_override' ), 10, 2 );
		$this->registered = true;
	}

	/**
	 * WordPress action adapter for the testable visit decision.
	 *
	 * @return void
	 */
	public function process_frontend_visit_action() {
		$this->process_frontend_visit();
	}

	/**
	 * Complete the current eligible step through LearnDash's canonical API.
	 *
	 * @return bool Whether LearnDash completed the step during this call.
	 */
	public function process_frontend_visit() {
		$step = $this->current_request_step();

		if ( ! $step ) {
			return false;
		}

		return $this->complete_step( $step );
	}

	/**
	 * Complete one explicitly supplied step after all safety checks.
	 *
	 * Kept public so the progress-writing boundary can be integration tested without
	 * pretending a CLI process is a browser request.
	 *
	 * @param \WP_Post $step Lesson or topic post.
	 * @return bool Whether LearnDash completed the step during this call.
	 */
	public function complete_step( $step ) {
		if (
			! is_a( $step, 'WP_Post' )
			|| 'publish' !== $step->post_status
			|| ( function_exists( 'post_password_required' ) && post_password_required( $step ) )
			|| ! $this->is_enabled_for_step( $step->ID, $step->post_type )
		) {
			return false;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! function_exists( 'learndash_get_course_id' ) ) {
			return false;
		}

		return ProgressWriteGuard::run(
			$user_id,
			function () use ( $step, $user_id ) {
				return $this->complete_locked_step( $step, $user_id );
			}
		);
	}

	/**
	 * Recheck the learner and step after waiting for any cooperating writer.
	 *
	 * @param \WP_Post $step Requested step.
	 * @param int      $user_id Learner whose progress lock is held.
	 * @return bool
	 */
	private function complete_locked_step( $step, $user_id ) {
		if ( get_current_user_id() !== $user_id || 'publish' !== $step->post_status
			|| ( function_exists( 'post_password_required' ) && post_password_required( $step ) )
			|| ! $this->is_enabled_for_step( $step->ID, $step->post_type ) ) {
			return false;
		}
		$course_id = absint( learndash_get_course_id( $step->ID ) );
		if (
			$course_id <= 0
			|| ! $this->step_belongs_to_course( $step->ID, $course_id, $step->post_type )
			|| ! function_exists( 'sfwd_lms_has_access' )
			|| ! sfwd_lms_has_access( $course_id, $user_id )
			// Enrollment alone is not enough: a drip-scheduled step that is not
			// released yet, or a course whose prerequisites are unmet, must not
			// be completed just because its URL was opened.
			|| ! $this->access->is_step_released( $step->ID, $course_id, $user_id )
			|| ! $this->access->prerequisites_met( $course_id, $user_id )
		) {
			return false;
		}

		if ( $this->is_complete( $step, $user_id, $course_id ) || ! function_exists( 'learndash_process_mark_complete' ) ) {
			return false;
		}

		return (bool) learndash_process_mark_complete( $user_id, $step->ID, false, $course_id );
	}

	/**
	 * Remove only the Mark Complete form for the current automatically managed step.
	 *
	 * @param string   $html Existing LearnDash form HTML.
	 * @param \WP_Post $step Step being rendered.
	 * @return string
	 */
	public function hide_mark_complete( $html, $step ) {
		$current_step = $this->current_request_step();

		if (
			! is_a( $step, 'WP_Post' )
			|| ! $current_step
			|| (int) $current_step->ID !== (int) $step->ID
			|| ( function_exists( 'post_password_required' ) && post_password_required( $step ) )
			|| ! $this->is_enabled_for_step( $step->ID, $step->post_type )
		) {
			return $html;
		}

		$user_id   = get_current_user_id();
		$course_id = function_exists( 'learndash_get_course_id' ) ? absint( learndash_get_course_id( $step->ID ) ) : 0;

		if (
			$user_id <= 0
			|| $course_id <= 0
			|| ! $this->step_belongs_to_course( $step->ID, $course_id, $step->post_type )
			|| ! function_exists( 'sfwd_lms_has_access' )
			|| ! sfwd_lms_has_access( $course_id, $user_id )
			|| ! $this->is_complete( $step, $user_id, $course_id )
		) {
			return $html;
		}

		return '';
	}

	/**
	 * Resolve the per-step override followed by the module defaults.
	 *
	 * @param int    $post_id Step ID.
	 * @param string $post_type Step post type.
	 * @return bool
	 */
	public function is_enabled_for_step( $post_id, $post_type ) {
		if ( ! in_array( $post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true ) ) {
			return false;
		}

		$override = sanitize_key( (string) get_post_meta( absint( $post_id ), self::META_KEY, true ) );
		if ( 'enabled' === $override ) {
			return true;
		}

		if ( 'disabled' === $override ) {
			return false;
		}

		return 'sfwd-lessons' === $post_type
			? $this->settings['autocomplete_lessons']
			: $this->settings['autocomplete_topics'];
	}

	/**
	 * Add a compact side-panel override to lesson and topic editors.
	 *
	 * @param \WP_Post $post Current step.
	 * @return void
	 */
	public function add_override_meta_box( $post ) {
		if ( ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true ) ) {
			return;
		}

		add_meta_box(
			'lmscfp-autocomplete-on-visit',
			__( 'Vital Addons Autocomplete', 'vital-addons-for-learndash' ),
			array( $this, 'render_override_meta_box' ),
			$post->post_type,
			'side',
			'default',
			array( '__block_editor_compatible_meta_box' => true )
		);
	}

	/**
	 * Render the step-level override field.
	 *
	 * @param \WP_Post $post Current step.
	 * @return void
	 */
	public function render_override_meta_box( $post ) {
		$value          = sanitize_key( (string) get_post_meta( $post->ID, self::META_KEY, true ) );
		$value          = in_array( $value, array( 'enabled', 'disabled' ), true ) ? $value : 'inherit';
		$global_enabled = $this->is_global_enabled( $post->post_type );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<p>
			<label for="lmscfp-autocomplete-on-visit-override"><strong><?php esc_html_e( 'Completion on visit', 'vital-addons-for-learndash' ); ?></strong></label>
		</p>
		<select id="lmscfp-autocomplete-on-visit-override" name="lmscfp_autocomplete_on_visit_override" class="widefat">
			<option value="inherit" <?php selected( 'inherit', $value ); ?>>
				<?php
				echo esc_html(
					$global_enabled
						? __( 'Use global setting — enabled', 'vital-addons-for-learndash' )
						: __( 'Use global setting — disabled', 'vital-addons-for-learndash' )
				);
				?>
			</option>
			<option value="enabled" <?php selected( 'enabled', $value ); ?>><?php esc_html_e( 'Always enable for this step', 'vital-addons-for-learndash' ); ?></option>
			<option value="disabled" <?php selected( 'disabled', $value ); ?>><?php esc_html_e( 'Never enable for this step', 'vital-addons-for-learndash' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'LearnDash still enforces access, progression, quizzes, assignments, timers, videos, and external-step rules.', 'vital-addons-for-learndash' ); ?></p>
		<?php
	}

	/**
	 * Save an allowlisted per-step override.
	 *
	 * @param int      $post_id Step ID.
	 * @param \WP_Post $post Step post.
	 * @return void
	 */
	public function save_override( $post_id, $post ) {
		if (
			! is_a( $post, 'WP_Post' )
			|| ! in_array( $post->post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
			|| ! isset( $_POST[ self::NONCE_NAME ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_revision( $post_id )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return;
		}

		$value = isset( $_POST['lmscfp_autocomplete_on_visit_override'] )
			? sanitize_key( wp_unslash( $_POST['lmscfp_autocomplete_on_visit_override'] ) )
			: 'inherit';

		if ( in_array( $value, array( 'enabled', 'disabled' ), true ) ) {
			update_post_meta( $post_id, self::META_KEY, $value );
			return;
		}

		delete_post_meta( $post_id, self::META_KEY );
	}

	/**
	 * Return the current canonical lesson/topic or false for non-page contexts.
	 *
	 * @return \WP_Post|false
	 */
	private function current_request_step() {
		if (
			is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() )
			|| is_feed()
			|| is_embed()
			|| is_preview()
			|| $this->is_speculative_request()
			|| ! is_singular( array( 'sfwd-lessons', 'sfwd-topic' ) )
		) {
			return false;
		}

		$step = get_queried_object();
		if (
			! is_a( $step, 'WP_Post' )
			|| 'publish' !== $step->post_status
			|| ! in_array( $step->post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true )
		) {
			return false;
		}

		return $step;
	}

	/**
	 * Browsers prefetch or prerender links a learner merely hovers (instant.page,
	 * Speculation Rules, link prefetch). Those requests carry the learner's
	 * cookies but are not visits, so they must never complete a step.
	 *
	 * @return bool
	 */
	private function is_speculative_request() {
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' ) as $header ) {
			if ( ! isset( $_SERVER[ $header ] ) || ! is_scalar( $_SERVER[ $header ] ) ) {
				continue;
			}
			$value = strtolower( sanitize_text_field( wp_unslash( (string) $_SERVER[ $header ] ) ) );
			if ( false !== strpos( $value, 'prefetch' ) || false !== strpos( $value, 'prerender' ) || false !== strpos( $value, 'preview' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check completion without triggering any write.
	 *
	 * @param \WP_Post $step Step post.
	 * @param int      $user_id User ID.
	 * @param int      $course_id Course ID.
	 * @return bool
	 */
	private function is_complete( $step, $user_id, $course_id ) {
		if ( 'sfwd-lessons' === $step->post_type && function_exists( 'learndash_is_lesson_complete' ) ) {
			return (bool) learndash_is_lesson_complete( $user_id, $step->ID, $course_id );
		}

		if ( 'sfwd-topic' === $step->post_type && function_exists( 'learndash_is_topic_complete' ) ) {
			return (bool) learndash_is_topic_complete( $user_id, $step->ID, $course_id );
		}

		return false;
	}

	/**
	 * Prove the current lesson/topic belongs to the exact resolved course.
	 *
	 * This prevents a Shared Course Steps or forged course context from writing a
	 * step into an unrelated course's progress record.
	 *
	 * @param int    $step_id Step ID.
	 * @param int    $course_id Course ID.
	 * @param string $post_type Step post type.
	 * @return bool
	 */
	private function step_belongs_to_course( $step_id, $course_id, $post_type ) {
		if (
			'sfwd-courses' !== get_post_type( $course_id )
			|| 'publish' !== get_post_status( $course_id )
			|| ! function_exists( 'learndash_get_course_steps' )
		) {
			return false;
		}

		$steps = learndash_get_course_steps( absint( $course_id ), array( (string) $post_type ) );
		if ( ! is_array( $steps ) ) {
			return false;
		}

		return in_array( absint( $step_id ), array_map( 'absint', $steps ), true );
	}

	/**
	 * Resolve one post type's global default.
	 *
	 * @param string $post_type Step post type.
	 * @return bool
	 */
	private function is_global_enabled( $post_type ) {
		return 'sfwd-lessons' === $post_type
			? $this->settings['autocomplete_lessons']
			: $this->settings['autocomplete_topics'];
	}
}
