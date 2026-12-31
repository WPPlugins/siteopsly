<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * WP admin screens (Dashboard, Plugins, Security, Backups, Settings, Updates,
 * Connect) and their AJAX handlers. Every handler checks the nonce and the
 * user's capability first.
 */

class SiteOpsly_Admin {
    
    private $risk_engine;
    private $scanner;
    private $updater;
    
    public function __construct() {
        $this->risk_engine = new SiteOpsly_Risk_Engine();
        $this->scanner = new SiteOpsly_Scanner();
        $this->updater = new SiteOpsly_Updater();

        // AJAX handlers
        add_action('wp_ajax_siteopsly_run_scan', [$this, 'ajax_run_scan']);
        add_action('wp_ajax_siteopsly_safe_update', [$this, 'ajax_safe_update']);
        add_action('wp_ajax_siteopsly_rollback_plugin', [$this, 'ajax_rollback_plugin']);
        add_action('wp_ajax_siteopsly_take_snapshot', [$this, 'ajax_take_snapshot']);
        add_action('wp_ajax_siteopsly_check_integrity', [$this, 'ajax_check_integrity']);
        add_action('wp_ajax_siteopsly_get_login_stats', [$this, 'ajax_get_login_stats']);
        add_action('wp_ajax_siteopsly_wporg_checks', [$this, 'ajax_wporg_checks']);
        add_action('wp_ajax_siteopsly_unblock_ip', [$this, 'ajax_unblock_ip']);
    }
    
    /**
     * Safe updates and rollbacks replace plugin files: the same rights WordPress asks
     * for its own updates, and never when file changes are turned off (DISALLOW_FILE_MODS).
     */
    public static function can_change_plugins() {
        return current_user_can('update_plugins') && wp_is_file_mod_allowed('siteopsly_safe_update');
    }

    /**
     * Backups hold the whole database and wp-config.php, and a restore replaces both.
     * On multisite only a network admin may do that (a site admin could otherwise read
     * or overwrite the whole network).
     */
    public static function can_manage_backups() {
        return is_multisite() ? current_user_can('manage_network_options') : current_user_can('manage_options');
    }

    /** Admin menu: one top-level SiteOpsly menu with its pages. */
    public function add_admin_menu() {
        $icon_data = siteopsly_get_brand_data_uri('sidebar-icon');

        add_menu_page(
            'SiteOpsly',
            'SiteOpsly',
            'manage_options',
            'siteopsly',
            [$this, 'render_dashboard'],
            $icon_data,
            81 // below Settings: plugins shouldn't sit among the core menus
        );
        
        add_submenu_page(
            'siteopsly',
            'Dashboard',
            'Dashboard',
            'manage_options',
            'siteopsly',
            [$this, 'render_dashboard']
        );
        
        add_submenu_page(
            'siteopsly',
            'Plugin Risk Analysis',
            'Plugins',
            'manage_options',
            'siteopsly-plugins',
            [$this, 'render_plugins_page']
        );
        
        add_submenu_page(
            'siteopsly',
            'Security & Login',
            'Security',
            'manage_options',
            'siteopsly-security',
            [$this, 'render_security_page']
        );

        // Backups
        add_submenu_page(
            'siteopsly',
            'Backups',
            'Backups',
            is_multisite() ? 'manage_network_options' : 'manage_options', // see can_manage_backups()
            'siteopsly-backups',
            [$this, 'render_backups_page']
        );

        add_submenu_page(
            'siteopsly',
            'Settings',
            'Settings',
            'manage_options',
            'siteopsly-settings',
            [$this, 'render_settings_page']
        );
        
        add_submenu_page(
            'siteopsly',
            'Safe Updates',
            'Updates',
            'manage_options',
            'siteopsly-updates',
            [$this, 'render_updates_page']
        );
        
        add_submenu_page(
            'siteopsly',
            'Connect to SiteOpsly',
            'Connect',
            'manage_options',
            'siteopsly-cloud',
            [$this, 'render_cloud_connect_page']
        );
    }
    
    /**
     * Enqueue admin assets
     */
    public function enqueue_assets($hook) {
        if (strpos($hook, 'siteopsly') === false) {
            return;
        }
        
        wp_enqueue_style(
            'siteopsly-admin',
            SITEOPSLY_PLUGIN_URL . 'assets/css/admin.css',
            [],
            SITEOPSLY_VERSION
        );
        
        wp_enqueue_script(
            'siteopsly-admin',
            SITEOPSLY_PLUGIN_URL . 'assets/js/admin.js',
            ['jquery'],
            SITEOPSLY_VERSION,
            true
        );
        
        wp_localize_script('siteopsly-admin', 'siteopslyData', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('siteopsly-nonce')
        ]);

        // Backups screen only (hook: siteopsly_page_siteopsly-backups).
        if (substr($hook, -strlen('_page_siteopsly-backups')) === '_page_siteopsly-backups') {
            wp_enqueue_script(
                'siteopsly-backups',
                SITEOPSLY_PLUGIN_URL . 'assets/js/backups.js',
                ['siteopsly-admin'],
                SITEOPSLY_VERSION,
                true
            );
        }
    }

    /**
     * Render main dashboard
     */
    public function render_dashboard() {
        $plugins = $this->scanner->get_plugins();
        $risk_results = $this->risk_engine->analyze_plugins($plugins);
        
        $critical = array_filter($risk_results, fn($p) => $p['risk_level'] === 'critical');
        $high = array_filter($risk_results, fn($p) => $p['risk_level'] === 'high');
        $medium = array_filter($risk_results, fn($p) => $p['risk_level'] === 'medium');
        
        // Calculate health score distribution for dashboard
        $healthy = [];
        $fair = [];
        $at_risk = [];
        foreach ($risk_results as $p) {
            $score = isset($p['health_score']) ? $p['health_score'] : 0;
            if ($score >= 80) {
                $healthy[] = $p;
            } elseif ($score >= 50) {
                $fair[] = $p;
            } else {
                $at_risk[] = $p;
            }
        }
        
        $total_score = 0;
        $count = 0;
        foreach ($risk_results as $plugin) {
            if (isset($plugin['health_score'])) {
                $total_score += $plugin['health_score'];
                $count++;
            }
        }
        $avg_health = $count > 0 ? round($total_score / $count) : 100;
        
        $health = [
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => phpversion(),
            'active_plugins_count' => count((array) get_option('active_plugins', [])),
        ];
        $last_scan = get_option('siteopsly_last_scan', 'Never');
        $cloud_connected = SiteOpsly_Cloud_Sync::get_instance()->is_connected();
        
        include SITEOPSLY_PLUGIN_DIR . 'admin/views/dashboard.php';
    }
    
    /**
     * Render plugins risk analysis page
     */
    public function render_plugins_page() {
        $plugins = $this->scanner->get_plugins();
        $risk_results = $this->risk_engine->analyze_plugins($plugins);
        
        include SITEOPSLY_PLUGIN_DIR . 'admin/views/plugins.php';
    }
    
    /** Security page: login protection, file checks and hardening switches. */
    public function render_security_page() {
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-login-security.php';
        $security = new SiteOpsly_Login_Security();
        
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php';
        $integrity = new SiteOpsly_File_Integrity();
        
        $login_stats = $security->get_stats();
        $blocked_ips = $security->get_blocked_ips();
        $login_alerts = $security->get_alerts(10);
        $integrity_stats = $integrity->get_stats();
        $integrity_alerts = $integrity->get_alerts(5);
        $hardening = SiteOpsly_Hardening::settings();
        $xmlrpc_needed_by = SiteOpsly_Hardening::xmlrpc_needed_by();
        $hardening_locked = [
            'file_editor' => defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT && empty($hardening['file_editor']),
        ];
        
        include SITEOPSLY_PLUGIN_DIR . 'admin/views/security.php';
    }
    
    public function render_backups_page() {
        $backup_manager = new SiteOpsly_Backup_Manager();

        // Load backup status
        $backup_status = get_option('siteopsly_last_backup_status', 'UNKNOWN');
        $last_backup_at = get_option('siteopsly_last_backup_at', 0);
        $backup_job = get_option('siteopsly_backup_job', []);
        $restore_job = get_option('siteopsly_restore_job', []);
        $cloud_connected = SiteOpsly_Cloud_Sync::get_instance()->is_connected();
        $local_backups = $backup_manager->get_snapshot_rows();
        $site_size = $backup_manager->get_site_size();
        $cloud_list = $cloud_connected ? $backup_manager->fetch_cloud_backups() : null;
        $cloud_storage = is_array($cloud_list) && !empty($cloud_list['storage']) ? $cloud_list['storage'] : null;
        $size_warnings = array_merge($backup_manager->old_store_warnings(), $backup_manager->get_size_warnings($site_size, $cloud_storage));
        $restore_history = $backup_manager->get_restore_history();

        require_once SITEOPSLY_PLUGIN_DIR . 'admin/views/backups.php';
    }

    public function render_settings_page() {
        include SITEOPSLY_PLUGIN_DIR . 'admin/views/settings.php';
    }
    
    /**
     * Render safe updates page
     */
    public function render_updates_page() {
        $updater = new SiteOpsly_Updater();
        $update_history = $updater->get_update_history(20);
        include SITEOPSLY_PLUGIN_DIR . 'admin/views/updates.php';
    }
    
    /**
     * Render cloud connect page
     */
    public function render_cloud_connect_page() {
        include SITEOPSLY_PLUGIN_DIR . 'admin/views/cloud-connect.php';
    }
    
    /**
     * AJAX: turn WordPress.org checks on or off. Turning them on runs a scan right away,
     * so the pages show the results without waiting for the daily scan.
     */
    public function ajax_wporg_checks() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $on = !empty($_POST['enabled']) && sanitize_text_field(wp_unslash($_POST['enabled'])) === '1';
        update_option(SiteOpsly_Scanner::OPTION_WPORG_CHECKS, $on ? '1' : '0', false);

        if ($on) {
            $this->scanner->run_full_scan();
        }

        wp_send_json_success(['enabled' => $on]);
    }

    /**
     * AJAX: Run scan
     */
    public function ajax_run_scan() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $result = $this->scanner->run_full_scan();
        $plugins = isset($result['plugins']) ? (array) $result['plugins'] : [];

        wp_send_json_success([
            'message' => 'Scan completed',
            'plugins_scanned' => count($plugins),
            'critical_count' => count(array_filter($plugins, fn($p) => isset($p['risk_level']) && $p['risk_level'] === 'critical'))
        ]);
    }
    
    /**
     * AJAX: Safe update plugin
     */
    public function ajax_safe_update() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!self::can_change_plugins()) {
            wp_send_json_error(['message' => 'You are not allowed to update plugins on this site.'], 403);
        }
        
        $plugin_path = (isset($_POST['plugin_path']) ? sanitize_text_field(wp_unslash($_POST['plugin_path'])) : '');
        
        if (empty($plugin_path)) {
            wp_send_json_error(['message' => 'No plugin specified']);
        }
        
        $result = $this->updater->safe_update($plugin_path);
        
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        
        wp_send_json_success($result);
    }
    
    /**
     * AJAX: Rollback plugin
     */
    public function ajax_rollback_plugin() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!self::can_change_plugins()) {
            wp_send_json_error(['message' => 'You are not allowed to update plugins on this site.'], 403);
        }

        $update_id = isset($_POST['update_id']) ? absint(wp_unslash($_POST['update_id'])) : 0;
        
        if (!$update_id) {
            wp_send_json_error(['message' => 'No update ID specified']);
        }
        
        $result = $this->updater->rollback_plugin($update_id);
        
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        
        wp_send_json_success($result);
    }

    /**
     * AJAX: Take file integrity snapshot
     */
    public function ajax_take_snapshot() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php';
        $integrity = new SiteOpsly_File_Integrity();
        
        $result = $integrity->take_snapshot();
        $message = sprintf(
            'Snapshot updated: %d files recorded',
            $result['files_hashed']
        );

        if ((isset($result['new_files']) ? $result['new_files'] : 0) || (isset($result['modified_files']) ? $result['modified_files'] : 0) || (isset($result['deleted_files']) ? $result['deleted_files'] : 0)) {
            $message .= sprintf(
                ' (%d new, %d modified, %d deleted since last baseline)',
                isset($result['new_files']) ? $result['new_files'] : 0,
                isset($result['modified_files']) ? $result['modified_files'] : 0,
                isset($result['deleted_files']) ? $result['deleted_files'] : 0
            );
        } else {
            $message .= ' (no changes since the previous snapshot)';
        }
        
        wp_send_json_success([
            'message' => $message,
            'files_hashed' => $result['files_hashed'],
            'new_files' => isset($result['new_files']) ? $result['new_files'] : 0,
            'modified_files' => isset($result['modified_files']) ? $result['modified_files'] : 0,
            'deleted_files' => isset($result['deleted_files']) ? $result['deleted_files'] : 0
        ]);
    }
    
    /**
     * AJAX: Check file integrity
     */
    public function ajax_check_integrity() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php';
        $integrity = new SiteOpsly_File_Integrity();
        
        $result = $integrity->check_integrity();
        
        if ($result['status'] === 'no_snapshot') {
            wp_send_json_error(['message' => $result['message']]);
        } elseif ($result['status'] === 'clean') {
            wp_send_json_success([
                'message' => 'No file changes detected. Your site is clean.',
                'checked' => $result['checked']
            ]);
        } else {
            $total = count($result['changes']['added']) + count($result['changes']['modified']) + count($result['changes']['deleted']);
            $msg = sprintf('%d file change(s) detected:', $total);
            if (!empty($result['changes']['added'])) {
                $msg .= "\n➕ Added: " . implode(', ', array_column($result['changes']['added'], 'file'));
            }
            if (!empty($result['changes']['modified'])) {
                $msg .= "\n✏️ Modified: " . implode(', ', array_column($result['changes']['modified'], 'file'));
            }
            if (!empty($result['changes']['deleted'])) {
                $msg .= "\n➖ Deleted: " . implode(', ', array_column($result['changes']['deleted'], 'file'));
            }
            wp_send_json_success([
                'message' => $msg,
                'changes' => $result['changes']
            ]);
        }
    }
    
    /**
     * AJAX: Get login security stats
     */
    public function ajax_get_login_stats() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-login-security.php';
        $security = new SiteOpsly_Login_Security();
        
        $stats = $security->get_stats();
        $blocked = $security->get_blocked_ips();
        $alerts = $security->get_alerts(5);
        
        wp_send_json_success([
            'stats' => $stats,
            'blocked_ips' => count($blocked),
            'recent_alerts' => $alerts
        ]);
    }
    
    /**
     * AJAX: Unblock an IP address
     */
    public function ajax_unblock_ip() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $ip = (isset($_POST['ip']) ? sanitize_text_field(wp_unslash($_POST['ip'])) : '');
        
        if (empty($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
            wp_send_json_error(['message' => 'Invalid IP address']);
        }
        
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-login-security.php';
        $security = new SiteOpsly_Login_Security();
        $security->unblock_ip($ip);
        
        wp_send_json_success(['message' => 'IP unblocked']);
    }
}
