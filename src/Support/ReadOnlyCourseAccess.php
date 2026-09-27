<?php
/**
 * Read-only LearnDash course-access evaluation.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Reproduce LearnDash's course-access decision without invoking its mutating
 * expired-access cleanup path.
 */
final class ReadOnlyCourseAccess {
	/** @var array<string,bool> */
	private $access_cache = array();

	/** @var array<string,int> */
	private $enrollment_cache = array();

	/**
	 * Determine whether a user currently has course access without writes.
	 *
	 * LearnDash's public sfwd_lms_has_access() function calls
	 * ld_course_access_expired(), which can remove enrollment and progress while
	 * answering a read. Navigation rendering must not trigger that lifecycle.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID, or zero for a guest.
	 * @param int $resource_id Course or step ID supplied to LearnDash's access filter.
	 * @return bool
	 */
	public function has_access( $course_id, $user_id, $resource_id = 0 ) {
		$course_id   = absint( $course_id );
		$user_id     = absint( $user_id );
		$resource_id = absint( $resource_id );
		$course      = get_post( $course_id );

		if ( ! is_a( $course, 'WP_Post' ) || 'sfwd-courses' !== $course->post_type || 'publish' !== $course->post_status ) {
			return false;
		}

		if ( $resource_id <= 0 ) {
			$resource_id = $course_id;
		}

		$cache_key = $course_id . ':' . $user_id . ':' . $resource_id;
		if ( ! array_key_exists( $cache_key, $this->access_cache ) ) {
			$this->access_cache[ $cache_key ] = $this->native_access( $course_id, $user_id, $resource_id );
		}

		$has_access = $this->access_cache[ $cache_key ];

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
		$has_access = (bool) apply_filters( 'sfwd_lms_has_access', $has_access, $resource_id, $user_id );

		return $has_access;
	}

	/**
	 * Determine whether current access comes from direct or group enrollment.
	 *
	 * Open-course access and administrator auto-enrollment do not count as an
	 * enrollment for audience targeting.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_enrolled( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( $course_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		return $this->enrollment_from( $course_id, $user_id ) > 0
			&& $this->has_access( $course_id, $user_id, $course_id );
	}

	/**
	 * Determine whether a step and its parent path are currently released.
	 *
	 * This mirrors the read-only portion of ld_lesson_access_from() without its
	 * fallback to ld_course_access_from(), which can backfill user meta while a
	 * navigation control is merely being rendered.
	 *
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_step_released( $step_id, $course_id, $user_id ) {
		$step_id   = absint( $step_id );
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		$step      = get_post( $step_id );

		if ( ! is_a( $step, 'WP_Post' ) || $course_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		if (
			function_exists( 'learndash_can_user_bypass' )
			&& learndash_can_user_bypass(
				$user_id,
				'learndash_course_lesson_not_available',
				array(
					'step_id' => $step_id,
					'step'    => $step,
				)
			)
		) {
			return true;
		}

		$step_ids = array( $step_id );
		$current  = $step_id;
		for ( $depth = 0; $depth < 3; ++$depth ) {
			if ( ! function_exists( 'learndash_course_get_single_parent_step' ) ) {
				break;
			}

			try {
				$parent = learndash_course_get_single_parent_step( $course_id, $current );
			} catch ( \Throwable $error ) {
				unset( $error );
				return false;
			}

			$parent = is_scalar( $parent ) ? absint( $parent ) : 0;
			if ( $parent <= 0 || $parent === $course_id || in_array( $parent, $step_ids, true ) ) {
				break;
			}

			$step_ids[] = $parent;
			$current    = $parent;
		}

		foreach ( $step_ids as $release_step_id ) {
			if ( ! $this->step_release_allows( $release_step_id, $course_id, $user_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the learner has met the course's prerequisite courses, using
	 * LearnDash's own read-only check. Fails closed when prerequisites are
	 * enabled but LearnDash cannot answer.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function prerequisites_met( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( $course_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		if ( ! function_exists( 'learndash_get_course_prerequisite_enabled' ) || ! learndash_get_course_prerequisite_enabled( $course_id ) ) {
			return true;
		}

		if ( ! function_exists( 'learndash_is_course_prerequities_completed' ) ) {
			return false;
		}

		try {
			return (bool) learndash_is_course_prerequities_completed( $course_id, $user_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * Calculate the unfiltered native access state without writes.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @param int $resource_id Course or step ID.
	 * @return bool
	 */
	private function native_access( $course_id, $user_id, $resource_id ) {
		if ( $user_id > 0 && function_exists( 'learndash_can_user_autoenroll_courses' ) && learndash_can_user_autoenroll_courses( $user_id ) ) {
			return true;
		}

		if ( $resource_id !== $course_id && function_exists( 'learndash_is_sample' ) && learndash_is_sample( $resource_id ) ) {
			return true;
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
			return true;
		}

		if ( $user_id <= 0 ) {
			return false;
		}

		$direct_from = $this->direct_access_from( $course_id, $user_id );
		$group_from  = $this->group_access_from( $user_id, $course_id );
		if ( $direct_from <= 0 && $group_from <= 0 ) {
			return false;
		}

		$legacy = function_exists( 'learndash_use_legacy_course_access_list' ) && learndash_use_legacy_course_access_list();
		if ( ! $legacy && $group_from <= 0 && ! $this->product_dates_allow( $course_id, $user_id ) ) {
			return false;
		}

		$access_from = $direct_from > 0 ? $direct_from : $group_from;
		$this->enrollment_cache[ $course_id . ':' . $user_id ] = $access_from;

		$expires_on = $this->access_expires_on( $course_id, $user_id, $access_from );
		return 0 === $expires_on || time() < $expires_on;
	}

	/**
	 * Resolve direct access first, then group access, matching LearnDash expiry.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return int Enrollment timestamp, or zero.
	 */
	private function enrollment_from( $course_id, $user_id ) {
		$cache_key = $course_id . ':' . $user_id;
		if ( array_key_exists( $cache_key, $this->enrollment_cache ) ) {
			return $this->enrollment_cache[ $cache_key ];
		}

		$direct_from = $this->direct_access_from( $course_id, $user_id );
		$from        = $direct_from > 0 ? $direct_from : $this->group_access_from( $user_id, $course_id );

		$this->enrollment_cache[ $cache_key ] = $from;

		return $from;
	}

	/**
	 * Resolve direct course enrollment without activity backfills.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return int Direct enrollment timestamp, or zero.
	 */
	private function direct_access_from( $course_id, $user_id ) {
		$direct_from = 0;
		$legacy      = function_exists( 'learndash_use_legacy_course_access_list' ) && learndash_use_legacy_course_access_list();
		if ( $legacy ) {
			$access_list = $this->course_setting( $course_id, 'course_access_list' );
			if ( is_string( $access_list ) ) {
				$access_list = explode( ',', $access_list );
			}
			$access_list = is_array( $access_list ) ? $this->positive_ids( $access_list ) : array();
			if ( in_array( $user_id, $access_list, true ) ) {
				$raw_direct  = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
				$direct_from = is_scalar( $raw_direct ) && absint( $raw_direct ) > 0 ? absint( $raw_direct ) : 1;
			}
		} else {
			$raw_direct  = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
			$direct_from = is_scalar( $raw_direct ) ? absint( $raw_direct ) : 0;
		}

		if ( $direct_from <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
		$filtered = apply_filters( 'ld_course_access_from', $direct_from, $course_id, $user_id );

		return is_scalar( $filtered ) ? absint( $filtered ) : 0;
	}

	/**
	 * Calculate course expiry without calling ld_course_access_expired().
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @param int $access_from Enrollment timestamp.
	 * @return int Expiry timestamp, or zero.
	 */
	private function access_expires_on( $course_id, $user_id, $access_from ) {
		$expire_days_raw = $this->course_setting( $course_id, 'expire_access_days' );
		$expire_days     = is_scalar( $expire_days_raw ) ? absint( $expire_days_raw ) : 0;
		$expires_on      = 0;

		if ( ! empty( $this->course_setting( $course_id, 'expire_access' ) ) && $expire_days > 0 && $access_from > 1 ) {
			$day_seconds = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
			$expires_on  = $access_from + ( $expire_days * $day_seconds );
			$extended    = get_user_meta( $user_id, 'learndash_course_' . $course_id . '_access_extended_until', true );
			if ( is_scalar( $extended ) && absint( $extended ) > $expires_on ) {
				$expires_on = absint( $extended );
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
		$filtered = apply_filters( 'ld_course_access_expires_on', $expires_on, $course_id, $user_id );

		return is_scalar( $filtered ) ? absint( $filtered ) : 0;
	}

	/**
	 * Evaluate one step's relative or fixed release date without writes.
	 *
	 * @param int $step_id Step ID.
	 * @param int $course_id Course ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function step_release_allows( $step_id, $course_id, $user_id ) {
		$available_on      = null;
		$visible_after_raw = $this->course_setting( $step_id, 'visible_after' );
		$visible_after     = is_scalar( $visible_after_raw ) ? absint( $visible_after_raw ) : 0;

		if ( $visible_after > 0 ) {
			$day_seconds = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
			$release_at  = $this->enrollment_from( $course_id, $user_id ) + ( $visible_after * $day_seconds );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
			$release_at   = apply_filters( 'ld_lesson_access_from__visible_after', $release_at, $step_id, $user_id );
			$available_on = is_scalar( $release_at ) && absint( $release_at ) > time()
				? absint( $release_at )
				: null;
		} else {
			$specific = $this->course_setting( $step_id, 'visible_after_specific_date' );
			if ( ! empty( $specific ) ) {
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
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
					$filtered     = apply_filters( 'ld_lesson_access_from__visible_after_specific_date', $timestamp, $step_id, $user_id );
					$available_on = is_scalar( $filtered ) ? absint( $filtered ) : null;
				}
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
		$available_on = apply_filters( 'ld_lesson_access_from', $available_on, $step_id, $user_id );

		return ! is_scalar( $available_on ) || absint( $available_on ) <= time();
	}

	/**
	 * Resolve read-only group enrollment from raw membership metadata.
	 *
	 * @param int $user_id User ID.
	 * @param int $course_id Course ID.
	 * @return int Earliest active group-course timestamp, or zero.
	 */
	private function group_access_from( $user_id, $course_id ) {
		$access_times = array();
		foreach ( $this->user_group_ids( $user_id ) as $group_id ) {
			$group = get_post( $group_id );
			if (
				! is_a( $group, 'WP_Post' )
				|| 'groups' !== $group->post_type
				|| 'publish' !== $group->post_status
			) {
				continue;
			}

			$group_has_access = $this->product_dates_allow( $group_id, $user_id );
			$group_has_access = $this->apply_product_access_filter( $group_has_access, $group_id, $user_id );
			if ( ! $group_has_access ) {
				continue;
			}

			$raw_enrolled = get_post_meta( $course_id, 'learndash_group_enrolled_' . $group_id, true );
			if ( ! is_scalar( $raw_enrolled ) ) {
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
			$filtered_enrolled = apply_filters( 'learndash_group_course_access_from', absint( $raw_enrolled ), $group_id, $course_id );
			$enrolled          = is_scalar( $filtered_enrolled ) ? absint( $filtered_enrolled ) : 0;
			if ( $enrolled > 0 ) {
				$access_times[ $group_id ] = $enrolled;
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
		asort( $access_times, SORT_NUMERIC );
		$access_times = apply_filters( 'learndash_user_group_enrolled_to_course_from_timestamps', $access_times, $user_id, $course_id );
		if ( ! is_array( $access_times ) ) {
			return 0;
		}

		$normalized = array();
		foreach ( $access_times as $group_id => $timestamp ) {
			if ( is_scalar( $timestamp ) && absint( $timestamp ) > 0 ) {
				$normalized[ absint( $group_id ) ] = absint( $timestamp );
			}
		}
		if ( empty( $normalized ) ) {
			return 0;
		}

		$selected_group = (int) array_key_first( $normalized );
		$access_from    = (int) reset( $normalized );
		if ( $access_from > time() ) {
			return 0;
		}

		if ( defined( 'LEARNDASH_GROUP_ENROLLED_COURSE_FROM_USER_REGISTRATION' ) && LEARNDASH_GROUP_ENROLLED_COURSE_FROM_USER_REGISTRATION ) {
			$user = get_userdata( $user_id );
			if ( is_object( $user ) && isset( $user->user_registered ) && is_scalar( $user->user_registered ) ) {
				$registered = strtotime( (string) $user->user_registered );
				if ( false !== $registered && $registered > $access_from ) {
					$access_from = absint( $registered );
				}
			}
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
		$filtered = apply_filters( 'learndash_user_group_enrolled_to_course_from', $access_from, $user_id, $course_id, $selected_group );

		return is_scalar( $filtered ) ? absint( $filtered ) : 0;
	}

	/**
	 * Read group membership and managed-leader keys without transient writes.
	 *
	 * @param int $user_id User ID.
	 * @return array<int>
	 */
	private function user_group_ids( $user_id ) {
		$metadata = get_user_meta( $user_id );
		if ( ! is_array( $metadata ) ) {
			return array();
		}

		$group_ids                  = array();
		$include_managed_leader_ids = $this->managed_leader_groups_are_enrolled( $user_id );
		foreach ( $metadata as $meta_key => $values ) {
			if ( ! is_string( $meta_key ) ) {
				continue;
			}

			$pattern = $include_managed_leader_ids
				? '/^learndash_group_(?:users|leaders)_([0-9]+)$/'
				: '/^learndash_group_users_([0-9]+)$/';
			if ( ! preg_match( $pattern, $meta_key, $matches ) ) {
				continue;
			}

			$group_id = absint( $matches[1] );
			foreach ( is_array( $values ) ? $values : array( $values ) as $value ) {
				if ( is_scalar( $value ) && absint( $value ) === $group_id ) {
					$group_ids[] = $group_id;
					break;
				}
			}
		}

		$group_ids = array_values( array_unique( $this->positive_ids( $group_ids ) ) );
		if ( function_exists( 'learndash_is_groups_hierarchical_enabled' ) && learndash_is_groups_hierarchical_enabled() && function_exists( 'learndash_get_group_children' ) ) {
			foreach ( $group_ids as $group_id ) {
				$children = learndash_get_group_children( $group_id );
				if ( is_array( $children ) ) {
					$group_ids = array_merge( $group_ids, $this->positive_ids( $children ) );
				}
			}
		}

		return array_values( array_unique( $group_ids ) );
	}

	/**
	 * Determine whether managed groups count as Group Leader enrollments.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function managed_leader_groups_are_enrolled( $user_id ) {
		if ( ! function_exists( 'learndash_is_group_leader_user' ) || ! learndash_is_group_leader_user( $user_id ) ) {
			return false;
		}

		$class_name = '\\LearnDash_Settings_Section';
		if ( ! class_exists( $class_name ) || ! is_callable( array( $class_name, 'get_section_setting' ) ) ) {
			return false;
		}

		try {
			$value = call_user_func(
				array( $class_name, 'get_section_setting' ),
				'LearnDash_Settings_Section_Groups_Group_Leader_User',
				'groups_autoenroll_managed'
			);
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}

		return 'yes' === $value;
	}

	/**
	 * Honor product start/end dates without calling Product::user_has_access().
	 *
	 * @param int $product_id Course or group ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function product_dates_allow( $product_id, $user_id ) {
		$class_name = '\\LearnDash\\Core\\Models\\Product';
		if ( ! class_exists( $class_name ) || ! is_callable( array( $class_name, 'find' ) ) ) {
			return true;
		}

		try {
			$product = call_user_func( array( $class_name, 'find' ), absint( $product_id ) );
			if ( ! is_object( $product ) || ! is_callable( array( $product, 'has_started' ) ) || ! is_callable( array( $product, 'has_ended' ) ) ) {
				return false;
			}

			return (bool) $product->has_started() && ! (bool) $product->has_ended( $user_id );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * Preserve LearnDash's modern product-access extension point.
	 *
	 * @param bool $has_access Current read-only decision.
	 * @param int  $product_id Course or group ID.
	 * @param int  $user_id User ID.
	 * @return bool
	 */
	private function apply_product_access_filter( $has_access, $product_id, $user_id ) {
		$class_name = '\\LearnDash\\Core\\Models\\Product';
		if ( ! class_exists( $class_name ) || ! is_callable( array( $class_name, 'find' ) ) ) {
			return (bool) $has_access;
		}

		try {
			$product = call_user_func( array( $class_name, 'find' ), absint( $product_id ) );
			if ( ! is_object( $product ) ) {
				return false;
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LearnDash owns this compatibility hook.
			return (bool) apply_filters( 'learndash_model_product_user_has_access', (bool) $has_access, $product, absint( $user_id ) );
		} catch ( \Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * @param int $course_id Course ID.
	 * @param string $key Setting key.
	 * @return mixed
	 */
	private function course_setting( $course_id, $key ) {
		return function_exists( 'learndash_get_setting' ) ? learndash_get_setting( $course_id, $key ) : '';
	}

	/**
	 * @param int $course_id Course ID.
	 * @param string $key Setting key.
	 * @return string
	 */
	private function scalar_setting( $course_id, $key ) {
		$value = $this->course_setting( $course_id, $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param array<mixed> $values Candidate IDs.
	 * @return array<int>
	 */
	private function positive_ids( array $values ) {
		$ids = array();
		foreach ( $values as $value ) {
			if ( is_scalar( $value ) && absint( $value ) > 0 ) {
				$ids[] = absint( $value );
			}
		}

		return array_values( array_unique( $ids ) );
	}
}
