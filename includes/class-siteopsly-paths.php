<?php
/**
 * Where this server keeps the plugins folder and the content folder, asked from
 * WordPress's filesystem API (the way WordPress's own updater finds them), so
 * the plugin never reads the location constants itself.
 */
if (!defined('ABSPATH')) exit;

class SiteOpsly_Paths {

    /**
     * WordPress's direct (local) file access. Backups, restores and rollbacks
     * work on files on this server, so they need local paths, not FTP ones.
     */
    public static function files() {
        static $fs = null;
        if ($fs === null) {
            if (!class_exists('WP_Filesystem_Direct')) {
                require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php'; // WP_Filesystem_Direct below extends it
                require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            }
            $fs = new WP_Filesystem_Direct(null);
        }
        return $fs;
    }

    /** The plugins folder, without a trailing slash. */
    public static function plugins_dir() {
        return untrailingslashit(self::files()->wp_plugins_dir());
    }

    /** The content folder (usually wp-content), without a trailing slash. */
    public static function content_dir() {
        return untrailingslashit(self::files()->wp_content_dir());
    }

    /** Disk path of an installed plugin from its get_plugins() key ("folder/file.php"). */
    public static function plugin_file($plugin_path) {
        return self::plugins_dir() . '/' . ltrim((string) $plugin_path, '/');
    }
}
