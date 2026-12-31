<?php
/**
 * SiteOpsly connector: lets the SiteOpsly app read data from this site through a
 * short, fixed list of signed requests (check the connection, list plugins and
 * themes with their versions, send a fresh sync). It cannot change the site: no
 * updates, installs, restores, logins or settings. Every request from the app is
 * signed; every answer is signed by this site.
 *
 * No connection key travels from the app to the site. The site makes its own
 * Ed25519 key pair; the secret key never leaves this database.
 */

if (!defined('ABSPATH')) {
    exit;
}

class SiteOpsly_Connector {
    const PROTOCOL = 'SO1';
    const OPTION = 'siteopsly_connector';
    const ROUTE = '/siteopsly/v1/command';
    const ENROLL_HOOK = 'siteopsly_connector_enroll';
    const MAX_SKEW = 300;     // seconds
    const NONCE_TTL = 600;    // seconds
    const COMMANDS = ['ping', 'inventory.get', 'sync.now', 'agent.unpair'];

    private static $instance = null;
    private $nonce = null;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function init() {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action(self::ENROLL_HOOK, [$this, 'maybe_enroll']);
        add_action('siteopsly_hourly_health_check', [$this, 'maybe_enroll'], 30);
        add_action('admin_init', [$this, 'schedule_enroll']);
    }

    // --- State -----------------------------------------------------------------

    public function get_state() {
        $state = get_option(self::OPTION, []);
        return is_array($state) ? $state : [];
    }

    private function save_state($state) {
        update_option(self::OPTION, $state, false);
    }

    /** Ready for commands: the app has sent at least one valid signed command. */
    public function is_paired() {
        $state = $this->get_state();
        return !empty($state['app_pk']) && !empty($state['confirmed_at']);
    }

    /** Ed25519 signing: PHP's sodium extension, or the sodium_compat copy WordPress core loads without it. */
    public static function crypto_available() {
        return function_exists('sodium_crypto_sign_detached') && function_exists('sodium_crypto_sign_verify_detached');
    }

    private function ensure_keys($state) {
        if (!empty($state['sk']) && !empty($state['pk'])) {
            return $state;
        }
        $pair = sodium_crypto_sign_keypair();
        $state['sk'] = base64_encode(sodium_crypto_sign_secretkey($pair));
        $state['pk'] = base64_encode(sodium_crypto_sign_publickey($pair));
        unset($state['app_pk'], $state['confirmed_at']);
        $this->save_state($state);
        return $state;
    }

    private function sign($state, $message) {
        return base64_encode(sodium_crypto_sign_detached($message, base64_decode($state['sk'])));
    }

    // --- Enrollment (offer our public key to the app) ----------------------------

    /** After an upgrade or a new connection: try soon, from WP-Cron. */
    public function schedule_enroll() {
        if ($this->is_paired() || !SiteOpsly_Cloud_Sync::get_instance()->is_connected()) {
            return;
        }
        if (!wp_next_scheduled(self::ENROLL_HOOK) && !get_transient('siteopsly_enroll_wait')) {
            wp_schedule_single_event(time() + 10, self::ENROLL_HOOK);
        }
    }

    public function maybe_enroll($force = false) {
        $cloud = SiteOpsly_Cloud_Sync::get_instance();
        if (!$cloud->is_connected() || !self::crypto_available()) {
            return false;
        }
        if ($this->is_paired() && !$force) {
            return true;
        }
        if (!$force && get_transient('siteopsly_enroll_wait')) {
            return false;
        }
        set_transient('siteopsly_enroll_wait', 1, 10 * MINUTE_IN_SECONDS);

        $state = $this->ensure_keys($this->get_state());
        $site_url = home_url();
        $rest_url = rest_url(ltrim(self::ROUTE, '/'));
        $ts = time();
        $message = implode("\n", [self::PROTOCOL . '-ENROLL', $site_url, $rest_url, $state['pk'], (string) $ts]);

        $response = wp_remote_post($cloud->get_cloud_url() . '/api/agent/enroll', [
            'timeout' => 20,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-SiteOpsly-Key' => get_option('siteopsly_connection_key', ''),
                'X-SO-Signature' => $this->sign($state, $message),
            ],
            'body' => wp_json_encode([
                'site_url' => $site_url,
                'rest_url' => $rest_url,
                'site_pubkey' => $state['pk'],
                'ts' => $ts,
                'agent_version' => SITEOPSLY_VERSION,
                'wp' => get_bloginfo('version'),
                'php' => PHP_VERSION,
            ]),
        ]);

        if (is_wp_error($response)) {
            $state['last_error'] = $response->get_error_message();
            $this->save_state($state);
            return false;
        }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code !== 200 || empty($body['app_pubkey'])) {
            $state['last_error'] = isset($body['error']) ? sanitize_text_field((string) $body['error']) : 'HTTP ' . $code;
            $this->save_state($state);
            return false;
        }
        $app_pk = base64_decode((string) $body['app_pubkey'], true);
        if ($app_pk === false || strlen($app_pk) !== 32) {
            $state['last_error'] = 'Bad app key';
            $this->save_state($state);
            return false;
        }
        $app_pk_b64 = base64_encode($app_pk); // the validated 32-byte key, re-encoded
        if (!empty($state['app_pk']) && $state['app_pk'] !== $app_pk_b64) {
            unset($state['confirmed_at']);
        }
        $state['app_pk'] = $app_pk_b64;
        $state['site_id'] = isset($body['site_id']) && is_scalar($body['site_id']) ? sanitize_text_field((string) $body['site_id']) : '';
        $state['enrolled_at'] = time();
        unset($state['last_error']);
        $this->save_state($state);
        return true;
    }

    // --- Incoming commands -----------------------------------------------------------

    public function register_routes() {
        register_rest_route('siteopsly/v1', '/command', [
            'methods' => 'POST',
            'callback' => [$this, 'handle'],
            'permission_callback' => [$this, 'verify_request'],
        ]);
    }

    private static function header($request, $name) {
        $value = $request->get_header($name);
        return is_string($value) ? trim($value) : '';
    }

    public function verify_request($request) {
        $deny = function ($why) {
            return new WP_Error('siteopsly_unauthorized', $why, ['status' => 401]);
        };
        if (!self::crypto_available()) {
            return $deny('This server has no Ed25519 support (sodium).');
        }
        $state = $this->get_state();
        if (empty($state['app_pk']) || empty($state['site_id']) || empty($state['sk'])) {
            return $deny('Not paired with SiteOpsly.');
        }
        $site = self::header($request, 'x_so_site');
        $ts = self::header($request, 'x_so_timestamp');
        $nonce = self::header($request, 'x_so_nonce');
        $signature = base64_decode(self::header($request, 'x_so_signature'), true);

        if (!hash_equals((string) $state['site_id'], $site)) {
            return $deny('Wrong site.');
        }
        if (!ctype_digit($ts) || abs(time() - (int) $ts) > self::MAX_SKEW) {
            return $deny('Request too old or clock off by more than 5 minutes.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || $signature === false || strlen($signature) !== 64) {
            return $deny('Bad signature.');
        }
        $message = implode("\n", [self::PROTOCOL, 'POST', self::ROUTE, $site, $ts, $nonce, hash('sha256', $request->get_body())]);
        if (!sodium_crypto_sign_verify_detached($signature, $message, base64_decode($state['app_pk']))) {
            return $deny('Bad signature.');
        }
        // Only now (signature good) write anything: one use per nonce.
        $seen = 'siteopsly_n_' . substr(hash('sha256', $nonce), 0, 40);
        if (get_transient($seen)) {
            return $deny('Request already used.');
        }
        set_transient($seen, 1, self::NONCE_TTL);
        $this->nonce = $nonce;
        return true;
    }

    public function handle($request) {
        $state = $this->get_state();
        if (empty($state['confirmed_at'])) {
            $state['confirmed_at'] = time();
            $this->save_state($state);
        }
        $command = json_decode($request->get_body(), true);
        $id = isset($command['id']) ? (string) $command['id'] : '';
        $type = isset($command['type']) ? (string) $command['type'] : '';
        $args = isset($command['args']) && is_array($command['args']) ? $command['args'] : [];

        $ok = true;
        $result = null;
        $error = null;
        try {
            if (!in_array($type, self::COMMANDS, true)) {
                throw new SiteOpsly_Command_Error('unknown_command', 'Unknown command.');
            }
            switch ($type) {
                case 'ping':
                    $result = ['pong' => true, 'site_url' => home_url(), 'wp' => get_bloginfo('version'), 'php' => PHP_VERSION];
                    break;
                case 'inventory.get':
                    $result = $this->inventory(!empty($args['refresh']));
                    break;
                case 'sync.now':
                    $result = $this->sync_now();
                    break;
                case 'agent.unpair':
                    $result = ['unpaired' => true];
                    break;
            }
        } catch (SiteOpsly_Command_Error $e) {
            $ok = false;
            $error = ['code' => $e->error_code, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            $ok = false;
            $error = ['code' => 'php_error', 'message' => $e->getMessage()];
        }

        $payload = wp_json_encode([
            'id' => $id,
            'ok' => $ok,
            'result' => $result,
            'error' => $error,
            'agent_version' => SITEOPSLY_VERSION,
            'time' => time(),
        ]);
        $signature = $this->sign($state, implode("\n", [self::PROTOCOL . '-RESP', $this->nonce, hash('sha256', $payload)]));

        if ($ok && $type === 'agent.unpair') {
            delete_option(self::OPTION);
        }
        return new WP_REST_Response(['payload' => $payload, 'sig' => $signature], 200);
    }

    // --- Commands -------------------------------------------------------------------------

    private static function plugin_slug($path) {
        $slug = dirname($path);
        return $slug === '.' ? basename($path, '.php') : $slug;
    }

    /**
     * "Refresh from site": have WordPress run its own update check now instead of
     * using the answer it keeps for up to 12 hours. Only when the admin turned on
     * WordPress.org checks; otherwise the dashboard gets what WordPress already has
     * (WordPress checks by itself twice a day).
     */
    private static function refresh_update_info($drop_cache) {
        if (!SiteOpsly_Scanner::wporg_checks_on()) {
            return;
        }
        if ($drop_cache) {
            delete_site_transient('update_plugins');
            delete_site_transient('update_themes');
        }
        if (!function_exists('wp_update_plugins')) {
            return; // loaded by WordPress on every request; never expected to be missing
        }
        wp_update_plugins();
        wp_update_themes();
    }

    private function inventory($refresh) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php'; // get_plugins() and is_plugin_active(), used below
        }
        if ($refresh) {
            self::refresh_update_info(false);
        }
        $plugin_updates = get_site_transient('update_plugins');
        $theme_updates = get_site_transient('update_themes');
        $plugins = [];
        foreach (get_plugins() as $path => $data) {
            $plugins[] = [
                'slug' => self::plugin_slug($path),
                'name' => $data['Name'],
                'version' => $data['Version'],
                'active' => is_plugin_active($path),
                'new_version' => isset($plugin_updates->response[$path]->new_version) ? $plugin_updates->response[$path]->new_version : null,
            ];
        }
        $themes = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $themes[] = [
                'slug' => $slug,
                'name' => $theme->get('Name'),
                'version' => $theme->get('Version'),
                'active' => get_stylesheet() === $slug,
                'new_version' => isset($theme_updates->response[$slug]['new_version']) ? $theme_updates->response[$slug]['new_version'] : null,
            ];
        }
        return ['wp' => get_bloginfo('version'), 'plugins' => $plugins, 'themes' => $themes];
    }

    private function sync_now() {
        $cloud = SiteOpsly_Cloud_Sync::get_instance();
        if (get_transient(SiteOpsly_Cloud_Sync::SYNC_LOCK)) {
            throw new SiteOpsly_Command_Error('busy', 'A sync is already running.');
        }
        set_transient(SiteOpsly_Cloud_Sync::SYNC_LOCK, time(), 10 * MINUTE_IN_SECONDS);
        try {
            self::refresh_update_info(true);
            $synced = $cloud->sync_to_cloud();
        } finally {
            delete_transient(SiteOpsly_Cloud_Sync::SYNC_LOCK);
        }
        if (!$synced) {
            $why = get_transient('siteopsly_sync_last_error');
            throw new SiteOpsly_Command_Error('sync_failed', $why ? (string) $why : 'Sync failed.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned to the SiteOpsly app as JSON text, never printed as HTML
        }
        return ['synced' => true];
    }
}

class SiteOpsly_Command_Error extends Exception {
    public $error_code;

    public function __construct($code, $message) {
        parent::__construct($message);
        $this->error_code = $code;
    }
}
