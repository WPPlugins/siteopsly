<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Risk Engine: scores plugins and themes from what the site knows locally
 * (update available, file age, parent theme) plus WordPress.org details
 * when the admin has turned those checks on. On a connected site the
 * Plugins page shows SiteOpsly's score and vulnerability counts instead.
 */

class SiteOpsly_Risk_Engine {

    /**
     * Disk path of another installed plugin's file. Plugin paths from
     * get_plugins() ("folder/file.php") are relative to the plugins folder,
     * the same way WordPress core resolves them.
     */
    private static function installed_plugin_file($relative) {
        return SiteOpsly_Paths::plugin_file($relative);
    }

    
    private $abandoned_cache = [];
    
    /**
     * Analyze all themes and assign risk scores
     * Same logic as plugins but with theme-specific risk factors
     */
    public function analyze_themes($themes) {
        $results = [];
        foreach ($themes as $theme) {
            $results[] = array_merge($theme, $this->analyze_theme_local($theme));
        }
        
        // Sort by risk score descending
        usort($results, function($a, $b) {
            return $b['risk_score'] <=> $a['risk_score'];
        });
        
        return $results;
    }
    
    /**
     * Theme risk from local and WordPress.org data
     */
    private function analyze_theme_local($theme) {
        $risk_score = 0;
        $risk_factors = [];
        $risk_level = 'low';
        
        // Factor 1: Abandoned (no updates in 2+ years)
        if ($this->is_theme_abandoned($theme)) {
            $risk_score += 40;
            $risk_factors[] = 'Theme appears abandoned (no updates in 2+ years)';
        }
        
        // Factor 2: Outdated (no updates in 6+ months)
        if ($this->is_theme_outdated($theme)) {
            $risk_score += 15;
            $risk_factors[] = 'Theme has not been updated in 6+ months';
        }
        
        // Factor 3: Incompatible with current WordPress version
        if (!empty($theme['tested'])) {
            $wp_version = get_bloginfo('version');
            if (version_compare($theme['tested'], $wp_version, '<')) {
                $risk_score += 20;
                $risk_factors[] = 'Not tested with current WordPress version';
            }
        }
        
        // Factor 4: Update available
        if (!empty($theme['update_available'])) {
            $risk_score += 10;
            $risk_factors[] = 'Update available but not installed';
        }
        
        // Factor 5: Commercial theme with no wporg data = can't verify security
        if (!empty($theme['is_commercial'])) {
            $risk_score += 10;
            $risk_factors[] = 'Commercial theme — cannot verify security via WordPress.org';
        }
        
        // Factor 6: Parent theme abandoned/missing
        if (!empty($theme['is_child']) && !empty($theme['parent_theme'])) {
            $parent = wp_get_theme($theme['parent_theme']);
            if (!$parent->exists()) {
                $risk_score += 25;
                $risk_factors[] = 'Parent theme missing or not installed';
            }
        }
        
        // Factor 7: Very low adoption
        if (!empty($theme['active_installs']) && $theme['active_installs'] > 0 && $theme['active_installs'] < 100) {
            $risk_score += 5;
            $risk_factors[] = 'Very low active installations';
        }
        
        // Determine risk level
        if ($risk_score >= 60) {
            $risk_level = 'critical';
        } elseif ($risk_score >= 40) {
            $risk_level = 'high';
        } elseif ($risk_score >= 20) {
            $risk_level = 'medium';
        } else {
            $risk_level = 'low';
        }
        
        return [
            'risk_score' => $risk_score,
            'risk_level' => $risk_level,
            'risk_factors' => $risk_factors,
            'abandoned' => $this->is_theme_abandoned($theme),
            'vulnerability_count' => 0,
            'vulnerabilities' => [],
            'outdated' => $this->is_theme_outdated($theme),
            'recommendation' => $this->get_basic_recommendation($risk_level),
        ];
    }
    
    /**
     * Check if theme is abandoned
     */
    private function is_theme_abandoned($theme) {
        $last_updated = isset($theme['last_updated']) ? $theme['last_updated'] : null;
        if (!$last_updated) return !empty($theme['is_commercial']); // Can't verify commercial
        
        $last_update_time = is_numeric($last_updated) ? $last_updated : strtotime($last_updated);
        return $last_update_time < strtotime('-2 years');
    }
    
    /**
     * Check if theme is outdated
     */
    private function is_theme_outdated($theme) {
        $last_updated = isset($theme['last_updated']) ? $theme['last_updated'] : null;
        if (!$last_updated) return false;
        
        $last_update_time = is_numeric($last_updated) ? $last_updated : strtotime($last_updated);
        return $last_update_time < strtotime('-6 months');
    }

    /**
     * Analyze all plugins and assign risk scores
     */
    public function analyze_plugins($plugins) {
        $results = [];
        foreach ($plugins as $plugin) {
            $results[] = array_merge($plugin, $this->analyze_plugin_local($plugin));
        }
        
        // Sort by risk score descending
        usort($results, function($a, $b) {
            return $b['risk_score'] <=> $a['risk_score'];
        });
        
        return $results;
    }
    
    /**
     * Plugin risk from local and WordPress.org data (when those checks are on).
     * Vulnerability data comes from SiteOpsly and is shown by the Plugins page.
     */
    private function analyze_plugin_local($plugin) {
        $risk_score = 0;
        $risk_factors = [];
        $risk_level = 'low';
        $health_factors = [];
        
        // === Factor 1: Abandoned (no updates in 2+ years) ===
        if ($this->is_abandoned($plugin)) {
            $risk_score += 40;
            $risk_factors[] = '⚠️ Plugin appears abandoned (no updates in 2+ years)';
        } else {
            $health_factors[] = '✓ Recently maintained';
        }
        
        // === Factor 2: Outdated (no updates in 6+ months) ===
        if ($this->is_outdated($plugin)) {
            $risk_score += 15;
            $risk_factors[] = '⚠️ Plugin has not been updated in 6+ months';
        } else {
            $health_factors[] = '✓ Up to date';
        }
        
        // === Factor 3: Incompatible with current WordPress version ===
        if (!empty($plugin['tested'])) {
            $wp_version = get_bloginfo('version');
            if (version_compare($plugin['tested'], $wp_version, '<')) {
                $risk_score += 20;
                $risk_factors[] = '⚠️ Not tested with current WordPress version';
            } else {
                $health_factors[] = '✓ Compatible with WordPress ' . substr($wp_version, 0, 3);
            }
        }
        
        // === Factor 4: Requires PHP newer than server ===
        if (!empty($plugin['requires_php'])) {
            if (version_compare($plugin['requires_php'], PHP_VERSION, '>')) {
                $risk_score += 25;
                $risk_factors[] = '⚠️ Requires PHP ' . esc_html($plugin['requires_php']) . ' but server runs ' . PHP_VERSION;
            } else {
                $health_factors[] = '✓ PHP compatible';
            }
        }
        
        // === Factor 5: Update available ===
        if (!empty($plugin['update_available'])) {
            $risk_score += 10;
            $risk_factors[] = '⚠️ Update available but not installed';
        } else {
            $health_factors[] = '✓ No pending updates';
        }
        
        // === Factor 6: Very low adoption ===
        if (!empty($plugin['active_installs']) && $plugin['active_installs'] > 0 && $plugin['active_installs'] < 100) {
            $risk_score += 5;
            $risk_factors[] = '⚠️ Very low active installations';
        } elseif (!empty($plugin['active_installs']) && $plugin['active_installs'] >= 10000) {
            $health_factors[] = '✓ Widely used (' . number_format($plugin['active_installs']) . '+ sites)';
        }
        
        // === Factor 7: Low rating ===
        if (!empty($plugin['rating']) && $plugin['rating'] > 0 && $plugin['rating'] < 3 && !empty($plugin['num_ratings']) && $plugin['num_ratings'] > 100) {
            $risk_score += 10;
            $risk_factors[] = '⚠️ Low WordPress.org rating';
        } elseif (!empty($plugin['rating']) && $plugin['rating'] >= 4 && !empty($plugin['num_ratings']) && $plugin['num_ratings'] > 50) {
            $health_factors[] = '✓ Highly rated';
        }
        
        // === Factor 8: Plugin file age (additional signal) ===
        if (!empty($plugin['path'])) {
            $plugin_file = self::installed_plugin_file($plugin['path']);
            if (file_exists($plugin_file)) {
                $mtime = filemtime($plugin_file);
                // Skip pre-2000 timestamps (deployment artifacts, not real ages)
                if ($mtime > strtotime('2000-01-01')) {
                    $file_age_days = (time() - $mtime) / 86400;
                    if ($file_age_days > 730) {
                        $risk_score += 10;
                        $risk_factors[] = '⚠️ Plugin files are very old (' . round($file_age_days / 365, 1) . ' years)';
                    } elseif ($file_age_days < 90) {
                        $health_factors[] = '✓ Recently updated files';
                    }
                }
            }
        }
        
        // === Factor 9: Author track record ===
        if (!empty($plugin['author'])) {
            $author_lower = strtolower($plugin['author']);
            $trusted = ['automattic', 'wordpress.org', 'the wordpress contributors', 'wordpress performance team', 'wordpress.org plugin review team'];
            if (in_array(trim(wp_strip_all_tags($author_lower)), $trusted, true)) {
                $health_factors[] = '✓ Trusted author';
            } elseif (strlen($plugin['author']) < 5 || strpos($author_lower, 'unknown') !== false) {
                $risk_score += 5;
                $risk_factors[] = '⚠️ Unknown or anonymous author';
            }
        }
        
        // === Factor 10: Code patterns (basic heuristics) ===
        if (!empty($plugin['path'])) {
            $plugin_dir = dirname(self::installed_plugin_file($plugin['path']));
            if (is_dir($plugin_dir)) {
                // Check for eval() or base64_decode patterns
                $has_suspicious = $this->scan_for_suspicious_code($plugin_dir);
                if ($has_suspicious) {
                    $risk_score += 30;
                    $risk_factors[] = '⚠️ Suspicious code patterns detected';
                }
                
                // Check for recent changelog
                $changelog_files = ['CHANGELOG.md', 'changelog.txt', 'readme.txt'];
                $has_changelog = false;
                foreach ($changelog_files as $clf) {
                    if (file_exists($plugin_dir . '/' . $clf)) {
                        $has_changelog = true;
                        break;
                    }
                }
                if ($has_changelog) {
                    $health_factors[] = '✓ Maintains changelog';
                }
            }
        }
        
        
        // Determine risk level
        if ($risk_score >= 60) {
            $risk_level = 'critical';
        } elseif ($risk_score >= 40) {
            $risk_level = 'high';
        } elseif ($risk_score >= 20) {
            $risk_level = 'medium';
        } else {
            $risk_level = 'low';
        }
        
        // Calculate health score (inverse of risk, 100 = perfect)
        $health_score = max(0, min(100, 100 - $risk_score));
        
        return [
            'risk_score' => $risk_score,
            'risk_level' => $risk_level,
            'health_score' => $health_score,
            'health_factors' => $health_factors,
            'risk_factors' => $risk_factors,
            'abandoned' => $this->is_abandoned($plugin),
            'vulnerability_count' => 0, // Unknown without SaaS
            'vulnerabilities' => [], // Not available locally
            'outdated' => $this->is_outdated($plugin),
            'recommendation' => $this->get_basic_recommendation($risk_level),
        ];
    }
    
    /**
     * Check if plugin is abandoned
     */
    private function is_abandoned($plugin) {
        $slug = isset($plugin['slug']) ? $plugin['slug'] : '';
        if (empty($slug)) return false;
        
        if (isset($this->abandoned_cache[$slug])) {
            return $this->abandoned_cache[$slug];
        }
        
        $last_updated = isset($plugin['last_updated']) ? $plugin['last_updated'] : null;

        // No WordPress.org date (checks off, or not a WordPress.org plugin): use the main file's age.
        // Pre-2000 timestamps are deployment artifacts, not real ages.
        if (!$last_updated && !empty($plugin['path'])) {
            $plugin_file = self::installed_plugin_file($plugin['path']);
            if (file_exists($plugin_file)) {
                $mtime = filemtime($plugin_file);
                if ($mtime > strtotime('2000-01-01')) {
                    $last_updated = gmdate('Y-m-d', $mtime);
                }
            }
        }
        
        if (!$last_updated) {
            $this->abandoned_cache[$slug] = false;
            return false;
        }
        
        $last_update_time = is_numeric($last_updated) ? $last_updated : strtotime($last_updated);
        $two_years_ago = strtotime('-2 years');
        
        $is_abandoned = $last_update_time < $two_years_ago;
        $this->abandoned_cache[$slug] = $is_abandoned;
        
        return $is_abandoned;
    }
    
    /**
     * Check if plugin is outdated
     */
    private function is_outdated($plugin) {
        $last_updated = isset($plugin['last_updated']) ? $plugin['last_updated'] : null;

        // No WordPress.org date: use the main file's age, as in is_abandoned().
        if (!$last_updated && !empty($plugin['path'])) {
            $plugin_file = self::installed_plugin_file($plugin['path']);
            if (file_exists($plugin_file)) {
                $mtime = filemtime($plugin_file);
                if ($mtime > strtotime('2000-01-01')) {
                    $last_updated = gmdate('Y-m-d', $mtime);
                }
            }
        }
        
        if (!$last_updated) return false;
        
        $last_update_time = is_numeric($last_updated) ? $last_updated : strtotime($last_updated);
        $six_months_ago = strtotime('-6 months');
        
        return $last_update_time < $six_months_ago;
    }
    
    /**
     * Get basic recommendation by risk level
     */
    private function get_basic_recommendation($risk_level) {
        switch ($risk_level) {
            case 'critical': return 'Replace immediately with a maintained alternative';
            case 'high': return 'Monitor closely; consider alternative';
            case 'medium': return 'Keep updated; evaluate alternatives periodically';
            default: return 'No action needed';
        }
    }
    
    /**
     * Look for code that hides and then runs code, the way malware and
     * backdoors do. Ordinary use of base64_decode(), eval-free templating or
     * file writes is NOT flagged: many well-known plugins use them for good
     * reasons. Basic heuristic, not a malware scan. Result cached per plugin
     * version, so files are read once, not on every page load.
     */
    private function scan_for_suspicious_code($plugin_dir) {
        $decoders = 'base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|rawurldecode|convert_uudecode';
        $input = '\$_(?:POST|GET|REQUEST|COOKIE|SERVER)\b';
        $suspicious_patterns = [
            '/\b(?:eval|assert)\s*\(\s*(?:' . $decoders . ')\s*\(/i',            // run decoded text
            '/\b(?:eval|assert)\s*\(\s*' . $input . '/i',                          // run text sent by a visitor
            '/\b(?:gzinflate|gzuncompress|gzdecode|str_rot13|strrev)\s*\(\s*base64_decode\s*\(/i', // classic obfuscation chains
            '/\bbase64_decode\s*\(\s*(?:str_rot13|strrev|gzinflate|gzuncompress)\s*\(/i',
            '/\b(?:shell_exec|passthru|system|exec|popen|proc_open)\s*\(\s*' . $input . '/i', // run a visitor's shell command
            '/\bcreate_function\s*\([^;]{0,200}' . $input . '/i',
            '/\bpreg_replace\s*\(\s*([\'"])(.)[^\'"]{0,200}?\2[a-zA-Z]*e[a-zA-Z]*\1\s*,/', // /e modifier runs the replacement as code
        ];

        $version = '';
        $main = glob(trailingslashit($plugin_dir) . '*.php') ?: [];
        foreach ($main as $f) {
            $headers = get_file_data($f, ['Version' => 'Version']);
            if (!empty($headers['Version'])) { $version = $headers['Version']; break; }
        }
        $cache_key = 'siteopsly_codescan_' . md5($plugin_dir . '|' . $version);
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return $cached === 'yes';
        }

        $found = false;
        $checked = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin_dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($checked >= 300) break;
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getSize() > 2 * MB_IN_BYTES) continue;
            $checked++;
            $content = @file_get_contents($file->getPathname()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads local plugin files
            if ($content === false) continue;
            foreach ($suspicious_patterns as $pattern) {
                if (preg_match($pattern, $content)) {
                    $found = true;
                    break 2;
                }
            }
        }
        set_transient($cache_key, $found ? 'yes' : 'no', WEEK_IN_SECONDS);
        return $found;
    }
}