<?php
/**
 * Uninstall routine — removes all plugin-owned options (including the
 * encrypted Stripe key) so nothing lingers in the database after the
 * plugin is deleted via the WordPress admin.
 *
 * WordPress only runs this file when the plugin is DELETED (not on a
 * plain deactivate), and only if WP_UNINSTALL_PLUGIN is defined, which is
 * WordPress's own guard against this file being hit directly.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'sws_stripe_api_key' );
delete_option( 'sws_sync_interval' );
delete_option( 'sws_last_sync_result' );
delete_option( 'sws_last_skipped_products' );
delete_option( 'sws_dry_run_result' );
delete_option( 'sws_filter_enabled' );
delete_option( 'sws_filter_meta_key' );
delete_option( 'sws_filter_meta_value' );
delete_option( 'sws_run_log' );
delete_option( 'sws_consecutive_failures' );
delete_option( 'sws_alert_email_enabled' );
delete_option( 'sws_alert_email_to' );
delete_option( 'sws_archive_cap_blocked' );
delete_option( 'sws_filter_applied' );
delete_transient( 'sws_sync_lock' );
delete_transient( 'sws_filter_preview' );

$timestamp = wp_next_scheduled( 'sws_run_stripe_sync' );
if ( $timestamp ) {
	wp_unschedule_event( $timestamp, 'sws_run_stripe_sync' );
}

// Note: synced WooCommerce PRODUCTS themselves are deliberately left in
// place — uninstalling the sync plugin should not delete a merchant's
// product catalog. Only this plugin's own settings/state are removed.
