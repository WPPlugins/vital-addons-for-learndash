<?php
/**
 * Activation routines.
 *
 * @package LMSCrafter\FeaturePack
 */

namespace LMSCrafter\FeaturePack;

use LMSCrafter\FeaturePack\Modules\Registry;
use LMSCrafter\FeaturePack\Settings\DesignRepository;
use LMSCrafter\FeaturePack\Settings\Repository;
use LMSCrafter\FeaturePack\Settings\SchemaValidator;

defined( 'ABSPATH' ) || exit;

final class Installer {
	/**
	 * Create non-autoloaded default records for the activated site or network.
	 *
	 * @param bool $network_wide Whether WordPress is activating the plugin network-wide.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			self::for_each_site( array( self::class, 'activate_site' ) );
			return;
		}

		self::activate_site();
	}

	/**
	 * Provision Vital Addons defaults for one current-site context.
	 *
	 * @return void
	 */
	public static function activate_site() {
		if ( false === get_option( Repository::OPTION_NAME, false ) ) {
			$repository = new Repository( new Registry(), new SchemaValidator() );
			add_option( Repository::OPTION_NAME, $repository->defaults(), '', false );
		}
		if ( false === get_option( DesignRepository::OPTION_NAME, false ) ) {
			$design = new DesignRepository( new SchemaValidator() );
			add_option( DesignRepository::OPTION_NAME, $design->defaults(), '', false );
		}

		$repository = new Repository( new Registry(), new SchemaValidator() );
		if ( self::controls_taxonomy_routes( $repository ) ) {
			update_option( Repository::REWRITE_FLUSH_OPTION, 1, false );
		}
	}

	/**
	 * Make WordPress rebuild cached rules after archive controls are removed on
	 * the deactivated site or every site in a network deactivation.
	 *
	 * @param bool $network_wide Whether WordPress is deactivating the plugin network-wide.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			self::for_each_site( array( self::class, 'deactivate_site' ) );
			return;
		}

		self::deactivate_site();
	}

	/**
	 * Clean rewrite state for one current-site context without deleting settings.
	 *
	 * @return void
	 */
	public static function deactivate_site() {
		delete_option( \LMSCrafter\FeaturePack\Modules\Course\CompletedStepAccess::EPOCH_OPTION );
		$repository = new Repository( new Registry(), new SchemaValidator() );

		delete_option( Repository::REWRITE_FLUSH_OPTION );

		if ( self::controls_taxonomy_routes( $repository ) ) {
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * Provision a site created after Vital Addons was activated network-wide.
	 * WordPress's own wp_initialize_site callback runs at priority 10; this
	 * callback is registered later so the site's tables and options exist first.
	 *
	 * @param \WP_Site|int $site New site object or ID.
	 * @param array        $args Site initialization arguments, intentionally unused.
	 * @return void
	 */
	public static function initialize_site( $site, $args = array() ) {
		unset( $args );
		if ( ! is_multisite() || ! self::is_network_active() || ( $site instanceof \WP_Site && (int) $site->network_id !== get_current_network_id() ) ) {
			return;
		}

		$site_id = $site instanceof \WP_Site
			? absint( $site->blog_id )
			: absint( $site );
		if ( $site_id <= 0 ) {
			return;
		}

		self::in_site( $site_id, array( self::class, 'activate_site' ) );
	}

	/**
	 * Remove a deleted subsite's learner data from the shared user-meta table.
	 *
	 * Subsite records use site-suffixed keys that nothing else can reach once
	 * the site is gone (uninstall.php only visits existing sites), so they are
	 * removed here, just before WordPress drops the site's tables.
	 *
	 * @param \WP_Site|int $site Site being deleted.
	 * @return void
	 */
	public static function uninitialize_site( $site ) {
		if ( ! is_multisite() || ! function_exists( 'delete_metadata' ) || ( $site instanceof \WP_Site && (int) $site->network_id !== get_current_network_id() ) ) {
			return;
		}

		$site_id = $site instanceof \WP_Site ? absint( $site->blog_id ) : absint( $site );
		$main_id = function_exists( 'get_main_site_id' ) ? absint( get_main_site_id() ) : 0;
		if ( $site_id <= 0 || $site_id === $main_id ) {
			return;
		}

		foreach ( array( '_lmscfp_resume_learning', '_lmscfp_account_verified', '_lmscfp_expired_review', '_lmscfp_bulk_access_job' ) as $base_key ) {
			delete_metadata( 'user', 0, $base_key . '_' . $site_id, '', true );
		}
	}

	/**
	 * Run a callback once for every site in the current network that still
	 * exists. Archived and spam-flagged sites are included: they can be
	 * restored later, so they need the same defaults and, on deactivation,
	 * the same invalidation of completed-step review rights and rewrite rules.
	 *
	 * @param callable $callback Current-site callback.
	 * @return void
	 */
	private static function for_each_site( $callback ) {
		if ( ! function_exists( 'get_sites' ) ) {
			call_user_func( $callback );
			return;
		}

		$network_id = get_current_network_id();
		$batch_size = 100;
		$offset     = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'     => 'ids',
					'network_id' => $network_id,
					'number'     => $batch_size,
					'offset'     => $offset,
					'orderby'    => 'id',
					'order'      => 'ASC',
					'deleted'    => 0,
				)
			);
			if ( 0 === $offset && empty( $site_ids ) ) {
				call_user_func( $callback );
				return;
			}

			foreach ( $site_ids as $site_id ) {
				$site_id = is_object( $site_id ) && isset( $site_id->blog_id ) ? $site_id->blog_id : $site_id;
				if ( absint( $site_id ) > 0 ) {
					self::in_site( absint( $site_id ), $callback );
				}
			}
			$offset += $batch_size;
		} while ( count( $site_ids ) === $batch_size );
	}

	/**
	 * Execute one callback in a site context and always restore the caller.
	 *
	 * @param int      $site_id Site ID.
	 * @param callable $callback Current-site callback.
	 * @return void
	 */
	private static function in_site( $site_id, $callback ) {
		$current_id = function_exists( 'get_current_blog_id' ) ? absint( get_current_blog_id() ) : $site_id;
		$switched   = $current_id !== $site_id && function_exists( 'switch_to_blog' ) && switch_to_blog( $site_id );
		if ( $current_id !== $site_id && ! $switched ) {
			return;
		}

		try {
			call_user_func( $callback );
		} finally {
			if ( $switched && function_exists( 'restore_current_blog' ) ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Check the canonical network activation record without relying on an admin-
	 * only plugin helper being loaded during programmatic site creation.
	 *
	 * @return bool
	 */
	private static function is_network_active() {
		if ( ! function_exists( 'get_site_option' ) || ! function_exists( 'plugin_basename' ) || ! defined( 'LMSCFP_FILE' ) ) {
			return false;
		}

		$active = get_site_option( 'active_sitewide_plugins', array() );
		return is_array( $active ) && array_key_exists( plugin_basename( LMSCFP_FILE ), $active );
	}

	/**
	 * Determine whether Vital Addons changes at least one LearnDash route.
	 *
	 * @param Repository $repository Settings repository.
	 * @return bool
	 */
	private static function controls_taxonomy_routes( Repository $repository ) {
		if ( ! $repository->is_enabled( 'learndash-taxonomy-archives' ) ) {
			return false;
		}

		foreach ( $repository->module_settings( 'learndash-taxonomy-archives' ) as $key => $mode ) {
			if ( is_string( $key ) && '_mode' === substr( $key, -5 ) && 'native' !== $mode ) {
				return true;
			}
		}

		return false;
	}
}
