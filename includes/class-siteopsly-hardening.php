<?php
/**
 * Hardening switches (all plans). Each is off until the owner turns it on.
 *
 * - xmlrpc:      turn off XML-RPC (xmlrpc.php answers 403, no X-Pingback header).
 *                Jetpack and the WordPress mobile apps need it: the page warns.
 * - user_lookup: stop visitors finding user names (?author=N, /wp-json/wp/v2/users,
 *                the users list in WordPress's own sitemap). Logged-in users unaffected.
 * - file_editor: turn off the theme and plugin file editor in wp-admin.
 * - version:     hide the WordPress version (generator tag, feeds, ?ver= on core files).
 */
if (!defined('ABSPATH')) exit;

class SiteOpsly_Hardening {
    const OPTION = 'siteopsly_hardening';
    const SWITCHES = ['xmlrpc', 'user_lookup', 'file_editor', 'version'];

    public static function settings() {
        $saved = get_option(self::OPTION, []);
        $out = [];
        foreach (self::SWITCHES as $k) {
            $out[$k] = is_array($saved) && !empty($saved[$k]);
        }
        return $out;
    }

    public static function save(array $values) {
        $out = [];
        foreach (self::SWITCHES as $k) {
            $out[$k] = !empty($values[$k]);
        }
        update_option(self::OPTION, $out, true);
        return $out;
    }

    /** True when something that needs XML-RPC is active. */
    public static function xmlrpc_needed_by() {
        $needs = [];
        if (defined('JETPACK__VERSION') || class_exists('Jetpack')) {
            $needs[] = 'Jetpack';
        }
        return $needs;
    }

    /** Runs as the plugin file loads, so the file editor switch is in place before wp-admin builds its menus. */
    public static function apply() {
        $s = self::settings();

        if ($s['file_editor'] && !defined('DISALLOW_FILE_EDIT')) {
            define('DISALLOW_FILE_EDIT', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant (the hardening switch)
        }

        if ($s['xmlrpc']) {
            add_filter('xmlrpc_enabled', '__return_false');
            add_filter('xmlrpc_methods', '__return_empty_array', 999);
            add_filter('wp_headers', [__CLASS__, 'drop_pingback_header']);
            add_filter('pings_open', '__return_false', 999);
            if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
                add_action('plugins_loaded', [__CLASS__, 'refuse_xmlrpc'], 0);
            }
        }

        if ($s['user_lookup']) {
            add_action('template_redirect', [__CLASS__, 'block_author_query'], 0);
            add_filter('rest_endpoints', [__CLASS__, 'hide_user_endpoints']);
            add_filter('wp_sitemaps_add_provider', [__CLASS__, 'drop_user_sitemap'], 10, 2);
            add_filter('oembed_response_data', [__CLASS__, 'drop_oembed_author'], 10, 1);
        }

        if ($s['version']) {
            remove_action('wp_head', 'wp_generator');
            add_filter('the_generator', '__return_empty_string');
            add_filter('style_loader_src', [__CLASS__, 'strip_core_version'], 999);
            add_filter('script_loader_src', [__CLASS__, 'strip_core_version'], 999);
            add_filter('script_module_loader_src', [__CLASS__, 'strip_core_version'], 999); // WordPress 6.5+ script modules
        }
    }

    public static function drop_pingback_header($headers) {
        unset($headers['X-Pingback'], $headers['x-pingback']);
        return $headers;
    }

    public static function refuse_xmlrpc() {
        status_header(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'XML-RPC is turned off on this site.';
        exit;
    }

    /** ?author=3 redirects to /author/<username>/ and gives the user name away. */
    public static function block_author_query() {
        if (is_user_logged_in() || is_admin()) {
            return;
        }
        if (isset($_GET['author']) && $_GET['author'] !== '') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public page; only checks whether the parameter is present
            wp_safe_redirect(home_url('/'), 301);
            exit;
        }
    }

    public static function hide_user_endpoints($endpoints) {
        if (is_user_logged_in()) {
            return $endpoints;
        }
        foreach (array_keys($endpoints) as $route) {
            if (strpos($route, '/wp/v2/users') === 0) {
                unset($endpoints[$route]);
            }
        }
        return $endpoints;
    }

    public static function drop_user_sitemap($provider, $name) {
        return $name === 'users' ? false : $provider;
    }

    public static function drop_oembed_author($data) {
        unset($data['author_url']);
        return $data;
    }

    public static function strip_core_version($src) {
        if (!is_string($src) || strpos($src, 'ver=') === false) {
            return $src;
        }
        $wp = get_bloginfo('version');
        return $wp && strpos($src, 'ver=' . $wp) !== false ? remove_query_arg('ver', $src) : $src;
    }

    /** AJAX: save the switches (admins only). */
    public static function ajax_save() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        $in = isset($_POST['hardening']) && is_array($_POST['hardening']) ? array_map('sanitize_text_field', wp_unslash($_POST['hardening'])) : [];
        $vals = [];
        foreach (self::SWITCHES as $k) {
            $vals[$k] = isset($in[$k]) && $in[$k] === '1';
        }
        $saved = self::save($vals);
        if (class_exists('SiteOpsly_Activity_Log')) {
            SiteOpsly_Activity_Log::record('settings', 'Changed SiteOpsly hardening', implode(', ', array_keys(array_filter($saved))) ?: 'all off');
        }
        SiteOpsly_Cloud_Sync::get_instance()->request_sync();
        wp_send_json_success(['hardening' => $saved]);
    }
}
