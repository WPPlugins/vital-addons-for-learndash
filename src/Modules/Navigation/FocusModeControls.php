<?php
/**
 * Focus Mode Controls module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Navigation;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

final class FocusModeControls implements ModuleInterface {
	private const COMMENT_FORM_TITLE_MAX_LENGTH = 120;

	/** @var array<string,mixed> */
	private $settings;
	/** @var bool */
	private $rendering_focus_sidebar = false;

	public function __construct( array $settings ) {
		$comment_form_title = isset( $settings['comment_form_title'] ) && is_string( $settings['comment_form_title'] )
			? trim( sanitize_text_field( $settings['comment_form_title'] ) )
			: '';
		$comment_form_title = function_exists( 'mb_substr' )
			? mb_substr( $comment_form_title, 0, self::COMMENT_FORM_TITLE_MAX_LENGTH )
			: substr( $comment_form_title, 0, self::COMMENT_FORM_TITLE_MAX_LENGTH );

		$this->settings = array(
			'use_first_name'       => $this->enabled_setting( isset( $settings['use_first_name'] ) ? $settings['use_first_name'] : false ),
			'expand_lessons'       => $this->enabled_setting( isset( $settings['expand_lessons'] ) ? $settings['expand_lessons'] : false ),
			'enable_quiz_comments' => $this->enabled_setting( isset( $settings['enable_quiz_comments'] ) ? $settings['enable_quiz_comments'] : false ),
			'comment_form_title'   => $comment_form_title,
		);
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( $this->settings['use_first_name'] ) {
			add_filter( 'ld_focus_mode_welcome_name', array( $this, 'filter_welcome_name' ), 50, 2 );
			add_filter( 'learndash_focus_mode_welcome_name', array( $this, 'filter_welcome_name' ), 50, 2 );
		}

		if ( $this->settings['expand_lessons'] ) {
			// LD30 emits the sidebar actions; Breezy exposes exact template actions.
			add_action( 'learndash-focus-sidebar-before', array( $this, 'begin_focus_sidebar' ), 0, 0 );
			add_action( 'learndash-focus-sidebar-after', array( $this, 'end_focus_sidebar' ), PHP_INT_MAX, 0 );
			add_action( 'learndash_template_before_include:focus/sidebar', array( $this, 'begin_focus_sidebar' ), 0, 0 );
			add_action( 'learndash_template_after_include:focus/sidebar', array( $this, 'end_focus_sidebar' ), PHP_INT_MAX, 0 );
			add_filter( 'learndash-nav-widget-expand-class', array( $this, 'filter_lesson_expand_class' ), 50, 4 );
		}

		if ( $this->settings['enable_quiz_comments'] ) {
			add_filter( 'learndash_focus_mode_comments', array( $this, 'filter_focus_comments' ), 50, 2 );
		}

		if ( '' !== $this->settings['comment_form_title'] ) {
			add_filter( 'learndash_focus_mode_comment_form_args', array( $this, 'filter_comment_form_args' ), 50, 1 );
		}
	}

	/**
	 * Prefer a non-empty first name and otherwise preserve LearnDash's native name.
	 *
	 * @param string $name Native welcome name.
	 * @param object $user User object.
	 * @return string
	 */
	public function filter_welcome_name( $name, $user ) {
		$native_name = is_string( $name ) ? $name : '';
		if ( ! is_a( $user, WP_User::class ) || ! isset( $user->first_name ) || ! is_string( $user->first_name ) ) {
			return $native_name;
		}

		$first_name = trim( sanitize_text_field( $user->first_name ) );
		return '' !== $first_name ? $first_name : $native_name;
	}

	/**
	 * Mark the narrow LearnDash sidebar render boundary as active.
	 *
	 * @return void
	 */
	public function begin_focus_sidebar() {
		$this->rendering_focus_sidebar = true;
	}

	/**
	 * Leave the narrow LearnDash sidebar render boundary.
	 *
	 * @return void
	 */
	public function end_focus_sidebar() {
		$this->rendering_focus_sidebar = false;
	}

	/**
	 * Expand a lesson while retaining classes supplied by LearnDash or another plugin.
	 *
	 * @param string $classes Existing expand classes.
	 * @param int    $lesson_id Lesson ID.
	 * @param int    $course_id Course ID.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public function filter_lesson_expand_class( $classes = '', $lesson_id = 0, $course_id = 0, $user_id = 0 ) {
		unset( $lesson_id, $course_id, $user_id );

		$classes = is_string( $classes ) ? trim( $classes ) : '';
		if ( ! $this->rendering_focus_sidebar ) {
			return $classes;
		}

		if ( false !== strpos( ' ' . $classes . ' ', ' ld-expanded ' ) ) {
			return $classes;
		}

		return trim( $classes . ' ld-expanded' );
	}

	/**
	 * Open Focus Mode comments only for a valid LearnDash quiz post.
	 *
	 * LearnDash calls this filter only after its global comment support and per-post
	 * comment-status checks have passed, so this does not force comments site-wide.
	 *
	 * @param string       $status Current comment status.
	 * @param WP_Post|null $post Current course-step post.
	 * @return string
	 */
	public function filter_focus_comments( $status, $post ) {
		if ( is_a( $post, WP_Post::class ) && 'sfwd-quiz' === $post->post_type ) {
			return 'open';
		}

		return is_string( $status ) ? $status : 'closed';
	}

	/**
	 * @param array $args Native comment-form arguments.
	 * @return array
	 */
	public function filter_comment_form_args( $args ) {
		if ( ! is_array( $args ) || '' === $this->settings['comment_form_title'] ) {
			return $args;
		}

		$args['title_reply'] = $this->settings['comment_form_title'];
		return $args;
	}

	/**
	 * Accept only canonical stored booleans and WordPress checkbox values.
	 *
	 * @param mixed $value Submitted or stored setting value.
	 * @return bool
	 */
	private function enabled_setting( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}
}
