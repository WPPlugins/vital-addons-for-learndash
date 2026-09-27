<?php
/**
 * Page-cache invalidation for Vital Addons-owned presentation and access changes.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack\Compatibility;

use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Settings\Repository;
use Throwable;

defined( 'ABSPATH' ) || exit;

final class PageCacheCompatibility {
	/**
	 * Register cache invalidation boundaries.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'added_option', array( $this, 'option_added' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 3 );
		add_action( 'lmscfp_not_enrolled_redirect_destination_changed', array( $this, 'course_destination_changed' ) );
	}

	/**
	 * Purge after a Vital Addons frontend option is first created.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function option_added( $option, $value ) {
		unset( $value );
		if ( $this->is_frontend_option( $option ) ) {
			$this->purge_site_cache( 'option-added' );
		}
	}

	/**
	 * Purge after an effective Vital Addons frontend option change.
	 *
	 * @param string $option Option name.
	 * @param mixed  $old_value Previous value.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function option_updated( $option, $old_value, $value ) {
		if ( $old_value !== $value && $this->is_frontend_option( $option ) ) {
			$this->purge_site_cache( 'option-updated' );
		}
	}

	/**
	 * Purge after one course's not-enrolled destination changes.
	 *
	 * The whole site is intentionally purged. A course can be linked from course
	 * grids, menus, archives, and builder output whose cache key is not the course
	 * permalink, so clearing only one URL would leave valid stale entry points.
	 *
	 * @param mixed $change Sanitized module event payload.
	 * @return void
	 */
	public function course_destination_changed( $change ) {
		if (
			! is_array( $change )
			|| 'redirect-non-enrolled-visitors' !== ( isset( $change['module_id'] ) ? $change['module_id'] : '' )
			|| empty( $change['course_id'] )
		) {
			return;
		}

		$this->purge_site_cache( 'course-destination' );
	}

	/**
	 * Purge each recognized active page-cache layer without making settings saves
	 * depend on a third-party plugin's success.
	 *
	 * @param string $reason Internal low-cardinality reason.
	 * @return array{purged:array<int,string>,failed:array<int,string>}
	 */
	public function purge_site_cache( $reason ) {
		$purged = array();
		$failed = array();

		if ( is_callable( array( '\\Cache_Enabler', 'clear_site_cache' ) ) ) {
			$this->attempt( 'cache-enabler', array( '\\Cache_Enabler', 'clear_site_cache' ), $purged, $failed );
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			$this->attempt(
				'wp-super-cache',
				static function () {
					wp_cache_clear_cache();
				},
				$purged,
				$failed
			);
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			$this->attempt(
				'wp-rocket',
				static function () {
					rocket_clean_domain();
				},
				$purged,
				$failed
			);
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			$w3tc_callback = static function () {
				w3tc_flush_all();
			};
			$this->attempt(
				'w3-total-cache',
				function () use ( $w3tc_callback ) {
					$this->purge_w3_total_cache( $w3tc_callback );
				},
				$purged,
				$failed
			);
		}
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
			$this->attempt(
				'litespeed-cache',
				static function () {
					do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented public purge hook.
				},
				$purged,
				$failed
			);
		}

		$result = array(
			'purged' => $purged,
			'failed' => $failed,
		);

		do_action(
			'lmscfp_page_cache_purge_completed',
			array(
				'scope'     => 'site',
				'reason'    => sanitize_key( $reason ),
				'providers' => $purged,
				'failed'    => $failed,
			)
		);

		return $result;
	}

	/**
	 * Purge W3 Total Cache and remove Disk: Enhanced's stale-serving copies.
	 *
	 * W3TC's public purge deliberately renames Disk: Enhanced entries to
	 * `*_old` so they can remain available during regeneration. Vital Addons
	 * settings can change access and audience output, so those stale copies
	 * must not survive the policy change. The hard-clean step uses W3TC's own
	 * feature-detected cleaner and is constrained to its page-cache directory.
	 * Other engines retain the public purge behavior.
	 *
	 * @param callable $flush_callback W3TC's discovered public purge callback.
	 * @return void
	 */
	private function purge_w3_total_cache( $flush_callback ) {
		call_user_func( $flush_callback );

		$cleaner_class = '\\W3TC\\Cache_File_Cleaner_Generic_HardDelete';
		if (
			! class_exists( $cleaner_class )
			|| ! defined( 'W3TC_CACHE_DIR' )
			|| ! defined( 'W3TC_CACHE_PAGE_ENHANCED_DIR' )
		) {
			return;
		}

		$cache_root = realpath( (string) constant( 'W3TC_CACHE_DIR' ) );
		$page_root  = realpath( (string) constant( 'W3TC_CACHE_PAGE_ENHANCED_DIR' ) );
		if (
			false === $cache_root
			|| false === $page_root
			|| is_link( (string) constant( 'W3TC_CACHE_PAGE_ENHANCED_DIR' ) )
			|| 0 !== strpos( $page_root, trailingslashit( $cache_root ) )
		) {
			return;
		}

		$cleaner = new $cleaner_class(
			array(
				'cache_dir'       => $page_root,
				'exclude'         => array( '.htaccess' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- W3TC cleaner option, not a WP_Query argument.
				'clean_timelimit' => 180,
				'time_min_valid'  => PHP_INT_MAX,
			)
		);
		if ( is_callable( array( $cleaner, 'clean' ) ) ) {
			call_user_func( array( $cleaner, 'clean' ) );
		}
	}

	/**
	 * @param string              $provider Provider slug.
	 * @param callable            $callback Purge callback.
	 * @param array<int,string>   $purged Successful provider slugs.
	 * @param array<int,string>   $failed Failed provider slugs.
	 * @return void
	 */
	private function attempt( $provider, $callback, array &$purged, array &$failed ) {
		try {
			call_user_func( $callback );
			$purged[] = $provider;
		} catch ( Throwable $error ) {
			unset( $error );
			$failed[] = $provider;
		}
	}

	/**
	 * @param mixed $option Option name candidate.
	 * @return bool
	 */
	private function is_frontend_option( $option ) {
		return is_string( $option ) && in_array( $option, array( Repository::OPTION_NAME, DesignRepository::OPTION_NAME ), true );
	}
}
