<?php
/**
 * Disable Block Editor for LearnDash Content module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class DisableBlockEditor implements ModuleInterface {
	/** Script that supplies LearnDash's missing Classic Editor data-store contract. */
	public const QUIZ_COMPATIBILITY_SCRIPT = 'lmscfp-classic-editor-compatibility';

	/** @var array<string,string> */
	private const POST_TYPES = array(
		'courses'         => 'sfwd-courses',
		'lessons'         => 'sfwd-lessons',
		'topics'          => 'sfwd-topic',
		'quizzes'         => 'sfwd-quiz',
		'groups'          => 'groups',
		'challenge_exams' => 'ld-exam',
	);

	/** @var string[] */
	private $selected_post_types = array();
	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		foreach ( self::POST_TYPES as $setting_key => $post_type ) {
			if ( $this->canonical_boolean( isset( $settings[ $setting_key ] ) ? $settings[ $setting_key ] : false ) ) {
				$this->selected_post_types[] = $post_type;
			}
		}
	}

	/**
	 * Register only when at least one authoring screen was selected.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		if ( ! empty( $this->selected_post_types ) ) {
			add_filter( 'use_block_editor_for_post_type', array( $this, 'filter_use_block_editor' ), 20, 2 );
			add_filter( 'use_block_editor_for_post', array( $this, 'filter_use_block_editor_for_post' ), 20, 2 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_quiz_compatibility' ), 0 );
		}
	}

	/**
	 * Prevent LearnDash's quiz script from calling an absent block-editor store.
	 *
	 * LearnDash 5.1.9 loads its ProQuiz administration script on Classic Editor
	 * quiz screens, but that script still subscribes to `core/editor`. WordPress
	 * does not register that data store outside the block editor. The small shim
	 * is therefore loaded only when this module explicitly routes quizzes to the
	 * Classic Editor; every other screen and post type remains untouched.
	 *
	 * @return void
	 */
	public function enqueue_quiz_compatibility() {
		if ( ! $this->should_disable( 'sfwd-quiz' ) || ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'sfwd-quiz' !== $screen->post_type ) {
			return;
		}

		wp_enqueue_script(
			self::QUIZ_COMPATIBILITY_SCRIPT,
			LMSCFP_URL . 'assets/classic-editor-compatibility.js',
			array( 'wp-data' ),
			LMSCFP_VERSION,
			true
		);
	}

	/**
	 * Disable the block editor only for selected, currently registered LearnDash types.
	 *
	 * @param bool   $use_block_editor Existing WordPress decision.
	 * @param string $post_type Post type slug.
	 * @return mixed
	 */
	public function filter_use_block_editor( $use_block_editor, $post_type ) {
		if ( $this->should_disable( $post_type ) ) {
			return false;
		}

		return $use_block_editor;
	}

	/**
	 * Keep the selected post in the Classic Editor after post-specific filters run.
	 *
	 * WordPress applies `use_block_editor_for_post` after the post-type decision. This
	 * second boundary prevents an earlier post-specific callback from accidentally
	 * reopening the block editor for a type the administrator explicitly selected.
	 *
	 * @param mixed $use_block_editor Existing WordPress decision.
	 * @param mixed $post             Candidate post object.
	 * @return mixed
	 */
	public function filter_use_block_editor_for_post( $use_block_editor, $post ) {
		if ( $post instanceof WP_Post && $this->should_disable( $post->post_type ) ) {
			return false;
		}

		return $use_block_editor;
	}

	/**
	 * Check the fixed allowlist and the currently registered WordPress post type.
	 *
	 * @param mixed $post_type Candidate post type.
	 * @return bool
	 */
	private function should_disable( $post_type ) {
		return is_string( $post_type )
			&& in_array( $post_type, $this->selected_post_types, true )
			&& post_type_exists( $post_type );
	}

	/**
	 * Accept only repository booleans and WordPress checkbox values.
	 *
	 * @param mixed $value Candidate stored setting.
	 * @return bool
	 */
	private function canonical_boolean( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}
}
