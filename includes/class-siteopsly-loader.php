<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Wires the plugin together: loads the classes, registers hooks, cron jobs
 * and the one REST route the SiteOpsly dashboard uses without a signature
 * (/backup/trigger, checked against this site's connection key).
 *
 * Local features (risk scan, login protection, file checks, backups,
 * safe updates) work the same with or without a SiteOpsly account.
 */

class SiteOpsly_Loader {
    
    // Lazy-loaded instances
    private $integrity_monitor = null;
    private $login_security = null;
    private $backup_manager = null;
    private $cloud_sync = null;
    private $scanner = null;
    private $updater = null;
    private $admin = null;
    
    public function __construct() {
        $this->load_dependencies();
        $this->set_hooks();
    }
    
    /**
     * Load core dependencies
     */
    private function load_dependencies() {
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-scanner.php';
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-risk-engine.php';
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-updater.php';
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-admin.php';
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-cloud-sync.php';
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-backup-manager.php';
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-connector.php';
        
        $this->scanner = new SiteOpsly_Scanner();
        $this->updater = new SiteOpsly_Updater();
        $this->admin = new SiteOpsly_Admin();
        $this->cloud_sync = SiteOpsly_Cloud_Sync::get_instance();
        $this->backup_manager = new SiteOpsly_Backup_Manager();
    }
    
    
    public function get_integrity_monitor() {
        if ($this->integrity_monitor === null) {
            require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php';
            $this->integrity_monitor = new SiteOpsly_File_Integrity();
        }
        return $this->integrity_monitor;
    }
    
    public function ensure_integrity_schedule() {
        if (!wp_next_scheduled('siteopsly_daily_integrity_check')) {
            wp_schedule_event(time() + 2 * HOUR_IN_SECONDS, 'daily', 'siteopsly_daily_integrity_check');
        }
        // Runs on every request: the small version number decides, and the
        // baseline (it can be several MB) is only read when there is work to do.
        require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php';
        $fim_version = (int) get_option('siteopsly_fim_version', 1);
        if ($fim_version >= SiteOpsly_File_Integrity::FIM_VERSION
            || wp_next_scheduled('siteopsly_fim_rebuild') || wp_next_scheduled('siteopsly_fim_add_folders')) {
            return;
        }
        if (get_option('siteopsly_fim_snapshot', false) === false) {
            // No baseline yet, so nothing to bring up to date.
            update_option('siteopsly_fim_version', SiteOpsly_File_Integrity::FIM_VERSION, true);
            return;
        }
        // Both can hash thousands of files: in the background, never in a page load.
        if ($fim_version < 2) {
            // Baselines made by versions before 1.0.53 (500-file limit): rebuild.
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'siteopsly_fim_rebuild');
        } else {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'siteopsly_fim_add_folders');
        }
    }

    public function integrity_add_folders() {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $this->get_integrity_monitor()->add_missing_folders();
    }

    public function integrity_rebuild() {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $this->get_integrity_monitor()->rebuild_baseline();
        // Let the app know the old alerts are gone.
        SiteOpsly_Cloud_Sync::get_instance()->request_sync();
    }

    public function integrity_on_upgrade($upgrader, $hook_extra = []) {
        $this->get_integrity_monitor()->on_upgrade($upgrader, is_array($hook_extra) ? $hook_extra : []);
    }

    public function integrity_on_deleted_plugin($plugin_file, $deleted = true) {
        $this->get_integrity_monitor()->on_deleted_plugin($plugin_file, $deleted);
    }

    public function integrity_on_deleted_theme($stylesheet, $deleted = true) {
        $this->get_integrity_monitor()->on_deleted_theme($stylesheet, $deleted);
    }

    public function get_login_security() {
        if ($this->login_security === null) {
            require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-login-security.php';
            $this->login_security = new SiteOpsly_Login_Security();
        }
        return $this->login_security;
    }

    private function set_hooks() {
        // Admin hooks (the admin class registers its own AJAX handlers)
        add_action('admin_menu', [$this->admin, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [$this->admin, 'enqueue_assets']);
        
        // Cloud Sync — initialize early
        add_action('init', [$this->cloud_sync, 'init']);
        // Connector: signed read-only requests from the SiteOpsly app (inventory, sync).
        SiteOpsly_Connector::get_instance()->init();

        // Backup manager: AJAX handlers and the background backup and restore jobs.
        $this->backup_manager->init();

        // Hardening switches (saved from the Security page) and the activity log (sent to SiteOpsly while connected).
        add_action('wp_ajax_siteopsly_save_hardening', ['SiteOpsly_Hardening', 'ajax_save']);
        SiteOpsly_Activity_Log::register();
        add_action('siteopsly_activity_flush', ['SiteOpsly_Activity_Log', 'flush']);
        
        // Cron hooks
        add_action('siteopsly_daily_scan', [$this->scanner, 'run_full_scan']);
        add_action('siteopsly_safe_update_check', [$this->updater, 'verify_update_status'], 10, 2);
        
        // Login protection (always on)
        add_action('init', [$this, 'init_login_security']);

        // Daily file check
        add_action('siteopsly_daily_integrity_check', [$this, 'run_integrity_check']);
        add_action('siteopsly_daily_integrity_check', [$this->updater, 'sweep_rollback_leftovers']);
        add_action('init', [$this, 'ensure_integrity_schedule']);
        // Sites upgrading from 1.0.71 or older: move old backups into the private folder.
        add_action('init', [$this->backup_manager, 'maybe_secure_local_store'], 20);
        // Updates, installs and deletions become the new normal right away,
        // instead of showing up as hundreds of "changed files".
        add_action('upgrader_process_complete', [$this, 'integrity_on_upgrade'], 15, 2);
        add_action('deleted_plugin', [$this, 'integrity_on_deleted_plugin'], 10, 2);
        add_action('deleted_theme', [$this, 'integrity_on_deleted_theme'], 10, 2);
        add_action('siteopsly_fim_rebuild', [$this, 'integrity_rebuild']);
        add_action('siteopsly_fim_add_folders', [$this, 'integrity_add_folders']);

        // REST API endpoints
        add_action('rest_api_init', [$this, 'register_rest_routes']);
    }
    
    /** Login protection (always on). */
    public function init_login_security() {
        $this->get_login_security()->init();
    }
    
    /** Daily file check. */
    public function run_integrity_check() {
        $integrity = $this->get_integrity_monitor();
        $result = $integrity->check_integrity();
        
        if ($result['status'] === 'changes_found') {
            update_option('siteopsly_last_integrity_check', [
                'status' => $result['status'],
                'changes' => $result['changes'],
                'timestamp' => time()
            ]);
        }
        
        return $result;
    }
    
    public function register_rest_routes() {
        // The dashboard starts scheduled backups here. The backup itself runs in
        // the background and is uploaded with the same key.
        register_rest_route('siteopsly/v1', '/backup/trigger', [
            'methods' => 'POST',
            'callback' => [$this, 'rest_trigger_backup'],
            'permission_callback' => [$this, 'verify_site_key']
        ]);
    }

    /**
     * The request must carry this site's connection key in the X-SiteOpsly-Key
     * header. Never in the URL query string (query strings end up in server and
     * proxy access logs).
     */
    public function verify_site_key($request) {
        $sent_key = $request->get_header('X-SiteOpsly-Key');
        $stored_key = get_option('siteopsly_connection_key', '');

        if (!is_string($sent_key) || $sent_key === '' || !is_string($stored_key) || $stored_key === '') {
            return new WP_Error('rest_forbidden', 'Connection key required', ['status' => 403]);
        }

        return hash_equals($stored_key, $sent_key);
    }
    
    public function rest_trigger_backup($request) {
        $type_param = $request->get_param('type');
        $type = is_string($type_param) ? strtoupper(sanitize_key($type_param)) : 'FULL';
        if (!in_array($type, ['FULL', 'DATABASE', 'FILES'], true)) {
            $type = 'FULL';
        }
        
        // Runs in the background (a big site can take longer than any web request);
        // SiteOpsly hears back through the upload, or a failure report.
        $result = $this->backup_manager->queue_backup($type);
        
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 500;
            $payload = is_array($data) ? $data : [];
            $payload['status'] = $status;

            return new WP_Error(
                $result->get_error_code() ?: 'backup_failed',
                $result->get_error_message(),
                $payload
            );
        }
        
        return [
            'success' => true,
            'snapshot_id' => null,
            'type' => $type,
            'status' => 'started',
            'message' => 'Backup started. It appears in SiteOpsly when the upload is done.',
        ];
    }
    
    public function run() {
        // Plugin is initialized
    }
}
