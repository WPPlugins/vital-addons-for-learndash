<?php
/**
 * Vital Addons uninstall handling.
 *
 * Settings and long-lived module metadata are preserved unless the explicit
 * remove-data preference is enabled for that site. Ephemeral safety and
 * throttling state is always removed from every site in a network.
 *
 * @package LMSCrafter\FeaturePack
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$lmscfp_main_site_id = is_multisite() && function_exists( 'get_main_site_id' )
	? absint( get_main_site_id() )
	: 0;

/**
 * Resolve the user-meta key owned by the current site. This deliberately
 * mirrors SiteScopedUserMeta without relying on the plugin bootstrap during
 * WordPress's standalone uninstall request.
 *
 * @param string $base_key Unsuffixed Vital Addons user-meta key.
 * @return string
 */
$lmscfp_site_meta_key = static function ( $base_key ) use ( $lmscfp_main_site_id ) {
	if ( ! is_multisite() || ! function_exists( 'get_current_blog_id' ) ) {
		return $base_key;
	}

	$site_id = absint( get_current_blog_id() );
	return $site_id > 0 && $lmscfp_main_site_id > 0 && $site_id !== $lmscfp_main_site_id
		? $base_key . '_' . $site_id
		: $base_key;
};

/**
 * Remove Vital Addons state from the current site context.
 *
 * @return void
 */
$lmscfp_cleanup_current_site = static function () use ( $lmscfp_site_meta_key ) {
	$lmscfp_delete_data = true === get_option( 'lmscfp_delete_data_on_uninstall', false )
		|| 1 === get_option( 'lmscfp_delete_data_on_uninstall', false )
		|| '1' === get_option( 'lmscfp_delete_data_on_uninstall', false );

	delete_option( 'lmscfp_flush_rewrite_rules' );
	delete_option( 'lmscfp_email_sandbox_expires_at' );
	delete_option( 'lmscfp_review_epoch' );
	delete_option( 'lmscfp_delete_data_on_uninstall' );

	// Remove only Vital Addons authentication throttles. Enumerating first lets
	// delete_transient() clear both database rows and WordPress object caches.
	global $wpdb;
	$lmscfp_transient_prefix         = '_transient_lmscfp_auth_';
	$lmscfp_transient_timeout_prefix = '_transient_timeout_lmscfp_auth_';
	$lmscfp_transient_options        = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall must discover bounded dynamic transient keys.
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( $lmscfp_transient_prefix ) . '%',
			$wpdb->esc_like( $lmscfp_transient_timeout_prefix ) . '%'
		)
	);

	foreach ( array_unique( is_array( $lmscfp_transient_options ) ? $lmscfp_transient_options : array() ) as $lmscfp_transient_option ) {
		if ( 0 === strpos( $lmscfp_transient_option, $lmscfp_transient_timeout_prefix ) ) {
			$lmscfp_transient = substr( $lmscfp_transient_option, strlen( '_transient_timeout_' ) );
		} elseif ( 0 === strpos( $lmscfp_transient_option, $lmscfp_transient_prefix ) ) {
			$lmscfp_transient = substr( $lmscfp_transient_option, strlen( '_transient_' ) );
		} else {
			continue;
		}

		delete_transient( $lmscfp_transient );
	}

	if ( ! $lmscfp_delete_data ) {
		// Reinstalling must never silently resume intercepting site mail.
		$lmscfp_settings = get_option( 'lmscfp_settings', array() );
		if ( ! empty( $lmscfp_settings['modules']['email-sandbox-mode']['enabled'] ) ) {
			$lmscfp_settings['modules']['email-sandbox-mode']['enabled'] = false;
			$lmscfp_settings['revision'] = (int) ( $lmscfp_settings['revision'] ?? 1 ) + 1;
			update_option( 'lmscfp_settings', $lmscfp_settings, false );
		}
		return;
	}

	delete_option( 'lmscfp_settings' );
	delete_option( 'lmscfp_design' );
	delete_option( 'lmscfp_rating_prompt_started' );
	delete_option( 'widget_lmscfp_earned_certificates' );

	foreach ( array( '_lmscfp_autocomplete_on_visit', '_lmscfp_not_enrolled_redirect', '_lmscfp_prerequisite_cta_destination', '_lmscfp_nav_visibility', '_lmscfp_bulk_access_token' ) as $lmscfp_post_meta_key ) {
		delete_post_meta_by_key( $lmscfp_post_meta_key );
	}

	foreach ( array( '_lmscfp_resume_learning', '_lmscfp_account_verified', '_lmscfp_expired_review', '_lmscfp_bulk_access_job', '_lmscfp_rating_prompt_dismissed' ) as $lmscfp_user_meta_key ) {
		delete_metadata( 'user', 0, $lmscfp_site_meta_key( $lmscfp_user_meta_key ), '', true );
	}
};

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	$lmscfp_site_ids = get_sites(
		array(
			'fields'  => 'ids',
			'number'  => 0,
			'deleted' => 0,
		)
	);

	foreach ( array_unique( array_map( 'absint', is_array( $lmscfp_site_ids ) ? $lmscfp_site_ids : array() ) ) as $lmscfp_site_id ) {
		if ( $lmscfp_site_id <= 0 ) {
			continue;
		}

		$lmscfp_current_site_id = function_exists( 'get_current_blog_id' ) ? absint( get_current_blog_id() ) : $lmscfp_site_id;
		$lmscfp_switched        = $lmscfp_current_site_id !== $lmscfp_site_id
			&& function_exists( 'switch_to_blog' )
			&& switch_to_blog( $lmscfp_site_id );
		if ( $lmscfp_current_site_id !== $lmscfp_site_id && ! $lmscfp_switched ) {
			continue;
		}

		try {
			$lmscfp_cleanup_current_site();
		} finally {
			if ( $lmscfp_switched && function_exists( 'restore_current_blog' ) ) {
				restore_current_blog();
			}
		}
	}
} else {
	$lmscfp_cleanup_current_site();
}
