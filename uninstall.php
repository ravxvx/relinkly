<?php
/**
 * Remove Relinkly tables, options and scheduled events when the plugin is deleted.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;
foreach (['links', 'instances'] as $relinkly_table) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own tables on uninstall.
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'relinkly_' . $relinkly_table));
}
foreach (['relinkly_settings', 'relinkly_db_version', 'relinkly_index', 'relinkly_log', 'relinkly_broken_urls', 'relinkly_last_digest', 'relinkly_last_run'] as $relinkly_option) {
    delete_option($relinkly_option);
}
wp_clear_scheduled_hook('relinkly_cron');
wp_clear_scheduled_hook('relinkly_digest');
wp_clear_scheduled_hook('relinkly_continue');
