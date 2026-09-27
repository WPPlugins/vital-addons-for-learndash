<?php
/**
 * Control public LearnDash course-step category and tag archives.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

use LMSCrafter\FeaturePack\Support\PrivateResponse;
use LMSCrafter\FeaturePack\Modules\ModuleInterface;

defined( 'ABSPATH' ) || exit;


/**
 * Apply explicit public archive modes to selected LearnDash taxonomies.
 */
final class CourseTaxonomyArchives implements ModuleInterface {
	/** Preserve LearnDash's complete native registration. */
	private const NATIVE = 'native';
	/** Explicitly expose the public term archive. */
	private const ENABLED = 'enabled';
	/** Explicitly close the public term archive. */
	private const DISABLED = 'disabled';
	/** Private query variable containing the exact result allowlist. */
	private const QUERY_ALLOWED_IDS = '_lmscfp_archive_allowed_ids';

	/**
	 * Normalized archive mode keyed by supported taxonomy.
	 *
	 * @var array<string,string>
	 */
	private $modes;

	/**
	 * Safe course context selected for each visible shared step in this request.
	 *
	 * @var array<int,int>
	 */
	private $archive_course_context = array();

	/** @var CourseTaxonomyArchiveAccess */
	private $access;

	/** @var bool */
	private $registered = false;

	/**
	 * Store allowlisted category and tag modes.
	 *
	 * @param array $settings Clean module settings.
	 */
	public function __construct( array $settings ) {
		$this->modes  = array(
			'ld_course_category' => $this->mode_setting( $settings, 'course_category_mode' ),
			'ld_course_tag'      => $this->mode_setting( $settings, 'course_tag_mode' ),
			'ld_lesson_category' => $this->mode_setting( $settings, 'lesson_category_mode' ),
			'ld_lesson_tag'      => $this->mode_setting( $settings, 'lesson_tag_mode' ),
			'ld_topic_category'  => $this->mode_setting( $settings, 'topic_category_mode' ),
			'ld_topic_tag'       => $this->mode_setting( $settings, 'topic_tag_mode' ),
			'ld_quiz_category'   => $this->mode_setting( $settings, 'quiz_category_mode' ),
			'ld_quiz_tag'        => $this->mode_setting( $settings, 'quiz_tag_mode' ),
		);
		$this->access = new CourseTaxonomyArchiveAccess();
	}

	/**
	 * Register before LearnDash creates its taxonomies.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		if ( count( array_unique( $this->modes ) ) === 1 && self::NATIVE === reset( $this->modes ) ) {
			return;
		}

		add_filter( 'learndash_taxonomy_args', array( $this, 'filter_taxonomy_args' ), 100, 2 );
		add_filter( 'register_taxonomy_args', array( $this, 'filter_wordpress_taxonomy_args' ), 100, 3 );
		if ( in_array( self::ENABLED, $this->modes, true ) ) {
			add_action( 'pre_get_posts', array( $this, 'constrain_public_archive_query' ), PHP_INT_MAX, 1 );
			add_filter( 'posts_results', array( $this, 'filter_visible_archive_posts' ), PHP_INT_MAX, 2 );
			add_filter( 'learndash_post_link_course_id', array( $this, 'filter_archive_step_course_context' ), 20, 3 );
			add_action( 'template_redirect', array( $this, 'send_private_archive_headers' ), 0 );
		}
	}

	/**
	 * Keep enabled taxonomy archives limited to their published object type.
	 *
	 * A third-party plugin can attach a taxonomy to additional post types after
	 * registration. WordPress would then include those objects in the public
	 * archive. Constraining only the main front-end archive query prevents that
	 * cross-type leak while leaving normal WordPress query filters in place.
	 *
	 * @param mixed $query WordPress query object.
	 * @return void
	 */
	public function constrain_public_archive_query( $query ) {
		if (
			is_admin()
			|| ! is_object( $query )
			|| ! method_exists( $query, 'is_main_query' )
			|| ! method_exists( $query, 'is_tax' )
			|| ! method_exists( $query, 'set' )
			|| ! $query->is_main_query()
		) {
			return;
		}

		$taxonomy = $this->enabled_taxonomy_for_query( $query );
		if ( '' === $taxonomy ) {
			return;
		}

		$post_type = $this->post_type_for_taxonomy( $taxonomy );
		$query->set( 'post_type', array( $post_type ) );
		$query->set( 'post_status', 'publish' );
		$query->set( 'ignore_sticky_posts', true );

		$object_ids = $this->archive_object_ids( $query, $taxonomy );
		if ( null === $object_ids ) {
			// The final result guard remains authoritative. WordPress main taxonomy
			// queries normally resolve their term here, so this fallback is reserved
			// for unusual third-party query objects that cannot expose one safely.
			return;
		}

		$allowed_ids = array();
		foreach ( $object_ids as $object_id ) {
			$post = get_post( $object_id );
			if (
				! is_object( $post )
				|| empty( $post->ID )
				|| $post_type !== $post->post_type
				|| 'publish' !== $post->post_status
			) {
				continue;
			}

			if ( 0 === strpos( $taxonomy, 'ld_course_' ) ) {
				$allowed_ids[] = (int) $post->ID;
				continue;
			}

			$course_id = $this->visible_course_context( $post );
			if ( $course_id <= 0 ) {
				continue;
			}

			$allowed_ids[]                                   = (int) $post->ID;
			$this->archive_course_context[ (int) $post->ID ] = $course_id;
		}

		$allowed_ids = array_values( array_unique( array_map( 'absint', $allowed_ids ) ) );
		if ( method_exists( $query, 'get' ) ) {
			$existing = $query->get( 'post__in' );
			if ( is_array( $existing ) && ! empty( $existing ) ) {
				$allowed_ids = array_values( array_intersect( $allowed_ids, array_map( 'absint', $existing ) ) );
			}
		}

		$query->set( self::QUERY_ALLOWED_IDS, $allowed_ids );
		$query->set( 'post__in', empty( $allowed_ids ) ? array( 0 ) : $allowed_ids );

		if ( 0 !== strpos( $taxonomy, 'ld_course_' ) ) {
			$this->mark_response_private();
		}
	}

	/**
	 * Remove protected steps from enabled public step-taxonomy archives.
	 *
	 * Course archives remain public marketing indexes. Lesson, topic, and quiz
	 * archives are different: their titles and excerpts can disclose protected
	 * curriculum. Each bounded result page is therefore filtered through current
	 * LearnDash course access, sample-step, publication, and release-date rules.
	 *
	 * @param mixed $posts Query results.
	 * @param mixed $query WordPress query object.
	 * @return mixed
	 */
	public function filter_visible_archive_posts( $posts, $query ) {
		if ( ! is_array( $posts ) || ! is_object( $query ) ) {
			return $posts;
		}

		$taxonomy = $this->enabled_taxonomy_for_query( $query );
		if ( '' === $taxonomy ) {
			return $posts;
		}

		$post_type   = $this->post_type_for_taxonomy( $taxonomy );
		$allowed_ids = null;
		if ( method_exists( $query, 'get' ) ) {
			$query_allowed = $query->get( self::QUERY_ALLOWED_IDS );
			if ( is_array( $query_allowed ) ) {
				$allowed_ids = array_map( 'absint', $query_allowed );
			}
		}

		$visible = array();
		foreach ( $posts as $post ) {
			if (
				! is_object( $post )
				|| empty( $post->ID )
				|| $post_type !== $post->post_type
				|| 'publish' !== $post->post_status
			) {
				continue;
			}

			if ( is_array( $allowed_ids ) ) {
				if ( in_array( (int) $post->ID, $allowed_ids, true ) ) {
					$visible[] = $post;
				}
				continue;
			}

			if ( 0 === strpos( $taxonomy, 'ld_course_' ) ) {
				$visible[] = $post;
				continue;
			}

			$course_id = $this->visible_course_context( $post );
			if ( $course_id <= 0 ) {
				continue;
			}

			$this->archive_course_context[ (int) $post->ID ] = $course_id;
			$visible[]                                       = $post;
		}

		return $visible;
	}

	/**
	 * Preserve the access-approved course context in Shared Course Steps URLs.
	 *
	 * @param mixed $course_id Native LearnDash course context.
	 * @param mixed $post_link Current post link.
	 * @param mixed $post Current post object.
	 * @return mixed
	 */
	public function filter_archive_step_course_context( $course_id, $post_link, $post ) {
		unset( $post_link );

		if ( is_object( $post ) && ! empty( $post->ID ) && isset( $this->archive_course_context[ (int) $post->ID ] ) ) {
			return $this->archive_course_context[ (int) $post->ID ];
		}

		return $course_id;
	}

	/**
	 * Mark personalized step archives as private/no-store for compatible caches.
	 *
	 * @return void
	 */
	public function send_private_archive_headers() {
		global $wp_query;

		$taxonomy = $this->enabled_taxonomy_for_query( $wp_query );
		if ( '' !== $taxonomy && 0 !== strpos( $taxonomy, 'ld_course_' ) ) {
			$this->mark_response_private();
		}
	}

	/**
	 * Change only public archive routing for LearnDash's selected taxonomies.
	 *
	 * Term management, labels, capabilities, REST support, object types, and every
	 * unrelated registration argument are deliberately preserved.
	 *
	 * @param mixed  $tax_options LearnDash taxonomy registration structure.
	 * @param string $tax_slug Taxonomy being registered.
	 * @return mixed
	 */
	public function filter_taxonomy_args( $tax_options, $tax_slug ) {
		if (
			! is_array( $tax_options )
			|| ! is_scalar( $tax_slug )
			|| ! isset( $this->modes[ (string) $tax_slug ] )
			|| self::NATIVE === $this->modes[ (string) $tax_slug ]
			|| ! isset( $tax_options['tax_args'] )
			|| ! is_array( $tax_options['tax_args'] )
		) {
			return $tax_options;
		}

		$tax_slug                = (string) $tax_slug;
		$tax_options['tax_args'] = $this->apply_mode_to_args( $tax_options['tax_args'], $tax_slug );
		return $tax_options;
	}

	/**
	 * Apply the mode at WordPress's final taxonomy-registration boundary too.
	 *
	 * @param mixed $args Taxonomy arguments.
	 * @param mixed $taxonomy Taxonomy slug.
	 * @param mixed $object_types Object types (preserved).
	 * @return mixed
	 */
	public function filter_wordpress_taxonomy_args( $args, $taxonomy, $object_types = array() ) {
		unset( $object_types );

		if (
			! is_array( $args )
			|| ! is_scalar( $taxonomy )
			|| ! isset( $this->modes[ (string) $taxonomy ] )
			|| self::NATIVE === $this->modes[ (string) $taxonomy ]
		) {
			return $args;
		}

		return $this->apply_mode_to_args( $args, (string) $taxonomy );
	}

	/**
	 * Change routing while preserving authoring, REST, menu, and capability flags.
	 *
	 * @param array<string,mixed> $args Registration arguments.
	 * @param string              $taxonomy Supported taxonomy.
	 * @return array<string,mixed>
	 */
	private function apply_mode_to_args( array $args, $taxonomy ) {
		if ( self::DISABLED === $this->modes[ $taxonomy ] ) {
			$args['publicly_queryable'] = false;
			$args['query_var']          = false;
			$args['rewrite']            = false;

			return $args;
		}

		$args['public']             = true;
		$args['publicly_queryable'] = true;
		if ( empty( $args['query_var'] ) ) {
			$args['query_var'] = true;
		}

		if ( empty( $args['rewrite'] ) || ! is_array( $args['rewrite'] ) ) {
			$args['rewrite'] = array( 'slug' => $this->rewrite_slug( $taxonomy ) );
		}

		return $args;
	}

	/**
	 * Resolve LearnDash's configured permalink base without changing it.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string
	 */
	private function rewrite_slug( $taxonomy ) {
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
		$saved    = get_option( 'learndash_settings_permalinks_taxonomies', array() );
		$value    = is_array( $saved ) && isset( $saved[ $taxonomy ] ) && is_scalar( $saved[ $taxonomy ] )
			? sanitize_title( (string) $saved[ $taxonomy ] )
			: '';

		return '' !== $value ? $value : $defaults[ $taxonomy ];
	}

	/**
	 * Find the enabled taxonomy represented by a public main query.
	 *
	 * @param mixed $query WordPress query object.
	 * @return string
	 */
	private function enabled_taxonomy_for_query( $query ) {
		if (
			is_admin()
			|| ! is_object( $query )
			|| ! method_exists( $query, 'is_main_query' )
			|| ! method_exists( $query, 'is_tax' )
			|| ! $query->is_main_query()
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		) {
			return '';
		}

		foreach ( $this->modes as $taxonomy => $mode ) {
			if ( self::ENABLED === $mode && $query->is_tax( $taxonomy ) ) {
				return $taxonomy;
			}
		}

		return '';
	}

	/**
	 * Resolve the sole object type an approved taxonomy is allowed to expose.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string
	 */
	private function post_type_for_taxonomy( $taxonomy ) {
		$type = 'course';
		if ( false !== strpos( $taxonomy, 'ld_lesson_' ) ) {
			$type = 'lesson';
		} elseif ( false !== strpos( $taxonomy, 'ld_topic_' ) ) {
			$type = 'topic';
		} elseif ( false !== strpos( $taxonomy, 'ld_quiz_' ) ) {
			$type = 'quiz';
		}

		$fallbacks = array(
			'course' => 'sfwd-courses',
			'lesson' => 'sfwd-lessons',
			'topic'  => 'sfwd-topic',
			'quiz'   => 'sfwd-quiz',
		);

		$post_type = function_exists( 'learndash_get_post_type_slug' ) ? learndash_get_post_type_slug( $type ) : '';
		return is_scalar( $post_type ) && '' !== (string) $post_type ? (string) $post_type : $fallbacks[ $type ];
	}

	/**
	 * Resolve all objects assigned to the current term before SQL pagination.
	 *
	 * @param object $query Main taxonomy query.
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<int>|null Null when the current term cannot be resolved.
	 */
	private function archive_object_ids( $query, $taxonomy ) {
		if ( ! function_exists( 'get_objects_in_term' ) ) {
			return null;
		}

		$term = method_exists( $query, 'get_queried_object' ) ? $query->get_queried_object() : null;
		if (
			! is_object( $term )
			|| empty( $term->term_id )
			|| empty( $term->taxonomy )
			|| $taxonomy !== $term->taxonomy
		) {
			return null;
		}

		$term_ids = array( absint( $term->term_id ) );
		if ( function_exists( 'get_taxonomy' ) && function_exists( 'get_term_children' ) ) {
			$taxonomy_object = get_taxonomy( $taxonomy );
			if ( is_object( $taxonomy_object ) && ! empty( $taxonomy_object->hierarchical ) ) {
				$children = get_term_children( absint( $term->term_id ), $taxonomy );
				if ( is_array( $children ) ) {
					$term_ids = array_merge( $term_ids, array_map( 'absint', $children ) );
				}
			}
		}

		$object_ids = get_objects_in_term( array_values( array_unique( $term_ids ) ), $taxonomy );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $object_ids ) ) {
			return null;
		}

		return is_array( $object_ids ) ? array_values( array_unique( array_map( 'absint', $object_ids ) ) ) : null;
	}

	/**
	 * Select one course in which the current visitor may see a step.
	 *
	 * @param object $post LearnDash step post.
	 * @return int
	 */
	private function visible_course_context( $post ) {
		return $this->access->visible_course_context( $post );
	}

	/**
	 * Tell WordPress and compatible page caches not to reuse personalized HTML.
	 *
	 * @return void
	 */
	private function mark_response_private() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin interoperability constant.
			define( 'DONOTCACHEPAGE', true );
		}

		if ( function_exists( 'nocache_headers' ) ) {
			PrivateResponse::send_headers();
		}
	}

	/**
	 * Resolve one mode while distinguishing an absent default from corruption.
	 *
	 * @param array<string,mixed> $settings Settings record.
	 * @param string              $key Mode field.
	 * @return string
	 */
	private function mode_setting( array $settings, $key ) {
		return array_key_exists( $key, $settings )
			? $this->normalize_mode( $settings[ $key ], self::NATIVE )
			: self::ENABLED;
	}

	/**
	 * Normalize a saved archive mode.
	 *
	 * @param mixed  $mode Submitted mode.
	 * @param string $fallback Safe fallback.
	 * @return string
	 */
	private function normalize_mode( $mode, $fallback ) {
		if ( ! is_scalar( $mode ) ) {
			return $fallback;
		}

		$mode = sanitize_key( (string) $mode );

		return in_array( $mode, array( self::NATIVE, self::ENABLED, self::DISABLED ), true ) ? $mode : $fallback;
	}
}
