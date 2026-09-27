<?php
/**
 * Hide Course Price module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\AssetVersion;

defined( 'ABSPATH' ) || exit;

final class HideCoursePrice implements ModuleInterface {
	/** @var bool */
	private $registered = false;

	/**
	 * Register the Modern template guard and narrowly scoped Classic fallback.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		add_filter( 'learndash_template_skip_rendering', array( $this, 'skip_modern_pricing' ), 20, 6 );
		add_action( 'learndash-course-infobar-noaccess-price-before', array( $this, 'render_classic_price_marker' ), 20, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_classic_style' ), 20 );
	}

	/**
	 * Mark only the queried course's native Classic price cell.
	 *
	 * LearnDash fires this hook immediately before its price cell. Its group
	 * template also fires the course-named hook, so the object ID must match the
	 * actual queried course before Vital Addons emits its adjacent-sibling marker.
	 *
	 * @param string|false $post_type Current global post type; not trusted for identity.
	 * @param int          $course_id Course or group ID supplied by the template.
	 * @param int          $user_id Current user ID.
	 * @return void
	 */
	public function render_classic_price_marker( $post_type, $course_id, $user_id ) {
		unset( $post_type, $user_id );

		if ( ! $this->is_queried_course( $course_id ) ) {
			return;
		}

		echo '<span class="lmscfp-hide-course-price-marker" hidden aria-hidden="true"></span>';
	}

	/**
	 * Skip only the Modern course-enrollment pricing partial.
	 *
	 * The enrollment access details and join/payment action are separate sibling
	 * templates, so this does not change whether or how a course can be purchased.
	 *
	 * @param bool   $skip_rendering Whether LearnDash will skip this template.
	 * @param string $name Template name.
	 * @param array  $args Template arguments.
	 * @param bool   $should_echo Whether LearnDash will echo the template.
	 * @param bool   $return_file_path Whether LearnDash should return a file path.
	 * @param object $instance Current LearnDash template instance.
	 * @return bool
	 */
	public function skip_modern_pricing( $skip_rendering, $name, $args, $should_echo, $return_file_path, $instance ) {
		unset( $should_echo, $return_file_path, $instance );

		if ( $skip_rendering ) {
			return (bool) $skip_rendering;
		}

		if ( ! is_scalar( $name ) || 'modern/course/enrollment/pricing' !== trim( (string) $name, '/' ) ) {
			return false;
		}

		$product = is_array( $args ) && isset( $args['product'] ) ? $args['product'] : null;
		if ( ! is_object( $product ) || ! is_callable( array( $product, 'get_id' ) ) ) {
			return false;
		}

		try {
			$product_id = $product->get_id();
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		return $this->is_queried_course( $product_id );
	}

	/**
	 * Load the LD30 fallback only on a singular LearnDash course request.
	 *
	 * @return void
	 */
	public function enqueue_classic_style() {
		if ( ! $this->is_course_page() ) {
			return;
		}

		wp_enqueue_style(
			'lmscfp-hide-course-price',
			LMSCFP_URL . 'assets/hide-course-price.css',
			array(),
			AssetVersion::for_file( 'assets/hide-course-price.css' )
		);
	}

	/**
	 * Confirm the current front-end request is a LearnDash course page.
	 *
	 * @return bool
	 */
	private function is_course_page() {
		return $this->queried_course_id() > 0;
	}

	/**
	 * Confirm a supplied template object is the queried singular course.
	 *
	 * @param mixed $course_id Candidate course ID.
	 * @return bool
	 */
	private function is_queried_course( $course_id ) {
		$course_id = $this->positive_id( $course_id );
		if ( $course_id <= 0 ) {
			return false;
		}

		$queried_course_id = $this->queried_course_id();

		return $queried_course_id > 0 && $course_id === $queried_course_id;
	}

	/**
	 * Resolve the current front-end LearnDash course without trusting globals
	 * from an embedded infobar or nested template render.
	 *
	 * @return int
	 */
	private function queried_course_id() {
		if ( is_admin() || ! function_exists( 'learndash_get_post_type_slug' ) ) {
			return 0;
		}

		$course_post_type = learndash_get_post_type_slug( 'course' );
		if ( ! is_string( $course_post_type ) || '' === $course_post_type || ! is_singular( $course_post_type ) ) {
			return 0;
		}

		$queried = get_queried_object();
		if (
			! is_object( $queried )
			|| ! isset( $queried->ID, $queried->post_type )
			|| ! is_string( $queried->post_type )
			|| $course_post_type !== $queried->post_type
		) {
			return 0;
		}

		return $this->positive_id( $queried->ID );
	}

	/**
	 * Accept only the integer and canonical digit-string IDs WordPress may supply.
	 *
	 * @param mixed $value Candidate ID.
	 * @return int
	 */
	private function positive_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
			return 0;
		}

		return absint( $value );
	}
}
