<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Safe updates, started by an admin from WP admin:
 * 1. Copy the plugin as it is now (zip, in SiteOpsly's private folder)
 * 2. Run the WordPress update
 * 3. Check WordPress still sees the plugin
 * 4. Check again 5 minutes later for fatal errors in debug.log
 * 5. If anything breaks, put the copy back
 */

class SiteOpsly_Updater {
    
    /** Copies of plugins taken before an update, in SiteOpsly's private folder. */
    private function backup_dir() {
        return SiteOpsly_Backup_Manager::storage_dir('updates');
    }
    
    /**
     * Update one plugin the way a person asked for in WP admin: back it up first,
     * update, check WordPress still sees it, and roll back if anything fails.
     */
    public function safe_update($plugin_path) {
        $plugin_slug = dirname($plugin_path);
        if ($plugin_slug === '.') {
            $plugin_slug = basename($plugin_path, '.php');
        }
        
        // Step 0b: Is there an update at all? (Otherwise WordPress quietly does nothing.)
        self::load_plugin_functions();
        if (!class_exists('Plugin_Upgrader')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php'; // Plugin_Upgrader and WP_Ajax_Upgrader_Skin, used below
        }
        $updates = get_site_transient('update_plugins');
        if (empty($updates->response[$plugin_path])) {
            // wp_update_plugins() alone skips the check if one ran in the last
            // 12 hours; drop the cached answer so WordPress asks wordpress.org now.
            delete_site_transient('update_plugins');
            wp_update_plugins();
            $updates = get_site_transient('update_plugins');
        }
        if (empty($updates->response[$plugin_path])) {
            return new WP_Error('no_update', 'No update available for this plugin. It may already be up to date.');
        }
        if (empty($updates->response[$plugin_path]->package)) {
            return new WP_Error('no_package', 'WordPress has no download for this update (often a premium plugin that needs its own license). Update it from its own settings.');
        }

        // Step 1: Create backup before any changes
        $backup = $this->create_backup($plugin_path);
        if ($backup) {
            $backup['plugin_path'] = $plugin_path;
            $backup['was_active'] = is_plugin_active($plugin_path);
        }
        if (!$backup) {
            return new WP_Error('backup_failed', 'Failed to create backup before update. Update aborted to keep your site safe.');
        }
        
        // Step 2: Record update intent
        $update_id = $this->record_update_start($plugin_slug, $plugin_path, $backup);
        
        // Step 3: Perform the update
        $all_plugins = get_plugins();
        $current_version = isset($all_plugins[$plugin_path]['Version']) ? $all_plugins[$plugin_path]['Version'] : 'unknown';
        $was_active = is_plugin_active($plugin_path);
        
        // Quiet skin: collects errors instead of printing HTML (this runs from AJAX).
        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        ob_start();
        $result = $upgrader->upgrade($plugin_path);
        ob_end_clean();
        if (!is_wp_error($result) && !$result) {
            $messages = $skin->get_error_messages();
            $result = new WP_Error('update_failed', $messages !== '' ? $messages : 'WordPress could not install the update (check file permissions).');
        }
        
        // Step 4: Check result
        if (is_wp_error($result)) {
            return $this->roll_back_after_failure($update_id, $plugin_path, $backup, $current_version, 'Update failed: ' . $result->get_error_message());
        }
        
        // Step 5: Immediate verification — can WordPress still see the plugin?
        $updated_plugins = get_plugins();
        if (!isset($updated_plugins[$plugin_path])) {
            return $this->roll_back_after_failure($update_id, $plugin_path, $backup, $current_version, 'The plugin disappeared after the update');
        }
        
        $new_version_actual = isset($updated_plugins[$plugin_path]['Version']) ? $updated_plugins[$plugin_path]['Version'] : 'unknown';
        
        // Step 6: Re-activate if it was active before
        if ($was_active && !is_plugin_active($plugin_path)) {
            activate_plugin($plugin_path);
        }
        
        // Step 7: Schedule delayed health check (5 minutes)
        // This catches issues that don't surface immediately (PHP errors on specific pages, etc.)
        wp_schedule_single_event(time() + 300, 'siteopsly_safe_update_check', [
            $update_id,
            $plugin_path
        ]);
        
        $this->record_update_complete($update_id, $current_version, $new_version_actual, 'success');
        
        return [
            'success' => true,
            'update_id' => $update_id,
            'backup_id' => $backup,
            'old_version' => $current_version,
            'new_version' => $new_version_actual,
            'message' => 'Plugin updated successfully. Backup saved. Monitoring for stability.'
        ];
    }

    /**
     * Put the copy back after a failed update, and say honestly whether that worked.
     */
    private function roll_back_after_failure($update_id, $plugin_path, $backup, $version, $why) {
        $rollback = $this->trigger_rollback($update_id, $plugin_path, $backup);
        if (is_wp_error($rollback)) {
            $message = $why . '. Rolling back also failed: ' . $rollback->get_error_message();
            $this->record_update_complete($update_id, $version, $version, 'failed', $message);
            return new WP_Error('rollback_failed', $message);
        }
        $this->record_update_complete($update_id, $version, $version, 'failed_rolled_back', $why);
        return new WP_Error('update_failed', $why . '. Rolled back to the previous version.');
    }

    /**
     * Create a backup of plugin before update
     */
    public function create_backup($plugin_path) {
        // Find the actual plugin directory
        $plugin_dir_path = $this->get_plugin_directory($plugin_path);

        // A folder, or the file itself for single-file plugins (like Hello Dolly).
        if (!$plugin_dir_path || !file_exists($plugin_dir_path)) {
            return false;
        }
        
        $plugin_name = basename($plugin_dir_path);
        $backup_name = $plugin_name . '_' . gmdate('Y-m-d-His');
        $backup_path = $this->backup_dir() . '/' . $backup_name . '-' . strtolower(wp_generate_password(12, false, false)) . '.zip';
        
        $zip_result = $this->create_zip($plugin_dir_path, $backup_path);
        
        if (!$zip_result) {
            return false;
        }
        
        return [
            'path' => $backup_path,
            'name' => $backup_name,
            'plugin' => $plugin_name,
            'created' => current_time('mysql')
        ];
    }
    
    /**
     * Get the filesystem path to a plugin's directory
     */
    private function get_plugin_directory($plugin_path) {
        $parts = explode('/', $plugin_path);
        
        if (count($parts) >= 2) {
            // Normal: slug/file.php → directory is slug
            $dir = SiteOpsly_Paths::plugin_file($parts[0]);
            if (is_dir($dir)) return $dir;
        }
        
        // Single-file plugin: file.php
        $file_path = SiteOpsly_Paths::plugin_file($plugin_path);
        if (file_exists($file_path)) {
            return $file_path; // the file itself
        }
        
        return null;
    }
    
    /**
     * Create zip archive of directory or file
     */
    private function create_zip($source, $destination) {
        if (!class_exists('ZipArchive')) {
            // Fallback: just copy the directory
            return $this->copy_directory($source, $destination . '_dir');
        }
        
        $zip = new ZipArchive();
        if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return false;
        }
        
        if (is_dir($source)) {
            $base = realpath($source); // file paths below are real paths too (the plugins folder may be a symlink)
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            
            foreach ($files as $file) {
                $file_path = $file->getRealPath();
                $relative_path = substr($file_path, strlen($base) + 1);
                
                if ($relative_path === '') continue;
                
                if (is_dir($file_path)) {
                    $zip->addEmptyDir($relative_path);
                } else {
                    $zip->addFile($file_path, $relative_path);
                }
            }
        } else {
            $zip->addFile($source, basename($source));
        }
        
        return $zip->close();
    }
    
    /**
     * Fallback: copy directory recursively (if ZipArchive unavailable)
     */
    private function copy_directory($source, $destination) {
        if (!is_dir($source)) return false;
        
        wp_mkdir_p($destination);
        
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        
        foreach ($files as $file) {
            if ($file->isDir()) {
                wp_mkdir_p($destination . '/' . substr($file->getPathname(), strlen($source) + 1));
            } else {
                if (!copy($file->getPathname(), $destination . '/' . substr($file->getPathname(), strlen($source) + 1))) {
                    return false;
                }
            }
        }

        return true;
    }
    
    /**
     * Record update start in database
     */
    private function record_update_start($slug, $path, $backup) {
        global $wpdb;
        $table = $wpdb->prefix . 'siteopsly_updates';
        
        // Check if table exists
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return 0;
        }
        
        $plugins = get_plugins();
        $current = isset($plugins[$path]['Version']) ? $plugins[$path]['Version'] : '';
        
        $wpdb->insert($table, [
            'plugin_slug' => $slug,
            'plugin_name' => isset($plugins[$path]['Name']) ? $plugins[$path]['Name'] : $slug,
            'old_version' => $current,
            'new_version' => 'pending',
            'backup_path' => is_array($backup) ? wp_json_encode($backup) : $backup,
            'status' => 'in_progress',
            'started_at' => current_time('mysql')
        ]);
        
        $local_id = $wpdb->insert_id;
        
        // Sync to SaaS
        $this->sync_update_to_cloud('start', [
            'localId' => $local_id,
            'pluginSlug' => $slug,
            'pluginName' => isset($plugins[$path]['Name']) ? $plugins[$path]['Name'] : $slug,
            'oldVersion' => $current,
            'newVersion' => 'pending',
            'status' => 'PENDING',
        ]);
        
        return $local_id;
    }
    
    /**
     * Record update completion in database
     */
    private function record_update_complete($update_id, $old_version, $new_version, $status, $error = null) {
        if (!$update_id) return;
        
        global $wpdb;
        $table = $wpdb->prefix . 'siteopsly_updates';
        
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) return;
        
        $wpdb->update(
            $table,
            [
                'new_version' => $new_version,
                'status' => $status,
                'error_message' => $error,
                'completed_at' => current_time('mysql')
            ],
            ['id' => $update_id]
        );
        
        // Sync to SaaS
        $saas_status = match($status) {
            'success' => 'SUCCESS',
            'verified' => 'VERIFIED',
            'failed', 'failed_rolled_back' => 'FAILED',
            'rolled_back' => 'ROLLED_BACK',
            default => 'IN_PROGRESS',
        };
        $this->sync_update_to_cloud('complete', [
            'localId' => $update_id,
            'newVersion' => $new_version,
            'status' => $saas_status,
            'error' => $error,
        ]);
    }
    
    /**
     * Verify update status after installation (called by scheduled hook)
     * Checks if the plugin still loads and if the site has PHP errors
     */
    public function verify_update_status($update_id, $plugin_path) {
        if (!$update_id) return;
        
        self::load_plugin_functions();
        $plugin_data = get_plugins();
        $plugin = isset($plugin_data[$plugin_path]) ? $plugin_data[$plugin_path] : null;
        
        // Plugin disappeared — rollback
        if (!$plugin) {
            $this->do_rollback_from_record($update_id, $plugin_path);
            return ['rolled_back' => true, 'reason' => 'Plugin not found during health check'];
        }
        
        // PHP fatal errors in the error log since the update
        $has_errors = $this->check_recent_errors($plugin_path, $this->update_started_at($update_id));
        
        if ($has_errors) {
            $this->do_rollback_from_record($update_id, $plugin_path);
            return ['rolled_back' => true, 'reason' => 'PHP errors detected after update'];
        }

        // All good — mark as verified
        $this->record_update_complete($update_id, '', $plugin['Version'], 'verified');

        // Keep the last 5 copies per plugin
        $this->cleanup_old_backups($plugin_path);
        
        return ['verified' => true, 'version' => $plugin['Version']];
    }
    
    /** When the update started (Unix time), or 0 if unknown. */
    private function update_started_at($update_id) {
        global $wpdb;
        $started = $wpdb->get_var($wpdb->prepare('SELECT started_at FROM %i WHERE id = %d', $wpdb->prefix . 'siteopsly_updates', (int) $update_id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own updates table
        // Stored in site time (current_time('mysql')).
        return $started ? (int) get_gmt_from_date($started, 'U') : 0;
    }

    /**
     * A fatal error in debug.log since the update started that names this
     * plugin's files, in the message or its stack trace (the check runs about
     * 5 minutes later, or later on a quiet site). Older lines don't count.
     */
    private function check_recent_errors($plugin_path, $since = 0) {
        // Where PHP writes errors: WordPress points this at debug.log (or the
        // WP_DEBUG_LOG path) when debug logging is on.
        $debug_log = (string) ini_get('error_log');
        if ($debug_log === '' || !is_file($debug_log) || !is_readable($debug_log)) {
            return false;
        }
        // The plugin's own folder (or file) as it appears in error messages: under
        // the plugins folder, or the real path PHP shows when the folder is a symlink.
        $own = strpos($plugin_path, '/') !== false ? dirname($plugin_path) : $plugin_path;
        $needles = ['/' . basename(SiteOpsly_Paths::plugins_dir()) . '/' . $own . (strpos($plugin_path, '/') !== false ? '/' : '')];
        $real = realpath(SiteOpsly_Paths::plugin_file($own));
        if ($real) {
            $needles[] = str_replace('\\', '/', $real) . (is_dir($real) ? '/' : '');
        }

        // The last 256 KB: enough for the time since the update on all but very noisy logs.
        $fp = fopen($debug_log, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions -- reads the end of debug.log after an update
        if (!$fp) {
            return false;
        }
        $size = (int) filesize($debug_log);
        fseek($fp, max(0, $size - 262144));
        $tail = (string) stream_get_contents($fp);
        fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions -- reads the end of debug.log after an update

        // A minute of slack for clocks; without a start time, the last 10 minutes.
        $since = $since > 0 ? $since - MINUTE_IN_SECONDS : time() - 10 * MINUTE_IN_SECONDS;
        $in_fatal = false;
        foreach (preg_split('/\R/', $tail) as $line) {
            // A log entry starts with the time: [28-Dec-2026 14:02:11 UTC]. Lines
            // without it belong to the entry above (the stack trace of a fatal error).
            if (preg_match('/^\[([^\]]+)\]/', $line, $m)) {
                $at = strtotime($m[1]);
                $in_fatal = $at && $at >= $since
                    && (stripos($line, 'Fatal error') !== false || stripos($line, 'Call to undefined') !== false);
            }
            if (!$in_fatal) {
                continue;
            }
            $line = str_replace('\\', '/', $line); // Windows paths
            foreach ($needles as $needle) {
                if (stripos($line, $needle) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Rollback using the update record
     */
    private function do_rollback_from_record($update_id, $plugin_path) {
        global $wpdb;
        $table = $wpdb->prefix . 'siteopsly_updates';
        
        $update = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id = %d",
            $table,
            $update_id
        ));
        
        if (!$update || empty($update->backup_path)) return;
        
        $backup_data = json_decode($update->backup_path, true);
        $backup = is_array($backup_data) ? $backup_data : ['path' => $update->backup_path];
        
        $rollback = $this->trigger_rollback($update_id, $plugin_path, $backup);
        if (is_wp_error($rollback)) {
            $this->record_update_complete($update_id, $update->old_version, $update->old_version, 'failed', 'Health check failed; rolling back also failed: ' . $rollback->get_error_message());
            return;
        }
        $this->record_update_complete($update_id, $update->old_version, $update->old_version, 'failed_rolled_back', 'Health check failed — rolled back');
    }
    
    /**
     * Put the plugin back as it was before the update: same folder, same
     * active/inactive state. $plugin_path may be "folder/file.php" or, from
     * older update records, just the folder name.
     */
    public function trigger_rollback($update_id, $plugin_path, $backup = null) {
        // Get backup info if not provided
        if (!$backup) {
            global $wpdb;
            $table = $wpdb->prefix . 'siteopsly_updates';
            
            $update = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM %i WHERE id = %d",
                $table,
                $update_id
            ));
            
            if (!$update || empty($update->backup_path)) {
                return new WP_Error('no_backup', 'No backup found for rollback');
            }
            
            $backup_data = json_decode($update->backup_path, true);
            $backup = is_array($backup_data) ? $backup_data : ['path' => $update->backup_path];
        }

        self::load_plugin_functions();
        if (!empty($backup['plugin_path'])) {
            $plugin_path = $backup['plugin_path'];
        }
        $plugin_path = $this->resolve_plugin_path($plugin_path);
        if (!$plugin_path) {
            return new WP_Error('plugin_unknown', 'Could not tell which plugin to roll back.');
        }
        $was_active = isset($backup['was_active']) ? (bool) $backup['was_active'] : is_plugin_active($plugin_path);
        
        $copy = isset($backup['path']) ? (string) $backup['path'] : '';
        $backup_path = $this->find_backup_file($copy);
        $dir_backup = $backup_path === '' ? $this->find_backup_file($copy . '_dir') : ''; // sites without ZipArchive
        if ($backup_path === '' && ($dir_backup === '' || !is_dir($dir_backup))) {
            return new WP_Error('backup_missing', 'The copy taken before the update was not found.');
        }
        if ($backup_path !== '' && !class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive is required to roll back.');
        }

        // Unpack the copy in a temporary folder first. Only when that worked is the
        // plugin swapped for it, so a damaged copy or a full disk leaves the plugin as it is.
        $temp = $this->rollback_temp_dir();
        $stage = $temp . '/stage';
        if ($temp === '' || !wp_mkdir_p($stage)) {
            if ($temp !== '') $this->delete_directory($temp);
            return new WP_Error('rollback_failed', 'Could not write to the uploads folder (check file permissions). The plugin was left as it is.');
        }
        if ($backup_path !== '') {
            $zip = new ZipArchive();
            $ok = $zip->open($backup_path) === true;
            if ($ok) {
                $ok = $zip->extractTo($stage);
                $zip->close();
            }
        } else {
            $ok = $this->copy_directory($dir_backup, $stage);
        }
        if (!$ok) {
            $this->delete_directory($temp);
            return new WP_Error('rollback_failed', 'The copy taken before the update could not be unpacked (damaged file, or not enough disk space). The plugin was left as it is.');
        }
        if (!is_file($stage . '/' . basename($plugin_path))) {
            $this->delete_directory($temp);
            return new WP_Error('rollback_failed', 'The copy taken before the update does not contain the plugin. The plugin was left as it is.');
        }

        if (is_plugin_active($plugin_path)) {
            deactivate_plugins($plugin_path, true);
        }
        $swapped = $this->swap_in($stage, $plugin_path, $temp);
        $this->delete_directory($temp);
        if (is_wp_error($swapped)) {
            $this->reactivate_if_needed($plugin_path, $was_active);
            return $swapped;
        }

        $this->reactivate_if_needed($plugin_path, $was_active);

        return ['rolled_back' => true, 'backup' => $backup];
    }

    /**
     * A new temporary folder for one rollback, inside SiteOpsly's private folder in
     * uploads (random folder name, no web access), never in the plugins folder.
     * Its own name is long and random too. Returns '' when it can't be made.
     */
    private function rollback_temp_dir() {
        $dir = SiteOpsly_Backup_Manager::storage_dir('rollback') . '/' . time() . '-' . strtolower(wp_generate_password(32, false, false));
        return SiteOpsly_Backup_Manager::protect_dir($dir) ? $dir : '';
    }

    /**
     * Move a folder: a rename when both places are on the same disk, otherwise a
     * copy and then a delete (uploads can sit on another disk than the plugins folder).
     */
    private function move_folder($from, $to) {
        if (SiteOpsly_Paths::files()->move($from, $to)) {
            return true;
        }
        if (!$this->copy_directory($from, $to)) {
            $this->delete_directory($to);
            return false;
        }
        $this->delete_directory($from);
        return true;
    }

    /**
     * Replace the plugin with the unpacked copy in $stage: a folder plugin by
     * moving folders (the old one waits in $temp until the new one is in place),
     * a single-file plugin by copying its file.
     */
    private function swap_in($stage, $plugin_path, $temp) {
        if (strpos($plugin_path, '/') === false) {
            $file = $stage . '/' . basename($plugin_path);
            if (!is_file($file) || !SiteOpsly_Paths::files()->copy($file, SiteOpsly_Paths::plugin_file($plugin_path), true)) {
                return new WP_Error('rollback_failed', 'The copy could not be put back (check file permissions).');
            }
            return true;
        }
        $slug = dirname($plugin_path);
        $target = SiteOpsly_Paths::plugin_file($slug);
        $aside = '';
        if (is_dir($target)) {
            $aside = $temp . '/old-' . $slug;
            if (!$this->move_folder($target, $aside)) {
                return new WP_Error('rollback_failed', 'The plugin folder could not be replaced (check file permissions). The plugin was left as it is.');
            }
        }
        if (!$this->move_folder($stage, $target)) {
            if ($aside !== '') {
                $this->move_folder($aside, $target); // put the plugin back as it was
            }
            return new WP_Error('rollback_failed', 'The copy could not be put in place (check file permissions). The plugin was left as it is.');
        }
        return true;
    }

    /**
     * Daily: temporary folders a rollback leaves when PHP is stopped halfway (a
     * rollback takes seconds, so only ones over an hour old). A plugin that was
     * moved aside goes back to its folder if that is empty; everything else in
     * the temporary folder is deleted.
     */
    public function sweep_rollback_leftovers() {
        $root = SiteOpsly_Backup_Manager::storage_dir('rollback');
        $cutoff = time() - HOUR_IN_SECONDS;
        foreach ((array) glob($root . '/*', GLOB_ONLYDIR) as $temp) {
            if (!preg_match('/^(\d+)-[a-z0-9]{32}$/', basename($temp), $m) || (int) $m[1] >= $cutoff) {
                continue;
            }
            foreach ((array) glob($temp . '/old-*', GLOB_ONLYDIR) as $aside) {
                $slug = substr(basename($aside), 4);
                $target = SiteOpsly_Paths::plugin_file($slug);
                if ($slug !== '' && validate_file($slug) === 0 && !file_exists($target) && $this->move_folder($aside, $target)) {
                    siteopsly_log('A rollback of ' . $slug . ' was stopped halfway; the plugin was put back as it was (turn it on again under Plugins if needed).');
                }
            }
            $this->delete_directory($temp);
        }
    }

    /**
     * Turn the plugin back on if it was on before the update. WordPress keeps the plugin
     * list from just after the update in its cache, where the rolled-back plugin may be
     * missing, and activate_plugin() would refuse it; so the cache is cleared first.
     */
    private function reactivate_if_needed($plugin_path, $was_active) {
        wp_clean_plugins_cache(false);
        if ($was_active && file_exists(SiteOpsly_Paths::plugin_file($plugin_path))) {
            $result = activate_plugin($plugin_path);
            if (is_wp_error($result)) {
                siteopsly_log('Rollback: could not turn ' . $plugin_path . ' back on: ' . $result->get_error_message());
            }
        }
    }

    /** "folder/file.php" for a plugin given as that path or (older records) as its folder name. */
    private function resolve_plugin_path($plugin) {
        $plugins = get_plugins();
        if (isset($plugins[$plugin])) {
            return $plugin;
        }
        foreach (array_keys($plugins) as $path) {
            if (dirname($path) === $plugin || basename($path, '.php') === $plugin) {
                return $path;
            }
        }
        return strpos($plugin, '/') !== false ? $plugin : '';
    }

    /** The copy on disk; copies made before 1.0.72 were moved into the private folder. */
    private function find_backup_file($path) {
        if ($path === '' || $path === '_dir') {
            return '';
        }
        if (file_exists($path)) {
            return $path;
        }
        foreach (['updates', 'backups'] as $sub) {
            $moved = SiteOpsly_Backup_Manager::storage_dir($sub) . '/' . basename($path);
            if (file_exists($moved)) {
                return $moved;
            }
        }
        return '';
    }

    /** get_plugins(), is_plugin_active(), activate_plugin(), deactivate_plugins() outside WP admin (cron). */
    private static function load_plugin_functions() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
    }
    
    /**
     * Rollback a plugin to a specific version (from update history)
     */
    public function rollback_plugin($update_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'siteopsly_updates';
        
        $update = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id = %d",
            $table,
            $update_id
        ));
        
        if (!$update) {
            return new WP_Error('update_not_found', 'Update record not found');
        }
        
        return $this->trigger_rollback($update_id, $update->plugin_slug);
    }
    
    /**
     * Delete directory recursively
     */
    private function delete_directory($dir) {
        if (!is_dir($dir)) return false;
        
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path) && !is_link($path)) {
                $this->delete_directory($path);
            } else {
                wp_delete_file($path); // a symlink: only the link goes, never what it points to
            }
        }
        
        return rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes the plugin's own update copy folder
    }
    
    /** Keep the newest 5 pre-update copies of this plugin (named "<folder or file>_<date>-<random>.zip"). */
    private function cleanup_old_backups($plugin_path) {
        $dir = $this->get_plugin_directory($plugin_path);
        if (!$dir) {
            return;
        }
        $pattern = '/^' . preg_quote(basename($dir), '/') . '_\d{4}-\d{2}-\d{2}-\d{6}(-[a-z0-9]{12})?\.zip$/';
        $backups = array_values(array_filter((array) glob($this->backup_dir() . '/*.zip'), function ($file) use ($pattern) {
            return (bool) preg_match($pattern, basename($file));
        }));
        if (count($backups) <= 5) {
            return;
        }
        usort($backups, fn($a, $b) => filemtime($a) - filemtime($b));
        foreach (array_slice($backups, 0, count($backups) - 5) as $file) {
            wp_delete_file($file);
        }
    }

    /**
     * Get update history
     */
    public function get_update_history($limit = 20) {
        global $wpdb;
        $table = $wpdb->prefix . 'siteopsly_updates';
        
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return [];
        }
        
        return $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i ORDER BY started_at DESC LIMIT %d', $table, (int) $limit),
            ARRAY_A
        );
    }
    
    /**
     * Push update event to SaaS cloud
     */
    private function sync_update_to_cloud($phase, $data) {
        $cloud = SiteOpsly_Cloud_Sync::get_instance();
        $site_id = $cloud->get_site_id();
        $connection_key = get_option('siteopsly_connection_key');
        
        if (!$site_id || !$connection_key) return;
        
        if ($phase === 'start') {
            // Create new update record on SaaS
            wp_remote_post($cloud->get_cloud_url() . '/api/sites/update-record/' . $site_id, [
                'timeout' => 10,
                'headers' => [
                    'X-SiteOpsly-Key' => $connection_key,
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode($data),
            ]);
        } elseif ($phase === 'complete') {
            // Update existing record on SaaS (POST, not PATCH — WordPress doesn't support PATCH)
            wp_remote_post($cloud->get_cloud_url() . '/api/sites/update-record/' . $site_id . '/' . (isset($data['localId']) ? $data['localId'] : '0'), [
                'timeout' => 10,
                'headers' => [
                    'X-SiteOpsly-Key' => $connection_key,
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode($data),
            ]);
        }
    }
}
