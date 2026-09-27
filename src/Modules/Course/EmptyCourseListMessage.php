<?php
/**
 * Empty Course Message module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use LMSCrafter\FeaturePack\Support\FrontendAppearance;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

final class EmptyCourseListMessage implements ModuleInterface {
	/**
	 * Temporary attribute used to identify the one parser-approved container.
	 *
	 * @var string
	 */
	const MARKER_ATTRIBUTE = 'data-lmscfp-empty-course-list-marker';

	/** @var string */
	private $message;
	/** @var FrontendAppearance */
	private $appearance;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$message          = isset( $settings['message'] ) && is_scalar( $settings['message'] ) ? (string) $settings['message'] : '';
		$this->message    = trim( wp_kses_post( $message ) );
		$this->appearance = new FrontendAppearance( $settings, 'empty-course-list-message' );
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( $this->registered || '' === $this->message ) {
			return;
		}

		$this->registered = true;
		add_filter( 'ld_course_list', array( $this, 'filter_course_list' ), 50, 3 );
		add_filter( 'do_shortcode_tag', array( $this, 'filter_shortcode_output' ), 50, 4 );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_style' ) );
	}

	/**
	 * Register, but do not enqueue, the component stylesheet.
	 *
	 * Registration at WordPress's normal front-end boundary lets the output
	 * filters enqueue the asset only when an empty-course component is actually
	 * rendered. An enabled module therefore adds no CSS to unrelated theme pages.
	 *
	 * @return void
	 */
	public function register_style() {
		FrontendAppearance::register_style();
		wp_register_style(
			'lmscfp-empty-course-message',
			LMSCFP_URL . 'assets/empty-course-message.css',
			array( FrontendAppearance::STYLE_HANDLE ),
			$this->asset_version()
		);
	}

	/** @return void */
	public function enqueue_style() {
		$this->register_style();
		wp_enqueue_style( 'lmscfp-empty-course-message' );
	}

	/**
	 * Supply an empty state when LearnDash returns before its own output filter.
	 *
	 * LearnDash exits early for valid empty states such as an enrolled-course
	 * list whose learner has no enrollments. The final WordPress shortcode filter
	 * is the only current public boundary shared by the shortcode and Course List
	 * block in those paths.
	 *
	 * @param string $output Shortcode output.
	 * @param string $tag Shortcode name.
	 * @param array  $atts Raw shortcode attributes.
	 * @param array  $shortcode_match Shortcode parser match.
	 * @return string
	 */
	public function filter_shortcode_output( $output, $tag, $atts, $shortcode_match ) {
		unset( $shortcode_match );

		if (
			'' === $this->message
			|| ! is_string( $output )
			|| '' !== trim( $output )
			|| ! is_string( $tag )
			|| 'ld_course_list' !== $tag
			|| ! is_array( $atts )
			|| ! $this->is_course_list_attributes( $atts )
		) {
			return $output;
		}

		if ( isset( $atts['array'] ) ) {
			if ( ! is_string( $atts['array'] ) || 'true' === $atts['array'] ) {
				return $output;
			}
		}

		$include_outer_wrapper = true;
		if ( isset( $atts['include_outer_wrapper'] ) ) {
			if ( ! is_string( $atts['include_outer_wrapper'] ) ) {
				return $output;
			}

			$include_outer_wrapper = 'true' === $atts['include_outer_wrapper'];
		}

		$items = '<div class="ld-course-list-items row">' . $this->message_markup() . '</div>';

		return $include_outer_wrapper
			? '<div class="ld-course-list-content lmscfp-empty-course-list">' . $items . '</div>'
			: $items;
	}

	/**
	 * Add a message inside an actually empty LearnDash course-list container.
	 *
	 * @param string $output Shortcode or block output.
	 * @param array  $atts Normalized LearnDash shortcode attributes.
	 * @param array  $filter LearnDash query arguments.
	 * @return string
	 */
	public function filter_course_list( $output, $atts, $filter ) {
		unset( $filter );

		if (
			'' === $this->message
			|| ! is_string( $output )
			|| '' === trim( $output )
			|| ! is_array( $atts )
			|| ! isset( $atts['post_type'] )
			|| ! is_string( $atts['post_type'] )
			|| ! function_exists( 'learndash_get_post_type_slug' )
			|| learndash_get_post_type_slug( 'course' ) !== $atts['post_type']
			|| ! class_exists( WP_HTML_Tag_Processor::class )
		) {
			return $output;
		}

		$processor = new WP_HTML_Tag_Processor( $output );
		if (
			! $processor->next_tag(
				array(
					'tag_name'   => 'DIV',
					'class_name' => 'ld-course-list-items',
				)
			)
			|| null !== $processor->get_attribute( self::MARKER_ATTRIBUTE )
		) {
			return $output;
		}

		$marker = 'lmscfp-' . substr( hash( 'sha256', $output . '|' . $this->message ), 0, 20 );
		if ( false !== strpos( $output, $marker ) || ! $processor->set_attribute( self::MARKER_ATTRIBUTE, $marker ) ) {
			return $output;
		}

		$found_closer = false;
		while ( $processor->next_token() ) {
			$token_type = $processor->get_token_type();
			if ( '#text' === $token_type && '' === trim( $processor->get_modifiable_text() ) ) {
				continue;
			}

			if ( '#comment' === $token_type ) {
				continue;
			}

			if ( '#tag' === $token_type && $processor->is_tag_closer() && 'DIV' === $processor->get_tag() ) {
				$found_closer = true;
				break;
			}

			return $output;
		}

		if (
			! $found_closer
			|| $processor->next_tag(
				array(
					'tag_name'   => 'DIV',
					'class_name' => 'ld-course-list-items',
				)
			)
		) {
			return $output;
		}

		$message          = $this->message_markup();
		$marked           = $processor->get_updated_html();
		$marker_attribute = ' ' . self::MARKER_ATTRIBUTE . '="' . $marker . '"';

		if ( 1 !== substr_count( $marked, $marker_attribute ) ) {
			return $output;
		}

		$tag_pattern = '/<div\b[^>]*' . preg_quote( $marker_attribute, '/' ) . '[^>]*>/i';
		if ( 1 !== preg_match( $tag_pattern, $marked, $tag_match, PREG_OFFSET_CAPTURE ) ) {
			return $output;
		}

		$marked_tag = $tag_match[0][0];
		$clean_tag  = str_replace( $marker_attribute, '', $marked_tag, $marker_count );
		if ( 1 !== $marker_count ) {
			return $output;
		}

		$result = substr_replace(
			$marked,
			$clean_tag . $message,
			$tag_match[0][1],
			strlen( $marked_tag )
		);

		return $result;
	}

	/**
	 * Confirm raw shortcode attributes still describe the course-list shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return bool
	 */
	private function is_course_list_attributes( array $atts ) {
		if ( ! function_exists( 'learndash_get_post_type_slug' ) ) {
			return false;
		}

		if ( ! isset( $atts['post_type'] ) ) {
			return true;
		}

		return is_string( $atts['post_type'] )
			&& learndash_get_post_type_slug( 'course' ) === $atts['post_type'];
	}

	/** @return string */
	private function message_markup() {
		$this->enqueue_style();

		return '<div ' . $this->appearance->attributes( 'lmscfp-empty-course-list__message' ) . ' role="status">' . wpautop( wp_kses_post( $this->message ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontendAppearance returns escaped attributes.
	}

	/** @return string */
	private function asset_version() {
		$asset_path = dirname( __DIR__, 3 ) . '/assets/empty-course-message.css';
		$modified   = is_readable( $asset_path ) ? filemtime( $asset_path ) : false;

		return false === $modified
			? LMSCFP_VERSION
			: LMSCFP_VERSION . '.' . (string) $modified;
	}
}
