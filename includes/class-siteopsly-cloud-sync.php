<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * The optional connection to the SiteOpsly service: connect and disconnect,
 * the site sync, heartbeat and plan check. Nothing is sent until the owner
 * connects the site with its connection key (stored as siteopsly_connection_key).
 * Every local feature works the same without it.
 */

class SiteOpsly_Cloud_Sync {
    
    const OPTION_CONNECTION_KEY = 'siteopsly_connection_key';
    const OPTION_API_KEY = 'siteopsly_cloud_api_key';
    const OPTION_SITE_ID = 'siteopsly_site_id';
    const OPTION_CLOUD_URL = 'siteopsly_cloud_url';
    const OPTION_PLAN = 'siteopsly_plan';
    
    const DEFAULT_CLOUD_URL = 'https://api.siteopsly.com';
    const DEFAULT_FRONTEND_URL = 'https://app.siteopsly.com';
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function get_cloud_url() {
        if (defined('SITEOPSLY_API_URL') && SITEOPSLY_API_URL) {
            return rtrim(SITEOPSLY_API_URL, '/');
        }
        $url = get_option(self::OPTION_CLOUD_URL, self::DEFAULT_CLOUD_URL);
        return rtrim(empty($url) ? self::DEFAULT_CLOUD_URL : $url, '/');
    }

    /**
     * Get frontend dashboard URL (distinct from API URL)
     */
    public function get_dashboard_url() {
        if (defined('SITEOPSLY_APP_URL') && SITEOPSLY_APP_URL) {
            return rtrim(SITEOPSLY_APP_URL, '/');
        }
        return rtrim(self::DEFAULT_FRONTEND_URL, '/');
    }
    
    const DEFERRED_SYNC_HOOK = 'siteopsly_deferred_sync';
    const REGULAR_SYNC_HOOK = 'siteopsly_regular_sync';
    const SYNC_DELAY = 300;            // group changes made within 5 minutes into one sync
    const SYNC_LOCK = 'siteopsly_sync_lock';
    const OPTION_SYNCED_FINGERPRINT = 'siteopsly_synced_fingerprint';
    const STATUS_RETRY_HOOK = 'siteopsly_retry_status_notice';

    public function init() {
        // The daily scan already syncs (SiteOpsly_Scanner::run_full_scan), so no second sync here.
        add_action('siteopsly_daily_scan', [$this, 'maybe_send_heartbeat'], 25);

        // Auto-sync: keep the SiteOpsly app current without anyone pressing "Sync now".
        // 1. Right after something changes (debounced, runs in the background).
        add_action('upgrader_process_complete', [$this, 'request_sync'], 20, 0);
        add_action('_core_updated_successfully', [$this, 'request_sync'], 20, 0);
        add_action('activated_plugin', [$this, 'request_sync'], 20, 0);
        add_action('deactivated_plugin', [$this, 'request_sync'], 20, 0);
        add_action('deleted_plugin', [$this, 'request_sync'], 20, 0);
        add_action('switch_theme', [$this, 'request_sync'], 20, 0);
        add_action('deleted_theme', [$this, 'request_sync'], 20, 0);
        add_action(self::DEFERRED_SYNC_HOOK, [$this, 'run_background_sync']);
        // 2. Hourly: catch changes WordPress doesn't announce (files replaced by FTP or a host panel).
        add_action('siteopsly_hourly_health_check', [$this, 'sync_if_changed'], 15);
        // 3. Every 6 hours as a safety net.
        add_filter('cron_schedules', [$this, 'add_cron_schedule']);
        add_action(self::REGULAR_SYNC_HOOK, [$this, 'run_background_sync']);
        $this->ensure_regular_sync_scheduled(); // init() itself runs on 'init'

        add_action('siteopsly_hourly_health_check', [$this, 'maybe_send_heartbeat'], 20);
        // Plan changes made in the app (upgrade, downgrade, renewal) reach the plugin.
        add_action('siteopsly_hourly_health_check', [$this, 'refresh_plan'], 25, 0);
        add_action('wp_ajax_siteopsly_sync_now', [$this, 'ajax_sync_now']);
        add_action('wp_ajax_siteopsly_connect_site', [$this, 'ajax_connect_site']);
        add_action('wp_ajax_siteopsly_disconnect', [$this, 'ajax_disconnect']);
        add_action(self::STATUS_RETRY_HOOK, [$this, 'retry_status_notice'], 10, 5);
    }
    
    /**
     * Connected = a connection key was accepted and SiteOpsly answered with its API key.
     */
    public function is_connected() {
        $api_key = get_option(self::OPTION_API_KEY, '');
        $connection_key = get_option(self::OPTION_CONNECTION_KEY, '');
        return !empty($api_key) && !empty($connection_key);
    }
    
    /**
     * Get current site ID
     */
    public function get_site_id() {
        $site_id = get_option(self::OPTION_SITE_ID, '');
        if (empty($site_id)) {
            $site_id = wp_generate_uuid4();
            update_option(self::OPTION_SITE_ID, $site_id);
        }
        return $site_id;
    }
    
    /**
     * Get current plan name
     */
    public function get_plan() {
        $connection_key = get_option(self::OPTION_CONNECTION_KEY, '');
        if (empty($connection_key)) {
            return 'FREE';
        }

        $plan = strtoupper(get_option(self::OPTION_PLAN, 'FREE'));
        return $plan !== '' ? $plan : 'FREE';
    }
    
    const PLAN_CHECKED = 'siteopsly_plan_checked_at';

    /**
     * Ask SiteOpsly for the account's current plan and store it. The plan used
     * to be stored only when the site was first connected, so an upgrade
     * never reached the plugin. Runs at most once per $max_age seconds.
     * Returns the plan in force afterwards.
     */
    public function refresh_plan($max_age = 6 * HOUR_IN_SECONDS) {
        $connection_key = get_option(self::OPTION_CONNECTION_KEY, '');
        if (empty($connection_key)) {
            return 'FREE';
        }
        $checked = (int) get_option(self::PLAN_CHECKED, 0);
        if ($checked && (time() - $checked) < (int) $max_age) {
            return $this->get_plan();
        }
        update_option(self::PLAN_CHECKED, time(), false);

        $response = wp_remote_post($this->get_cloud_url() . '/api/connect', [
            'timeout' => 10,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'key' => $connection_key,
                'site_url' => home_url(),
                'site_name' => get_bloginfo('name'),
                'site_id' => $this->get_site_id(),
            ]),
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return $this->get_plan(); // app unreachable or key refused: keep what we have
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['valid']) || empty($body['plan'])) {
            return $this->get_plan();
        }
        $plan = self::clean_plan($body['plan']);
        if ($plan !== $this->get_plan()) {
            update_option(self::OPTION_PLAN, $plan);
        }
        return $plan;
    }

    /** A plan name SiteOpsly sent: one of the four plans, anything else counts as Free. */
    private static function clean_plan($value) {
        $plan = is_string($value) ? strtoupper(sanitize_key($value)) : '';
        return in_array($plan, ['FREE', 'STARTER', 'PRO', 'AGENCY'], true) ? $plan : 'FREE';
    }

    /**
     * Connect this site with the key the owner copied from SiteOpsly (the only way
     * to connect): POST /api/connect checks the key and answers with
     * the site's id and plan, which are stored here.
     */
    public function validate_and_connect($connection_key) {
        if (empty($connection_key)) {
            return ['success' => false, 'message' => 'No connection key provided'];
        }
        
        $cloud_url = $this->get_cloud_url();
        $site_id = $this->get_site_id();
        
        $response = wp_remote_post($cloud_url . '/api/connect', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'key' => $connection_key,
                'site_url' => home_url(),
                'site_name' => get_bloginfo('name'),
                'site_id' => $site_id,
            ])
        ]);
        
        if (is_wp_error($response)) {
            return ['success' => false, 'message' => 'Cannot reach SiteOpsly: ' . $response->get_error_message()];
        }
        
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        // SiteOpsly says why in "error" (older servers used "message").
        $why = '';
        foreach (['error', 'message'] as $field) {
            if ($why === '' && isset($body[$field]) && is_scalar($body[$field])) {
                $why = sanitize_text_field((string) $body[$field]);
            }
        }
        if ($code >= 400) {
            return ['success' => false, 'message' => $why !== '' ? $why : 'The key was not accepted (HTTP ' . $code . ')'];
        }

        if (empty($body['valid'])) {
            return ['success' => false, 'message' => $why !== '' ? $why : 'Invalid or expired key'];
        }
        
        // Store everything
        update_option(self::OPTION_CONNECTION_KEY, sanitize_text_field($connection_key));
        
        if (!empty($body['siteId']) && is_scalar($body['siteId'])) {
            update_option(self::OPTION_SITE_ID, sanitize_text_field((string) $body['siteId']));
        }
        
        $plan = self::clean_plan(isset($body['plan']) ? $body['plan'] : '');
        update_option(self::OPTION_PLAN, $plan);
        
        // Store the real API key if provided; fall back to 'connected' marker only if absent.
        $real_api_key = !empty($body['api_key']) && is_string($body['api_key']) ? sanitize_text_field($body['api_key']) : 'connected';
        update_option(self::OPTION_API_KEY, $real_api_key);
        
        update_option(self::PLAN_CHECKED, time(), false);

        // Set up the connector (signed read-only requests from the dashboard) once the first sync has created the site in the app.
        delete_transient('siteopsly_enroll_wait');
        if (!wp_next_scheduled(SiteOpsly_Connector::ENROLL_HOOK)) {
            wp_schedule_single_event(time() + 60, SiteOpsly_Connector::ENROLL_HOOK);
        }
        
        return [
            'success' => true,
            'plan' => $plan,
            'message' => 'Connected to SiteOpsly. Plan: ' . ucfirst(strtolower($plan))
        ];
    }
    
    /**
     * Tell the SiteOpsly app that the plugin was disconnected, deactivated or deleted,
     * so the dashboard shows it and the owner is told. Static so uninstall can use it.
     *
     * @return bool True when there is nothing left to tell: the app confirmed,
     *              or it no longer knows this key or site (401/404).
     */
    public static function send_status_notice($cloud_url, $site_id, $connection_key, $reason, $timeout = 8) {
        if (empty($connection_key) || empty($site_id) || empty($cloud_url)) {
            return true;
        }
        $response = wp_remote_post(rtrim($cloud_url, '/') . '/api/sites/' . rawurlencode($site_id) . '/disconnect', [
            'timeout' => $timeout,
            'headers' => [
                'X-SiteOpsly-Key' => $connection_key,
                'Content-Type'  => 'application/json',
            ],
            'body' => wp_json_encode(['reason' => $reason]),
        ]);
        if (is_wp_error($response)) {
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return ($code >= 200 && $code < 300) || $code === 401 || $code === 404;
    }

    /**
     * WP-Cron: try a failed "disconnected" notice again (3 more tries: 30, 60, 90 minutes apart).
     */
    public function retry_status_notice($cloud_url, $site_id, $connection_key, $reason, $attempt = 1) {
        // Reconnected since: the app already knows, and a late notice would be wrong.
        if ($this->is_connected()) {
            return;
        }
        if (self::send_status_notice($cloud_url, $site_id, $connection_key, $reason)) {
            return;
        }
        $attempt = (int) $attempt;
        if ($attempt < 4) {
            wp_schedule_single_event(time() + $attempt * 30 * MINUTE_IN_SECONDS, self::STATUS_RETRY_HOOK, [$cloud_url, $site_id, $connection_key, $reason, $attempt + 1]);
        }
    }

    /**
     * Disconnect: tell the app, then clear the key and connection data.
     * The site ID is kept (it's only an identifier).
     */
    public function disconnect() {
        if ($this->is_connected()) {
            $args = [$this->get_cloud_url(), $this->get_site_id(), get_option(self::OPTION_CONNECTION_KEY, ''), 'disconnected', 1];
            if (!self::send_status_notice($args[0], $args[1], $args[2], $args[3])) {
                // The app didn't get it (network, app down): try again from WP-Cron.
                wp_schedule_single_event(time() + 10 * MINUTE_IN_SECONDS, self::STATUS_RETRY_HOOK, $args);
            }
        }
        
        // Clear SaaS data (keep site_id — it's just an identifier)
        delete_option(SiteOpsly_Connector::OPTION);
        delete_option(self::OPTION_API_KEY);
        delete_option(self::OPTION_CONNECTION_KEY);
        delete_option(self::OPTION_PLAN);
        delete_option(self::PLAN_CHECKED);
        delete_transient('siteopsly_enriched_plugins');
    }
    
    /**
     * Send this site's data to SiteOpsly (what the readme's External Services
     * section lists) and keep the risk scores and vulnerability counts it answers with.
     */
    public function sync_to_cloud() {
        if (!$this->is_connected()) {
            set_transient('siteopsly_sync_last_error', 'Not connected to cloud', HOUR_IN_SECONDS);
            return false;
        }
        
        $api_key = get_option(self::OPTION_API_KEY, '');
        $site_id = $this->get_site_id();
        $cloud_url = $this->get_cloud_url();
        $connection_key = get_option(self::OPTION_CONNECTION_KEY, '');
        
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $all_plugins = get_plugins();
        $active_plugins = get_option('active_plugins', []);
        $plugin_updates = get_site_transient('update_plugins');
        
        $plugins_thin = [];
        foreach ($all_plugins as $path => $data) {
            $slug = dirname($path);
            if ($slug === '.') $slug = basename($path, '.php');
            
            $plugins_thin[] = [
                'slug' => $slug,
                'name' => isset($data['Name']) ? $data['Name'] : '',
                'version' => isset($data['Version']) ? $data['Version'] : '',
                'active' => in_array($path, $active_plugins, true),
                'update_available' => isset($plugin_updates->response[$path]),
                'new_version' => isset($plugin_updates->response[$path]->new_version) ? (string) $plugin_updates->response[$path]->new_version : null,
            ];
        }
        
        // Collect theme data
        $installed_themes = wp_get_themes();
        $active_theme = wp_get_theme();
        $theme_updates = get_site_transient('update_themes');
        
        $themes_thin = [];
        foreach ($installed_themes as $slug => $theme) {
            $is_active = ($theme->get_stylesheet() === $active_theme->get_stylesheet());
            $parent = $theme->parent();
            
            $themes_thin[] = [
                'slug' => $theme->get_stylesheet(),
                'name' => $theme->get('Name'),
                'version' => $theme->get('Version'),
                'active' => $is_active,
                'parent_theme' => $parent ? $parent->get_stylesheet() : null,
                'update_available' => isset($theme_updates->response[$theme->get_stylesheet()]),
                'new_version' => isset($theme_updates->response[$theme->get_stylesheet()]['new_version']) ? (string) $theme_updates->response[$theme->get_stylesheet()]['new_version'] : null,
            ];
        }
        
        // Collect login security stats
        $login_stats = null;
        if (file_exists(SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-login-security.php')) {
            require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-login-security.php';
            $login_security = new SiteOpsly_Login_Security();
            $login_stats_raw = $login_security->get_stats();
            $recent_alerts = $login_security->get_alerts(20);
            // Failed logins only: successful logins stay on this site (the paid activity log is the only
            // place they are sent, as the readme says).
            $login_log = $login_security->get_log(100, 'failed');
            
            $login_stats = [
                'total_failed_24h' => isset($login_stats_raw['total_failed_24h']) ? $login_stats_raw['total_failed_24h'] : 0,
                'unique_ips_24h' => isset($login_stats_raw['unique_ips_24h']) ? $login_stats_raw['unique_ips_24h'] : 0,
                'active_blocks' => isset($login_stats_raw['active_blocks']) ? $login_stats_raw['active_blocks'] : 0,
                'recent_failures_hour' => isset($login_stats_raw['recent_failures_hour']) ? $login_stats_raw['recent_failures_hour'] : 0,
                'blocked_ips' => $login_security->get_blocked_ips(),
                'recent_attempts' => array_map(function($entry) {
                    return [
                        'ip' => isset($entry['ip']) ? $entry['ip'] : 'unknown',
                        'username' => isset($entry['username']) ? $entry['username'] : '',
                        'status' => 'failed',
                        'user_agent' => isset($entry['user_agent']) ? $entry['user_agent'] : '',
                        'timestamp' => isset($entry['timestamp']) ? $entry['timestamp'] : time(),
                    ];
                }, $login_log),
                'recent_alerts' => array_map(function($alert) {
                    return [
                        'timestamp' => isset($alert['timestamp']) ? $alert['timestamp'] : time(),
                        'type' => isset($alert['type']) ? $alert['type'] : 'unknown',
                        'message' => isset($alert['message']) ? $alert['message'] : '',
                        'severity' => isset($alert['severity']) ? $alert['severity'] : 'medium',
                        'ip' => isset($alert['ip']) ? $alert['ip'] : 'unknown',
                    ];
                }, $recent_alerts),
            ];
        }

        // Collect file integrity stats
        $file_stats = null;
        if (file_exists(SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php')) {
            require_once SITEOPSLY_PLUGIN_DIR . 'includes/class-siteopsly-integrity.php';
            $integrity_monitor = new SiteOpsly_File_Integrity();
            $integrity_stats = $integrity_monitor->get_stats();
            $integrity_alerts = $integrity_monitor->get_alerts(10);
            
            $file_stats = [
                'baseline_files' => isset($integrity_stats['baseline_files']) ? $integrity_stats['baseline_files'] : 0,
                'current_files' => isset($integrity_stats['current_files']) ? $integrity_stats['current_files'] : 0,
                'baseline_age' => isset($integrity_stats['baseline_age']) ? $integrity_stats['baseline_age'] : null,
                'alerts_count' => isset($integrity_stats['alerts_count']) ? $integrity_stats['alerts_count'] : 0,
                'recent_alerts' => array_map(function($alert) {
                    return [
                        'timestamp' => isset($alert['timestamp']) ? $alert['timestamp'] : time(),
                        'changes' => isset($alert['changes']) ? $alert['changes'] : [],
                    ];
                }, $integrity_alerts),
            ];
        }

        $payload = [
            'site_id' => $site_id,
            'site_url' => home_url(),
            'site_name' => get_bloginfo('name'),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => phpversion(),
            'timestamp' => time(),
            'plugins' => $plugins_thin,
            'themes' => $themes_thin,
            'health' => [
                'ssl' => is_ssl(),
                'wp_version' => get_bloginfo('version'),
                'php_version' => phpversion(),
                'active_plugins' => count($active_plugins),
                'total_plugins' => count($all_plugins),
                'active_theme' => $active_theme->get('Name'),
                'total_themes' => count($installed_themes),
            ],
            'loginStats' => $login_stats,
            'fileStats' => $file_stats,
            'siteSize' => self::site_size_report(),
            'hardening' => class_exists('SiteOpsly_Hardening') ? SiteOpsly_Hardening::settings() : null,
        ];
        
        try {
            $response = wp_remote_post($cloud_url . '/api/sites/sync/' . $site_id, [
                'timeout' => 30,
                'headers' => [
                    'X-SiteOpsly-Key' => $connection_key,
                    'Content-Type' => 'application/json'
                ],
                'body' => json_encode($payload)
            ]);
        } catch (\Exception $e) {
            set_transient('siteopsly_sync_last_error', 'Exception: ' . $e->getMessage(), HOUR_IN_SECONDS);
            siteopsly_log('Cloud sync exception: ' . $e->getMessage());
            return false;
        }
        
        if (is_wp_error($response)) {
            $err_msg = $response->get_error_message();
            set_transient('siteopsly_sync_last_error', 'Connection error: ' . $err_msg, HOUR_IN_SECONDS);
            siteopsly_log('Cloud sync failed: ' . $err_msg);
            return false;
        }
        
        $code = wp_remote_retrieve_response_code($response);
        $body_raw = wp_remote_retrieve_body($response);
        
        if ($code >= 400) {
            $body = json_decode($body_raw, true);
            $err_detail = isset($body['error']) ? sanitize_text_field((string) $body['error']) : (isset($body['message']) ? sanitize_text_field((string) $body['message']) : 'HTTP ' . $code);
            set_transient('siteopsly_sync_last_error', 'Server error: ' . $err_detail, HOUR_IN_SECONDS);
            siteopsly_log('Cloud sync error: HTTP ' . $code . ' - ' . $err_detail);
            if (in_array($code, [401, 403])) {
                // Key revoked or deleted in SiteOpsly: disconnect
                $this->disconnect();
            }
            return false;
        }
        
        $body = json_decode(wp_remote_retrieve_body($response), true);
        
        // Update site_id if SaaS returned the real one (fixes plugin-generated UUID mismatch)
        if (!empty($body['siteId']) && is_scalar($body['siteId']) && (string) $body['siteId'] !== $site_id) {
            $new_id = sanitize_text_field((string) $body['siteId']);
            update_option(self::OPTION_SITE_ID, $new_id);
            siteopsly_log('Updated site_id from ' . $site_id . ' to ' . $new_id);
        }
        
        // Risk scores from SiteOpsly, shown on the Plugins page
        if (isset($body['plugins']) && is_array($body['plugins'])) {
            set_transient('siteopsly_enriched_plugins', self::clean_plugin_rows($body['plugins'], function ($row) {
                $level = isset($row['riskLevel']) && is_string($row['riskLevel']) ? strtolower($row['riskLevel']) : '';
                if (!in_array($level, ['low', 'medium', 'high', 'critical'], true)) {
                    return null;
                }
                $score = isset($row['riskScore']) && is_numeric($row['riskScore']) ? (int) $row['riskScore'] : 0;
                return ['riskScore' => max(0, min(100, $score)), 'riskLevel' => $level];
            }), 12 * HOUR_IN_SECONDS);
        }

        // Vulnerability counts per plugin (details are on the SiteOpsly dashboard).
        // An empty list means "no known issues" and must be saved too,
        // otherwise every page view would ask for another sync.
        if (isset($body['vulnSummary']) && is_array($body['vulnSummary'])) {
            set_transient('siteopsly_vuln_summary', self::clean_plugin_rows($body['vulnSummary'], function ($row) {
                return [
                    'vulnCount' => isset($row['vulnCount']) ? absint($row['vulnCount']) : 0,
                    'unpatchedCount' => isset($row['unpatchedCount']) ? absint($row['unpatchedCount']) : 0,
                ];
            }), 12 * HOUR_IN_SECONDS);
        }
        
        if (isset($body['healthScore']) && is_numeric($body['healthScore'])) {
            update_option('siteopsly_health_score', max(0, min(100, (int) $body['healthScore'])));
        }
        
        update_option('siteopsly_last_cloud_sync', time());
        update_option(self::OPTION_SYNCED_FINGERPRINT, $this->get_site_fingerprint(), false);

        return true;
    }

    // --- Auto-sync ---------------------------------------------------------

    /**
     * Ask for a sync in the background. Several changes within SYNC_DELAY
     * (a bulk update, say) result in one sync.
     */
    public function request_sync() {
        if (!$this->is_connected()) {
            return;
        }
        if (!wp_next_scheduled(self::DEFERRED_SYNC_HOOK)) {
            wp_schedule_single_event(time() + self::SYNC_DELAY, self::DEFERRED_SYNC_HOOK);
        }
    }

    /**
     * Runs from WP-Cron. One sync at a time.
     */
    public function run_background_sync() {
        if (!$this->is_connected()) {
            return;
        }
        if (get_transient(self::SYNC_LOCK)) {
            // Another sync is running; try again shortly.
            $this->request_sync();
            return;
        }
        set_transient(self::SYNC_LOCK, time(), 10 * MINUTE_IN_SECONDS);
        try {
            $this->sync_to_cloud();
        } finally {
            delete_transient(self::SYNC_LOCK);
        }
    }

    /**
     * A short fingerprint of what's installed: WordPress version, plugins and
     * themes with versions and active state. Cheap — no file hashing.
     */
    public function get_site_fingerprint() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active = (array) get_option('active_plugins', []);
        // Updates WordPress has found count as a change too, so a new release
        // reaches SiteOpsly within the hour (and a pulled one disappears).
        $plugin_updates = get_site_transient('update_plugins');
        $theme_updates = get_site_transient('update_themes');
        $plugins = [];
        foreach (get_plugins() as $path => $data) {
            $plugins[$path] = (isset($data['Version']) ? $data['Version'] : '') . (in_array($path, $active, true) ? ':on' : ':off')
                . (isset($plugin_updates->response[$path]->new_version) ? ':up' . $plugin_updates->response[$path]->new_version : '');
        }
        ksort($plugins);
        $themes = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $themes[$slug] = $theme->get('Version')
                . (isset($theme_updates->response[$slug]['new_version']) ? ':up' . $theme_updates->response[$slug]['new_version'] : '');
        }
        ksort($themes);
        return md5(wp_json_encode([
            'wp' => get_bloginfo('version'),
            'theme' => get_stylesheet(),
            'plugins' => $plugins,
            'themes' => $themes,
        ]));
    }

    /** The measured site size for SiteOpsly (bytes by part), or null before the first measurement. */
    public static function site_size_report() {
        $size = get_option('siteopsly_site_size', null);
        if (!is_array($size) || !isset($size['total'])) {
            return null;
        }
        return [
            'total' => (int) $size['total'],
            'uploads' => (int) $size['uploads'],
            'plugins' => (int) $size['plugins'],
            'themes' => (int) $size['themes'],
            'other' => (int) $size['other'],
            'database' => $size['database'] === null ? null : (int) $size['database'],
            'partial' => !empty($size['partial']),
            'measuredAt' => (int) $size['measured_at'],
        ];
    }

    /**
     * Hourly: sync when something changed since the last sync, even if
     * WordPress didn't announce it (FTP upload, host control panel, restore).
     */
    public function sync_if_changed() {
        if (!$this->is_connected()) {
            return;
        }
        if ($this->get_site_fingerprint() !== get_option(self::OPTION_SYNCED_FINGERPRINT, '')) {
            $this->request_sync();
        }
    }

    public function add_cron_schedule($schedules) {
        if (!isset($schedules['siteopsly_six_hours'])) {
            $schedules['siteopsly_six_hours'] = [
                'interval' => 6 * HOUR_IN_SECONDS,
                'display' => 'Every 6 hours (SiteOpsly)',
            ];
        }
        return $schedules;
    }

    /**
     * Existing installs never re-run the activator, so make sure the
     * 6-hour sync is scheduled on any request.
     */
    public function ensure_regular_sync_scheduled() {
        if (!wp_next_scheduled(self::REGULAR_SYNC_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'siteopsly_six_hours', self::REGULAR_SYNC_HOOK);
        }
    }

    /**
     * Send a lightweight heartbeat to the cloud.
     * Throttled so repeated cron runs don't spam the API.
     */
    /**
     * Send PHP fatal errors and activity log events to SiteOpsly
     * (POST /api/sites/events/{site}). True when SiteOpsly stored them.
     */
    public function send_events(array $payload, $timeout = 15) {
        if (!$this->is_connected()) {
            return false;
        }
        $response = wp_remote_post(rtrim($this->get_cloud_url(), '/') . '/api/sites/events/' . rawurlencode($this->get_site_id()), [
            'timeout' => $timeout,
            'headers' => [
                'X-SiteOpsly-Key' => get_option(self::OPTION_CONNECTION_KEY, ''),
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode($payload),
        ]);
        if (is_wp_error($response)) {
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return $code >= 200 && $code < 300;
    }

    public function maybe_send_heartbeat() {
        if (!$this->is_connected()) {
            return false;
        }

        $last_sent = (int) get_transient('siteopsly_last_heartbeat_sent');
        if ($last_sent && (time() - $last_sent) < 6 * HOUR_IN_SECONDS) {
            return false;
        }

        return $this->send_heartbeat();
    }

    /**
     * Send a heartbeat payload with minimal availability metadata.
     */
    public function send_heartbeat() {
        if (!$this->is_connected()) {
            return false;
        }

        $site_id = $this->get_site_id();
        $cloud_url = $this->get_cloud_url();
        $active_theme = wp_get_theme();

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins = get_plugins();
        $active_plugins = get_option('active_plugins', []);

        $payload = [
            'site_id' => $site_id,
            'site_url' => home_url(),
            'site_name' => get_bloginfo('name'),
            'timestamp' => time(),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => phpversion(),
            'ssl' => is_ssl(),
            'health_score' => (int) get_option('siteopsly_health_score', 0),
            'last_scan_at' => get_option('siteopsly_last_scan', null),
            'last_integrity_check' => get_option('siteopsly_last_integrity_check', null),
            'heartbeat_interval_hours' => 6,
            'siteSize' => self::site_size_report(),
            'plugin_counts' => [
                'active' => count($active_plugins),
                'total' => count($all_plugins),
            ],
            'active_theme' => [
                'name' => $active_theme->get('Name'),
                'stylesheet' => $active_theme->get_stylesheet(),
            ],
        ];

        $response = wp_remote_post($cloud_url . '/api/sites/heartbeat/' . $site_id, [
            'timeout' => 15,
            'headers' => [
                'X-SiteOpsly-Key' => get_option(self::OPTION_CONNECTION_KEY, ''),
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            siteopsly_log('Heartbeat failed: ' . $response->get_error_message());
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            siteopsly_log('Heartbeat error: HTTP ' . $code);
            if (in_array($code, [401, 403])) {
                $this->disconnect();
            }
            return false;
        }

        update_option('siteopsly_last_heartbeat_at', time());
        set_transient('siteopsly_last_heartbeat_sent', time(), 6 * HOUR_IN_SECONDS);

        return true;
    }
    
    /**
     * Rows SiteOpsly sends back per plugin: keep a clean slug plus the fields $clean returns
     * (null drops the row).
     */
    private static function clean_plugin_rows(array $rows, callable $clean) {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['slug']) || !is_string($row['slug'])) {
                continue;
            }
            $fields = $clean($row);
            if ($fields !== null) {
                $out[] = ['slug' => sanitize_text_field($row['slug'])] + $fields;
            }
        }
        return $out;
    }

    /**
     * Get enriched plugin data from SaaS cache
     */
    public function get_enriched_plugins() {
        $cached = get_transient('siteopsly_enriched_plugins');
        if ($cached !== false) return is_array($cached) ? $cached : [];

        // Never sync while a page loads (that blanked the Plugins page).
        // Ask for a background sync and show what we have.
        $this->request_sync();
        return [];
    }
    
    /**
     * Vulnerability counts per plugin (the details are on the SiteOpsly dashboard).
     */
    public function get_vuln_summary() {
        $cached = get_transient('siteopsly_vuln_summary');
        if ($cached !== false) return is_array($cached) ? $cached : [];

        // Never sync while a page loads (that blanked the Plugins page).
        // Ask for a background sync and show what we have.
        $this->request_sync();
        return [];
    }
    
    // --- AJAX handlers ---
    
    public function ajax_connect_site() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        self::require_connect_rights();
        
        $connection_key = (isset($_POST['connection_key']) ? sanitize_text_field(wp_unslash($_POST['connection_key'])) : '');
        $result = $this->validate_and_connect($connection_key);
        
        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }
    
    public function ajax_sync_now() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);
        if (!$this->is_connected()) wp_send_json_error(['message' => 'Not connected. Enter the connection key on SiteOpsly → Connect first.'], 400);

        $result = $this->sync_to_cloud();
        if ($result) {
            wp_send_json_success(['message' => 'Sync completed successfully']);
        } else {
            // Provide actionable error
            $last_error = get_transient('siteopsly_sync_last_error');
            wp_send_json_error([
                'message' => 'Sync failed — ' . ($last_error ?: 'could not reach cloud server'),
            ]);
        }
    }
    
    public function ajax_disconnect() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        self::require_connect_rights();
        
        $this->disconnect();
        wp_send_json_success(['message' => 'Disconnected from cloud']);
    }

    /**
     * Connecting lets SiteOpsly start backups, and a backup holds the whole
     * database and wp-config.php. On multisite that is the whole network, so
     * only a network admin may connect or disconnect (same rule as the Backups page).
     */
    private static function require_connect_rights() {
        if (SiteOpsly_Admin::can_manage_backups()) {
            return;
        }
        $message = is_multisite()
            ? 'On a multisite network, only a network admin can connect or disconnect SiteOpsly.'
            : 'Unauthorized';
        wp_send_json_error(['message' => $message], 403);
    }
}
