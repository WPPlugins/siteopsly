<?php
/**
 * Activity log: who did what on the site, sent to SiteOpsly while the site is
 * connected. The SiteOpsly service stores and shows it (how long depends on the
 * account's plan); nothing is kept in this database.
 *
 * Records: logins, users added / deleted / role changed / password reset,
 * plugins installed / updated / activated / deactivated / deleted, themes
 * switched / updated, WordPress updates, posts and pages published / moved to
 * trash / deleted, and changes to key settings (site address, admin email,
 * who can register, search engine visibility...).
 *
 * Events wait in a small buffer and go to SiteOpsly with the hourly check
 * (sooner when the buffer fills). Nothing is recorded while the site isn't
 * connected, as there is nowhere to send it.
 */
if (!defined('ABSPATH')) exit;

class SiteOpsly_Activity_Log {
    const BUFFER = 'siteopsly_activity_buffer';
    const MAX_BUFFER = 1000;
    const SEND_AT = 100;
    const WATCHED_OPTIONS = [
        'blogname' => 'Site title', 'siteurl' => 'WordPress address', 'home' => 'Site address',
        'admin_email' => 'Admin email', 'users_can_register' => 'Anyone can register', 'default_role' => 'New user role',
        'blog_public' => 'Search engine visibility', 'permalink_structure' => 'Permalinks', 'WPLANG' => 'Site language',
    ];

    private static $pending = [];
    private static $seen_posts = [];

    public static function register() {
        if (!self::enabled()) {
            add_action('siteopsly_hourly_health_check', [__CLASS__, 'flush'], 35);
            return;
        }
        add_action('wp_login', [__CLASS__, 'on_login'], 10, 2);
        add_action('user_register', [__CLASS__, 'on_user_register']);
        add_action('delete_user', [__CLASS__, 'on_delete_user']);
        add_action('set_user_role', [__CLASS__, 'on_set_role'], 10, 3);
        add_action('after_password_reset', [__CLASS__, 'on_password_reset']);
        add_action('activated_plugin', [__CLASS__, 'on_plugin_activated']);
        add_action('deactivated_plugin', [__CLASS__, 'on_plugin_deactivated']);
        add_action('deleted_plugin', [__CLASS__, 'on_plugin_deleted'], 10, 2);
        add_action('upgrader_process_complete', [__CLASS__, 'on_upgrade'], 10, 2);
        add_action('switch_theme', [__CLASS__, 'on_switch_theme'], 10, 1);
        add_action('_core_updated_successfully', [__CLASS__, 'on_core_updated']);
        add_action('transition_post_status', [__CLASS__, 'on_post_status'], 10, 3);
        add_action('before_delete_post', [__CLASS__, 'on_delete_post']);
        add_action('updated_option', [__CLASS__, 'on_option'], 10, 3);
        add_action('shutdown', [__CLASS__, 'save'], 5);
        add_action('siteopsly_hourly_health_check', [__CLASS__, 'flush'], 35);
    }

    /** Connected to SiteOpsly, on any plan. */
    public static function enabled() {
        return class_exists('SiteOpsly_Cloud_Sync') && SiteOpsly_Cloud_Sync::get_instance()->is_connected();
    }

    /** Add one event (kept in memory, written to the buffer once at the end of the request). */
    public static function record($kind, $action, $object = '', $details = '', $user = null) {
        $u = $user instanceof WP_User ? $user : wp_get_current_user();
        $actor = ($u && $u->exists()) ? $u->user_login : (defined('DOING_CRON') && DOING_CRON ? 'WordPress (scheduled task)' : (defined('WP_CLI') && WP_CLI ? 'WP-CLI' : 'Someone not logged in'));
        $role = ($u && $u->exists() && !empty($u->roles)) ? (string) reset($u->roles) : '';
        self::$pending[] = [
            'at' => time(),
            'kind' => substr((string) $kind, 0, 30),
            'action' => substr((string) $action, 0, 120),
            'object' => substr(wp_strip_all_tags((string) $object), 0, 200),
            'details' => substr(wp_strip_all_tags((string) $details), 0, 300),
            'actor' => substr((string) $actor, 0, 60),
            'role' => substr($role, 0, 30),
            'ip' => $kind === 'login' ? self::ip() : '',
        ];
    }

    private static function ip() {
        if (class_exists('SiteOpsly_Login_Security')) {
            $ls = new SiteOpsly_Login_Security();
            return (string) $ls->get_client_ip();
        }
        return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    }

    public static function save() {
        if (!self::$pending) return;
        $buffer = get_option(self::BUFFER, []);
        $buffer = array_merge(is_array($buffer) ? $buffer : [], self::$pending);
        self::$pending = [];
        if (count($buffer) > self::MAX_BUFFER) {
            $buffer = array_slice($buffer, -self::MAX_BUFFER); // keep the newest
        }
        update_option(self::BUFFER, $buffer, false);
        if (count($buffer) >= self::SEND_AT && !wp_next_scheduled('siteopsly_activity_flush')) {
            wp_schedule_single_event(time() + 60, 'siteopsly_activity_flush');
        }
    }

    /** Send the buffer to SiteOpsly; empty it once it arrived. */
    public static function flush() {
        $buffer = get_option(self::BUFFER, []);
        if (empty($buffer) || !is_array($buffer)) return true;
        if (!self::enabled()) {
            delete_option(self::BUFFER); // disconnected: don't keep it
            return true;
        }
        $batch = array_slice($buffer, 0, 500);
        $ok = SiteOpsly_Cloud_Sync::get_instance()->send_events(['activity' => $batch], 20);
        if ($ok) {
            $now = get_option(self::BUFFER, []);
            update_option(self::BUFFER, array_slice(is_array($now) ? $now : [], count($batch)), false);
        }
        return $ok;
    }

    // --- Events -------------------------------------------------------------

    public static function on_login($login, $user) {
        self::record('login', 'Logged in', '', '', $user);
    }

    public static function on_user_register($user_id) {
        $u = get_userdata($user_id);
        self::record('user', 'Added a user', $u ? $u->user_login : '#' . $user_id, $u && $u->roles ? 'Role: ' . implode(', ', $u->roles) : '');
    }

    public static function on_delete_user($user_id) {
        $u = get_userdata($user_id);
        self::record('user', 'Deleted a user', $u ? $u->user_login : '#' . $user_id);
    }

    public static function on_set_role($user_id, $role, $old_roles) {
        if (empty($old_roles)) return; // new user: already recorded
        $u = get_userdata($user_id);
        self::record('user', 'Changed a user\'s role', $u ? $u->user_login : '#' . $user_id, implode(', ', (array) $old_roles) . ' → ' . $role);
    }

    public static function on_password_reset($user) {
        self::record('user', 'Reset a password', $user instanceof WP_User ? $user->user_login : '');
    }

    private static function plugin_name($file) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php'; // get_plugins(), used below
        }
        $plugins = get_plugins();
        if (!empty($plugins[$file]['Name'])) {
            $d = $plugins[$file];
            return $d['Name'] . (!empty($d['Version']) ? ' ' . $d['Version'] : '');
        }
        return dirname($file) !== '.' ? dirname($file) : $file;
    }

    public static function on_plugin_activated($file) { self::record('plugin', 'Activated a plugin', self::plugin_name($file)); }
    public static function on_plugin_deactivated($file) { self::record('plugin', 'Deactivated a plugin', self::plugin_name($file)); }
    public static function on_plugin_deleted($file, $deleted) {
        if ($deleted) self::record('plugin', 'Deleted a plugin', dirname($file) !== '.' ? dirname($file) : $file);
    }

    public static function on_upgrade($upgrader, $extra) {
        if (!is_array($extra) || empty($extra['type'])) return;
        $action = isset($extra['action']) ? $extra['action'] : '';
        if ($extra['type'] === 'plugin') {
            $files = !empty($extra['plugins']) ? (array) $extra['plugins'] : (!empty($extra['plugin']) ? [$extra['plugin']] : []);
            if ($action === 'install' && !$files && isset($upgrader->new_plugin_data['Name'])) {
                self::record('plugin', 'Installed a plugin', $upgrader->new_plugin_data['Name'] . ' ' . $upgrader->new_plugin_data['Version']);
            }
            foreach ($files as $f) self::record('plugin', $action === 'install' ? 'Installed a plugin' : 'Updated a plugin', self::plugin_name($f));
        } elseif ($extra['type'] === 'theme') {
            $themes = !empty($extra['themes']) ? (array) $extra['themes'] : (!empty($extra['theme']) ? [$extra['theme']] : []);
            if ($action === 'install' && !$themes && isset($upgrader->new_theme_data['Name'])) {
                self::record('theme', 'Installed a theme', $upgrader->new_theme_data['Name']);
            }
            foreach ($themes as $t) {
                $th = wp_get_theme($t);
                self::record('theme', $action === 'install' ? 'Installed a theme' : 'Updated a theme', $th->exists() ? $th->get('Name') . ' ' . $th->get('Version') : $t);
            }
        } elseif ($extra['type'] === 'translation') {
            // translations: too noisy to list
        }
    }

    public static function on_switch_theme($name) { self::record('theme', 'Switched the theme', $name); }

    public static function on_core_updated($version) { self::record('core', 'Updated WordPress', 'WordPress ' . $version); }

    public static function on_post_status($new, $old, $post) {
        if (!$post instanceof WP_Post || wp_is_post_revision($post) || wp_is_post_autosave($post)) return;
        $type = get_post_type_object($post->post_type);
        if (!$type || !$type->public || $post->post_type === 'attachment') return;
        $label = $type->labels->singular_name;
        $title = $post->post_title !== '' ? $post->post_title : '(no title)';
        if ($new === 'publish' && $old !== 'publish') {
            self::record('content', $old === 'future' ? "Scheduled {$label} went live" : "Published a {$label}", $title);
        } elseif ($old === 'publish' && $new === 'trash') {
            self::record('content', "Moved a {$label} to the trash", $title);
        } elseif ($old === 'publish' && in_array($new, ['draft', 'pending', 'private'], true)) {
            self::record('content', "Unpublished a {$label}", $title, 'Now ' . $new);
        }
    }

    public static function on_delete_post($post_id) {
        $post = get_post($post_id);
        if (!$post || isset(self::$seen_posts[$post_id]) || wp_is_post_revision($post)) return;
        $type = get_post_type_object($post->post_type);
        if (!$type || !$type->public || $post->post_type === 'attachment') return;
        self::$seen_posts[$post_id] = true;
        self::record('content', 'Deleted a ' . $type->labels->singular_name . ' for good', $post->post_title !== '' ? $post->post_title : '(no title)');
    }

    public static function on_option($option, $old, $new) {
        if (!isset(self::WATCHED_OPTIONS[$option]) || $old === $new) return;
        $show = function ($v) { return is_scalar($v) ? substr((string) $v, 0, 100) : '…'; };
        $details = $option === 'admin_email' ? '' : $show($old) . ' → ' . $show($new); // emails stay out of the log
        self::record('settings', 'Changed a setting', self::WATCHED_OPTIONS[$option], $details);
    }
}
