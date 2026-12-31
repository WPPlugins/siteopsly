<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Plugin Deactivator
 */

class SiteOpsly_Deactivator {
    
    public static function deactivate() {
        // Tell the SiteOpsly app right away, so the dashboard doesn't keep showing the site as connected.
        if (class_exists('SiteOpsly_Cloud_Sync')) {
            $sync = SiteOpsly_Cloud_Sync::get_instance();
            if ($sync->is_connected()) {
                SiteOpsly_Cloud_Sync::send_status_notice($sync->get_cloud_url(), $sync->get_site_id(), get_option(SiteOpsly_Cloud_Sync::OPTION_CONNECTION_KEY, ''), 'deactivated', 5);
            }
        }

        // Clear scheduled cron jobs (wp_unschedule_hook also removes events scheduled with arguments).
        $hooks = [
            'siteopsly_daily_scan',
            'siteopsly_hourly_health_check',
            'siteopsly_safe_update_check',
            'siteopsly_daily_integrity_check',
            'siteopsly_fim_rebuild',
            'siteopsly_fim_add_folders',
            'siteopsly_regular_sync',
            'siteopsly_deferred_sync',
            'siteopsly_connector_enroll',
            'siteopsly_cleanup_login_data',
            'siteopsly_activity_flush',
            'siteopsly_run_backup_job',
            'siteopsly_process_restore_job',
            // Removed in 1.0.72; cleared in case an older version left them scheduled.
            'siteopsly_daily_backup',
            'siteopsly_check_cloud_restores',
        ];
        foreach ($hooks as $hook) {
            wp_unschedule_hook($hook);
        }
        
        // Note: We keep database tables and options for data preservation
        // User can uninstall to remove completely
    }
}
