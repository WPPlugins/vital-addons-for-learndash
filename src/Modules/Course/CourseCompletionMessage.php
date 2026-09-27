<?php
/**
 * Course Completion Message module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;

defined( 'ABSPATH' ) || exit;

final class CourseCompletionMessage implements ModuleInterface {
	/** @var string */
	private $message;
	/** @var FrontendAppearance */
	private $appearance;

	/** @var bool */
	private $registered = false;

	/** @var array<string,bool> */
	private $rendered = array();

	public function __construct( array $settings ) {
		$message          = isset( $settings['message'] ) && is_scalar( $settings['message'] )
			? (string) $settings['message']
			: '';
		$this->message    = trim( wp_kses_post( $message ) );
		$this->appearance = new FrontendAppearance( $settings, 'course-completion-message' );
	}

	/**
	 * Register the current LearnDash course-template filter.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered || '' === $this->message ) {
			return;
		}

		$this->registered = true;

		FrontendAppearance::register_style();
		wp_register_style(
			'lmscfp-course-completion-message',
			LMSCFP_URL . 'assets/course-completion-message.css',
			array( FrontendAppearance::STYLE_HANDLE ),
			AssetVersion::for_file( 'assets/course-completion-message.css' )
		);

		add_filter( 'ld_after_course_status_template_container', array( $this, 'append_message' ), 10, 4 );
		add_filter( 'learndash_ld30_modern_course_show_header', array( $this, 'show_modern_header' ), 20, 5 );
		add_filter( 'learndash_template_after_include_html:modern/components/progress-bar', array( $this, 'append_modern_progress_message' ), 20, 6 );
		add_filter( 'learndash_template_after_include_html:modern/course/header', array( $this, 'append_modern_header_fallback' ), 20, 6 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_course_style' ), 20 );
		add_action( 'template_redirect', array( $this, 'protect_personalized_response' ), 1 );
	}

	/**
	 * Append the safe message once for the current learner's completed course.
	 *
	 * @param mixed $content Existing filtered content.
	 * @param mixed $status_index LearnDash course-status index.
	 * @param mixed $course_id Course ID.
	 * @param mixed $user_id User ID.
	 * @return mixed
	 */
	public function append_message( $content, $status_index, $course_id, $user_id ) {
		if (
			! is_string( $content )
			|| ! is_scalar( $status_index )
			|| 'completed' !== (string) $status_index
			|| ! is_scalar( $course_id )
			|| ! is_scalar( $user_id )
		) {
			return $content;
		}

		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( ! $this->message_is_eligible( $course_id, $user_id ) ) {
			return $content;
		}

		return $content . $this->message_markup( $course_id, $user_id );
	}

	/**
	 * Keep the Modern course header available for a completed learner even when
	 * access has expired and LearnDash has no progress bar or certificate alert.
	 *
	 * @param mixed $show_header Existing LearnDash decision.
	 * @param mixed $view Modern course view.
	 * @param mixed $user Current user object.
	 * @param mixed $course Modern course model.
	 * @param mixed $context Modern view context.
	 * @return bool
	 */
	public function show_modern_header( $show_header, $view, $user, $course, $context ) {
		unset( $view, $context );

		if ( $show_header ) {
			return true;
		}

		$course_id = $this->model_id( $course );
		$user_id   = $user instanceof \WP_User ? absint( $user->ID ) : 0;

		return $this->message_is_eligible( $course_id, $user_id );
	}

	/**
	 * Append the message inside a Modern course header after its progress bar.
	 *
	 * The shared progress partial is also used by lessons, topics, and groups, so
	 * the root view model must resolve to the same published course first.
	 *
	 * @param mixed $html Existing after-template HTML.
	 * @param mixed $args Current template arguments.
	 * @param mixed $name Current template name.
	 * @param mixed $file_path Current template path.
	 * @param mixed $should_echo Whether LearnDash echoes the template.
	 * @param mixed $instance Current LearnDash template instance.
	 * @return mixed
	 */
	public function append_modern_progress_message( $html, $args, $name, $file_path, $should_echo, $instance ) {
		unset( $file_path, $should_echo );

		if (
			! is_string( $html )
			|| ! is_array( $args )
			|| ! is_scalar( $name )
			|| 'modern/components/progress-bar' !== trim( (string) $name, '/' )
			|| ! is_object( $instance )
			|| ! is_callable( array( $instance, 'get_current_view' ) )
		) {
			return $html;
		}

		try {
			$view = $instance->get_current_view();
		} catch ( \Throwable $error ) {
			unset( $error );
			return $html;
		}

		if ( ! is_object( $view ) || ! is_callable( array( $view, 'get_model' ) ) ) {
			return $html;
		}

		try {
			$course = $view->get_model();
		} catch ( \Throwable $error ) {
			unset( $error );
			return $html;
		}

		return $this->append_modern_message( $html, $args, $course );
	}

	/**
	 * Fallback for child-theme Modern headers that omit the progress partial.
	 * The per-request guard keeps the standard header path from rendering twice.
	 *
	 * @param mixed $html Existing after-template HTML.
	 * @param mixed $args Current template arguments.
	 * @param mixed $name Current template name.
	 * @param mixed $file_path Current template path.
	 * @param mixed $should_echo Whether LearnDash echoes the template.
	 * @param mixed $instance Current LearnDash template instance.
	 * @return mixed
	 */
	public function append_modern_header_fallback( $html, $args, $name, $file_path, $should_echo, $instance ) {
		unset( $file_path, $should_echo, $instance );

		if (
			! is_string( $html )
			|| ! is_array( $args )
			|| ! is_scalar( $name )
			|| 'modern/course/header' !== trim( (string) $name, '/' )
		) {
			return $html;
		}

		$course = isset( $args['course'] ) ? $args['course'] : null;

		return $this->append_modern_message( $html, $args, $course );
	}

	/**
	 * Enqueue the scoped presentation on a qualifying singular course before the
	 * page head is printed. Rendering also enqueues defensively for early embeds.
	 *
	 * @return void
	 */
	public function enqueue_course_style() {
		$course_id = $this->queried_course_id();
		$user      = wp_get_current_user();
		$user_id   = $user instanceof \WP_User ? absint( $user->ID ) : 0;

		if ( $this->message_is_eligible( $course_id, $user_id ) ) {
			wp_enqueue_style( 'lmscfp-course-completion-message' );
		}
	}

	/**
	 * Prevent a fresh personalized completion response from entering a shared
	 * page cache. External caches that bypass WordPress still need normal LMS
	 * cache exclusions.
	 *
	 * @return void
	 */
	public function protect_personalized_response() {
		$course_id = $this->queried_course_id();
		$user      = wp_get_current_user();
		$user_id   = $user instanceof \WP_User ? absint( $user->ID ) : 0;

		if ( ! $this->message_is_eligible( $course_id, $user_id ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant consumed by supported cache products.
		}

		if ( function_exists( 'nocache_headers' ) && ( 'cli' === PHP_SAPI || ! headers_sent() ) ) {
			PrivateResponse::send_headers();
		}
	}

	/**
	 * Append one Modern message using the current template model and user.
	 *
	 * @param string $html Existing Modern after-template HTML.
	 * @param array  $args Current template arguments.
	 * @param mixed  $course Course model.
	 * @return string
	 */
	private function append_modern_message( $html, array $args, $course ) {
		$course_id = $this->model_id( $course );
		$user      = isset( $args['user'] ) ? $args['user'] : null;
		$user_id   = $user instanceof \WP_User ? absint( $user->ID ) : 0;

		if ( ! $this->message_is_eligible( $course_id, $user_id ) ) {
			return $html;
		}

		return $html . $this->message_markup( $course_id, $user_id );
	}

	/**
	 * Confirm all identity, publication, and stored-progress boundaries.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function message_is_eligible( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( '' === $this->message || 0 === $course_id || 0 === $user_id ) {
			return false;
		}

		$current_user = wp_get_current_user();
		if ( ! $current_user instanceof \WP_User || (int) $current_user->ID !== $user_id ) {
			return false;
		}

		$course = get_post( $course_id );
		if ( ! $course instanceof \WP_Post || 'sfwd-courses' !== $course->post_type || 'publish' !== $course->post_status ) {
			return false;
		}

		return $this->has_stored_completion( $course_id, $user_id );
	}

	/**
	 * Render the safe message once per course and learner in this request.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function message_markup( $course_id, $user_id ) {
		$key = $course_id . ':' . $user_id;
		if ( isset( $this->rendered[ $key ] ) ) {
			return '';
		}

		$this->rendered[ $key ] = true;
		wp_enqueue_style( 'lmscfp-course-completion-message' );

		return sprintf(
			'<div %1$s data-lmscfp-module="course-completion-message">%2$s</div>',
			$this->appearance->attributes( 'lmscfp-course-completion-message' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
			wp_kses_post( wpautop( $this->message ) )
		);
	}

	/**
	 * Read a scalar ID from a current LearnDash model without trusting it.
	 *
	 * @param mixed $model LearnDash model candidate.
	 * @return int
	 */
	private function model_id( $model ) {
		if ( ! is_object( $model ) || ! is_callable( array( $model, 'get_id' ) ) ) {
			return 0;
		}

		try {
			$model_id = $model->get_id();
		} catch ( \Throwable $error ) {
			unset( $error );
			return 0;
		}

		return is_scalar( $model_id ) ? absint( $model_id ) : 0;
	}

	/**
	 * Resolve only the queried singular published LearnDash course.
	 *
	 * @return int
	 */
	private function queried_course_id() {
		if ( is_admin() || ! is_singular( 'sfwd-courses' ) ) {
			return 0;
		}

		$course = get_queried_object();
		if ( ! $course instanceof \WP_Post || 'sfwd-courses' !== $course->post_type || 'publish' !== $course->post_status ) {
			return 0;
		}

		return absint( $course->ID );
	}

	/**
	 * Read the stored LearnDash course state without asking its status helper to
	 * reconcile or write progress while a template is rendering.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function has_stored_completion( $course_id, $user_id ) {
		if ( ! function_exists( 'learndash_user_get_course_progress' ) ) {
			return false;
		}

		$progress = learndash_user_get_course_progress( $user_id, $course_id, 'legacy' );

		return is_array( $progress )
			&& isset( $progress['status'] )
			&& is_scalar( $progress['status'] )
			&& 'completed' === sanitize_key( (string) $progress['status'] );
	}
}
