<?php
/**
 * Read-only compatibility diagnostics for LearnDash taxonomy archive routes.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Report missing LearnDash taxonomies and duplicate effective rewrite bases.
 *
 * This service never registers a taxonomy, changes rewrite-rule order, or flushes
 * routes. It only describes the runtime WordPress has already registered.
 */
final class CourseTaxonomyArchiveDiagnostics {
	/** @var array<string,mixed> */
	private $environment;

	/**
	 * Deterministic environment overrides are intended for isolated tests only.
	 * Production callers should use the empty default.
	 *
	 * @param array<string,mixed> $environment Optional registered-object overrides.
	 */
	public function __construct( array $environment = array() ) {
		$this->environment = $environment;
	}

	/**
	 * Evaluate only taxonomies selected for Vital Addons's public archive mode.
	 *
	 * @param array<string,mixed> $settings Current clean module settings.
	 * @return array{ready:bool,selected:int,issues:array<int,array<string,mixed>>,missing_labels:array<int,string>,collision_labels:array<int,string>}
	 */
	public function report( array $settings ) {
		$taxonomies       = $this->registered_taxonomies();
		$post_types       = $this->registered_post_types();
		$specifications   = $this->supported_taxonomies();
		$projected_bases  = array();
		$issues           = array();
		$missing_labels   = array();
		$collision_labels = array();
		$selected         = 0;

		foreach ( $specifications as $setting_key => $spec ) {
			$mode     = $this->mode( $settings, $setting_key );
			$taxonomy = isset( $taxonomies[ $spec['taxonomy'] ] ) ? $taxonomies[ $spec['taxonomy'] ] : null;

			if ( 'disabled' === $mode || ( ! is_array( $taxonomy ) && ! is_object( $taxonomy ) ) ) {
				$projected_bases[ $spec['taxonomy'] ] = '';
				continue;
			}

			$projected_bases[ $spec['taxonomy'] ] = 'enabled' === $mode
				? $this->selected_base( $spec['taxonomy'], $taxonomy )
				: $this->effective_base( $this->value( $taxonomy, 'rewrite', false ) );
		}

		foreach ( $specifications as $setting_key => $spec ) {
			$mode = $this->mode( $settings, $setting_key );
			if ( 'enabled' !== $mode ) {
				continue;
			}

			++$selected;
			$taxonomy = isset( $taxonomies[ $spec['taxonomy'] ] ) ? $taxonomies[ $spec['taxonomy'] ] : null;
			if ( ! is_array( $taxonomy ) && ! is_object( $taxonomy ) ) {
				$missing_labels[] = $spec['label'];
				$issues[]         = array(
					'type'      => 'missing',
					'taxonomy'  => $spec['taxonomy'],
					'label'     => $spec['label'],
					'base'      => '',
					'conflicts' => array(),
				);
				continue;
			}

			$base = $projected_bases[ $spec['taxonomy'] ];
			if ( '' === $base ) {
				$missing_labels[] = $spec['label'];
				$issues[]         = array(
					'type'      => 'unroutable',
					'taxonomy'  => $spec['taxonomy'],
					'label'     => $spec['label'],
					'base'      => '',
					'conflicts' => array(),
				);
				continue;
			}

			$conflicts = $this->conflicting_claims( $base, $spec['taxonomy'], $taxonomies, $post_types, $projected_bases );
			if ( empty( $conflicts ) ) {
				continue;
			}

			$collision_labels[] = $spec['label'];
			$issues[]           = array(
				'type'      => 'collision',
				'taxonomy'  => $spec['taxonomy'],
				'label'     => $spec['label'],
				'base'      => '/' . trim( $base, '/' ) . '/',
				'conflicts' => $conflicts,
			);
		}

		return array(
			'ready'            => empty( $issues ),
			'selected'         => $selected,
			'issues'           => $issues,
			'missing_labels'   => array_values( array_unique( $missing_labels ) ),
			'collision_labels' => array_values( array_unique( $collision_labels ) ),
		);
	}

	/**
	 * @param array<string,mixed> $settings Current clean settings.
	 * @param string              $setting_key Stable setting key.
	 * @return string
	 */
	private function mode( array $settings, $setting_key ) {
		if ( ! array_key_exists( $setting_key, $settings ) ) {
			return 'enabled';
		}

		if ( ! is_scalar( $settings[ $setting_key ] ) ) {
			return 'native';
		}

		$mode = sanitize_key( (string) $settings[ $setting_key ] );

		return in_array( $mode, array( 'enabled', 'native', 'disabled' ), true ) ? $mode : 'native';
	}

	/**
	 * Predict the route Vital Addons's enabled mode will register. Existing
	 * LearnDash rewrite details win; its saved/default base is only a fallback.
	 *
	 * @param string $taxonomy_key LearnDash taxonomy key.
	 * @param mixed  $taxonomy Registered taxonomy object.
	 * @return string
	 */
	private function selected_base( $taxonomy_key, $taxonomy ) {
		$rewrite = $this->value( $taxonomy, 'rewrite', false );
		$base    = $this->effective_base( $rewrite );
		if ( '' !== $base ) {
			return $base;
		}

		$slug = $this->configured_learndash_base( $taxonomy_key );
		return '' === $slug
			? ''
			: $this->effective_base(
				array(
					'slug'       => $slug,
					'with_front' => true,
				)
			);
	}

	/**
	 * @param string $taxonomy_key LearnDash taxonomy key.
	 * @return string
	 */
	private function configured_learndash_base( $taxonomy_key ) {
		$defaults = array(
			'ld_course_category' => 'course-category',
			'ld_course_tag'      => 'course-tag',
			'ld_lesson_category' => 'lesson-category',
			'ld_lesson_tag'      => 'lesson-tag',
			'ld_topic_category'  => 'topic-category',
			'ld_topic_tag'       => 'topic-tag',
			'ld_quiz_category'   => 'quiz-category',
			'ld_quiz_tag'        => 'quiz-tag',
		);
		$saved    = array_key_exists( 'learndash_bases', $this->environment )
			? $this->environment['learndash_bases']
			: ( function_exists( 'get_option' ) ? get_option( 'learndash_settings_permalinks_taxonomies', array() ) : array() );
		$saved    = is_array( $saved ) ? $saved : array();
		$slug     = isset( $saved[ $taxonomy_key ] ) && is_scalar( $saved[ $taxonomy_key ] )
			? trim( (string) $saved[ $taxonomy_key ], '/' )
			: '';

		return '' !== $slug ? $slug : ( isset( $defaults[ $taxonomy_key ] ) ? $defaults[ $taxonomy_key ] : '' );
	}

	/**
	 * Create one concise card message while the settings dialog retains details.
	 *
	 * @param array<string,mixed> $report Diagnostic report.
	 * @return string
	 */
	public function card_message( array $report ) {
		$issue_count = isset( $report['issues'] ) && is_array( $report['issues'] )
			? count( $report['issues'] )
			: 0;

		if ( $issue_count <= 0 ) {
			return __( 'Review the taxonomy archive settings before use.', 'vital-addons-for-learndash' );
		}

		if ( 1 === $issue_count ) {
			return __( '1 archive route needs attention. Open Settings for the exact fix.', 'vital-addons-for-learndash' );
		}

		return sprintf(
			/* translators: %d is the number of taxonomy archive route issues. */
			__( '%d archive routes need attention. Open Settings for exact fixes.', 'vital-addons-for-learndash' ),
			$issue_count
		);
	}

	/**
	 * Return the eight stable setting/taxonomy mappings in interface order.
	 *
	 * @return array<string,array{taxonomy:string,label:string}>
	 */
	private function supported_taxonomies() {
		return array(
			'course_category_mode' => array(
				'taxonomy' => 'ld_course_category',
				'label'    => __( 'Course category archives', 'vital-addons-for-learndash' ),
			),
			'course_tag_mode'      => array(
				'taxonomy' => 'ld_course_tag',
				'label'    => __( 'Course tag archives', 'vital-addons-for-learndash' ),
			),
			'lesson_category_mode' => array(
				'taxonomy' => 'ld_lesson_category',
				'label'    => __( 'Lesson category archives', 'vital-addons-for-learndash' ),
			),
			'lesson_tag_mode'      => array(
				'taxonomy' => 'ld_lesson_tag',
				'label'    => __( 'Lesson tag archives', 'vital-addons-for-learndash' ),
			),
			'topic_category_mode'  => array(
				'taxonomy' => 'ld_topic_category',
				'label'    => __( 'Topic category archives', 'vital-addons-for-learndash' ),
			),
			'topic_tag_mode'       => array(
				'taxonomy' => 'ld_topic_tag',
				'label'    => __( 'Topic tag archives', 'vital-addons-for-learndash' ),
			),
			'quiz_category_mode'   => array(
				'taxonomy' => 'ld_quiz_category',
				'label'    => __( 'Quiz category archives', 'vital-addons-for-learndash' ),
			),
			'quiz_tag_mode'        => array(
				'taxonomy' => 'ld_quiz_tag',
				'label'    => __( 'Quiz tag archives', 'vital-addons-for-learndash' ),
			),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function registered_taxonomies() {
		if ( array_key_exists( 'taxonomies', $this->environment ) ) {
			return is_array( $this->environment['taxonomies'] ) ? $this->environment['taxonomies'] : array();
		}

		$taxonomies = function_exists( 'get_taxonomies' ) ? get_taxonomies( array(), 'objects' ) : array();
		return is_array( $taxonomies ) ? $taxonomies : array();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function registered_post_types() {
		if ( array_key_exists( 'post_types', $this->environment ) ) {
			return is_array( $this->environment['post_types'] ) ? $this->environment['post_types'] : array();
		}

		$post_types = function_exists( 'get_post_types' ) ? get_post_types( array(), 'objects' ) : array();
		return is_array( $post_types ) ? $post_types : array();
	}

	/**
	 * Find every other registered rewrite route with the same effective base.
	 *
	 * @param string              $base Effective target base.
	 * @param string              $target_taxonomy Target taxonomy key.
	 * @param array<string,mixed> $taxonomies Registered taxonomies.
	 * @param array<string,mixed> $post_types Registered post types.
	 * @param array<string,string> $projected_bases Projected Vital Addons taxonomy routes.
	 * @return array<int,array{kind:string,key:string,label:string,owner:string}>
	 */
	private function conflicting_claims( $base, $target_taxonomy, array $taxonomies, array $post_types, array $projected_bases ) {
		$claims = array();

		foreach ( $taxonomies as $taxonomy_key => $taxonomy ) {
			$taxonomy_key = (string) $taxonomy_key;
			if ( $target_taxonomy === $taxonomy_key || ( ! is_array( $taxonomy ) && ! is_object( $taxonomy ) ) ) {
				continue;
			}

			$other_base = array_key_exists( $taxonomy_key, $projected_bases )
				? $projected_bases[ $taxonomy_key ]
				: $this->effective_base( $this->value( $taxonomy, 'rewrite', false ) );
			if ( '' === $other_base || $base !== $other_base ) {
				continue;
			}

			$claims[] = array(
				'kind'  => 'taxonomy',
				'key'   => $taxonomy_key,
				'label' => $this->object_label( $taxonomy, $taxonomy_key ),
				'owner' => $this->known_owner( 'taxonomy', $taxonomy_key ),
			);
		}

		foreach ( $post_types as $post_type_key => $post_type ) {
			$post_type_key = (string) $post_type_key;
			if ( ! is_array( $post_type ) && ! is_object( $post_type ) ) {
				continue;
			}

			if ( false === $this->value( $post_type, 'rewrite', false ) || $base !== $this->effective_base( $this->value( $post_type, 'rewrite', false ) ) ) {
				continue;
			}

			$claims[] = array(
				'kind'  => 'post_type',
				'key'   => $post_type_key,
				'label' => $this->object_label( $post_type, $post_type_key ),
				'owner' => $this->known_owner( 'post_type', $post_type_key ),
			);
		}

		usort(
			$claims,
			static function ( $left, $right ) {
				return strcmp( $left['kind'] . ':' . $left['key'], $right['kind'] . ':' . $right['key'] );
			}
		);

		return $claims;
	}

	/**
	 * Convert WordPress rewrite data into the actual base beneath the site root.
	 *
	 * @param mixed $rewrite Expanded WordPress rewrite value.
	 * @return string
	 */
	private function effective_base( $rewrite ) {
		if ( ! is_array( $rewrite ) || empty( $rewrite['slug'] ) || ! is_scalar( $rewrite['slug'] ) ) {
			return '';
		}

		$slug = trim( trim( (string) $rewrite['slug'] ), '/' );
		if ( '' === $slug ) {
			return '';
		}

		$with_front = ! array_key_exists( 'with_front', $rewrite ) || ! empty( $rewrite['with_front'] );
		$prefix     = $with_front ? $this->rewrite_front() : $this->rewrite_root();

		return trim( trim( $prefix, '/' ) . '/' . $slug, '/' );
	}

	/**
	 * @return string
	 */
	private function rewrite_front() {
		if ( array_key_exists( 'rewrite_front', $this->environment ) ) {
			return (string) $this->environment['rewrite_front'];
		}

		global $wp_rewrite;
		return is_object( $wp_rewrite ) && isset( $wp_rewrite->front ) ? (string) $wp_rewrite->front : '/';
	}

	/**
	 * @return string
	 */
	private function rewrite_root() {
		if ( array_key_exists( 'rewrite_root', $this->environment ) ) {
			return (string) $this->environment['rewrite_root'];
		}

		global $wp_rewrite;
		return is_object( $wp_rewrite ) && isset( $wp_rewrite->root ) ? (string) $wp_rewrite->root : '/';
	}

	/**
	 * @param mixed  $registered_object Registered object or deterministic test array.
	 * @param string $fallback Stable object key.
	 * @return string
	 */
	private function object_label( $registered_object, $fallback ) {
		$labels = $this->value( $registered_object, 'labels', null );
		$label  = $this->value( $labels, 'name', '' );
		if ( ! is_scalar( $label ) || '' === trim( (string) $label ) ) {
			$label = $this->value( $registered_object, 'label', '' );
		}

		return is_scalar( $label ) && '' !== trim( (string) $label ) ? trim( (string) $label ) : $fallback;
	}

	/**
	 * Identify only stable, well-known keys. Unknown integrations retain their
	 * exact WordPress label and key without guessing an owner.
	 *
	 * @param string $kind Object kind.
	 * @param string $key Registered key.
	 * @return string
	 */
	private function known_owner( $kind, $key ) {
		if ( 'taxonomy' === $kind && $this->lifterlms_is_present() && in_array( $key, array( 'course_cat', 'course_tag' ), true ) ) {
			return 'LifterLMS';
		}

		if ( 'taxonomy' === $kind && 0 === strpos( $key, 'ld_' ) ) {
			return 'LearnDash';
		}

		return '';
	}

	/**
	 * Do not attribute a generic taxonomy key to LifterLMS unless the integration
	 * is actually present. The deterministic override is test-only.
	 *
	 * @return bool
	 */
	private function lifterlms_is_present() {
		if ( array_key_exists( 'lifterlms_present', $this->environment ) ) {
			return (bool) $this->environment['lifterlms_present'];
		}

		return defined( 'LLMS_VERSION' ) || class_exists( 'LifterLMS', false );
	}

	/**
	 * @param mixed  $source Object or array.
	 * @param string $key Property key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	private function value( $source, $key, $fallback ) {
		if ( is_array( $source ) && array_key_exists( $key, $source ) ) {
			return $source[ $key ];
		}

		if ( is_object( $source ) && isset( $source->{$key} ) ) {
			return $source->{$key};
		}

		return $fallback;
	}
}
