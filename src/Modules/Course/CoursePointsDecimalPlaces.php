<?php
/**
 * Course Points Decimal Places module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

final class CoursePointsDecimalPlaces implements ModuleInterface {
	/** @var int */
	private $decimal_places;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$value = 2;
		if ( isset( $settings['decimal_places'] ) ) {
			$candidate = $settings['decimal_places'];
			if ( is_int( $candidate ) ) {
				$value = $candidate;
			} elseif ( is_string( $candidate ) && 1 === preg_match( '/^-?\d+$/D', trim( $candidate ) ) ) {
				$value = (int) trim( $candidate );
			}
		}

		$this->decimal_places = max( 0, min( 4, $value ) );
	}

	/**
	 * Register display-only LearnDash integrations.
	 *
	 * LearnDash's global `learndash_course_points_format_round` filter is intentionally
	 * not used. LearnDash also calls that filter while persisting and calculating point
	 * values, so using it for a presentation setting can change course, quiz, and essay
	 * data.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		add_filter( 'learndash_template_include_html:modern/course/details/awards/points', array( $this, 'filter_course_detail_html' ), 20, 6 );
		add_filter( 'learndash_template_include_html:modern/course/details/requirements/points', array( $this, 'filter_course_detail_html' ), 20, 6 );
		add_filter( 'ld_template_args_learndash_course_points_user_message', array( $this, 'filter_user_points_template_args' ), 20, 3 );
		add_filter( 'ld_template_args_learndash_course_points_access_message', array( $this, 'filter_access_points_template_args' ), 20, 3 );
		add_filter( 'learndash_profile_stats', array( $this, 'filter_profile_stats' ), 20, 2 );
		add_filter( 'gettext_with_context', array( $this, 'filter_access_message_translation' ), 20, 4 );
	}

	/**
	 * Format the numeric value for visual output without changing its source.
	 *
	 * @param mixed $value Candidate numeric value.
	 * @return string|null Formatted value, or null when the input is not a scalar number.
	 */
	public function format_for_display( $value ) {
		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) ) {
				return null;
			}
			$number = $value;
		} elseif ( is_int( $value ) ) {
			$number = (float) $value;
		} elseif ( is_string( $value ) && is_numeric( trim( $value ) ) ) {
			$number = (float) $value;
		} else {
			return null;
		}

		if ( ! is_finite( $number ) ) {
			return null;
		}

		return number_format_i18n( $number, $this->decimal_places );
	}

	/**
	 * Format the one numeric bold label in LearnDash's Modern course details partials.
	 *
	 * @param mixed  $html      Template HTML.
	 * @param mixed  $args      Template arguments.
	 * @param string $name      Template name.
	 * @param string $file_path Template file path.
	 * @param bool   $is_echo   Whether LearnDash is echoing the template.
	 * @param mixed  $instance  LearnDash template instance.
	 * @return mixed
	 */
	public function filter_course_detail_html( $html, $args, $name, $file_path, $is_echo, $instance ) {
		unset( $args, $file_path, $is_echo, $instance );

		$supported_templates = array(
			'modern/course/details/awards/points',
			'modern/course/details/requirements/points',
		);

		if (
			! is_string( $html )
			|| '' === trim( $html )
			|| ! in_array( $name, $supported_templates, true )
			|| ! class_exists( WP_HTML_Tag_Processor::class )
		) {
			return $html;
		}

		$target = $this->find_numeric_bold_text( $html );
		if ( null === $target ) {
			return $html;
		}

		$formatted = $this->format_for_display( $target['text'] );
		if ( null === $formatted ) {
			return $html;
		}

		$processor  = new WP_HTML_Tag_Processor( $html );
		$bold_index = 0;
		$in_target  = false;

		while ( $processor->next_token() ) {
			if ( '#tag' === $processor->get_token_type() && 'B' === $processor->get_tag() ) {
				if ( $processor->is_tag_closer() ) {
					$in_target = false;
					continue;
				}

				++$bold_index;
				$in_target = $bold_index === $target['index'];
				continue;
			}

			if (
				$in_target
				&& '#text' === $processor->get_token_name()
				&& '' !== trim( $processor->get_modifiable_text() )
			) {
				// number_format_i18n() returns HTML entities for some locales (for
				// example "&nbsp;" as the French thousands separator), while
				// set_modifiable_text() expects plain text and escapes it again.
				$plain = html_entity_decode( (string) $formatted, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				return $processor->set_modifiable_text( $plain ) ? $processor->get_updated_html() : $html;
			}
		}

		return $html;
	}

	/**
	 * Format the user-points value passed to LearnDash's shortcode template.
	 *
	 * @param mixed  $args     Template arguments.
	 * @param string $filepath Template path.
	 * @param bool   $is_echo  Whether the template is echoed.
	 * @return mixed
	 */
	public function filter_user_points_template_args( $args, $filepath = '', $is_echo = false ) {
		unset( $filepath, $is_echo );

		if ( ! is_array( $args ) || ! array_key_exists( 'user_course_points', $args ) ) {
			return $args;
		}

		$formatted = $this->format_for_display( $args['user_course_points'] );
		if ( null !== $formatted ) {
			$args['user_course_points'] = $formatted;
		}

		return $args;
	}

	/**
	 * Format both values passed to LearnDash's course-points access message.
	 *
	 * @param mixed  $args     Template arguments.
	 * @param string $filepath Template path.
	 * @param bool   $is_echo  Whether the template is echoed.
	 * @return mixed
	 */
	public function filter_access_points_template_args( $args, $filepath = '', $is_echo = false ) {
		unset( $filepath, $is_echo );

		if ( ! is_array( $args ) ) {
			return $args;
		}

		foreach ( array( 'course_access_points', 'user_course_points' ) as $key ) {
			if ( ! array_key_exists( $key, $args ) ) {
				continue;
			}

			$formatted = $this->format_for_display( $args[ $key ] );
			if ( null !== $formatted ) {
				$args[ $key ] = $formatted;
			}
		}

		return $args;
	}

	/**
	 * Format only LearnDash's native profile Points statistic.
	 *
	 * @param mixed $stats   Profile statistics.
	 * @param int   $user_id Profile user ID.
	 * @return mixed
	 */
	public function filter_profile_stats( $stats, $user_id = 0 ) {
		unset( $user_id );

		if ( ! is_array( $stats ) ) {
			return $stats;
		}

		foreach ( $stats as $index => $stat ) {
			if ( ! is_array( $stat ) || ! isset( $stat['class'] ) || ! is_string( $stat['class'] ) || ! array_key_exists( 'value', $stat ) ) {
				continue;
			}

			$classes = preg_split( '/\s+/', trim( $stat['class'] ) );
			if ( ! is_array( $classes ) || ! in_array( 'ld-profile-stat-points', $classes, true ) ) {
				continue;
			}

			$formatted = $this->format_for_display( $stat['value'] );
			if ( null !== $formatted ) {
				$stats[ $index ]['value'] = $formatted;
			}
		}

		return $stats;
	}

	/**
	 * Let LearnDash's access message accept preformatted display strings.
	 *
	 * LearnDash hard-codes one-decimal `%f` placeholders in both its Legacy and LD30
	 * templates. Replacing only those two placeholders with `%s` retains the active
	 * LearnDash translation while allowing the template-argument filter above to supply
	 * the selected visual precision.
	 *
	 * @param mixed  $translation Translated text.
	 * @param string $text        Original text.
	 * @param string $context     Translation context.
	 * @param string $domain      Text domain.
	 * @return mixed
	 */
	public function filter_access_message_translation( $translation, $text, $context, $domain ) {
		unset( $context );

		$source = 'To take this %1$s you need at least %2$.01f total points. You currently have %3$.01f points.';
		if ( 'learndash' !== $domain || $source !== $text || ! is_string( $translation ) ) {
			return $translation;
		}

		$filtered = preg_replace_callback(
			'/%([23])\$\.0*1f/',
			static function ( $matches ) {
				return '%' . $matches[1] . '$s';
			},
			$translation
		);

		return is_string( $filtered ) ? $filtered : $translation;
	}

	/**
	 * Locate one unambiguous numeric text node wrapped directly in a bold tag.
	 *
	 * @param string $html Template HTML.
	 * @return array{index:int,text:string}|null
	 */
	private function find_numeric_bold_text( $html ) {
		$processor       = new WP_HTML_Tag_Processor( $html );
		$bold_index      = 0;
		$current_index   = 0;
		$current_text    = '';
		$current_nodes   = 0;
		$current_invalid = false;
		$in_bold         = false;
		$candidate       = null;

		while ( $processor->next_token() ) {
			if ( '#tag' === $processor->get_token_type() ) {
				if ( 'B' === $processor->get_tag() ) {
					if ( $processor->is_tag_closer() ) {
						if (
							$in_bold
							&& ! $current_invalid
							&& 1 === $current_nodes
							&& is_numeric( trim( $current_text ) )
						) {
							if ( null !== $candidate ) {
								return null;
							}

							$candidate = array(
								'index' => $current_index,
								'text'  => trim( $current_text ),
							);
						}

						$in_bold = false;
						continue;
					}

					if ( $in_bold ) {
						$current_invalid = true;
						continue;
					}

					++$bold_index;
					$current_index   = $bold_index;
					$current_text    = '';
					$current_nodes   = 0;
					$current_invalid = false;
					$in_bold         = true;
					continue;
				}

				if ( $in_bold ) {
					$current_invalid = true;
				}

				continue;
			}

			if ( $in_bold && '#text' === $processor->get_token_name() && '' !== trim( $processor->get_modifiable_text() ) ) {
				++$current_nodes;
				$current_text = $processor->get_modifiable_text();
			}
		}

		return $in_bold ? null : $candidate;
	}
}
