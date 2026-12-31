<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * File check: notices added, changed and deleted files in WordPress core
 * (wp-admin, wp-includes), plugins and themes, by comparing each file's MD5
 * hash with a baseline kept in an option. Updates done through WordPress
 * become the new baseline right away.
 */

class SiteOpsly_File_Integrity {
    
    const OPTION_PREFIX = 'siteopsly_fim_';
    const SNAPSHOT_OPTION = 'siteopsly_fim_snapshot';
    const ALERT_OPTION = 'siteopsly_fim_alerts';
    
    // Folders to monitor. The keys are labels used in stored snapshots and
    // alerts; disk_path() maps each to the real folder (plugins and themes can
    // live outside ABSPATH/wp-content).
    const MONITOR_PATHS = [
        'wp-admin/' => 'wordpress',
        'wp-includes/' => 'wordpress',
        'wp-content/plugins/' => 'plugins',
        'wp-content/themes/' => 'themes',
    ];
    
    // File extensions to monitor
    const MONITOR_EXTENSIONS = ['php', 'js', 'css', 'html', 'htaccess', 'txt'];
    
    
    // Safety cap across all folders. The old 500-per-folder cap left most of
    // WordPress core out of the snapshot, so every later check reported those
    // files as "added".
    const MAX_FILES_TOTAL = 30000;

    /** Baseline format: 2 = complete baseline (1.0.53), 3 = plugins and themes found wherever they are (1.0.72). */
    const FIM_VERSION = 3;

    /** Real folder for each MONITOR_PATHS label. */
    private static function disk_roots() {
        $norm = function ($dir) {
            return trailingslashit(str_replace('\\', '/', $dir));
        };
        return [
            'wp-admin/' => $norm(ABSPATH . 'wp-admin'),
            'wp-includes/' => $norm(ABSPATH . WPINC),
            'wp-content/plugins/' => $norm(SiteOpsly_Paths::plugins_dir()),
            'wp-content/themes/' => $norm(get_theme_root()),
        ];
    }

    /** Disk path for a snapshot key such as "wp-content/plugins/akismet/akismet.php". */
    private static function disk_path($key) {
        foreach (self::disk_roots() as $label => $dir) {
            if (strpos($key, $label) === 0) {
                return $dir . substr($key, strlen($label));
            }
        }
        return ''; // not one of the monitored folders
    }

    /** Snapshot key for a file found under one of the monitored folders. */
    private static function key_for($file) {
        $file = str_replace('\\', '/', $file);
        foreach (self::disk_roots() as $label => $dir) {
            if (strpos($file, $dir) === 0) {
                return $label . substr($file, strlen($dir));
            }
        }
        return '';
    }
    
    /**
     * Take a snapshot of current file hashes
     */
    public function take_snapshot($force = false) {
        $existing = get_option(self::SNAPSHOT_OPTION, []);
        $hashes = [];
        $total = 0;
        
        foreach (self::MONITOR_PATHS as $path => $type) {
            $full_path = self::disk_path($path);
            if (!is_dir($full_path)) {
                continue;
            }
            
            $files = $this->get_files_to_monitor($full_path);

            
            foreach ($files as $file) {
                if ($total >= self::MAX_FILES_TOTAL) {
                    break;
                }
                
                $relative = self::key_for($file);
                $hash = md5_file($file);

                if ($hash !== false && $relative !== '') {
                    $hashes[$relative] = [
                        'hash' => $hash,
                        'mtime' => filemtime($file),
                        'size' => filesize($file),
                        'type' => $type
                    ];
                }
                
                $total++;
            }
        }

        $new_files = 0;
        $modified_files = 0;
        $deleted_files = 0;

        foreach ($hashes as $relative => $data) {
            if (!isset($existing[$relative])) {
                $new_files++;
                continue;
            }

            if ((isset($existing[$relative]['hash']) ? $existing[$relative]['hash'] : null) !== $data['hash']) {
                $modified_files++;
            }
        }

        foreach ($existing as $relative => $data) {
            if (!isset($hashes[$relative])) {
                $deleted_files++;
            }
        }
        
        update_option(self::SNAPSHOT_OPTION, $hashes, false);
        update_option('siteopsly_fim_version', self::FIM_VERSION, true); // small, read on every request
        
        return [
            'files_hashed' => count($hashes),
            'new_files' => $new_files,
            'modified_files' => $modified_files,
            'deleted_files' => $deleted_files,
            'timestamp' => time()
        ];
    }
    
    /**
     * Check files against snapshot
     */
    public function check_integrity($quick = true) {
        $snapshot = get_option(self::SNAPSHOT_OPTION, []);
        
        if (empty($snapshot)) {
            return ['status' => 'no_snapshot', 'message' => 'No baseline snapshot exists. Run a scan first.'];
        }
        
        $changes = [
            'added' => [],
            'modified' => [],
            'deleted' => []
        ];
        
        $checked = 0;
        $start_time = time();
        $max_time = $quick ? 30 : 120; // 30s for quick, 2min for full
        
        foreach (self::MONITOR_PATHS as $path => $type) {
            $full_path = self::disk_path($path);
            if (!is_dir($full_path)) {
                continue;
            }
            
            // Check timeout
            if (time() - $start_time >= $max_time) {
                break; // Stop gracefully
            }
            
            $files = $this->get_files_to_monitor($full_path);
            
            foreach ($files as $file) {
                
                if (time() - $start_time >= $max_time) {
                    break 2;
                }
                
                $relative = self::key_for($file);
                if ($relative === '') {
                    continue;
                }

                if (!isset($snapshot[$relative])) {
                    // New file
                    $changes['added'][] = [
                        'file' => $relative,
                        'type' => $type,
                        'size' => filesize($file),
                        'mtime' => filemtime($file)
                    ];
                } else {
                    // Check hash
                    $current_hash = md5_file($file);
                    if ($current_hash !== $snapshot[$relative]['hash']) {
                        $changes['modified'][] = [
                            'file' => $relative,
                            'type' => $type,
                            'old_hash' => $snapshot[$relative]['hash'],
                            'new_hash' => $current_hash,
                            'mtime' => filemtime($file)
                        ];
                    }
                    $checked++;
                }
            }
        }
        
        // Check for deleted files
        foreach ($snapshot as $relative => $data) {
            $disk = self::disk_path($relative);
            if ($disk !== '' && !file_exists($disk)) {
                $changes['deleted'][] = [
                    'file' => $relative,
                    'type' => $data['type'],
                    'last_hash' => $data['hash']
                ];
            }
        }
        
        // Store alerts
        $total_changes = count($changes['added']) + count($changes['modified']) + count($changes['deleted']);
        if ($total_changes > 0) {
            $this->store_alerts($changes);
        }
        
        return [
            'status' => $total_changes > 0 ? 'changes_found' : 'clean',
            'checked' => $checked,
            'changes' => $changes,
            'scan_time' => time() - $start_time
        ];
    }
    
    /**
     * Get list of files to monitor
     */
    private function get_files_to_monitor($base_path) {
        $files = [];
        
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base_path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }
            
            $ext = strtolower($file->getExtension());
            if (!in_array($ext, self::MONITOR_EXTENSIONS)) {
                continue;
            }
            
            // Skip common non-critical paths
            $path = $file->getPathname();
            if (strpos($path, '/node_modules/') !== false ||
                strpos($path, '/vendor/') !== false ||
                strpos($path, '/cache/') !== false ||
                strpos($path, '/logs/') !== false) {
                continue;
            }
            
            $files[] = $path;
        }
        
        return $files;
    }
    
    /**
     * Store alerts for admin review
     */
    private function store_alerts($changes) {
        $existing = get_option(self::ALERT_OPTION, []);
        
        $alert = [
            'timestamp' => time(),
            'changes' => $changes
        ];
        
        // Keep last 10 alerts
        array_unshift($existing, $alert);
        $existing = array_slice($existing, 0, 10);
        
        update_option(self::ALERT_OPTION, $existing, false);
    }

    /**
     * Get stored alerts
     */
    public function get_alerts($limit = 10) {
        $alerts = get_option(self::ALERT_OPTION, []);
        return array_slice($alerts, 0, $limit);
    }
    
    /**
     * Clear alerts
     */
    public function clear_alerts() {
        delete_option(self::ALERT_OPTION);
        return true;
    }

    /**
     * Count the current monitored files on disk.
     */
    public function get_current_file_count() {
        $count = 0;

        foreach (self::MONITOR_PATHS as $path => $type) {
            $full_path = self::disk_path($path);
            if (!is_dir($full_path)) {
                continue;
            }

            $files = $this->get_files_to_monitor($full_path);
            $count += count($files);
        }

        return $count;
    }
    
    /**
     * Get scan statistics
     */
    public function get_stats() {
        $snapshot = get_option(self::SNAPSHOT_OPTION, []);
        $alerts = get_option(self::ALERT_OPTION, []);
        $current_files = $this->get_current_file_count();
        
        $last_alert = !empty($alerts) ? $alerts[0] : null;
        
        return [
            'baseline_files' => count($snapshot),
            'current_files' => $current_files,
            'baseline_age' => !empty($snapshot) ? (time() - max(array_column($snapshot, 'mtime'))) : null,
            'alerts_count' => count($alerts),
            'last_alert' => $last_alert
        ];
    }
    /**
     * Accept the current files under the given folders as the new normal.
     * Used right after WordPress updates or installs something, so a routine
     * update isn't reported as hundreds of changed files.
     *
     * @param string[] $prefixes Snapshot keys, e.g. "wp-content/plugins/akismet/" (see disk_path()).
     */
    public function rebaseline_paths(array $prefixes) {
        $prefixes = array_values(array_filter(array_unique($prefixes)));
        if (empty($prefixes)) {
            return 0;
        }
        $snapshot = get_option(self::SNAPSHOT_OPTION, []);
        if (empty($snapshot)) {
            return 0; // no baseline yet; the first full snapshot will include everything
        }

        foreach (array_keys($snapshot) as $relative) {
            foreach ($prefixes as $prefix) {
                if (strpos($relative, $prefix) === 0) {
                    unset($snapshot[$relative]);
                    break;
                }
            }
        }

        $added = 0;
        foreach ($prefixes as $prefix) {
            $full = self::disk_path($prefix);
            if (!is_dir($full)) {
                continue; // removed: its entries are gone from the baseline now
            }
            $type = 'plugins';
            foreach (self::MONITOR_PATHS as $path => $t) {
                if (strpos($prefix, $path) === 0) {
                    $type = $t;
                    break;
                }
            }
            foreach ($this->get_files_to_monitor($full) as $file) {
                if (count($snapshot) >= self::MAX_FILES_TOTAL) {
                    break 2;
                }
                $hash = md5_file($file);
                $key = self::key_for($file);
                if ($hash === false || $key === '') {
                    continue;
                }
                $snapshot[$key] = [
                    'hash' => $hash,
                    'mtime' => filemtime($file),
                    'size' => filesize($file),
                    'type' => $type,
                ];
                $added++;
            }
        }

        update_option(self::SNAPSHOT_OPTION, $snapshot, false);
        return $added;
    }

    /**
     * upgrader_process_complete: re-baseline exactly what was updated or installed.
     */
    public function on_upgrade($upgrader, $hook_extra) {
        $type = isset($hook_extra['type']) ? $hook_extra['type'] : '';
        $prefixes = [];

        if ($type === 'core') {
            $prefixes = ['wp-admin/', 'wp-includes/'];
        } elseif ($type === 'plugin') {
            $files = [];
            if (!empty($hook_extra['plugins']) && is_array($hook_extra['plugins'])) {
                $files = $hook_extra['plugins'];
            } elseif (!empty($hook_extra['plugin'])) {
                $files = [$hook_extra['plugin']];
            }
            foreach ($files as $f) {
                $dir = dirname($f);
                if ($dir !== '.') {
                    $prefixes[] = 'wp-content/plugins/' . $dir . '/';
                }
            }
            // Fresh install: WordPress reports the folder it created.
            if (empty($prefixes) && is_object($upgrader) && !empty($upgrader->result['destination_name'])) {
                $prefixes[] = 'wp-content/plugins/' . $upgrader->result['destination_name'] . '/';
            }
        } elseif ($type === 'theme') {
            $themes = [];
            if (!empty($hook_extra['themes']) && is_array($hook_extra['themes'])) {
                $themes = $hook_extra['themes'];
            } elseif (!empty($hook_extra['theme'])) {
                $themes = [$hook_extra['theme']];
            }
            foreach ($themes as $t) {
                $prefixes[] = 'wp-content/themes/' . $t . '/';
            }
            if (empty($prefixes) && is_object($upgrader) && !empty($upgrader->result['destination_name'])) {
                $prefixes[] = 'wp-content/themes/' . $upgrader->result['destination_name'] . '/';
            }
        }

        if (!empty($prefixes)) {
            $this->rebaseline_paths($prefixes);
        }
    }

    /** deleted_plugin: drop the plugin's files from the baseline. */
    public function on_deleted_plugin($plugin_file, $deleted = true) {
        $dir = dirname((string) $plugin_file);
        if ($deleted && $dir !== '.') {
            $this->rebaseline_paths(['wp-content/plugins/' . $dir . '/']);
        }
    }

    /** deleted_theme: drop the theme's files from the baseline. */
    public function on_deleted_theme($stylesheet, $deleted = true) {
        if ($deleted && $stylesheet) {
            $this->rebaseline_paths(['wp-content/themes/' . $stylesheet . '/']);
        }
    }

    /**
     * One-time fix for sites with a snapshot from versions before 1.0.53:
     * take a complete baseline and clear the false "added"/"changed" alerts
     * the old 500-file limit produced.
     */
    public function rebuild_baseline() {
        $this->take_snapshot(true);
        $this->clear_alerts();
    }

    /**
     * Baselines from before 1.0.72 only looked for plugins and themes under
     * ABSPATH/wp-content. Where they live elsewhere, the baseline has none of
     * their files: add them once, so the next check doesn't list them all as
     * new. Files already in the baseline keep their old hashes, so real
     * changes are still found.
     */
    public function add_missing_folders() {
        // Marked done first: if PHP is stopped halfway this doesn't start over on
        // every cron run (the worst case is a one-time list of "new" files).
        update_option('siteopsly_fim_version', self::FIM_VERSION, true);
        $snapshot = get_option(self::SNAPSHOT_OPTION, []);
        $missing = [];
        foreach (['wp-content/plugins/', 'wp-content/themes/'] as $label) {
            $found = false;
            foreach (array_keys((array) $snapshot) as $key) {
                if (strpos($key, $label) === 0) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missing[] = $label;
            }
        }
        if ($missing) {
            $this->rebaseline_paths($missing);
        }
    }
}
