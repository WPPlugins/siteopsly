<?php
/**
 * Plugin Name: SiteOpsly – Security, Backups & Monitoring
 * Description: Security, backups and monitoring for WordPress by Fidextech. Vulnerability checks, plugin risk scores, safe updates with rollback, login protection and offsite backups.
 * Version: 1.0.74
 * Author: Fidextech
 * Author URI: https://siteopsly.com
 * Plugin URI: https://siteopsly.com/wordpress-plugin
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: siteopsly
 * Requires at least: 6.2
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SITEOPSLY_VERSION', '1.0.74');
define('SITEOPSLY_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SITEOPSLY_PLUGIN_URL', plugin_dir_url(__FILE__));

// Loaded with the plugin file (before other plugins), so they work even when a
// later plugin breaks the request: hardening switches and fatal error alerts.
/** Write to the PHP error log only when WP_DEBUG is on. */
function siteopsly_log($message) {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('[SiteOpsly] ' . (is_string($message) ? $message : wp_json_encode($message))); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug mode only
    }
}

require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-paths.php';
require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-hardening.php';
require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-error-monitor.php';
require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-activity-log.php';
SiteOpsly_Hardening::apply();
SiteOpsly_Error_Monitor::register();

/** The plugin's own icons as data: URIs ('icon' for page headers, 'sidebar-icon' for the admin menu). */
function siteopsly_get_brand_data_uri($variant = 'icon') {
    static $cache = [];
    $files = [
        'icon' => ['assets/images/siteopsly-icon.png', 'image/png'],
        'sidebar-icon' => ['assets/images/siteopsly-sidebar-icon.svg', 'image/svg+xml'],
    ];
    if (!isset($files[$variant])) {
        $variant = 'icon';
    }
    if (!isset($cache[$variant])) {
        list($file, $mime) = $files[$variant];
        $path = SITEOPSLY_PLUGIN_DIR . $file;
        $cache[$variant] = file_exists($path)
            ? 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path)) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the plugin's own image file
            : SITEOPSLY_PLUGIN_URL . $file;
    }
    return $cache[$variant];
}

/** Help articles live on the website: siteopsly.com/docs/<slug>. */
function siteopsly_docs_url($slug = '') {
    return 'https://siteopsly.com/docs' . ($slug ? '/' . rawurlencode($slug) : '');
}

/** "Help" link shown at the top right of every SiteOpsly screen. */
function siteopsly_help_link($slug = '') {
    echo '<a class="siteopsly-help-link" href="' . esc_url(siteopsly_docs_url($slug)) . '" target="_blank" rel="noopener">'
        . '<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>Help</a>';
}

/** Print the SiteOpsly icon (escaped at output). */
function siteopsly_the_icon() {
    echo '<img src="' . esc_attr(siteopsly_get_brand_data_uri('icon')) . '" alt="SiteOpsly" />';
}

// Autoloader
spl_autoload_register(function ($class) {
    $prefix = 'SiteOpsly_';
    $base_dir = SITEOPSLY_PLUGIN_DIR . 'includes/';
    
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }
    
    $relative_class = substr($class, $len);
    $file = $base_dir . 'class-siteopsly-' . str_replace('_', '-', strtolower($relative_class)) . '.php';
    
    if (file_exists($file)) {
        require $file;
    }
});

// Activation hook
register_activation_hook(__FILE__, function() {
    require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-activator.php';
    SiteOpsly_Activator::activate();
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-deactivator.php';
    SiteOpsly_Deactivator::deactivate();
});

/**
 * 1.0.74 renamed the option that holds the connection key. Move the key to the
 * new name and drop the old one. An empty new value counts as missing:
 * reactivating the plugin adds it empty before this runs.
 */
function siteopsly_move_connection_key() {
    $siteopsly_old_key = get_option('siteopsly_license_key', '');
    if (is_string($siteopsly_old_key) && $siteopsly_old_key !== '' && (string) get_option('siteopsly_connection_key', '') === '') {
        update_option('siteopsly_connection_key', $siteopsly_old_key);
    }
    delete_option('siteopsly_license_key');
}

/** Once per new version: remove settings and tables from older versions that nothing reads anymore. */
function siteopsly_remove_old_data() {
    global $wpdb;
    siteopsly_move_connection_key();
    $options = [
        'siteopsly_wpscan_api_key', 'siteopsly_pagespeed_api_key', 'siteopsly_minimax_endpoint', 'siteopsly_minimax_api_key', 'siteopsly_use_minimax',
        // Removed in 1.0.72.
        'siteopsly_backup_enabled', 'siteopsly_scan_schedule', 'siteopsly_auto_update_enabled', 'siteopsly_rollback_enabled',
        'siteopsly_dismissed_alerts', 'siteopsly_api_key', 'siteopsly_enriched_themes', 'siteopsly_fim_last_scan', // never written
    ];
    foreach ($options as $siteopsly_old) {
        delete_option($siteopsly_old);
    }
    foreach (['siteopsly_license_status', 'siteopsly_enriched_themes', 'siteopsly_security_notice', 'siteopsly_fim_admin_notice'] as $siteopsly_old) {
        delete_transient($siteopsly_old);
    }
    // Successful logins were recorded but never used: keep only the failed attempts.
    $siteopsly_log = get_option('siteopsly_login_log', null);
    if (is_array($siteopsly_log)) {
        update_option('siteopsly_login_log', array_values(array_filter($siteopsly_log, function ($entry) {
            return !isset($entry['status']) || $entry['status'] !== 'success';
        })), false);
    }
    // Scan results were saved to these tables but never read; alerts were never written.
    foreach (['siteopsly_plugins', 'siteopsly_themes', 'siteopsly_health', 'siteopsly_alerts'] as $siteopsly_table) {
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $siteopsly_table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SchemaChange -- removes the plugin's own unused tables
    }
}

function siteopsly_init() {
    if (get_option('siteopsly_plugin_version') !== SITEOPSLY_VERSION) {
        siteopsly_remove_old_data();
        update_option('siteopsly_plugin_version', SITEOPSLY_VERSION);
    }
    new SiteOpsly_Loader();
}

add_action('plugins_loaded', 'siteopsly_init');
