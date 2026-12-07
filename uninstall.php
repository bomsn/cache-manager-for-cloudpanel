<?php
/**
 * Removes everything the plugin stored: its options, the Cloudflare token, the
 * Elementor styling rebuild, the invalidation queue table and any scheduled events.
 *
 * The plugin's classes are not loaded during uninstall, so the names are spelled
 * out here; they match the constants in src/. Server settings (wp-config.php
 * constants, CloudPanel's Varnish settings) belong to the server and are left
 * as they are. Result notices are 60-second transients that expire on their own.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

foreach ([
    'cache_manager_for_cloudpanel_settings',
    'cache_manager_for_cloudpanel_last_cleared',
    'cache_manager_for_cloudpanel_last_warm',
    'cache_manager_for_cloudpanel_cloudflare_token',
    'cache_manager_for_cloudpanel_cloudflare_zone',
    'cache_manager_for_cloudpanel_error',
    'cache_manager_for_cloudpanel_changes',
    'cache_manager_for_cloudpanel_styling',
    'cache_manager_for_cloudpanel_styling_lock',
    'cache_manager_for_cloudpanel_last_styling',
] as $option) {
    delete_option($option);
}

// Every event of each hook, whatever its arguments (a warm-up carries its pages).
foreach (['cache_manager_for_cloudpanel_retry', 'cache_manager_for_cloudpanel_warm', 'cache_manager_for_cloudpanel_styling'] as $hook) {
    wp_unschedule_hook($hook);
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes the plugin's own table.
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}cache_manager_for_cloudpanel_queue");
