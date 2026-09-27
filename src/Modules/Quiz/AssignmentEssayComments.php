<?php
/**
 * Assignment and Essay Comments module.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Modules\Quiz;

use LMSCrafter\FeaturePack\Modules\ModuleInterface;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class AssignmentEssayComments implements ModuleInterface {
	private const DASHBOARD_QUERY_MARKER = 'lmscfp_dashboard_activity';
	private const DASHBOARD_CACHE_DOMAIN = 'lmscfp-dashboard-activity';

	/** @var bool */
	private $disable_assignment_comments;

	/** @var bool */
	private $hide_dashboard_activity;

	/** @var bool */
	private $registered = false;

	public function __construct( array $settings ) {
		$this->disable_assignment_comments = $this->setting_enabled( $settings, 'disable_assignment_comments' );
		$this->hide_dashboard_activity     = $this->setting_enabled( $settings, 'hide_dashboard_activity' );
	}

	/**
	 * Register only the selected comment controls.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		if ( $this->disable_assignment_comments ) {
			add_filter( 'comments_open', array( $this, 'filter_assignment_comments_open' ), 10, 2 );
		}

		if ( $this->hide_dashboard_activity ) {
			add_action( 'pre_get_comments', array( $this, 'mark_dashboard_activity_query' ), 100, 1 );
			add_filter( 'comments_clauses', array( $this, 'filter_dashboard_activity_clauses' ), 100, 2 );
		}
	}

	/**
	 * Close assignment comments for non-administrators without reopening a closed post.
	 *
	 * Existing comments and administrator moderation access remain unchanged.
	 *
	 * LearnDash's LD30 assignment templates pass the post's literal `open`
	 * comment-status value through this otherwise boolean WordPress filter. Accept
	 * only that documented LearnDash value in addition to core's boolean `true`.
	 * Every other malformed or closed state remains closed.
	 *
	 * @param mixed $open Whether comments are currently open.
	 * @param int  $post_id Commented post ID.
	 * @return bool
	 */
	public function filter_assignment_comments_open( $open, $post_id ) {
		if ( true !== $open && 'open' !== $open ) {
			return false;
		}

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$post_id = $this->normalize_nonnegative_integer( $post_id );
		if ( $post_id <= 0 ) {
			return true;
		}

		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && 'sfwd-assignment' === $post->post_type ) {
			// Group Leaders grade and leave feedback on their learners'
			// assignments, so the setting ("for learners") must not lock them out.
			return $this->current_user_leads_author( (int) $post->post_author );
		}

		return true;
	}

	/**
	 * Whether the current user is a LearnDash Group Leader of the given learner.
	 *
	 * @param int $author_id Assignment author.
	 * @return bool
	 */
	private function current_user_leads_author( $author_id ) {
		$leader_id = get_current_user_id();
		if ( $leader_id <= 0 || $author_id <= 0 || $leader_id === $author_id ) {
			return false;
		}

		if ( ! function_exists( 'learndash_is_group_leader_user' ) || ! learndash_is_group_leader_user( $leader_id ) ) {
			return false;
		}

		return function_exists( 'learndash_is_group_leader_of_user' ) && (bool) learndash_is_group_leader_of_user( $leader_id, $author_id );
	}

	/**
	 * Mark WordPress's bounded Dashboard Activity comment query.
	 *
	 * PowerPack builds an unbounded list of every assignment and essay post ID and
	 * passes it to post__not_in. Vital Addons preserves the visible result while
	 * giving the dashboard query its own cache key and filtering by post type in SQL.
	 *
	 * @param object $comment_query Current comment query.
	 * @return void
	 */
	public function mark_dashboard_activity_query( $comment_query ) {
		global $pagenow;

		if (
			! $comment_query instanceof \WP_Comment_Query
			|| ! is_admin()
			|| 'index.php' !== $pagenow
			|| current_user_can( 'moderate_comments' )
			|| ! is_array( $comment_query->query_vars )
			|| ! $this->matches_dashboard_activity_shape( $comment_query->query_vars, 'core' )
		) {
			return;
		}

		$comment_query->query_vars[ self::DASHBOARD_QUERY_MARKER ] = true;
		$comment_query->query_vars['cache_domain']                 = self::DASHBOARD_CACHE_DOMAIN;
	}

	/**
	 * Exclude only assignment and essay posts from the marked Activity query.
	 *
	 * @param string[] $clauses Compiled comment-query SQL clauses.
	 * @param object   $comment_query Current comment query.
	 * @return string[]
	 */
	public function filter_dashboard_activity_clauses( $clauses, $comment_query ) {
		global $pagenow, $wpdb;

		if (
			! is_array( $clauses )
			|| ! $comment_query instanceof \WP_Comment_Query
			|| ! is_admin()
			|| 'index.php' !== $pagenow
			|| current_user_can( 'moderate_comments' )
			|| ! is_array( $comment_query->query_vars )
			|| ! isset( $comment_query->query_vars[ self::DASHBOARD_QUERY_MARKER ] )
			|| true !== $comment_query->query_vars[ self::DASHBOARD_QUERY_MARKER ]
			|| ! $this->matches_dashboard_activity_shape( $comment_query->query_vars, self::DASHBOARD_CACHE_DOMAIN )
		) {
			return $clauses;
		}

		if (
			( isset( $clauses['join'] ) && ! is_string( $clauses['join'] ) )
			|| ( isset( $clauses['where'] ) && ! is_string( $clauses['where'] ) )
		) {
			return $clauses;
		}

		$join = isset( $clauses['join'] ) ? $clauses['join'] : '';
		if ( false === strpos( $join, 'lmscfp_dashboard_activity_posts' ) ) {
			$join .= " LEFT JOIN {$wpdb->posts} AS lmscfp_dashboard_activity_posts ON lmscfp_dashboard_activity_posts.ID = {$wpdb->comments}.comment_post_ID";
		}

		$condition = $wpdb->prepare(
			'(lmscfp_dashboard_activity_posts.ID IS NULL OR lmscfp_dashboard_activity_posts.post_type NOT IN (%s, %s))',
			'sfwd-assignment',
			'sfwd-essays'
		);
		if ( ! is_string( $condition ) || '' === $condition ) {
			return $clauses;
		}

		$where = isset( $clauses['where'] ) ? trim( $clauses['where'] ) : '';
		if ( false !== strpos( $where, 'lmscfp_dashboard_activity_posts.post_type NOT IN' ) ) {
			return $clauses;
		}

		$clauses['join']  = $join;
		$clauses['where'] = '' === $where ? $condition : $where . ' AND ' . $condition;

		return $clauses;
	}

	/**
	 * Identify the deliberately minimal query created by wp_dashboard_recent_comments().
	 *
	 * @param array  $query_vars Parsed WP_Comment_Query variables.
	 * @param string $cache_domain Expected query-cache namespace.
	 * @return bool
	 */
	private function matches_dashboard_activity_shape( array $query_vars, $cache_domain ) {
		if (
			! isset( $query_vars['number'], $query_vars['offset'], $query_vars['status'], $query_vars['order'], $query_vars['cache_domain'] )
			|| ! is_int( $query_vars['number'] )
			|| ! is_int( $query_vars['offset'] )
			|| ! is_string( $query_vars['status'] )
			|| ! is_string( $query_vars['order'] )
			|| ! is_string( $query_vars['cache_domain'] )
			|| ! array_key_exists( 'count', $query_vars )
			|| false !== $query_vars['count']
			|| ! array_key_exists( 'fields', $query_vars )
			|| '' !== $query_vars['fields']
			|| ! array_key_exists( 'orderby', $query_vars )
			|| '' !== $query_vars['orderby']
			|| ! array_key_exists( 'no_found_rows', $query_vars )
			|| true !== $query_vars['no_found_rows']
			|| ! array_key_exists( 'paged', $query_vars )
			|| 1 !== $query_vars['paged']
			|| ! array_key_exists( 'hierarchical', $query_vars )
			|| false !== $query_vars['hierarchical']
			|| ! array_key_exists( 'update_comment_meta_cache', $query_vars )
			|| true !== $query_vars['update_comment_meta_cache']
			|| ! array_key_exists( 'update_comment_post_cache', $query_vars )
			|| false !== $query_vars['update_comment_post_cache']
		) {
			return false;
		}

		$number                = $query_vars['number'];
		$offset                = $query_vars['offset'];
		$status                = $query_vars['status'];
		$order                 = $query_vars['order'];
		$domain                = $query_vars['cache_domain'];
		$is_core_activity_page = ( 25 === $number && 0 === $offset )
			|| ( 50 === $number && 25 <= $offset && 0 === ( $offset - 25 ) % 50 );

		if (
			! $is_core_activity_page
			|| ! in_array( $status, array( 'all', 'approve' ), true )
			|| 'DESC' !== $order
			|| $cache_domain !== $domain
		) {
			return false;
		}

		$scoped_query_vars = array(
			'ID',
			'author_email',
			'author_url',
			'author__in',
			'author__not_in',
			'comment__in',
			'comment__not_in',
			'date_query',
			'include_unapproved',
			'karma',
			'meta_key',
			'meta_query',
			'meta_value',
			'parent',
			'parent__in',
			'parent__not_in',
			'post_ID',
			'post_author',
			'post_author__in',
			'post_author__not_in',
			'post_id',
			'post_name',
			'post_parent',
			'post_status',
			'post_type',
			'post__in',
			'post__not_in',
			'search',
			'type',
			'type__in',
			'type__not_in',
			'user_id',
		);

		foreach ( $scoped_query_vars as $query_var ) {
			if ( ! empty( $query_vars[ $query_var ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Read one boolean setting without treating malformed values as enabled.
	 *
	 * @param array  $settings Module settings.
	 * @param string $key Setting key.
	 * @return bool
	 */
	private function setting_enabled( array $settings, $key ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return true;
		}

		return true === $settings[ $key ] || 1 === $settings[ $key ] || '1' === $settings[ $key ];
	}

	/**
	 * Normalize an integer or digit-only string without coercing objects or arrays.
	 *
	 * @param mixed $value Candidate value.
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
