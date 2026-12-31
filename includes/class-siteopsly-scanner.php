<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Plugin Scanner - Collects plugin and site health data
 */

class SiteOpsly_Scanner {

    const OPTION_WPORG_CHECKS = 'siteopsly_wporg_checks';

    /**
     * WordPress.org checks send each installed plugin's and theme's slug to api.wordpress.org,
     * so they stay off until an admin turns them on (Dashboard, Plugins or Settings).
     */
    public static function wporg_checks_on() {
        return get_option(self::OPTION_WPORG_CHECKS) === '1';
    }

    /** An admin has answered (Turn on, No thanks or the Settings switch): stop asking. */
    public static function wporg_checks_chosen() {
        return get_option(self::OPTION_WPORG_CHECKS) !== false;
    }

    /**
     * Keep only the WordPress.org fields the risk rules use, as clean scalars.
     */
    private static function clean_wporg_info($data) {
        $text = function ($key) use ($data) {
            return isset($data[$key]) && is_scalar($data[$key]) && $data[$key] !== false
                ? sanitize_text_field((string) $data[$key])
                : null;
        };
        $rating = isset($data['rating']) && is_numeric($data['rating']) ? (float) $data['rating'] : 0;
        return [
            'last_updated' => $text('last_updated'),
            'tested' => $text('tested'),
            'requires' => $text('requires'),
            'requires_php' => $text('requires_php'),
            'rating' => round(min(100, max(0, $rating)) / 20, 1), // WordPress.org gives 0-100; the rules use stars (0-5)
            'num_ratings' => isset($data['num_ratings']) ? absint($data['num_ratings']) : 0,
            'active_installs' => isset($data['active_installs']) ? absint($data['active_installs']) : 0,
        ];
    }

    /**
     * Get all installed themes with metadata
     */
    public function get_themes() {
        $installed_themes = wp_get_themes();
        $active_theme = wp_get_theme();
        $theme_updates = get_site_transient('update_themes');
        $results = [];
        
        foreach ($installed_themes as $stylesheet => $theme) {
            $is_active = ($theme->get_stylesheet() === $active_theme->get_stylesheet());
            $parent = $theme->parent();
            $slug = $theme->get_stylesheet();
            
            // Try WordPress.org API for theme info
            $wporg_info = $this->get_wporg_theme_info($slug);
            
            $results[] = [
                'name' => $theme->get('Name'),
                'slug' => $slug,
                'version' => $theme->get('Version'),
                'author' => $theme->get('Author'),
                'description' => $theme->get('Description'),
                'active' => $is_active,
                'is_child' => !empty($parent),
                'parent_theme' => $parent ? $parent->get_stylesheet() : null,
                'update_available' => isset($theme_updates->response[$stylesheet]),
                'last_updated' => isset($wporg_info['last_updated']) ? $wporg_info['last_updated'] : null,
                'tested' => isset($wporg_info['tested']) ? $wporg_info['tested'] : null,
                'requires_wp' => isset($wporg_info['requires']) ? $wporg_info['requires'] : null,
                'requires_php' => isset($wporg_info['requires_php']) ? $wporg_info['requires_php'] : null,
                'rating' => isset($wporg_info['rating']) ? $wporg_info['rating'] : 0,
                'active_installs' => isset($wporg_info['active_installs']) ? $wporg_info['active_installs'] : 0,
                'is_commercial' => self::wporg_checks_on() && empty($wporg_info), // not on WordPress.org = likely commercial; unknown while checks are off
            ];
        }
        
        return $results;
    }
    
    /**
     * Get theme info from WordPress.org API
     */
    private function get_wporg_theme_info($slug) {
        if (empty($slug) || !self::wporg_checks_on()) return [];
        
        $cache_key = 'siteopsly_theme_info_' . $slug;
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached;
        
        $url = add_query_arg([
            'action' => 'theme_information',
            'request[slug]' => rawurlencode($slug),
            'request[fields][sections]' => 0,
            'request[fields][description]' => 0,
            'request[fields][reviews]' => 0,
            'request[fields][screenshot_url]' => 0,
            'request[fields][versions]' => 0,
        ], 'https://api.wordpress.org/themes/info/1.2/');
        $response = wp_remote_get($url, ['timeout' => 5]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) >= 500) {
            set_transient($cache_key, [], HOUR_IN_SECONDS); // WordPress.org unreachable: don't wait again on every page load
            return [];
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (empty($data) || !is_array($data) || isset($data['error'])) {
            set_transient($cache_key, [], DAY_IN_SECONDS); // not on WordPress.org (premium or custom theme)
            return [];
        }
        
        $result = self::clean_wporg_info($data);
        set_transient($cache_key, $result, 12 * HOUR_IN_SECONDS);
        return $result;
    }

    /**
     * Get all installed plugins with metadata
     */
    public function get_plugins() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $all_plugins = get_plugins();
        $active_plugins = get_option('active_plugins', []);
        $plugin_updates = get_site_transient('update_plugins');
        $results = [];
        
        // Self-exclusion: never scan SiteOpsly itself
        $self_path = plugin_basename(SITEOPSLY_PLUGIN_DIR . 'siteopsly.php');
        $self_slug = dirname($self_path);

        foreach ($all_plugins as $path => $data) {
            $slug = dirname($path);
            if ($slug === '.') {
                $slug = basename($path, '.php');
            }

            // Skip self-scanning — SiteOpsly should never flag itself
            if ($slug === $self_slug) {
                continue;
            }
            
            // Get plugin info from WordPress.org API
            $wporg_info = $this->get_wporg_plugin_info($slug);
            
            $results[] = [
                'name' => isset($data['Name']) ? $data['Name'] : '',
                'slug' => $slug,
                'path' => $path,
                'version' => isset($data['Version']) ? $data['Version'] : '',
                'author' => isset($data['Author']) ? $data['Author'] : '',
                'description' => isset($data['Description']) ? $data['Description'] : '',
                'active' => in_array($path, $active_plugins, true),
                'update_available' => isset($plugin_updates->response[$path]),
                'last_updated' => isset($wporg_info['last_updated']) ? $wporg_info['last_updated'] : null,
                'tested' => isset($wporg_info['tested']) ? $wporg_info['tested'] : null,
                'requires_wp' => isset($wporg_info['requires']) ? $wporg_info['requires'] : null,
                'requires_php' => isset($wporg_info['requires_php']) ? $wporg_info['requires_php'] : null,
                'rating' => isset($wporg_info['rating']) ? $wporg_info['rating'] : 0,
                'num_ratings' => isset($wporg_info['num_ratings']) ? $wporg_info['num_ratings'] : 0,
                'active_installs' => isset($wporg_info['active_installs']) ? $wporg_info['active_installs'] : 0,
            ];
        }
        
        return $results;
    }
    
    /**
     * Get plugin info from WordPress.org API
     */
    private function get_wporg_plugin_info($slug) {
        if (empty($slug) || !self::wporg_checks_on()) {
            return [];
        }
        
        $cache_key = 'siteopsly_plugin_info_' . $slug;
        $cached = get_transient($cache_key);
        
        if ($cached !== false) {
            return $cached;
        }
        
        $url = add_query_arg([
            'action' => 'plugin_information',
            'request[slug]' => rawurlencode($slug),
            'request[fields][sections]' => 0,
            'request[fields][description]' => 0,
            'request[fields][reviews]' => 0,
            'request[fields][screenshots]' => 0,
            'request[fields][versions]' => 0,
            'request[fields][contributors]' => 0,
        ], 'https://api.wordpress.org/plugins/info/1.2/');
        $response = wp_remote_get($url, ['timeout' => 5]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) >= 500) {
            // WordPress.org unreachable from this server: don't wait for it again on every page load.
            set_transient($cache_key, [], HOUR_IN_SECONDS);
            return [];
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($data) || isset($data['error'])) {
            // Not on WordPress.org (premium or custom plugin): remember that for a day.
            set_transient($cache_key, [], DAY_IN_SECONDS);
            return [];
        }
        
        $result = self::clean_wporg_info($data);
        set_transient($cache_key, $result, 12 * HOUR_IN_SECONDS);
        
        return $result;
    }
    
    /**
     * Daily scan (and the "Run full scan" button): score plugins and themes,
     * and on a connected site send the result to SiteOpsly.
     */
    public function run_full_scan() {
        $risk_engine = new SiteOpsly_Risk_Engine();
        $risk_results = $risk_engine->analyze_plugins($this->get_plugins());
        $theme_risk_results = $risk_engine->analyze_themes($this->get_themes());

        update_option('siteopsly_last_scan', current_time('mysql'));

        $cloud_sync = SiteOpsly_Cloud_Sync::get_instance();
        if ($cloud_sync->is_connected()) {
            $cloud_sync->sync_to_cloud();
        }

        return [
            'plugins' => $risk_results,
            'themes' => $theme_risk_results,
        ];
    }
}
