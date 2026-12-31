<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Runs on activation: creates the safe-update history table, sets defaults and
 * schedules the daily scan and the hourly jobs. Nothing is sent anywhere.
 */

class SiteOpsly_Activator {

    public static function activate() {
        self::create_tables();
        self::set_default_options();
        self::schedule_cron_events();

        // Turned back on while still connected: check in soon so the app shows it as connected again.
        if (class_exists('SiteOpsly_Cloud_Sync')) {
            SiteOpsly_Cloud_Sync::get_instance()->request_sync();
        }
    }

    /** Safe-update history (Updates page). The plugin's only table. */
    private static function create_tables() {
        global $wpdb;
        $table = $wpdb->prefix . 'siteopsly_updates';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            return;
        }
        // dbDelta's format: one column per line, two spaces after PRIMARY KEY.
        $sql = "CREATE TABLE {$table} (
  id bigint(20) NOT NULL AUTO_INCREMENT,
  plugin_slug varchar(255) NOT NULL,
  plugin_name varchar(255),
  old_version varchar(50),
  new_version varchar(50),
  backup_path text,
  status varchar(20) DEFAULT 'pending',
  error_message text,
  initiated_by varchar(50) DEFAULT 'manual',
  started_at datetime DEFAULT CURRENT_TIMESTAMP,
  completed_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY plugin_slug (plugin_slug),
  KEY status (status),
  KEY started_at (started_at)
) " . $wpdb->get_charset_collate() . ';';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // dbDelta()
        dbDelta($sql);

        // Some database setups reject dbDelta's ALTER/CREATE parsing: create it directly.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            $wpdb->query(str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $sql)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.SchemaChange -- fixed CREATE TABLE statement; only $wpdb->prefix and the charset are inserted
        }
    }

    private static function set_default_options() {
        $defaults = [
            'siteopsly_site_id' => '',
            'siteopsly_cloud_api_key' => '',
            'siteopsly_cloud_url' => '',
            'siteopsly_connection_key' => '',
            'siteopsly_plan' => 'FREE',
            'siteopsly_last_scan' => '1970-01-01 00:00:00',
            'siteopsly_plugin_version' => SITEOPSLY_VERSION,
        ];

        foreach ($defaults as $key => $value) {
            if (get_option($key) === false) {
                add_option($key, $value);
            }
        }
    }

    private static function schedule_cron_events() {
        wp_clear_scheduled_hook('siteopsly_daily_scan');
        wp_clear_scheduled_hook('siteopsly_hourly_health_check');

        // First scan a day from now, not at activation. Scans only look things up on
        // WordPress.org once an admin turns that on (SiteOpsly_Scanner::wporg_checks_on()).
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'siteopsly_daily_scan');
        // Hourly jobs: sync when something changed, heartbeat, connector set-up, site size.
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'siteopsly_hourly_health_check');
    }
}
