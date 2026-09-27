<?php
/**
 * Current-user LearnDash earned-certificate queries.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Certificates;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Provide one normalized data source for every Vital Addons certificate view.
 *
 * The public API deliberately has no user ID argument. Certificate URLs contain
 * user-specific nonces, so shortcode, block, and widget output must always be
 * built for the authenticated viewer rather than an arbitrary requested user.
 */
final class EarnedCertificateRepository {
	/** @var array<int,array<string,array<int,array<string,mixed>>>> */
	private $request_cache = array();

	/**
	 * Get earned certificates for the current user.
	 *
	 * @param array<string,bool> $types Included certificate types.
	 * @return array<int,array{type:string,source_id:int,certificate_id:int,source_title:string,certificate_title:string,url:string,date_earned:int}>
	 */
	public function find_current( array $types = array() ) {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! function_exists( 'learndash_get_setting' ) ) {
			return array();
		}

		$types = array(
			'course' => $this->type_enabled( $types, 'course' ),
			'quiz'   => $this->type_enabled( $types, 'quiz' ),
			'group'  => $this->type_enabled( $types, 'group' ),
		);

		$items = array();
		if ( $types['course'] ) {
			$items = array_merge( $items, $this->cached_type( $user_id, 'course' ) );
		}
		if ( $types['quiz'] ) {
			$items = array_merge( $items, $this->cached_type( $user_id, 'quiz' ) );
		}
		if ( $types['group'] ) {
			$items = array_merge( $items, $this->cached_type( $user_id, 'group' ) );
		}

		return $items;
	}

	/**
	 * Cache each source independently and include the user ID in the key. The
	 * latter prevents nonce-bearing results leaking if code switches the current
	 * WordPress user during one request.
	 *
	 * @param int    $user_id Current user ID.
	 * @param string $type Certificate source.
	 * @return array<int,array<string,mixed>>
	 */
	private function cached_type( $user_id, $type ) {
		if ( isset( $this->request_cache[ $user_id ] ) && array_key_exists( $type, $this->request_cache[ $user_id ] ) ) {
			return $this->request_cache[ $user_id ][ $type ];
		}

		if ( 'course' === $type ) {
			$items = $this->course_certificates( $user_id );
		} elseif ( 'quiz' === $type ) {
			$items = $this->quiz_certificates( $user_id );
		} else {
			$items = $this->group_certificates( $user_id );
		}

		$this->request_cache[ $user_id ][ $type ] = $items;
		return $items;
	}

	/**
	 * Match Uncanny's historical-certificate behavior without trusting enrollment
	 * alone: a completed course certificate remains earned after access changes.
	 *
	 * @param int $user_id Current user ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function course_certificates( $user_id ) {
		$items            = array();
		$course_post_type = $this->post_type_slug( 'course', 'sfwd-courses' );
		foreach ( $this->course_completion_records( $user_id, $course_post_type ) as $course_id => $date_earned ) {
			$course = get_post( $course_id );
			if ( ! $course instanceof WP_Post || $course_post_type !== $course->post_type || 'publish' !== $course->post_status ) {
				continue;
			}

			$link = $this->course_certificate_link( $course, $user_id );
			if ( '' === $link ) {
				continue;
			}

			$item = $this->normalize_item( 'course', $course, $link, $date_earned );
			if ( ! empty( $item ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Read the current learner's completion records without scanning every course
	 * or calling LearnDash's completion-date helper. That helper backfills missing
	 * user meta, which would make a certificate view mutate learner state.
	 *
	 * Stored `course_completed_{id}` values remain authoritative. Current-user
	 * LearnDash activity supplies a read-only fallback for older completions whose
	 * timestamp has not been backfilled into user meta.
	 *
	 * @param int    $user_id Current user ID.
	 * @param string $course_post_type LearnDash course post type.
	 * @return array<int,int> Course ID to completion timestamp.
	 */
	private function course_completion_records( $user_id, $course_post_type ) {
		$records  = array();
		$metadata = get_user_meta( $user_id, '', false );
		if ( is_array( $metadata ) ) {
			foreach ( $metadata as $meta_key => $values ) {
				if ( ! is_string( $meta_key ) || 1 !== preg_match( '/^course_completed_([1-9][0-9]*)$/D', $meta_key, $matches ) ) {
					continue;
				}

				$course_id = $this->normalize_positive_integer( $matches[1] );
				$value     = is_array( $values ) && array_key_exists( 0, $values ) ? $values[0] : $values;
				$timestamp = $this->normalize_positive_integer( $value );
				if ( $course_id > 0 && $timestamp > 0 ) {
					$records[ $course_id ] = $timestamp;
				}
			}
		}

		if ( ! function_exists( 'learndash_reports_get_activity' ) ) {
			return $records;
		}

		$activity = learndash_reports_get_activity(
			array(
				'user_ids'        => array( $user_id ),
				'post_types'      => array( $course_post_type ),
				'activity_types'  => array( 'course' ),
				'activity_status' => array( 'COMPLETED' ),
				'per_page'        => 0,
				'include_meta'    => false,
			),
			$user_id
		);
		$results  = is_array( $activity ) && isset( $activity['results'] ) && is_array( $activity['results'] )
			? $activity['results']
			: array();

		foreach ( $results as $result ) {
			if ( ! is_object( $result ) ) {
				continue;
			}

			$activity_user_id = property_exists( $result, 'user_id' ) ? $this->normalize_positive_integer( $result->user_id ) : 0;
			$course_id        = property_exists( $result, 'post_id' ) ? $this->normalize_positive_integer( $result->post_id ) : 0;
			$post_type        = property_exists( $result, 'post_type' ) && is_string( $result->post_type ) ? sanitize_key( $result->post_type ) : '';
			$activity_type    = property_exists( $result, 'activity_type' ) && is_string( $result->activity_type ) ? sanitize_key( $result->activity_type ) : '';
			$status           = property_exists( $result, 'activity_status' ) ? $result->activity_status : null;
			$timestamp        = property_exists( $result, 'activity_completed' ) ? $this->normalize_positive_integer( $result->activity_completed ) : 0;
			if (
				$user_id !== $activity_user_id
				|| 0 === $course_id
				|| $course_post_type !== $post_type
				|| 'course' !== $activity_type
				|| ( 1 !== $status && '1' !== $status && true !== $status )
				|| 0 === $timestamp
			) {
				continue;
			}

			if ( ! isset( $records[ $course_id ] ) ) {
				$records[ $course_id ] = $timestamp;
			}
		}

		return $records;
	}

	/**
	 * Build LearnDash's current nonce-protected current-user course certificate
	 * URL without calling its status helper, which may write progress while a
	 * page is merely being rendered.
	 *
	 * @param WP_Post $course Completed published course.
	 * @param int     $user_id Current user ID.
	 * @return string
	 */
	private function course_certificate_link( WP_Post $course, $user_id ) {
		if ( get_current_user_id() !== $user_id ) {
			return '';
		}

		$certificate_id = $this->normalize_positive_integer( learndash_get_setting( $course->ID, 'certificate' ) );
		$certificate    = get_post( $certificate_id );
		if ( ! $certificate instanceof WP_Post || $this->post_type_slug( 'certificate', 'sfwd-certificates' ) !== $certificate->post_type || 'publish' !== $certificate->post_status ) {
			return '';
		}

		$permalink = get_permalink( $certificate_id );
		if ( ! is_scalar( $permalink ) || '' === trim( (string) $permalink ) ) {
			return '';
		}

		$url = add_query_arg(
			array(
				'course_id'  => $course->ID,
				'cert-nonce' => wp_create_nonce( $course->ID . $user_id . $user_id ),
			),
			(string) $permalink
		);
		$url = apply_filters( 'learndash_course_certificate_link', $url, $course->ID, $user_id );

		return is_scalar( $url ) ? trim( (string) $url ) : '';
	}

	/**
	 * Return every qualifying quiz attempt, matching Uncanny's shortcode. The
	 * attempt timestamp is retained in the URL so LearnDash renders that result.
	 *
	 * @param int $user_id Current user ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function quiz_certificates( $user_id ) {
		if ( ! function_exists( 'learndash_certificate_details' ) ) {
			return array();
		}

		$attempts = get_user_meta( $user_id, '_sfwd-quizzes', true );
		if ( ! is_array( $attempts ) ) {
			return array();
		}

		$items   = array();
		$seen    = array();
		$details = array();
		foreach ( $attempts as $attempt ) {
			if ( ! is_array( $attempt ) ) {
				continue;
			}

			$quiz_id = isset( $attempt['quiz'] ) ? $this->normalize_positive_integer( $attempt['quiz'] ) : 0;
			$quiz    = get_post( $quiz_id );
			if ( ! $quiz instanceof WP_Post || $this->post_type_slug( 'quiz', 'sfwd-quiz' ) !== $quiz->post_type || 'publish' !== $quiz->post_status ) {
				continue;
			}

			$attempt_time = isset( $attempt['time'] ) ? $this->normalize_positive_integer( $attempt['time'] ) : 0;
			if ( 0 === $attempt_time ) {
				continue;
			}

			$dedupe_key = $quiz_id . ':' . $attempt_time;
			if ( isset( $seen[ $dedupe_key ] ) ) {
				continue;
			}
			$seen[ $dedupe_key ] = true;

			if ( ! array_key_exists( $quiz_id, $details ) ) {
				$certificate_details = learndash_certificate_details( $quiz_id, $user_id );
				$details[ $quiz_id ] = is_array( $certificate_details ) ? $certificate_details : array();
			}

			$threshold = isset( $details[ $quiz_id ]['certificate_threshold'] ) && is_numeric( $details[ $quiz_id ]['certificate_threshold'] )
				? (float) $details[ $quiz_id ]['certificate_threshold']
				: -1;
			$link      = isset( $details[ $quiz_id ]['certificateLink'] ) && is_scalar( $details[ $quiz_id ]['certificateLink'] )
				? trim( (string) $details[ $quiz_id ]['certificateLink'] )
				: '';
			if ( '' === $link || $threshold < 0 || ! $this->attempt_earned_certificate( $attempt, $threshold ) ) {
				continue;
			}

			$link        = add_query_arg( 'time', $attempt_time, $link );
			$date_earned = isset( $attempt['completed'] )
				? $this->normalize_nonnegative_integer( $attempt['completed'] )
				: $attempt_time;
			$date_earned = $date_earned > 0 ? $date_earned : $attempt_time;
			$item        = $this->normalize_item( 'quiz', $quiz, $link, $date_earned );
			if ( ! empty( $item ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Query only the current user's LearnDash group memberships. This preserves
	 * Uncanny's group-certificate output without scanning unrelated groups.
	 *
	 * @param int $user_id Current user ID.
	 * @return array<int,array<string,mixed>>
	 */
	private function group_certificates( $user_id ) {
		if ( ! function_exists( 'learndash_get_users_group_ids' ) || ! function_exists( 'learndash_get_group_certificate_link' ) ) {
			return array();
		}

		$raw_group_ids = learndash_get_users_group_ids( $user_id );
		if ( ! is_array( $raw_group_ids ) ) {
			return array();
		}

		$items     = array();
		$group_ids = array();
		foreach ( $raw_group_ids as $raw_group_id ) {
			$group_id = $this->normalize_positive_integer( $raw_group_id );
			if ( $group_id > 0 ) {
				$group_ids[ $group_id ] = $group_id;
			}
		}
		foreach ( $group_ids as $group_id ) {
			$group = get_post( $group_id );
			if ( ! $group instanceof WP_Post || $this->post_type_slug( 'group', 'groups' ) !== $group->post_type || 'publish' !== $group->post_status ) {
				continue;
			}

			$link = learndash_get_group_certificate_link( $group_id, $user_id );
			if ( ! is_scalar( $link ) || '' === trim( (string) $link ) ) {
				continue;
			}

			$date_earned = function_exists( 'learndash_get_user_group_completed_timestamp' )
				? $this->normalize_nonnegative_integer( learndash_get_user_group_completed_timestamp( $group_id, $user_id ) )
				: 0;
			$item        = $this->normalize_item( 'group', $group, (string) $link, $date_earned );
			if ( ! empty( $item ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * @param string  $type Certificate type.
	 * @param WP_Post $source Course, quiz, or group.
	 * @param string  $url LearnDash-generated certificate URL.
	 * @param int     $date_earned Completion timestamp.
	 * @return array<string,mixed>|array{}
	 */
	private function normalize_item( $type, WP_Post $source, $url, $date_earned ) {
		$certificate_id = $this->normalize_positive_integer( learndash_get_setting( $source->ID, 'certificate' ) );
		$certificate    = get_post( $certificate_id );
		if ( ! $certificate instanceof WP_Post || $this->post_type_slug( 'certificate', 'sfwd-certificates' ) !== $certificate->post_type || 'publish' !== $certificate->post_status ) {
			return array();
		}

		$source_title      = get_the_title( $source->ID );
		$certificate_title = get_the_title( $certificate_id );
		$url               = is_scalar( $url ) ? esc_url_raw( trim( (string) $url ) ) : '';
		if ( '' === $url ) {
			return array();
		}

		return array(
			'type'              => $type,
			'source_id'         => absint( $source->ID ),
			'certificate_id'    => $certificate_id,
			'source_title'      => is_scalar( $source_title ) ? sanitize_text_field( (string) $source_title ) : '',
			'certificate_title' => is_scalar( $certificate_title ) ? sanitize_text_field( (string) $certificate_title ) : '',
			'url'               => $url,
			'date_earned'       => $this->normalize_nonnegative_integer( $date_earned ),
		);
	}

	/**
	 * @param string $key LearnDash post-type key.
	 * @param string $fallback Known post type.
	 * @return string
	 */
	private function post_type_slug( $key, $fallback ) {
		if ( function_exists( 'learndash_get_post_type_slug' ) ) {
			$raw_slug = learndash_get_post_type_slug( $key );
			$slug     = is_scalar( $raw_slug ) ? sanitize_key( (string) $raw_slug ) : '';
			if ( '' !== $slug ) {
				return $slug;
			}
		}

		return $fallback;
	}

	/**
	 * Match LearnDash certificate-display eligibility. LearnDash accepts either
	 * a qualifying percentage or a qualifying score/count ratio, including old
	 * or filtered records that happen to contain both representations.
	 *
	 * @param array<string,mixed> $attempt Quiz attempt.
	 * @param float               $threshold Normalized 0-to-1 threshold.
	 * @return bool
	 */
	private function attempt_earned_certificate( array $attempt, $threshold ) {
		$percentage_passed = isset( $attempt['percentage'] )
			&& is_numeric( $attempt['percentage'] )
			&& (float) $attempt['percentage'] >= $threshold * 100;
		if ( $percentage_passed ) {
			return true;
		}

		if ( ! isset( $attempt['score'], $attempt['count'] ) || ! is_numeric( $attempt['score'] ) || ! is_numeric( $attempt['count'] ) ) {
			return false;
		}

		$count = (float) $attempt['count'];
		return $count > 0 && (float) $attempt['score'] / $count >= $threshold;
	}

	/**
	 * Missing source flags default to enabled. Malformed explicit values fail
	 * closed instead of accidentally exposing another certificate category.
	 *
	 * @param array<string,mixed> $types Requested types.
	 * @param string              $key Type key.
	 * @return bool
	 */
	private function type_enabled( array $types, $key ) {
		if ( ! array_key_exists( $key, $types ) ) {
			return true;
		}

		return true === $types[ $key ] || 1 === $types[ $key ] || '1' === $types[ $key ];
	}

	/**
	 * @param mixed $value Candidate positive integer.
	 * @return int
	 */
	private function normalize_positive_integer( $value ) {
		$value = $this->normalize_nonnegative_integer( $value );
		return $value > 0 ? $value : 0;
	}

	/**
	 * @param mixed $value Candidate nonnegative integer.
	 * @return int
	 */
	private function normalize_nonnegative_integer( $value ) {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : 0;
		}

		if ( ! is_string( $value ) ) {
			return 0;
		}

		$value = trim( $value );
		if ( '' === $value || 1 !== preg_match( '/^[0-9]+$/', $value ) ) {
			return 0;
		}

		return absint( $value );
	}
}
