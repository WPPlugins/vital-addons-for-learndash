<?php
/**
 * Course Button Labels module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

final class CourseButtonLabels implements ModuleInterface {
	/** @var array */
	private $settings;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register only the hooks that have a configured replacement.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		if ( '' !== $this->label( 'closed_course_label' ) ) {
			add_filter( 'learndash_payment_button_closed', array( $this, 'filter_closed_course_button' ), 20, 2 );
		}

		if ( '' !== $this->label( 'stripe_button_label' ) ) {
			add_filter( 'learndash_payment_button_label', array( $this, 'filter_stripe_button_label' ), 20, 2 );
		}

		if ( '' !== $this->label( 'course_grid_button_label' ) ) {
			add_filter( 'learndash_course_grid_custom_button_text', array( $this, 'filter_course_grid_button_label' ), 20, 2 );
		}
	}

	/**
	 * Replace the visible text in LearnDash's linked closed-course CTA.
	 *
	 * @param string $button Existing button HTML.
	 * @param array  $params LearnDash payment parameters.
	 * @return string
	 */
	public function filter_closed_course_button( $button, $params ) {
		$label       = $this->label( 'closed_course_label' );
		$product_id  = is_array( $params ) && isset( $params['product_id'] ) ? $this->positive_integer_id( $params['product_id'] ) : 0;
		$type        = is_array( $params ) && isset( $params['type'] ) && is_string( $params['type'] ) ? $params['type'] : '';
		$button_url  = is_array( $params ) && isset( $params['custom_button_url'] ) && is_string( $params['custom_button_url'] ) ? trim( $params['custom_button_url'] ) : '';
		$button_html = is_string( $button ) ? $button : '';

		if (
			'' === $label
			|| '' === trim( $button_html )
			|| 0 === $product_id
			|| 'closed' !== $type
			|| '' === $button_url
			|| 'sfwd-courses' !== get_post_type( $product_id )
			|| ! class_exists( WP_HTML_Tag_Processor::class )
		) {
			return $button;
		}

		$scanner = new WP_HTML_Tag_Processor( $button_html );
		if ( ! $scanner->next_tag( array( 'tag_name' => 'A' ) ) ) {
			return $button;
		}

		$text_nodes = 0;
		$closed     = false;

		while ( $scanner->next_token() ) {
			if ( '#tag' === $scanner->get_token_type() && 'A' === $scanner->get_tag() ) {
				if ( $scanner->is_tag_closer() ) {
					$closed = true;
					break;
				}

				// Nested anchors are invalid and make the intended label ambiguous.
				return $button;
			}

			if ( '#text' !== $scanner->get_token_name() ) {
				continue;
			}

			if ( '' === trim( $scanner->get_modifiable_text() ) ) {
				continue;
			}

			++$text_nodes;
			if ( 1 < $text_nodes ) {
				// Preserve complex third-party markup rather than replacing an icon or auxiliary label.
				return $button;
			}
		}

		if ( ! $closed || 1 !== $text_nodes ) {
			return $button;
		}

		$processor = new WP_HTML_Tag_Processor( $button_html );
		if ( ! $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			return $button;
		}

		while ( $processor->next_token() ) {
			if ( '#tag' === $processor->get_token_type() && 'A' === $processor->get_tag() && $processor->is_tag_closer() ) {
				break;
			}

			if ( '#text' !== $processor->get_token_name() || '' === trim( $processor->get_modifiable_text() ) ) {
				continue;
			}

			return $processor->set_modifiable_text( $label ) ? $processor->get_updated_html() : $button;
		}

		return $button;
	}

	/**
	 * Change only the label emitted for LearnDash's Stripe gateway.
	 *
	 * @param string $label Existing label.
	 * @param string $gateway_name LearnDash gateway name.
	 * @return string
	 */
	public function filter_stripe_button_label( $label, $gateway_name ) {
		$replacement = $this->label( 'stripe_button_label' );

		if ( ! is_string( $label ) || ! is_string( $gateway_name ) || '' === $replacement || 'stripe_connect' !== $gateway_name ) {
			return $label;
		}

		return $replacement;
	}

	/**
	 * Change only LearnDash Course Grid CTAs for course cards.
	 *
	 * @param string $label Existing label.
	 * @param int    $post_id Grid item ID.
	 * @return string
	 */
	public function filter_course_grid_button_label( $label, $post_id ) {
		$replacement = $this->label( 'course_grid_button_label' );
		$post_id     = $this->positive_integer_id( $post_id );

		if ( ! is_string( $label ) || '' === $replacement || 0 === $post_id || 'sfwd-courses' !== get_post_type( $post_id ) ) {
			return $label;
		}

		return $replacement;
	}

	/**
	 * Read and defensively sanitize one configured label.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private function label( $key ) {
		if ( ! isset( $this->settings[ $key ] ) || ! is_string( $this->settings[ $key ] ) ) {
			return '';
		}

		return trim( sanitize_text_field( $this->settings[ $key ] ) );
	}

	/**
	 * Accept the positive integer IDs WordPress supplies without coercing
	 * floats, negative values, arrays, or objects into another content item.
	 *
	 * @param mixed $value Candidate ID.
	 * @return int
	 */
	private function positive_integer_id( $value ) {
		if ( is_int( $value ) ) {
			return 0 < $value ? $value : 0;
		}

		if ( ! is_string( $value ) || '' === $value || ! ctype_digit( $value ) ) {
			return 0;
		}

		$value = (int) $value;

		return 0 < $value ? $value : 0;
	}
}
