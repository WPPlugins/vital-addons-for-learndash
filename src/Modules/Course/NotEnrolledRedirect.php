<?php
/**
 * Per-course redirects for visitors without current LearnDash access.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\RedirectPolicy;

defined( 'ABSPATH' ) || exit;

final class NotEnrolledRedirect implements ModuleInterface {
	private const META_KEY           = '_lmscfp_not_enrolled_redirect';
	private const NONCE_ACTION       = 'lmscfp_not_enrolled_redirect';
	private const NONCE_NAME         = 'lmscfp_not_enrolled_redirect_nonce';
	private const LEARNDASH_METABOX  = 'learndash-course-display-content-settings';
	private const FIELD_NAME         = 'lmscfp_not_enrolled_destination';
	private const MAX_REDIRECT_CHAIN = 20;

	/** @var RedirectPolicy */
	private $policy;

	/**
	 * @param array $settings Reserved for future module-wide settings.
	 */
	public function __construct( array $settings = array() ) {
		unset( $settings );
		$this->policy = new RedirectPolicy();
	}

	/**
	 * Register the canonical front-end redirect and the course editor field.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'redirect_current_course_action' ), 20 );
		add_filter( 'learndash_settings_fields', array( $this, 'add_course_settings_field' ), 20, 2 );
		add_action( 'add_meta_boxes_sfwd-courses', array( $this, 'add_course_meta_box' ) );
		add_action( 'save_post_sfwd-courses', array( $this, 'save_destination' ), 10, 2 );
	}

	/**
	 * WordPress action adapter for the testable redirect decision.
	 *
	 * @return void
	 */
	public function redirect_current_course_action() {
		$this->redirect_current_course();
	}

	/**
	 * Redirect a canonical course request when LearnDash denies current access.
	 *
	 * @return bool False when no redirect was sent or WordPress rejected it.
	 */
	public function redirect_current_course() {
		$course = $this->current_request_course();
		if ( ! $course ) {
			return false;
		}

		$destination = $this->resolve_destination( $course );
		if ( '' === $destination ) {
			return false;
		}

		// In a normal web request WordPress cannot send a usable Location header
		// after output has started. Preserve native course rendering instead of
		// terminating the response without a redirect. CLI is retained for the
		// rollback-only integration harness and never serves this front-end route.
		if ( 'cli' !== PHP_SAPI && headers_sent() ) {
			return false;
		}

		PrivateResponse::send_headers();
		$redirected = wp_safe_redirect( $destination, 302, 'Vital Addons for LearnDash' );

		if ( $redirected ) {
			exit;
		}

		return false;
	}

	/**
	 * Resolve a safe destination for the current visitor without sending headers.
	 *
	 * @param \WP_Post $course Course being viewed.
	 * @return string Empty when native course output must remain in place.
	 */
	public function resolve_destination( $course ) {
		if ( ! is_a( $course, 'WP_Post' ) || 'sfwd-courses' !== $course->post_type || 'publish' !== $course->post_status ) {
			return '';
		}

		// Normalize cheaply first. Loop traversal is deliberately deferred until
		// after the administrator and access exits so authorized views do not pay
		// for as many as twenty unrelated course/meta lookups.
		$destination = $this->policy->normalize( get_post_meta( $course->ID, self::META_KEY, true ) );
		if ( '' === $destination ) {
			return '';
		}

		$user_id = get_current_user_id();
		if (
			( $user_id > 0 && current_user_can( 'manage_options' ) )
			|| ( $user_id > 0 && function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) )
		) {
			return '';
		}

		if ( $this->visitor_has_course_access( $course->ID, $user_id ) ) {
			return '';
		}

		$should_apply = (bool) apply_filters(
			'lmscfp_not_enrolled_redirect_should_apply',
			true,
			$course->ID,
			$user_id,
			$destination
		);
		if ( ! $should_apply ) {
			return '';
		}

		$destination = apply_filters(
			'lmscfp_not_enrolled_redirect_url',
			$destination,
			$course->ID,
			$user_id
		);

		return $this->safe_course_destination( $destination, $course->ID );
	}

	/**
	 * Add one compact, native course-editor panel.
	 *
	 * @param \WP_Post $post Current course.
	 * @return void
	 */
	public function add_course_meta_box( $post ) {
		if (
			! is_a( $post, 'WP_Post' )
			|| 'sfwd-courses' !== $post->post_type
			|| class_exists( '\LearnDash_Theme_Register' )
			|| class_exists( '\LearnDash_Settings_Metabox_Course_Display_Content' )
		) {
			return;
		}

		add_meta_box(
			'lmscfp-not-enrolled-redirect',
			__( 'Vital Addons Redirect', 'vital-addons-for-learndash' ),
			array( $this, 'render_course_meta_box' ),
			'sfwd-courses',
			'side',
			'default',
			array( '__block_editor_compatible_meta_box' => true )
		);
	}

	/**
	 * Add the destination to LearnDash's visible course Settings tab.
	 *
	 * Current LearnDash hides ordinary course side meta boxes behind its tab
	 * controller. The documented Settings-field filter keeps this control inside
	 * Display and Content Options, alongside Uncanny's established placement,
	 * while the native meta box above remains a fallback for older releases.
	 *
	 * @param array  $fields Current LearnDash settings fields.
	 * @param string $metabox_key LearnDash settings-metabox key.
	 * @return array
	 */
	public function add_course_settings_field( $fields, $metabox_key ) {
		global $post;

		if (
			! is_array( $fields )
			|| self::LEARNDASH_METABOX !== $metabox_key
			|| ! is_a( $post, 'WP_Post' )
			|| 'sfwd-courses' !== $post->post_type
		) {
			return $fields;
		}

		$fields[ self::FIELD_NAME ] = array(
			'name'        => self::FIELD_NAME,
			'label'       => __( 'Vital Addons: Not-enrolled destination', 'vital-addons-for-learndash' ),
			'type'        => 'text',
			'help_text'   => __( 'Same-site full URL or root-relative path. Leave blank to keep LearnDash’s native course page. Purge any cached course page after changing this value.', 'vital-addons-for-learndash' ),
			'placeholder' => '/course-sales/',
			'default'     => '',
			'value'       => $this->policy->normalize( get_post_meta( $post->ID, self::META_KEY, true ) ),
		);

		return $fields;
	}

	/**
	 * Render the per-course same-site destination field.
	 *
	 * @param \WP_Post $post Current course.
	 * @return void
	 */
	public function render_course_meta_box( $post ) {
		$value = $this->policy->normalize( get_post_meta( $post->ID, self::META_KEY, true ) );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<p>
			<label for="lmscfp-not-enrolled-destination"><strong><?php esc_html_e( 'Not-enrolled destination', 'vital-addons-for-learndash' ); ?></strong></label>
		</p>
		<input
			type="text"
			id="lmscfp-not-enrolled-destination"
			name="lmscfp_not_enrolled_destination"
			class="widefat"
			value="<?php echo esc_attr( $value ); ?>"
			placeholder="/course-sales/"
		>
		<p class="description"><?php esc_html_e( 'Same-site full URL or path. Visitors stay on this course when the field is blank or LearnDash grants access. Purge any cached course page after changing this value.', 'vital-addons-for-learndash' ); ?></p>
		<?php
	}

	/**
	 * Save one validated course destination.
	 *
	 * @param int      $post_id Course ID.
	 * @param \WP_Post $post Course post.
	 * @return void
	 */
	public function save_destination( $post_id, $post ) {
		if (
			! is_a( $post, 'WP_Post' )
			|| 'sfwd-courses' !== $post->post_type
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_revision( $post_id )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return;
		}

		if (
			absint( $post_id ) !== (int) $post->ID
			|| 'sfwd-courses' !== get_post_type( $post_id )
		) {
			return;
		}

		$submitted = $this->submitted_destination();
		if ( null === $submitted ) {
			return;
		}

		$previous = $this->policy->normalize( get_post_meta( $post_id, self::META_KEY, true ) );

		if ( '' === $submitted ) {
			if ( '' !== $previous ) {
				delete_post_meta( $post_id, self::META_KEY );
				$this->announce_destination_change( $post_id, $previous, '' );
			}
			return;
		}

		$value = $this->safe_course_destination( $submitted, $post_id );
		if ( '' === $value || $value === $previous ) {
			// Invalid input is ignored instead of silently deleting a previously
			// valid destination. The normalized saved value remains visible after
			// the editor reloads, making the rejected change apparent.
			return;
		}

		update_post_meta( $post_id, self::META_KEY, $value );
		$this->announce_destination_change( $post_id, $previous, $value );
	}

	/**
	 * Read a destination from either the current LearnDash Settings form or the
	 * legacy native fallback panel, verifying the nonce owned by that form.
	 *
	 * @return string|null Sanitized text, including an intentional blank; null
	 *                     when the request is missing, malformed, or untrusted.
	 */
	private function submitted_destination() {
		if ( isset( $_POST[ self::LEARNDASH_METABOX ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The array is unslashed here, structurally validated next, and each accepted scalar is sanitized only after the scoped nonce passes.
			$settings = wp_unslash( $_POST[ self::LEARNDASH_METABOX ] );
			if (
				! is_array( $settings )
				|| ! isset( $settings['nonce'], $settings[ self::FIELD_NAME ] )
				|| ! is_string( $settings['nonce'] )
				|| ! is_string( $settings[ self::FIELD_NAME ] )
				|| ! wp_verify_nonce( sanitize_text_field( $settings['nonce'] ), self::LEARNDASH_METABOX )
			) {
				return null;
			}

			// safe_course_destination() validates the URL after the explicit blank check.
			return trim( $settings[ self::FIELD_NAME ] );
		}

		if (
			! isset( $_POST[ self::NONCE_NAME ], $_POST[ self::FIELD_NAME ] )
			|| ! is_string( $_POST[ self::NONCE_NAME ] )
			|| ! is_string( $_POST[ self::FIELD_NAME ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION )
		) {
			return null;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by safe_course_destination() without stripping percent escapes.
		return trim( wp_unslash( $_POST[ self::FIELD_NAME ] ) );
	}

	/**
	 * Resolve a published canonical course request and reject non-page contexts.
	 *
	 * @return \WP_Post|false
	 */
	private function current_request_course() {
		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';

		if (
			! in_array( $method, array( 'GET', 'HEAD' ), true )
			|| is_admin()
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| is_feed()
			|| is_embed()
			|| is_preview()
			|| ! is_singular( 'sfwd-courses' )
		) {
			return false;
		}

		$course = get_queried_object();
		if ( ! is_a( $course, 'WP_Post' ) || 'sfwd-courses' !== $course->post_type || 'publish' !== $course->post_status ) {
			return false;
		}

		return $course;
	}

	/**
	 * Normalize a destination and reject direct or cross-course redirect loops.
	 *
	 * @param string $destination Candidate destination.
	 * @param int    $course_id Course ID.
	 * @return string
	 */
	private function safe_course_destination( $destination, $course_id ) {
		$destination = $this->policy->normalize( $destination );
		if ( '' === $destination || $this->creates_course_redirect_cycle( $destination, $course_id ) ) {
			return '';
		}

		return $destination;
	}

	/**
	 * Follow configured course destinations far enough to reject a direct loop,
	 * a multi-course cycle, or an unreasonably deep chain. Non-course targets and
	 * courses without their own destination end the chain safely.
	 *
	 * @param string $destination Normalized destination.
	 * @param int    $course_id Source course ID.
	 * @return bool
	 */
	private function creates_course_redirect_cycle( $destination, $course_id ) {
		$course_id = absint( $course_id );
		if ( $this->points_to_course( $destination, $course_id ) ) {
			return true;
		}

		$visited   = array( $course_id => true );
		$candidate = $destination;

		for ( $depth = 0; $depth < self::MAX_REDIRECT_CHAIN; ++$depth ) {
			$target_id = $this->course_id_from_destination( $candidate );
			if ( $target_id <= 0 || 'sfwd-courses' !== get_post_type( $target_id ) ) {
				return false;
			}

			if ( isset( $visited[ $target_id ] ) ) {
				return true;
			}
			$visited[ $target_id ] = true;

			$candidate = $this->policy->normalize( get_post_meta( $target_id, self::META_KEY, true ) );
			if ( '' === $candidate ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Detect a canonical URL or path that resolves back to the source course.
	 *
	 * @param string $destination Normalized destination.
	 * @param int    $course_id Source course ID.
	 * @return bool
	 */
	private function points_to_course( $destination, $course_id ) {
		$target_id = $this->course_id_from_destination( $destination );
		if ( $target_id > 0 ) {
			return absint( $course_id ) === $target_id;
		}

		$course_url = $this->policy->normalize( get_permalink( $course_id ) );
		if ( '' === $course_url ) {
			return false;
		}

		$destination_path = '/' . trim( (string) wp_parse_url( $destination, PHP_URL_PATH ), '/' );
		$course_path      = '/' . trim( (string) wp_parse_url( $course_url, PHP_URL_PATH ), '/' );
		$home_path        = '/' . trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

		// Plain custom-post-type permalinks share the home path and differ only by
		// query variables. Those routes are resolved above; path-only comparison at
		// the home path would otherwise reject every safe root query destination.
		if ( $course_path === $home_path ) {
			return false;
		}

		return $destination_path === $course_path;
	}

	/**
	 * Resolve a same-site destination to a LearnDash course ID.
	 *
	 * WordPress's url_to_postid() can resolve a plain CPT URL such as
	 * `/?sfwd-courses=course-slug` to the static front-page ID. Inspecting the
	 * registered course query variable after that lookup keeps self/cross-course
	 * loop protection correct under both pretty and plain permalink structures.
	 *
	 * @param string $destination Normalized same-site URL.
	 * @return int Course ID, or zero for a non-course/unknown destination.
	 */
	private function course_id_from_destination( $destination ) {
		if ( function_exists( 'url_to_postid' ) ) {
			$target_id = absint( url_to_postid( $destination ) );
			if ( $target_id > 0 && 'sfwd-courses' === get_post_type( $target_id ) ) {
				return $target_id;
			}
		}

		$query = wp_parse_url( $destination, PHP_URL_QUERY );
		if ( ! is_string( $query ) || '' === $query ) {
			return 0;
		}

		$query_vars = array();
		parse_str( $query, $query_vars );

		if ( isset( $query_vars['p'] ) && is_scalar( $query_vars['p'] ) ) {
			$post_id = absint( $query_vars['p'] );
			if ( $post_id > 0 && 'sfwd-courses' === get_post_type( $post_id ) ) {
				return $post_id;
			}
		}

		$query_keys = array( 'sfwd-courses' );
		if ( function_exists( 'get_post_type_object' ) ) {
			$post_type_object = get_post_type_object( 'sfwd-courses' );
			if ( is_object( $post_type_object ) && is_string( $post_type_object->query_var ) && '' !== $post_type_object->query_var ) {
				$query_keys[] = $post_type_object->query_var;
			}
		}

		if (
			isset( $query_vars['post_type'], $query_vars['name'] )
			&& is_string( $query_vars['post_type'] )
			&& 'sfwd-courses' === $query_vars['post_type']
			&& is_string( $query_vars['name'] )
		) {
			$query_vars['sfwd-courses'] = $query_vars['name'];
		}

		if ( ! function_exists( 'get_page_by_path' ) ) {
			return 0;
		}

		foreach ( array_unique( $query_keys ) as $query_key ) {
			if ( ! isset( $query_vars[ $query_key ] ) || ! is_string( $query_vars[ $query_key ] ) ) {
				continue;
			}

			$slug = trim( sanitize_text_field( $query_vars[ $query_key ] ), '/' );
			if ( '' === $slug ) {
				continue;
			}

			$course = get_page_by_path( $slug, 'OBJECT', 'sfwd-courses' );
			if ( is_a( $course, 'WP_Post' ) && 'sfwd-courses' === $course->post_type ) {
				return absint( $course->ID );
			}
		}

		return 0;
	}

	/**
	 * Use LearnDash's current product access decision with a legacy fallback.
	 *
	 * LearnDash 4.5+ wraps sfwd_lms_has_access() with product start/end rules and
	 * the `learndash_model_product_user_has_access` integration filter. Older
	 * supported releases retain the public legacy function. If neither boundary
	 * can be evaluated, fail open and preserve native course output.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id Current user ID, or zero for a guest.
	 * @return bool
	 */
	private function visitor_has_course_access( $course_id, $user_id ) {
		$product_class = '\\LearnDash\\Core\\Models\\Product';

		if ( class_exists( $product_class ) && is_callable( array( $product_class, 'find' ) ) ) {
			try {
				$product = call_user_func( array( $product_class, 'find' ), absint( $course_id ) );
				if ( is_object( $product ) && is_callable( array( $product, 'user_has_access' ) ) ) {
					return (bool) $product->user_has_access( absint( $user_id ) );
				}
			} catch ( \Throwable $error ) {
				unset( $error );
				// Fall through to the stable public API on partial/changed installs.
			}
		}

		return function_exists( 'sfwd_lms_has_access' )
			? (bool) sfwd_lms_has_access( absint( $course_id ), absint( $user_id ) )
			: true;
	}

	/**
	 * Notify cache integrations after one course's effective destination changes.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $previous Previous normalized destination.
	 * @param string $destination New normalized destination, or blank when removed.
	 * @return void
	 */
	private function announce_destination_change( $course_id, $previous, $destination ) {
		do_action(
			'lmscfp_not_enrolled_redirect_destination_changed',
			array(
				'module_id'            => 'redirect-non-enrolled-visitors',
				'course_id'            => absint( $course_id ),
				'previous_destination' => $previous,
				'destination'          => $destination,
			)
		);
	}
}
