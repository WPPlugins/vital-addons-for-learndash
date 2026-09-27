<?php
/**
 * Make unshared LearnDash course steps available to WordPress menu builders.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Compatibility\SharedCourseStepsState;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class CourseStepsNavigationMenus implements ModuleInterface {
	/** @var array<string,bool> */
	private $selected_types;
	/** @var SharedCourseStepsState */
	private $shared_steps_state;
	/** @var bool */
	private $registered = false;

	/**
	 * @param array<string,mixed>       $settings Saved module settings.
	 * @param SharedCourseStepsState|null $shared_steps_state Optional detector for tests.
	 */
	public function __construct( array $settings, $shared_steps_state = null ) {
		$this->selected_types     = array(
			'sfwd-lessons' => $this->canonical_boolean( isset( $settings['lessons'] ) ? $settings['lessons'] : false ),
			'sfwd-topic'   => $this->canonical_boolean( isset( $settings['topics'] ) ? $settings['topics'] : false ),
			'sfwd-quiz'    => $this->canonical_boolean( isset( $settings['quizzes'] ) ? $settings['quizzes'] : false ),
		);
		$this->shared_steps_state = $shared_steps_state instanceof SharedCourseStepsState
			? $shared_steps_state
			: new SharedCourseStepsState();
	}

	/**
	 * Register before LearnDash creates its post types.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		add_filter( 'learndash_post_args', array( $this, 'filter_post_args' ), 100, 1 );
	}

	/**
	 * Control each course-step type through WordPress's supported flag.
	 *
	 * WordPress uses show_in_nav_menus for Classic Menu meta boxes, Customizer
	 * discovery, and Navigation Link block variations. Shared Course Steps are
	 * intentionally rejected because a bare step URL has no authoritative course
	 * context and could lead to the wrong course hierarchy.
	 *
	 * @param mixed $post_args LearnDash post-type definitions.
	 * @return mixed
	 */
	public function filter_post_args( $post_args ) {
		if ( ! is_array( $post_args ) ) {
			return $post_args;
		}

		$shared_steps_blocked = $this->shared_steps_state->blocks_context_free_links();

		foreach ( $this->selected_types as $post_type => $selected ) {
			if (
				! isset( $post_args[ $post_type ] )
				|| ! is_array( $post_args[ $post_type ] )
			) {
				continue;
			}

			if ( ! isset( $post_args[ $post_type ]['cpt_options'] ) ) {
				$post_args[ $post_type ]['cpt_options'] = array();
			}

			if ( ! is_array( $post_args[ $post_type ]['cpt_options'] ) ) {
				continue;
			}

			$post_args[ $post_type ]['cpt_options']['show_in_nav_menus'] = $shared_steps_blocked ? false : $selected;
		}

		return $post_args;
	}

	/**
	 * Accept only the scalar values WordPress checkboxes and the repository store.
	 *
	 * @param mixed $value Candidate setting.
	 * @return bool
	 */
	private function canonical_boolean( $value ) {
		return true === $value || 1 === $value || '1' === $value;
	}
}
