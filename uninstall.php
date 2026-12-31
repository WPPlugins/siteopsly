<?php
/**
 * Uninstall cleanup for SiteOpsly.
 *
 * Removes the plugin's options, transients, scheduled jobs and tables. Backups
 * stay in uploads/siteopsly (the readme says so): deleting the plugin must not
 * delete the only copy of a site. Remove that folder by hand if you don't need it.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Tell the SiteOpsly app the plugin was deleted (only if the site was connected).
// The plugin's classes aren't loaded during uninstall, so this reads the options directly.
$siteopsly_key  = (string) get_option('siteopsly_connection_key', '');
$siteopsly_site = (string) get_option('siteopsly_site_id', '');
if ($siteopsly_key !== '' && $siteopsly_site !== '' && get_option('siteopsly_cloud_api_key', '') !== '') {
    $siteopsly_api = (defined('SITEOPSLY_API_URL') && SITEOPSLY_API_URL) ? SITEOPSLY_API_URL : (string) get_option('siteopsly_cloud_url', '');
    if ($siteopsly_api === '') {
        $siteopsly_api = 'https://api.siteopsly.com';
    }
    wp_remote_post(rtrim($siteopsly_api, '/') . '/api/sites/' . rawurlencode($siteopsly_site) . '/disconnect', [
        'timeout' => 5,
        'headers' => ['X-SiteOpsly-Key' => $siteopsly_key, 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode(['reason' => 'uninstalled']),
    ]);
}

$siteopsly_hooks = [
    'siteopsly_retry_status_notice',
    'siteopsly_regular_sync',
    'siteopsly_deferred_sync',
    'siteopsly_daily_scan',
    'siteopsly_hourly_health_check',
    'siteopsly_daily_backup',
    'siteopsly_safe_update_check',
    'siteopsly_daily_integrity_check',
    'siteopsly_connector_enroll',
    'siteopsly_check_cloud_restores',
    'siteopsly_run_backup_job',
    'siteopsly_process_restore_job',
    'siteopsly_fim_rebuild',
    'siteopsly_fim_add_folders',
    'siteopsly_cleanup_login_data',
    'siteopsly_activity_flush',
];

foreach ($siteopsly_hooks as $siteopsly_hook) {
    // wp_unschedule_hook also removes events scheduled with arguments.
    wp_unschedule_hook($siteopsly_hook);
}

// Every option and transient the plugin stores starts with siteopsly_.
global $wpdb;
$siteopsly_like = $wpdb->esc_like('siteopsly_') . '%';
$siteopsly_names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $siteopsly_like)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup on uninstall
foreach ((array) $siteopsly_names as $siteopsly_name) {
    delete_option($siteopsly_name);
}
$siteopsly_transients = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_siteopsly_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup on uninstall
foreach ((array) $siteopsly_transients as $siteopsly_name) {
    delete_transient(substr($siteopsly_name, strlen('_transient_')));
}

// The safe-update history, and tables from versions before 1.0.72.
foreach (['siteopsly_updates', 'siteopsly_plugins', 'siteopsly_themes', 'siteopsly_health', 'siteopsly_alerts'] as $siteopsly_table) {
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $siteopsly_table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SchemaChange -- removes the plugin's own tables on uninstall
}
