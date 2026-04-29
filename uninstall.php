<?php
// If uninstall is not called from WordPress, exit
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// 1. Delete custom database table
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}chatrix_messages" );

// 2. Delete plugin options
delete_option( 'chatrix_custom_logo' );
delete_option( 'chatrix_primary_color' );
delete_option( 'chatrix_chat_title' );
delete_option( 'chatrix_chat_subheading' );

// 3. Clear any transient/cache data related to plugin
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_chatrix_%'" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_chatrix_%'" );

// Clean object cache if persistent cache is active
wp_cache_delete( 'chatrix_unread_count', 'chatrix-web-chat' );
wp_cache_delete( 'chatrix_dashboard_messages', 'chatrix-web-chat' );

// Unschedule cron job
$chatrix_timestamp = wp_next_scheduled( 'chatrix_cleanup_expired_media' );
if ( $chatrix_timestamp ) {
    wp_unschedule_event( $chatrix_timestamp, 'chatrix_cleanup_expired_media' );
}
