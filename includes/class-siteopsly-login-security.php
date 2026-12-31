<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Login Anomaly Detector - Monitors for brute force and suspicious login activity
 * 
 * Tracks failed login attempts and flags suspicious patterns.
 * Supports WordPress native login, WooCommerce, and custom login forms.
 */

class SiteOpsly_Login_Security {
    
    const TRANSIENT_PREFIX = 'siteopsly_ls_';
    
    // Thresholds
    const FAILED_ATTEMPTS_THRESHOLD = 5;       // Lock out after 5 failed attempts
    const HOURLY_THRESHOLD = 20;              // Flag after 20 failed attempts/hour
    const BLOCK_THRESHOLD = 10;                // Block IP after 10 failed attempts
    const LOCKOUT_DURATION = 900;             // 15 minutes lockout
    
    // Stored data keys
    const OPTION_FAILED_LOGINS = 'siteopsly_failed_logins';
    const OPTION_BLOCKED_IPS = 'siteopsly_blocked_ips';
    const OPTION_LOGIN_LOG = 'siteopsly_login_log';
    
    /**
     * Initialize hooks
     * 
     * Always on, with or without a SiteOpsly account.
     */
    public function init() {
        // WordPress native login
        add_action('wp_login_failed', [$this, 'track_failed_login']);
        add_action('wp_login', [$this, 'track_successful_login'], 10, 2);
        
        // XMLRPC login
        add_action('xmlrpc_login_error', [$this, 'track_xmlrpc_failed']);
        
        // WooCommerce and other login forms also fire wp_login_failed (hooked above).
        
        // Admin AJAX login
        add_filter('authenticate', [$this, 'check_authenticate'], 30, 3);
        
        // Schedule cleanup
        if (!wp_next_scheduled('siteopsly_cleanup_login_data')) {
            wp_schedule_event(time(), 'hourly', 'siteopsly_cleanup_login_data');
        }
        add_action('siteopsly_cleanup_login_data', [$this, 'cleanup_old_data']);
    }
    
    /**
     * Track failed login attempt
     */
    public function track_failed_login($username) {
        $ip = $this->get_client_ip();
        $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
        
        $failed_logins = get_option(self::OPTION_FAILED_LOGINS, []);
        
        // Initialize IP record if not exists
        if (!isset($failed_logins[$ip])) {
            $failed_logins[$ip] = [
                'count' => 0,
                'first_attempt' => time(),
                'last_attempt' => time(),
                'usernames' => [],
                'user_agents' => [],
                'blocked' => false
            ];
        }
        
        // Increment
        $failed_logins[$ip]['count']++;
        $failed_logins[$ip]['last_attempt'] = time();
        
        // Track usernames tried (limit to 10)
        if (!in_array($username, $failed_logins[$ip]['usernames'])) {
            $failed_logins[$ip]['usernames'] = array_slice(
                array_merge([$username], $failed_logins[$ip]['usernames']),
                0, 10
            );
        }
        
        // Track user agents (limit to 5)
        if (!in_array($user_agent, $failed_logins[$ip]['user_agents'])) {
            $failed_logins[$ip]['user_agents'] = array_slice(
                array_merge([$user_agent], $failed_logins[$ip]['user_agents']),
                0, 5
            );
        }
        
        // Check if should block
        if ($failed_logins[$ip]['count'] >= self::BLOCK_THRESHOLD) {
            $failed_logins[$ip]['blocked'] = true;
            $this->block_ip($ip, 'Exceeded failed login threshold');
        }
        
        // Log the attempt
        $this->log_attempt($ip, $username, 'failed', $user_agent);
        
        // Check for anomaly patterns
        $anomaly = $this->detect_anomaly($failed_logins[$ip]);
        if ($anomaly) {
            $this->create_alert($anomaly);
        }
        
        update_option(self::OPTION_FAILED_LOGINS, $failed_logins, false);
        
        return $failed_logins[$ip];
    }
    
    /**
     * A successful login clears that address's failed attempts. The login itself
     * is not recorded (only failed attempts are kept).
     */
    public function track_successful_login($user_login, $user) {
        $ip = $this->get_client_ip();
        $failed_logins = get_option(self::OPTION_FAILED_LOGINS, []);
        if (isset($failed_logins[$ip])) {
            $failed_logins[$ip]['count'] = 0;
            $failed_logins[$ip]['usernames'] = [];
            update_option(self::OPTION_FAILED_LOGINS, $failed_logins, false);
        }
    }
    
    /**
     * Track XMLRPC failed login
     */
    public function track_xmlrpc_failed($error) {
        $ip = $this->get_client_ip();
        $this->track_failed_login('xmlrpc');
        return $error;
    }
    
    /**
     * Check authenticate hook - block if IP is blocked
     */
    public function check_authenticate($user, $username, $password) {
        $ip = $this->get_client_ip();
        
        // Block if IP is locked out
        if ($this->is_blocked($ip)) {
            return new WP_Error('ip_blocked', 'Too many failed login attempts. Try again later.');
        }
        
        return $user;
    }
    
    /**
     * Block an IP address
     */
    public function block_ip($ip, $reason = '') {
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        
        $blocked[$ip] = [
            'blocked_at' => time(),
            'reason' => $reason,
            'expires' => time() + self::LOCKOUT_DURATION
        ];
        
        update_option(self::OPTION_BLOCKED_IPS, $blocked, false);
        
        // Create alert
        $this->create_alert([
            'type' => 'ip_blocked',
            'ip' => $ip,
            'reason' => $reason,
            'severity' => 'high'
        ]);
    }
    
    /**
     * Unblock an IP address
     */
    public function unblock_ip($ip) {
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        if (isset($blocked[$ip])) {
            unset($blocked[$ip]);
            update_option(self::OPTION_BLOCKED_IPS, $blocked, false);
        }
        return true;
    }
    
    /**
     * Check if IP is blocked
     */
    public function is_blocked($ip = null) {
        $ip = isset($ip) ? $ip : $this->get_client_ip();
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        
        if (!isset($blocked[$ip])) {
            return false;
        }
        
        // Check if block has expired
        if ($blocked[$ip]['expires'] < time()) {
            $this->unblock_ip($ip);
            return false;
        }
        
        return true;
    }
    
    /**
     * Detect anomaly patterns
     */
    private function detect_anomaly($data) {
        $anomalies = [];
        
        // Rapid fire attempts
        if ($data['count'] >= self::FAILED_ATTEMPTS_THRESHOLD) {
            $time_span = $data['last_attempt'] - $data['first_attempt'];
            $rate = $data['count'] / max(1, $time_span / 60); // per minute
            
            if ($rate > 1) { // More than 1 attempt per second on average
                $anomalies[] = [
                    'type' => 'rapid_fire',
                    'message' => sprintf(
                        'Rapid login attempts detected: %d failures in %d seconds (%.1f/min)',
                        $data['count'],
                        $time_span,
                        $rate * 60
                    ),
                    'severity' => $data['count'] >= self::BLOCK_THRESHOLD ? 'critical' : 'high'
                ];
            }
        }
        
        // Multiple usernames from same IP
        if (count($data['usernames']) >= 3) {
            $anomalies[] = [
                'type' => 'multiple_usernames',
                'message' => sprintf(
                    'Same IP attempted %d different usernames - possible credential stuffing',
                    count($data['usernames'])
                ),
                'severity' => 'medium'
            ];
        }
        
        // Common admin username targeting
        $common_admins = ['admin', 'administrator', 'root', 'wp-admin'];
        $targeted_admin = array_intersect($common_admins, array_map('strtolower', $data['usernames']));
        if (!empty($targeted_admin) && $data['count'] >= 3) {
            $anomalies[] = [
                'type' => 'admin_targeting',
                'message' => 'Common admin username being targeted: ' . implode(', ', $targeted_admin),
                'severity' => 'medium'
            ];
        }
        
        // Multiple user agents
        if (count($data['user_agents']) >= 3) {
            $anomalies[] = [
                'type' => 'multiple_user_agents',
                'message' => 'Multiple user agents detected from same IP - possible automated attack',
                'severity' => 'low'
            ];
        }
        
        return !empty($anomalies) ? $anomalies[0] : null;
    }
    
    /**
     * Create alert
     */
    private function create_alert($anomaly) {
        $alerts = get_option('siteopsly_security_alerts', []);
        
        $alert = [
            'timestamp' => time(),
            'type' => $anomaly['type'],
            'message' => $anomaly['message'],
            'severity' => $anomaly['severity'],
            'ip' => isset($anomaly['ip']) ? $anomaly['ip'] : $this->get_client_ip()
        ];
        
        array_unshift($alerts, $alert);
        $alerts = array_slice($alerts, 0, 50); // Keep last 50
        
        update_option('siteopsly_security_alerts', $alerts, false);
    }
    
    /**
     * Log login attempt
     */
    private function log_attempt($ip, $username, $status, $user_agent) {
        $log = get_option(self::OPTION_LOGIN_LOG, []);
        
        $entry = [
            'timestamp' => time(),
            'ip' => $ip,
            'username' => $username,
            'status' => $status,
            'user_agent' => $user_agent
        ];
        
        array_unshift($log, $entry);
        $log = array_slice($log, 0, 1000); // Keep last 1000
        
        update_option(self::OPTION_LOGIN_LOG, $log, false);
    }
    
    /**
     * Get failed login stats
     */
    public function get_stats() {
        $failed = get_option(self::OPTION_FAILED_LOGINS, []);
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        
        $total_failed = array_sum(array_column($failed, 'count'));
        $unique_ips = count($failed);
        
        // Count currently blocked
        $active_blocks = 0;
        foreach ($blocked as $block) {
            if ($block['expires'] > time()) {
                $active_blocks++;
            }
        }
        
        // Recent activity (last hour)
        $recent_failures = 0;
        $one_hour_ago = time() - 3600;
        foreach ($failed as $data) {
            if ($data['last_attempt'] > $one_hour_ago) {
                $recent_failures += $data['count'];
            }
        }
        
        return [
            'total_failed_24h' => $total_failed,
            'unique_ips_24h' => $unique_ips,
            'active_blocks' => $active_blocks,
            'recent_failures_hour' => $recent_failures,
            'hourly_threshold' => self::HOURLY_THRESHOLD
        ];
    }
    
    /**
     * Get login log
     */
    public function get_log($limit = 50, $status = null) {
        $log = get_option(self::OPTION_LOGIN_LOG, []);
        
        if ($status !== null) {
            $log = array_filter($log, fn($e) => $e['status'] === $status);
        }
        
        return array_slice($log, 0, $limit);
    }
    
    /**
     * Get blocked IPs
     */
    public function get_blocked_ips() {
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        $active = [];
        
        foreach ($blocked as $ip => $data) {
            if ($data['expires'] > time()) {
                $active[$ip] = $data;
            }
        }
        
        return $active;
    }
    
    /**
     * Get security alerts
     */
    public function get_alerts($limit = 20) {
        $alerts = get_option('siteopsly_security_alerts', []);
        return array_slice($alerts, 0, $limit);
    }
    
    /**
     * Cleanup old data
     */
    public function cleanup_old_data() {
        $failed = get_option(self::OPTION_FAILED_LOGINS, []);
        $cleaned = 0;
        
        // Remove entries older than 24 hours
        $one_day_ago = time() - 86400;
        foreach ($failed as $ip => $data) {
            if ($data['last_attempt'] < $one_day_ago) {
                unset($failed[$ip]);
                $cleaned++;
            }
        }
        
        update_option(self::OPTION_FAILED_LOGINS, $failed, false);
        
        // Clean expired blocks
        $blocked = get_option(self::OPTION_BLOCKED_IPS, []);
        foreach ($blocked as $ip => $data) {
            if ($data['expires'] < time()) {
                unset($blocked[$ip]);
            }
        }
        update_option(self::OPTION_BLOCKED_IPS, $blocked, false);
        
        // Clean old log entries (older than 7 days)
        $log = get_option(self::OPTION_LOGIN_LOG, []);
        $one_week_ago = time() - 604800;
        $log = array_filter($log, fn($e) => $e['timestamp'] > $one_week_ago);
        update_option(self::OPTION_LOGIN_LOG, array_values($log), false);
        
        return $cleaned;
    }
    
    /**
     * Get client IP address
     */
    // Cloudflare's published edge ranges (https://www.cloudflare.com/ips/).
    const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * The visitor's real IP.
     *
     * Headers like X-Forwarded-For and CF-Connecting-IP can be sent by anyone,
     * so they're only used when the connection itself comes from Cloudflare or
     * from a private/loopback address (the host's own load balancer). Otherwise
     * an attacker could rotate fake IPs to dodge blocking, or send the site
     * owner's IP to get them locked out.
     *
     * Hosts with another trusted proxy can add its address/range with the
     * `siteopsly_trusted_proxies` filter.
     */
    public function get_client_ip() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? trim(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))) : '';
        if (!filter_var($remote, FILTER_VALIDATE_IP)) {
            return '0.0.0.0';
        }

        // Request came through Cloudflare: its header carries the visitor.
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && self::ip_in_ranges($remote, self::CLOUDFLARE_RANGES)) {
            $cf = trim(sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP'])));
            if (filter_var($cf, FILTER_VALIDATE_IP)) {
                return $cf;
            }
        }

        $trusted = (array) apply_filters('siteopsly_trusted_proxies', []);
        $from_proxy = self::is_private_ip($remote) || ($trusted && self::ip_in_ranges($remote, $trusted));

        if ($from_proxy) {
            foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $key) {
                if (empty($_SERVER[$key])) {
                    continue;
                }
                // Right-most address that isn't a proxy is the one the proxy saw.
                $parts = array_reverse(array_map('trim', explode(',', sanitize_text_field(wp_unslash($_SERVER[$key])))));
                foreach ($parts as $candidate) {
                    if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                        continue;
                    }
                    if (self::is_private_ip($candidate) || ($trusted && self::ip_in_ranges($candidate, $trusted))) {
                        continue;
                    }
                    return $candidate;
                }
            }
        }

        return $remote;
    }

    private static function is_private_ip($ip) {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** CIDR match for IPv4 and IPv6. A bare address counts as a /32 or /128. */
    public static function ip_in_ranges($ip, array $ranges) {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($ranges as $range) {
            $range = trim((string) $range);
            if ($range === '') {
                continue;
            }
            if (strpos($range, '/') === false) {
                $range .= strlen($bin) === 4 ? '/32' : '/128';
            }
            list($net, $bits) = explode('/', $range, 2);
            $net_bin = @inet_pton($net);
            $bits = (int) $bits;
            if ($net_bin === false || strlen($net_bin) !== strlen($bin)) {
                continue;
            }
            $full = intdiv($bits, 8);
            $rest = $bits % 8;
            if ($full && substr($bin, 0, $full) !== substr($net_bin, 0, $full)) {
                continue;
            }
            if ($rest) {
                $mask = chr((0xff << (8 - $rest)) & 0xff);
                if ((ord($bin[$full]) & ord($mask)) !== (ord($net_bin[$full]) & ord($mask))) {
                    continue;
                }
            }
            return true;
        }
        return false;
    }
}
