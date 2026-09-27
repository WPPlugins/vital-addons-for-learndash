<?php
/**
 * Read-only LearnDash visibility policy for public taxonomy archives.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Course;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve a safe course context without invoking LearnDash helpers that can
 * normalize course graphs, expire access, or auto-complete progress on reads.
 */
final class CourseTaxonomyArchiveAccess {
	/** @var array<int,array<int,array<int>|null>> */
	private $course_path_cache = array();

	/** @var array<int,array<int>> */
	private $course_linear_cache = array();

	/** @var array<string,bool> */
	private $course_access_cache = array();

	/** @var array<string,bool> */
	private $step_completion_cache = array();

	/** @var array<int,array<string,mixed>> */
	private $user_progress_cache = array();

	/**
	 * Select one verified course in which the visitor may view a step.
	 *
	 * @param object $post Published LearnDash step post.
	 * @return int
	 */
	public function visible_course_context( $post ) {
		if ( ! is_object( $post ) || empty( $post->ID ) ) {
			return 0;
		}

		$user_id = get_current_user_id();
		foreach ( $this->course_ids_for_step( (int) $post->ID ) as $course_id ) {
			$course = get_post( $course_id );
			if (
				! is_object( $course )
				|| 'publish' !== $course->post_status
				|| $this->post_type( 'course' ) !== $course->post_type
			) {
				continue;
			}

			$path = $this->course_path_for_step( $course_id, (int) $post->ID );
			if ( null === $path ) {
				continue;
			}

			// Editors are authorized to inspect their content, but a course must
			// still be published and the step must belong to its verified graph.
			if ( current_user_can( 'edit_post', (int) $post->ID ) ) {
				return $course_id;
			}

			if ( ! $this->published_parent_chain( $path ) || ! $this->release_schedule_allows( $post, $path, $course_id, $user_id ) ) {
				continue;
			}

			// Sample status never bypasses an unreleased drip date. The native
			// sample-access filter also lets Sample Lesson Controls require login.
			if ( $this->is_sample_for_course( $post, $path, $course_id, $user_id ) ) {
				return $course_id;
			}

			if (
				! $this->read_only_course_access( $course_id, $user_id, (int) $post->ID )
				|| ! $this->course_requirements_allow( $course_id, $user_id )
				|| ! $this->progression_allows( (int) $post->ID, $course_id, $user_id )
			) {
				continue;
			}

			return $course_id;
		}

		return 0;
	}

	/**
	 * Read candidate relationships and validate each against the actual graph.
	 *
	 * @param int $step_id Step post ID.
	 * @return array<int>
	 */
	private function course_ids_for_step( $step_id ) {
		$course_ids = array();
		$primary    = get_post_meta( $step_id, 'course_id', true );
		if ( is_scalar( $primary ) && absint( $primary ) > 0 ) {
			$course_ids[] = absint( $primary );
		}

		$shared_steps = function_exists( 'learndash_is_course_shared_steps_enabled' )
			&& true === learndash_is_course_shared_steps_enabled();
		if ( $shared_steps ) {
			$secondary = array();
			$metadata  = get_post_meta( $step_id );
			if ( is_array( $metadata ) ) {
				foreach ( $metadata as $meta_key => $values ) {
					if ( ! preg_match( '/^ld_course_([0-9]+)$/', (string) $meta_key, $matches ) ) {
						continue;
					}

					$course_id = absint( $matches[1] );
					$values    = is_array( $values ) ? $values : array( $values );
					foreach ( $values as $value ) {
						if ( is_scalar( $value ) && absint( $value ) === $course_id ) {
							$secondary[] = $course_id;
							break;
						}
					}
				}
			}

			sort( $secondary, SORT_NUMERIC );
			$course_ids = array_merge( $course_ids, $secondary );
		}

		$validated = array();
		foreach ( array_values( array_unique( $course_ids ) ) as $course_id ) {
			if ( null !== $this->course_path_for_step( $course_id, $step_id ) ) {
				$validated[] = $course_id;
			}
		}

		return $validated;
	}

	/**
	 * Resolve a parent path from raw Course Builder data.
	 *
	 * An empty array is a valid root-level step. Null means no verified membership.
	 *
	 * @param int $course_id Course ID.
	 * @param int $step_id Step ID.
	 * @return array<int>|null
	 */
	private function course_path_for_step( $course_id, $step_id ) {
		if ( isset( $this->course_path_cache[ $course_id ] ) && array_key_exists( $step_id, $this->course_path_cache[ $course_id ] ) ) {
			return $this->course_path_cache[ $course_id ][ $step_id ];
		}

		$raw       = get_post_meta( $course_id, 'ld_course_steps', true );
		$hierarchy = null;
		if ( is_array( $raw ) ) {
			if ( isset( $raw['steps']['h'] ) && is_array( $raw['steps']['h'] ) ) {
				$hierarchy = $raw['steps']['h'];
			} elseif ( isset( $raw['h'] ) && is_array( $raw['h'] ) ) {
				$hierarchy = $raw['h'];
			}
		}

		if ( is_array( $hierarchy ) ) {
			$step = get_post( $step_id );
			$path = is_object( $step )
				? $this->find_step_path( $hierarchy, $step_id, (string) $step->post_type, array() )
				: null;
		} elseif ( function_exists( 'learndash_is_course_builder_enabled' ) && ! learndash_is_course_builder_enabled() ) {
			$path = $this->legacy_step_path( $course_id, $step_id );
		} else {
			$path = null;
		}

		if ( ! isset( $this->course_path_cache[ $course_id ] ) ) {
			$this->course_path_cache[ $course_id ] = array();
		}
		$this->course_path_cache[ $course_id ][ $step_id ] = $path;

		return $path;
	}

	/**
	 * @param array<mixed> $hierarchy Current graph branch.
	 * @param int          $target_id Target step ID.
	 * @param string       $target_type Target LearnDash post type.
	 * @param array<int>   $parents Current parent path.
	 * @return array<int>|null
	 */
	private function find_step_path( array $hierarchy, $target_id, $target_type, array $parents ) {
		$supported_types = array(
			$this->post_type( 'lesson' ),
			$this->post_type( 'topic' ),
			$this->post_type( 'quiz' ),
		);

		foreach ( $hierarchy as $branch_type => $nodes ) {
			if ( ! in_array( (string) $branch_type, $supported_types, true ) ) {
				continue;
			}

			$branch_type = (string) $branch_type;
			if ( ! is_array( $nodes ) ) {
				continue;
			}

			foreach ( $nodes as $node_id => $children ) {
				if ( absint( $node_id ) <= 0 ) {
					continue;
				}

				$node_id = absint( $node_id );
				$node    = get_post( $node_id );
				if ( ! is_object( $node ) || $branch_type !== $node->post_type ) {
					continue;
				}

				if ( $node_id === $target_id && $branch_type === $target_type ) {
					return $parents;
				}

				if ( is_array( $children ) ) {
					$found = $this->find_step_path( $children, $target_id, $target_type, array_merge( $parents, array( $node_id ) ) );
					if ( null !== $found ) {
						return $found;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Verify legacy (Course Builder disabled) relationships without normalization.
	 *
	 * @param int $course_id Course ID.
	 * @param int $step_id Step ID.
	 * @return array<int>|null
	 */
	private function legacy_step_path( $course_id, $step_id ) {
		$step = get_post( $step_id );
		if ( ! is_object( $step ) ) {
			return null;
		}

		$stored_course = get_post_meta( $step_id, 'course_id', true );
		if ( ! is_scalar( $stored_course ) || absint( $stored_course ) !== $course_id ) {
			return null;
		}

		if ( $this->post_type( 'lesson' ) === $step->post_type ) {
			return array();
		}

		$parent_id = get_post_meta( $step_id, 'lesson_id', true );
		if ( ! is_scalar( $parent_id ) || absint( $parent_id ) <= 0 ) {
			return null;
		}

		$parent_id = absint( $parent_id );
		$parent    = get_post( $parent_id );
		if ( ! is_object( $parent ) ) {
			return null;
		}

		if ( $this->post_type( 'lesson' ) === $parent->post_type ) {
			return array( $parent_id );
		}

		if ( $this->post_type( 'topic' ) !== $parent->post_type ) {
			return null;
		}

		$lesson_id = get_post_meta( $parent_id, 'lesson_id', true );
		if ( ! is_scalar( $lesson_id ) || absint( $lesson_id ) <= 0 ) {
			return null;
		}

		return array( absint( $lesson_id ), $parent_id );
	}

	/**
	 * @param array<int> $path Verified parent path.
	 * @return bool
	 */
	private function published_parent_chain( array $path ) {
		foreach ( $path as $parent_id ) {
			$parent = get_post( $parent_id );
			if ( ! is_object( $parent ) || 'publish' !== $parent->post_status ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param object     $post Step post.
	 * @param array<int> $path Verified parent path.
	 * @param int        $course_id Course ID.
	 * @param int        $user_id User ID.
	 * @return bool
	 */
	private function is_sample_for_course( $post, array $path, $course_id, $user_id ) {
		if ( ! function_exists( 'learndash_is_sample' ) ) {
			return false;
		}

		$lesson_id = $this->post_type( 'lesson' ) === $post->post_type
			? (int) $post->ID
			: $this->lesson_id_from_path( $path );
		if ( $lesson_id <= 0 || ! learndash_is_sample( $lesson_id ) ) {
			return false;
		}

		return (bool) apply_filters( 'learndash_lesson_sample_access', true, $lesson_id, $course_id, $user_id );
	}

	/**
	 * @param array<int> $path Parent path.
	 * @return int
	 */
	private function lesson_id_from_path( array $path ) {
		foreach ( $path as $parent_id ) {
			$parent = get_post( $parent_id );
			if ( is_object( $parent ) && $this->post_type( 'lesson' ) === $parent->post_type ) {
				return (int) $parent->ID;
			}
		}

		return 0;
	}

	/**
	 * Evaluate course access without LearnDash's mutating expiry function.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @param int $step_id Step used by LearnDash's access extension point.
	 * @return bool
	 */
	private function read_only_course_access( $course_id, $user_id, $step_id ) {
		$cache_key = $course_id . ':' . $user_id;
		if ( isset( $this->course_access_cache[ $cache_key ] ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
			return (bool) apply_filters( 'sfwd_lms_has_access', $this->course_access_cache[ $cache_key ], $step_id, $user_id );
		}

		if ( $user_id > 0 && function_exists( 'learndash_can_user_autoenroll_courses' ) && learndash_can_user_autoenroll_courses( $user_id ) ) {
			return $this->cache_course_access( $cache_key, true, $step_id, $user_id );
		}

		$price_type = $this->scalar_setting( $course_id, 'course_price_type' );
		$price      = $this->course_setting( $course_id, 'course_price' );
		// LearnDash only treats a course as public when it is Open, or Buy Now
		// with no price. The legacy course_join key matters only together with
		// Buy Now; an empty course_join on a Closed/Free/Recurring course must
		// not make its lessons public.
		if (
			'open' === $price_type
			|| ( 'paynow' === $price_type && empty( $price ) )
		) {
			return $this->cache_course_access( $cache_key, true, $step_id, $user_id );
		}

		if ( $user_id <= 0 ) {
			return $this->cache_course_access( $cache_key, false, $step_id, $user_id );
		}

		$direct_from = 0;
		$legacy      = function_exists( 'learndash_use_legacy_course_access_list' ) && learndash_use_legacy_course_access_list();
		if ( $legacy ) {
			$access_list = $this->course_setting( $course_id, 'course_access_list' );
			if ( is_string( $access_list ) ) {
				$access_list = explode( ',', $access_list );
			}
			$access_list = is_array( $access_list ) ? array_map( 'absint', $access_list ) : array();
			if ( in_array( $user_id, $access_list, true ) ) {
				$raw_direct  = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
				$direct_from = is_scalar( $raw_direct ) && absint( $raw_direct ) > 0 ? absint( $raw_direct ) : 1;
			}
		} else {
			$raw_direct  = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
			$direct_from = is_scalar( $raw_direct ) ? absint( $raw_direct ) : 0;
		}

		$group_from = $this->read_only_group_access_from( $user_id, $course_id );
		if ( $direct_from <= 0 && $group_from <= 0 ) {
			return $this->cache_course_access( $cache_key, false, $step_id, $user_id );
		}

		if (
			! $legacy
			&& $group_from <= 0
			&& $direct_from > 0
			&& ! $this->product_dates_allow( $course_id, $user_id, true )
		) {
			return $this->cache_course_access( $cache_key, false, $step_id, $user_id );
		}

		$access_from = $group_from;
		if ( $direct_from > 0 ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
			$filtered_access_from = apply_filters( 'ld_course_access_from', $direct_from, $course_id, $user_id );
			$access_from          = is_scalar( $filtered_access_from ) ? absint( $filtered_access_from ) : 0;
		}

		$expire          = $this->course_setting( $course_id, 'expire_access' );
		$expire_days_raw = $this->course_setting( $course_id, 'expire_access_days' );
		$expire_days     = is_scalar( $expire_days_raw ) ? absint( $expire_days_raw ) : 0;
		$day_seconds     = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		$expires_on      = 0;
		if ( ! empty( $expire ) && $expire_days > 0 && $access_from > 1 ) {
			$expires_on = $access_from + ( $expire_days * $day_seconds );
			$extended   = get_user_meta( $user_id, 'learndash_course_' . $course_id . '_access_extended_until', true );
			if ( is_scalar( $extended ) && absint( $extended ) > $expires_on ) {
				$expires_on = absint( $extended );
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
		$filtered_expiry = apply_filters( 'ld_course_access_expires_on', $expires_on, $course_id, $user_id );
		if ( is_scalar( $filtered_expiry ) && absint( $filtered_expiry ) > 0 && time() >= absint( $filtered_expiry ) ) {
			return $this->cache_course_access( $cache_key, false, $step_id, $user_id );
		}

		return $this->cache_course_access( $cache_key, true, $step_id, $user_id );
	}

	/**
	 * Preserve LearnDash's public course-access extension point after the native
	 * decision has been reproduced without its expiry and relationship writes.
	 *
	 * @param string $cache_key Request-local cache key.
	 * @param bool   $has_access Read-only native-equivalent result.
	 * @param int    $step_id Step ID passed to LearnDash's public filter.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	private function cache_course_access( $cache_key, $has_access, $step_id, $user_id ) {
		$this->course_access_cache[ $cache_key ] = (bool) $has_access;

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
		return (bool) apply_filters( 'sfwd_lms_has_access', (bool) $has_access, $step_id, $user_id );
	}

	/**
	 * Read explicit group membership and course linkage without transients.
	 *
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return int Earliest active group-course timestamp, or zero.
	 */
	private function read_only_group_access_from( $user_id, $course_id ) {
		$access_times = array();
		foreach ( $this->read_only_user_group_ids( $user_id ) as $group_id ) {
			$group = get_post( $group_id );
			if (
				! is_object( $group )
				|| 'publish' !== $group->post_status
				|| $this->post_type( 'group' ) !== $group->post_type
				|| ! $this->product_dates_allow( $group_id, $user_id )
			) {
				continue;
			}

			$enrolled          = get_post_meta( $course_id, 'learndash_group_enrolled_' . $group_id, true );
			$filtered_enrolled = is_scalar( $enrolled )
				? apply_filters( 'learndash_group_course_access_from', absint( $enrolled ), $group_id, $course_id )
				: 0;
			$enrolled          = is_scalar( $filtered_enrolled ) ? absint( $filtered_enrolled ) : 0;
			if ( is_scalar( $enrolled ) && absint( $enrolled ) > 0 && absint( $enrolled ) <= time() ) {
				$access_from = absint( $enrolled );
				if ( defined( 'LEARNDASH_GROUP_ENROLLED_COURSE_FROM_USER_REGISTRATION' ) && LEARNDASH_GROUP_ENROLLED_COURSE_FROM_USER_REGISTRATION ) {
					$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
					if ( is_object( $user ) && ! empty( $user->user_registered ) ) {
						$registered = strtotime( (string) $user->user_registered );
						if ( false !== $registered && $registered > $access_from ) {
							$access_from = $registered;
						}
					}
				}

				$access_times[ $group_id ] = $access_from;
			}
		}

		$access_times = apply_filters( 'learndash_user_group_enrolled_to_course_from_timestamps', $access_times, $user_id, $course_id );
		if ( ! is_array( $access_times ) || empty( $access_times ) ) {
			return 0;
		}

		$normalized_times = array();
		foreach ( $access_times as $group_id => $timestamp ) {
			if ( is_scalar( $timestamp ) && absint( $timestamp ) > 0 ) {
				$normalized_times[ absint( $group_id ) ] = absint( $timestamp );
			}
		}
		if ( empty( $normalized_times ) ) {
			return 0;
		}

		asort( $normalized_times, SORT_NUMERIC );
		$selected_group = (int) array_key_first( $normalized_times );
		$access_from    = (int) reset( $normalized_times );
		if ( $access_from > time() ) {
			return 0;
		}

		return absint( apply_filters( 'learndash_user_group_enrolled_to_course_from', $access_from, $user_id, $course_id, $selected_group ) );
	}

	/**
	 * Read explicit group and optional managed Group Leader memberships.
	 *
	 * @param int $user_id User ID.
	 * @return array<int>
	 */
	private function read_only_user_group_ids( $user_id ) {
		$metadata = get_user_meta( $user_id );
		if ( ! is_array( $metadata ) ) {
			return array();
		}

		$include_managed = function_exists( 'learndash_is_group_leader_user' )
			&& learndash_is_group_leader_user( $user_id )
			&& class_exists( 'LearnDash_Settings_Section' )
			&& 'yes' === \LearnDash_Settings_Section::get_section_setting(
				'LearnDash_Settings_Section_Groups_Group_Leader_User',
				'groups_autoenroll_managed'
			);

		$patterns = array( '/^learndash_group_users_([0-9]+)$/' );
		if ( $include_managed ) {
			$patterns[] = '/^learndash_group_leaders_([0-9]+)$/';
		}

		$group_ids = array();
		foreach ( $metadata as $meta_key => $values ) {
			foreach ( $patterns as $pattern ) {
				if ( ! preg_match( $pattern, (string) $meta_key, $matches ) ) {
					continue;
				}

				$group_id = absint( $matches[1] );
				$values   = is_array( $values ) ? $values : array( $values );
				foreach ( $values as $value ) {
					if ( is_scalar( $value ) && absint( $value ) === $group_id ) {
						$group_ids[] = $group_id;
						break;
					}
				}
			}
		}

		$group_ids = array_values( array_unique( $group_ids ) );
		if (
			function_exists( 'learndash_is_groups_hierarchical_enabled' )
			&& learndash_is_groups_hierarchical_enabled()
			&& function_exists( 'learndash_get_group_children' )
		) {
			foreach ( $group_ids as $group_id ) {
				$children = learndash_get_group_children( $group_id );
				if ( is_array( $children ) ) {
					$group_ids = array_merge( $group_ids, array_map( 'absint', $children ) );
				}
			}
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $group_ids ) ) ) );
	}

	/**
	 * Apply Product start/end dates without calling Product::user_has_access().
	 *
	 * @param int  $product_id Course or group ID.
	 * @param int  $user_id User ID.
	 * @param bool $allow_missing Whether a missing product model preserves access.
	 * @return bool
	 */
	private function product_dates_allow( $product_id, $user_id, $allow_missing = false ) {
		$class_name = '\\LearnDash\\Core\\Models\\Product';
		if ( ! $this->runtime_class_method_exists( $class_name, 'find' ) ) {
			return true;
		}

		try {
			$product = $class_name::find( (int) $product_id );
			if ( ! is_object( $product ) ) {
				return (bool) $allow_missing;
			}

			if ( ! method_exists( $product, 'has_started' ) || ! method_exists( $product, 'has_ended' ) ) {
				return false;
			}

			return $product->has_started() && ! $product->has_ended( $user_id );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Feature-detect an optional dependency without teaching static analysis
	 * that the dependency must exist in every supported runtime.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @param string $method_name Method name.
	 * @return bool
	 */
	private function runtime_class_method_exists( $class_name, $method_name ) {
		return class_exists( $class_name ) && method_exists( $class_name, $method_name );
	}

	/**
	 * Enforce prerequisite and course-point enrollment requirements read-only.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function course_requirements_allow( $course_id, $user_id ) {
		$requirements         = $this->scalar_setting( $course_id, 'requirements_for_enrollment' );
		$prerequisites        = $this->course_setting( $course_id, 'course_prerequisite' );
		$prerequisites        = is_array( $prerequisites ) ? array_values( array_filter( array_map( 'absint', $prerequisites ) ) ) : array();
		$prerequisite_enabled = ! empty( $prerequisites ) && (
			'course_prerequisite_enabled' === $requirements
			|| 'on' === $this->scalar_setting( $course_id, 'course_prerequisite_enabled' )
		);

		if ( $prerequisite_enabled ) {
			if ( $user_id <= 0 ) {
				return false;
			}

			$statuses = array();
			foreach ( $prerequisites as $prerequisite_id ) {
				$statuses[] = $this->course_completed_read_only( $user_id, $prerequisite_id );
			}

			$compare = strtoupper( $this->scalar_setting( $course_id, 'course_prerequisite_compare' ) );
			if ( 'ALL' === $compare && in_array( false, $statuses, true ) ) {
				return false;
			}
			if ( 'ANY' === $compare && ! in_array( true, $statuses, true ) ) {
				return false;
			}
			if ( ! in_array( $compare, array( 'ALL', 'ANY' ), true ) ) {
				return false;
			}
		}

		$points_enabled  = 'course_points_enabled' === $requirements
			|| 'on' === $this->scalar_setting( $course_id, 'course_points_enabled' );
		$points_setting  = $this->course_setting( $course_id, 'course_points_access' );
		$points_required = is_scalar( $points_setting ) ? (float) $points_setting : 0;
		if ( $points_enabled && $points_required > 0 ) {
			if ( $user_id <= 0 || ! function_exists( 'learndash_get_user_course_points' ) ) {
				return false;
			}

			if ( (float) learndash_get_user_course_points( $user_id ) < $points_required ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private function course_completed_read_only( $user_id, $course_id ) {
		$completed = get_user_meta( $user_id, 'course_completed_' . $course_id, true );
		if ( ! empty( $completed ) ) {
			return true;
		}

		$progress = $this->user_progress( $user_id );
		return isset( $progress[ $course_id ]['status'] ) && 'completed' === $progress[ $course_id ]['status'];
	}

	/**
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function progression_allows( $step_id, $course_id, $user_id ) {
		if ( ! function_exists( 'learndash_lesson_progression_enabled' ) || ! learndash_lesson_progression_enabled( $course_id ) ) {
			return true;
		}

		if ( $user_id <= 0 ) {
			return false;
		}

		if ( function_exists( 'learndash_can_user_bypass' ) && learndash_can_user_bypass(
			$user_id,
			'learndash_course_progression',
			array(
				'course_id' => $course_id,
				'step_id'   => $step_id,
			)
		) ) {
			return true;
		}

		if ( $this->step_complete_read_only( $user_id, $course_id, $step_id ) ) {
			return true;
		}

		$linear = $this->course_linear_steps( $course_id );
		$index  = array_search( $step_id, $linear, true );
		if ( false === $index ) {
			return false;
		}

		foreach ( array_slice( $linear, 0, $index ) as $previous_id ) {
			if ( ! $this->step_complete_read_only( $user_id, $course_id, $previous_id ) ) {
				return (bool) apply_filters( 'learndash_previous_step_completed', false, $step_id, $user_id );
			}
		}

		$path    = $this->course_path_for_step( $course_id, $step_id );
		$visible = is_array( $path ) && $this->video_progression_allows( $path, $course_id, $user_id );

		return (bool) apply_filters( 'learndash_previous_step_completed', $visible, $step_id, $user_id );
	}

	/**
	 * Honor LearnDash's parent-video gate without constructing course models.
	 *
	 * @param array<int> $path Verified lesson/topic parent path.
	 * @param int        $course_id Course ID.
	 * @param int        $user_id User ID.
	 * @return bool
	 */
	private function video_progression_allows( array $path, $course_id, $user_id ) {
		if ( empty( $path ) ) {
			return true;
		}

		$parents = array_reverse( $path );
		foreach ( array_slice( $parents, 0, 2 ) as $parent_id ) {
			if ( ! $this->requires_video_before_children( $parent_id ) ) {
				continue;
			}

			return $this->video_complete_read_only( $parent_id, $course_id, $user_id );
		}

		return true;
	}

	/**
	 * @param int $step_id Parent lesson or topic ID.
	 * @return bool
	 */
	private function requires_video_before_children( $step_id ) {
		return 'on' === $this->scalar_setting( $step_id, 'lesson_video_enabled' )
			&& '' !== trim( $this->scalar_setting( $step_id, 'lesson_video_url' ) )
			&& 'BEFORE' === strtoupper( $this->scalar_setting( $step_id, 'lesson_video_shown' ) );
	}

	/**
	 * Reproduce the read-only parts of LearnDash's video completion check.
	 *
	 * @param int $step_id Parent step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function video_complete_read_only( $step_id, $course_id, $user_id ) {
		foreach ( $this->course_descendant_ids( $course_id, $step_id ) as $child_id ) {
			if ( $this->step_complete_read_only( $user_id, $course_id, $child_id ) ) {
				return true;
			}
		}

		$url        = html_entity_decode( trim( $this->scalar_setting( $step_id, 'lesson_video_url' ) ) );
		$cookie_key = 'learndash-video-progress-' . md5( 'learndash_video_' . $user_id . '_' . $course_id . '_' . $step_id . '_' . $url );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Type-checked below and sanitized before JSON decoding.
		$raw_cookie = isset( $_COOKIE[ $cookie_key ] ) ? wp_unslash( $_COOKIE[ $cookie_key ] ) : '';
		if ( ! is_scalar( $raw_cookie ) ) {
			return false;
		}

		$cookie = sanitize_text_field( (string) $raw_cookie );
		$data   = json_decode( $cookie, true );

		return is_array( $data ) && isset( $data['video_state'] ) && 'complete' === $data['video_state'];
	}

	/**
	 * @param int $course_id Course ID.
	 * @param int $parent_id Parent lesson or topic ID.
	 * @return array<int>
	 */
	private function course_descendant_ids( $course_id, $parent_id ) {
		$raw       = get_post_meta( $course_id, 'ld_course_steps', true );
		$hierarchy = is_array( $raw ) && isset( $raw['steps']['h'] ) && is_array( $raw['steps']['h'] )
			? $raw['steps']['h']
			: ( is_array( $raw ) && isset( $raw['h'] ) && is_array( $raw['h'] ) ? $raw['h'] : array() );

		$children = $this->find_node_children( $hierarchy, $parent_id );
		if ( null === $children ) {
			return array();
		}

		$ids = array();
		$this->collect_node_ids( $children, $ids );

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array<mixed> $hierarchy Hierarchy branch.
	 * @param int          $target_id Parent step ID.
	 * @return array<mixed>|null
	 */
	private function find_node_children( array $hierarchy, $target_id ) {
		foreach ( $hierarchy as $nodes ) {
			if ( ! is_array( $nodes ) ) {
				continue;
			}

			foreach ( $nodes as $node_id => $children ) {
				if ( absint( $node_id ) === $target_id ) {
					return is_array( $children ) ? $children : array();
				}
				if ( is_array( $children ) ) {
					$found = $this->find_node_children( $children, $target_id );
					if ( null !== $found ) {
						return $found;
					}
				}
			}
		}

		return null;
	}

	/**
	 * @param array<mixed> $hierarchy Hierarchy branch.
	 * @param array<int>   $ids Collected descendant IDs.
	 * @return void
	 */
	private function collect_node_ids( array $hierarchy, array &$ids ) {
		foreach ( $hierarchy as $nodes ) {
			if ( ! is_array( $nodes ) ) {
				continue;
			}

			foreach ( $nodes as $node_id => $children ) {
				if ( absint( $node_id ) > 0 ) {
					$ids[] = absint( $node_id );
				}
				if ( is_array( $children ) ) {
					$this->collect_node_ids( $children, $ids );
				}
			}
		}
	}

	/**
	 * @param int $course_id Course ID.
	 * @return array<int>
	 */
	private function course_linear_steps( $course_id ) {
		if ( isset( $this->course_linear_cache[ $course_id ] ) ) {
			return $this->course_linear_cache[ $course_id ];
		}

		$raw       = get_post_meta( $course_id, 'ld_course_steps', true );
		$hierarchy = is_array( $raw ) && isset( $raw['steps']['h'] ) && is_array( $raw['steps']['h'] )
			? $raw['steps']['h']
			: ( is_array( $raw ) && isset( $raw['h'] ) && is_array( $raw['h'] ) ? $raw['h'] : array() );
		$linear    = array();
		$this->flatten_completion_order( $hierarchy, $linear );
		$this->course_linear_cache[ $course_id ] = array_values( array_unique( $linear ) );

		return $this->course_linear_cache[ $course_id ];
	}

	/**
	 * @param array<mixed> $hierarchy Hierarchy branch.
	 * @param array<int>   $linear Collected step IDs.
	 * @return void
	 */
	private function flatten_completion_order( array $hierarchy, array &$linear ) {
		foreach ( $hierarchy as $nodes ) {
			if ( ! is_array( $nodes ) ) {
				continue;
			}

			foreach ( $nodes as $node_id => $children ) {
				if ( is_array( $children ) ) {
					$this->flatten_completion_order( $children, $linear );
				}
				if ( absint( $node_id ) > 0 ) {
					$linear[] = absint( $node_id );
				}
			}
		}
	}

	/**
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @param int $step_id Step ID.
	 * @return bool
	 */
	private function step_complete_read_only( $user_id, $course_id, $step_id ) {
		$cache_key = $user_id . ':' . $course_id . ':' . $step_id;
		if ( isset( $this->step_completion_cache[ $cache_key ] ) ) {
			return $this->step_completion_cache[ $cache_key ];
		}

		if ( $this->course_completed_read_only( $user_id, $course_id ) ) {
			$this->step_completion_cache[ $cache_key ] = true;
			return true;
		}

		$post     = get_post( $step_id );
		$progress = $this->user_progress( $user_id );
		$course   = isset( $progress[ $course_id ] ) && is_array( $progress[ $course_id ] ) ? $progress[ $course_id ] : array();
		$complete = false;

		if ( is_object( $post ) && $this->post_type( 'lesson' ) === $post->post_type ) {
			$complete = ! empty( $course['lessons'][ $step_id ] );
		} elseif ( is_object( $post ) && $this->post_type( 'topic' ) === $post->post_type ) {
			if ( isset( $course['topics'] ) && is_array( $course['topics'] ) ) {
				foreach ( $course['topics'] as $topics ) {
					if ( is_array( $topics ) && ! empty( $topics[ $step_id ] ) ) {
						$complete = true;
						break;
					}
				}
			}
		} elseif ( is_object( $post ) && $this->post_type( 'quiz' ) === $post->post_type ) {
			$complete = $this->quiz_complete_read_only( $user_id, $course_id, $step_id );
		}

		$this->step_completion_cache[ $cache_key ] = $complete;
		return $complete;
	}

	/**
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @param int $quiz_id Quiz ID.
	 * @return bool
	 */
	private function quiz_complete_read_only( $user_id, $course_id, $quiz_id ) {
		$attempts = get_user_meta( $user_id, '_sfwd-quizzes', true );
		if ( ! is_array( $attempts ) ) {
			return false;
		}

		$shared_steps = function_exists( 'learndash_is_course_shared_steps_enabled' ) && learndash_is_course_shared_steps_enabled();
		foreach ( $attempts as $attempt ) {
			if ( ! is_array( $attempt ) || empty( $attempt['quiz'] ) || absint( $attempt['quiz'] ) !== $quiz_id ) {
				continue;
			}

			if ( isset( $attempt['course'] ) && absint( $attempt['course'] ) !== $course_id ) {
				continue;
			}
			if ( ! isset( $attempt['course'] ) && $shared_steps ) {
				continue;
			}

			if ( isset( $attempt['pass'] ) ) {
				if ( 1 === absint( $attempt['pass'] ) ) {
					return true;
				}
				continue;
			}

			$count   = isset( $attempt['count'] ) && is_scalar( $attempt['count'] ) ? (float) $attempt['count'] : 0;
			$score   = isset( $attempt['score'] ) && is_scalar( $attempt['score'] ) ? (float) $attempt['score'] : 0;
			$passing = (float) $this->scalar_setting( $quiz_id, 'passingpercentage' );
			if ( $count > 0 && ( $score * 100 / $count ) >= $passing ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Keep future-dripped content and descendants out of public archives.
	 *
	 * @param object     $post Step post.
	 * @param array<int> $path Parent path.
	 * @param int        $course_id Course ID.
	 * @param int        $user_id User ID.
	 * @return bool
	 */
	private function release_schedule_allows( $post, array $path, $course_id, $user_id ) {
		if (
			function_exists( 'learndash_can_user_bypass' )
			&& learndash_can_user_bypass(
				$user_id,
				'learndash_course_lesson_not_available',
				array(
					'step_id' => (int) $post->ID,
					'step'    => $post,
				)
			)
		) {
			return true;
		}

		$step_ids    = array_values( array_unique( array_merge( array( (int) $post->ID ), $path ) ) );
		$day_seconds = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		foreach ( $step_ids as $step_id ) {
			$available_on      = null;
			$visible_after_raw = $this->course_setting( $step_id, 'visible_after' );
			$visible_after     = is_scalar( $visible_after_raw ) ? absint( $visible_after_raw ) : 0;
			if ( $visible_after > 0 ) {
				$access_from = $this->course_enrollment_from( $course_id, $user_id );
				$release_at  = $access_from + ( $visible_after * $day_seconds );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
				$release_at = apply_filters( 'ld_lesson_access_from__visible_after', $release_at, $step_id, $user_id );
				if ( is_scalar( $release_at ) && time() < absint( $release_at ) ) {
					$available_on = absint( $release_at );
				}
			} else {
				$specific = $this->course_setting( $step_id, 'visible_after_specific_date' );
				if ( empty( $specific ) ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
					$available_on = apply_filters( 'ld_lesson_access_from', $available_on, $step_id, $user_id );
					if ( is_scalar( $available_on ) && absint( $available_on ) > time() ) {
						return false;
					}
					continue;
				}

				if ( is_numeric( $specific ) ) {
					$timestamp = absint( $specific );
				} elseif ( is_scalar( $specific ) && function_exists( 'learndash_get_timestamp_from_date_string' ) ) {
					$timestamp = absint( learndash_get_timestamp_from_date_string( (string) $specific, true ) );
				} elseif ( is_scalar( $specific ) ) {
					$parsed    = strtotime( (string) $specific );
					$timestamp = false === $parsed ? 0 : absint( $parsed );
				} else {
					return false;
				}

				if ( $timestamp > time() ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
					$timestamp    = apply_filters( 'ld_lesson_access_from__visible_after_specific_date', $timestamp, $step_id, $user_id );
					$available_on = is_scalar( $timestamp ) ? absint( $timestamp ) : null;
				}
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
			$available_on = apply_filters( 'ld_lesson_access_from', $available_on, $step_id, $user_id );
			if ( is_scalar( $available_on ) && absint( $available_on ) > time() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function course_enrollment_from( $course_id, $user_id ) {
		$direct = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
		$direct = is_scalar( $direct ) ? absint( $direct ) : 0;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash compatibility hook.
		$filtered_direct = apply_filters( 'ld_course_access_from', $direct, $course_id, $user_id );
		$direct          = is_scalar( $filtered_direct ) ? absint( $filtered_direct ) : 0;
		$group           = $this->read_only_group_access_from( $user_id, $course_id );

		if ( $direct > 0 && $group > 0 ) {
			return min( $direct, $group );
		}

		return max( $direct, $group );
	}

	/**
	 * @param int $user_id User ID.
	 * @return array<string,mixed>
	 */
	private function user_progress( $user_id ) {
		if ( isset( $this->user_progress_cache[ $user_id ] ) ) {
			return $this->user_progress_cache[ $user_id ];
		}

		$progress = get_user_meta( $user_id, '_sfwd-course_progress', true );

		$this->user_progress_cache[ $user_id ] = is_array( $progress ) ? $progress : array();

		return $this->user_progress_cache[ $user_id ];
	}

	/**
	 * @param int $course_id Course or step ID.
	 * @param string $key Setting key.
	 * @return mixed
	 */
	private function course_setting( $course_id, $key ) {
		return function_exists( 'learndash_get_setting' ) ? learndash_get_setting( $course_id, $key ) : '';
	}

	/**
	 * @param int $course_id Course or step ID.
	 * @param string $key Setting key.
	 * @return string
	 */
	private function scalar_setting( $course_id, $key ) {
		$value = $this->course_setting( $course_id, $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Resolve a LearnDash post type with backwards-compatible fallbacks.
	 *
	 * @param string $type LearnDash type key.
	 * @return string
	 */
	private function post_type( $type ) {
		$fallbacks = array(
			'course' => 'sfwd-courses',
			'lesson' => 'sfwd-lessons',
			'topic'  => 'sfwd-topic',
			'quiz'   => 'sfwd-quiz',
			'group'  => 'groups',
		);
		$post_type = function_exists( 'learndash_get_post_type_slug' ) ? learndash_get_post_type_slug( $type ) : '';

		return is_scalar( $post_type ) && '' !== (string) $post_type ? (string) $post_type : $fallbacks[ $type ];
	}
}
