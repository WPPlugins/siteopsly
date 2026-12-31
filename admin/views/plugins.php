<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Plugins Risk Analysis View
 */
if (!defined('ABSPATH')) exit;

$cloud_sync = SiteOpsly_Cloud_Sync::get_instance();
$is_cloud_connected = $cloud_sync->is_connected();
$enriched_plugins = $cloud_sync->get_enriched_plugins(); // [{slug, riskScore, riskLevel}]
$vuln_summary = $cloud_sync->get_vuln_summary(); // [{slug, vulnCount, unpatchedCount}]

// Build lookup maps from SaaS data
$enriched_map = [];
foreach ($enriched_plugins as $ep) {
    $enriched_map[$ep['slug']] = $ep;
}
$vuln_map = [];
foreach ($vuln_summary as $vs) {
    $vuln_map[$vs['slug']] = $vs;
}
$auto_update_plugins = get_site_option('auto_update_plugins', []);
if (!is_array($auto_update_plugins)) {
    $auto_update_plugins = [];
}
?>

<div class="siteopsly-wrap">
    <div class="siteopsly-header">
        <div class="siteopsly-brand">
            <div class="siteopsly-brand-mark">
                <?php siteopsly_the_icon(); ?>
            </div>
            <div class="siteopsly-brand-text">
                <h1>Plugin Risk</h1>
                <p class="subtitle">Plugin health and risk checks<?php
                    $siteopsly_last_sync = (int) get_option('siteopsly_last_cloud_sync', 0);
                    if ($is_cloud_connected) {
                        echo ' · ' . esc_html($siteopsly_last_sync
                            ? sprintf('SiteOpsly data from %s ago (syncs automatically)', human_time_diff($siteopsly_last_sync))
                            : 'First cloud sync is running in the background');
                    }
                ?></p>
            </div>
        </div>
        <?php siteopsly_help_link('vulnerabilities'); ?>
    </div>

    <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/wporg-checks.php'; ?>

    <!-- How It Works Banner -->
    <div class="data-source-banner">
        <div class="data-source-left">
            <span class="data-source-icon dashicons dashicons-chart-bar" aria-hidden="true"></span>
            <div>
                <strong>How Risk Scores Work</strong>
                <p>Risk scores (0–100) are calculated on this site, with no account needed. They flag abandoned plugins, old code and missing updates. With WordPress.org checks on, they also use each plugin's last release date, tested WordPress version and rating.</p>
            </div>
        </div>
        <div class="data-source-right">
            <?php if ($is_cloud_connected): ?>
                <span class="data-status connected">Connected</span>
                <p>You can see <strong>how many known security holes</strong> each plugin has. For the full breakdown — what the holes are, how serious they are, and how to fix them — visit your <a href="<?php echo esc_url($cloud_sync->get_dashboard_url()); ?>/dashboard/vulns" target="_blank" rel="noopener">SiteOpsly Dashboard →</a></p>
            <?php else: ?>
                <span class="data-status disconnected">Not Connected</span>
                <p>Connect to SiteOpsly (free for one site) to see <strong>known security vulnerabilities</strong> for each plugin. <a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-cloud')); ?>">Connect now →</a></p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Risk Legend -->
    <div class="risk-legend">
        <span class="risk-badge critical">Critical (60+)</span>
        <span class="risk-badge high">High (40-59)</span>
        <span class="risk-badge medium">Medium (20-39)</span>
        <span class="risk-badge low">Low (0-19)</span>
    </div>

    <!-- What You Get -->
    <div class="data-layers">
        <div class="layer-card layer-local">
            <div class="layer-icon dashicons dashicons-admin-home" aria-hidden="true"></div>
            <div class="layer-content">
                <strong>On this site</strong>
                <span class="layer-tag free-tag">No account needed</span>
                <ul>
                    <li><strong>Risk Score</strong> — 0–100 based on how healthy the plugin looks</li>
                    <li><strong>Abandoned?</strong> — No updates in 2+ years (danger sign; from WordPress.org when its checks are on, otherwise from the plugin's file dates)</li>
                    <li><strong>Compatible?</strong> — Tested with your WordPress &amp; PHP version (needs WordPress.org checks)</li>
                    <li><strong>Update needed?</strong> — A newer version is available</li>
                </ul>
            </div>
        </div>
        <div class="layer-card layer-cloud">
            <div class="layer-icon dashicons dashicons-cloud" aria-hidden="true"></div>
            <div class="layer-content">
                <strong>SiteOpsly</strong>
                <span class="layer-tag cloud-tag">Free for one site</span>

                <ul>
                    <li><strong>Vulnerability alerts</strong> matched to the versions you have installed (Wordfence Intelligence) <span class="in-plugin-tag">shown here</span></li>
                    <li><strong>Uptime checks</strong> every 5 minutes, with an email when the site goes down and comes back</li>
                    <li><strong>Offsite backups</strong>, encrypted (weekly on Free, daily on paid plans), to restore from the Backups page</li>
                </ul>
                <?php if ($is_cloud_connected): ?>
                    <a href="<?php echo esc_url($cloud_sync->get_dashboard_url()); ?>/dashboard/vulns" target="_blank" rel="noopener" class="button button-primary view-dashboard-btn">See the details in SiteOpsly &rarr;</a>
                <?php else: ?>
                    <p class="layer-note"><a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-cloud')); ?>">Connect for free</a> to check your plugins for known vulnerabilities.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Vulnerability banner (all plans) -->
    <?php
    $total_unpatched = 0;
    $unpatched_plugins = [];
    if ($is_cloud_connected) {
        foreach ($vuln_summary as $vs) {
            if (intval($vs['unpatchedCount']) > 0) {
                $total_unpatched += intval($vs['unpatchedCount']);
                $unpatched_plugins[] = $vs['slug'];
            }
        }
    }
    ?>
    <?php if ($is_cloud_connected && $total_unpatched > 0): ?>
    <div class="unpatched-alert-banner">
        <div class="unpatched-alert-icon dashicons dashicons-warning" aria-hidden="true"></div>
        <div class="unpatched-alert-content">
            <strong>Your site has <?php echo esc_html($total_unpatched); ?> unpatched vulnerabilit<?php echo $total_unpatched !== 1 ? 'ies' : 'y'; ?> across <?php echo esc_html(count($unpatched_plugins)); ?> plugin<?php echo count($unpatched_plugins) !== 1 ? 's' : ''; ?></strong>
            <p>These are security holes with <em>no fix available in your current version</em>. Your version IS affected. Upgrade or find an alternative immediately.</p>
            <a href="<?php echo esc_url($cloud_sync->get_dashboard_url()); ?>/dashboard/vulns" target="_blank" rel="noopener" class="button button-primary unpatched-alert-link">See the details in SiteOpsly &rarr;</a>
        </div>
    </div>
    <?php elseif ($is_cloud_connected && $total_unpatched === 0 && is_array($vuln_summary)): ?>
    <div class="unpatched-alert-banner unpatched-alert-safe">
        <div class="unpatched-alert-icon dashicons dashicons-yes-alt" aria-hidden="true"></div>
        <div class="unpatched-alert-content">
            <strong>All known vulnerabilities are patched in your current versions</strong>
            <p>No urgent action needed. Keep plugins updated to stay protected.</p>
        </div>
    </div>
    <?php elseif (!$is_cloud_connected): ?>
    <div class="unpatched-alert-banner unpatched-alert-unknown">
        <div class="unpatched-alert-icon dashicons dashicons-cloud" aria-hidden="true"></div>
        <div class="unpatched-alert-content">
            <strong>Are your plugins vulnerable?</strong>
            <p>Connect to SiteOpsly to check if your current versions have known security holes. <a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-cloud')); ?>">Connect now →</a></p>
        </div>
    </div>
    <?php endif; ?>

    <!-- Filter Controls -->
    <div class="filter-controls">
        <input type="text" id="plugin-search" placeholder="Search plugins..." class="search-input">
        <select id="risk-filter">
            <option value="">All Risk Levels</option>
            <option value="critical">Critical</option>
            <option value="high">High</option>
            <option value="medium">Medium</option>
            <option value="low">Low</option>
        </select>
        <button id="refresh-analysis" class="button">Refresh</button>
    </div>

    <!-- Plugins Table -->
    <table class="widefat plugins-table" id="plugins-table">
        <thead>
            <tr>
                <th>Plugin</th>
                <th>Version</th>
                <th>Status</th>
                <th>Health Score</th>
                <th>Status Details</th>
                <th>Recommendation</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($risk_results as $plugin): ?>
            <?php
            // Override risk score/level with SaaS-enriched data if available
            $slug = $plugin['slug'];
            $display_score = $plugin['risk_score'];
            $display_level = $plugin['risk_level'];
            $vuln_count = 0;
            $unpatched_count = 0;
            
            if ($is_cloud_connected && isset($enriched_map[$slug])) {
                $display_score = $enriched_map[$slug]['riskScore'];
                $display_level = strtolower($enriched_map[$slug]['riskLevel']);
            }
            if ($is_cloud_connected && isset($vuln_map[$slug])) {
                $vuln_count = intval($vuln_map[$slug]['vulnCount']);
                $unpatched_count = intval($vuln_map[$slug]['unpatchedCount']);
            }
            ?>
            <tr data-risk="<?php echo esc_attr($display_level); ?>">
                <td>
                    <strong><?php echo esc_html($plugin['name']); ?></strong>
                    <br><small class="plugin-slug"><?php echo esc_html($plugin['slug']); ?></small>
                </td>
                <td>
                    <?php echo esc_html($plugin['version']); ?>
                    <?php if ($plugin['update_available']): ?>
                    <br><small class="update-available">↻ Update available</small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($plugin['active']): ?>
                    <span class="status-badge active">Active</span>
                    <?php else: ?>
                    <span class="status-badge inactive">Inactive</span>
                    <?php endif; ?>
                </td>
                <td>
                    <div class="health-score-container">
                        <div class="health-score-circle health-score-<?php echo esc_attr($plugin['health_score'] >= 80 ? 'good' : ($plugin['health_score'] >= 50 ? 'fair' : 'poor')); ?>">
                            <span class="health-score-number"><?php echo esc_html($plugin['health_score']); ?></span>
                        </div>
                        <div class="health-score-details">
                            <?php if ($plugin['health_score'] >= 80): ?>
                                <span class="health-status good">Healthy</span>
                            <?php elseif ($plugin['health_score'] >= 50): ?>
                                <span class="health-status fair">Fair</span>
                            <?php else: ?>
                                <span class="health-status poor">At Risk</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </td>
                <td>
                    <!-- Health Factors (positive signals) -->
                    <?php if (!empty($plugin['health_factors'])): ?>
                    <ul class="health-factors">
                        <?php foreach ($plugin['health_factors'] as $factor): ?>
                        <li><?php echo esc_html($factor); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                    
                    <!-- Risk Factors (negative signals) -->
                    <?php if (!empty($plugin['risk_factors'])): ?>
                    <ul class="risk-factors">
                        <?php foreach ($plugin['risk_factors'] as $factor): ?>
                        <?php if (strpos($factor, '💡') === 0): ?>
                        <li class="cta-missing"><?php echo esc_html($factor); ?></li>
                        <?php else: ?>
                        <li><?php echo esc_html($factor); ?></li>
                        <?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                    <span class="no-issues">No issues detected</span>
                    <?php endif; ?>
                    
                    <?php if ($plugin['abandoned']): ?>
                    <span class="issue-tag abandoned">Abandoned</span>
                    <?php endif; ?>

                    <?php if ($is_cloud_connected && $vuln_count > 0): ?>
                    <!-- Mini vulnerability card (all plans) -->
                    <div class="vuln-card <?php echo $unpatched_count > 0 ? 'vuln-card-critical' : 'vuln-card-warning'; ?>">
                        <div class="vuln-card-header">
                            <span class="vuln-card-count"><?php echo esc_html($vuln_count); ?> known vulnerabilit<?php echo $vuln_count !== 1 ? 'ies' : 'y'; ?></span>
                        </div>
                        <?php if ($unpatched_count > 0): ?>
                        <div class="vuln-card-affected">
                            <span class="vuln-affected-icon dashicons dashicons-warning" aria-hidden="true"></span>
                            <div>
                                <strong>Your version IS affected</strong>
                                <small><?php echo esc_html($unpatched_count); ?> unpatched — no fix in v<?php echo esc_html($plugin['version']); ?></small>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="vuln-card-affected">
                            <span class="vuln-affected-icon dashicons dashicons-warning" aria-hidden="true"></span>
                            <div>
                                <strong>Your version is affected</strong>
                                <small>A fixed version is available — update this plugin</small>
                            </div>
                        </div>
                        <?php endif; ?>
                        <a href="<?php echo esc_url($cloud_sync->get_dashboard_url()); ?>/dashboard/vulns/<?php echo esc_attr($slug); ?>" target="_blank" rel="noopener" class="vuln-card-link">View full details →</a>
                    </div>
                    <?php elseif ($is_cloud_connected && $vuln_count === 0): ?>
                    <div class="vuln-card vuln-card-clean">
                        <span class="vuln-safe-icon dashicons dashicons-yes-alt" aria-hidden="true"></span> <small>No known vulnerabilities</small>
                    </div>
                    <?php elseif (!$is_cloud_connected): ?>
                    <div class="vuln-card vuln-card-unknown">
                        <span></span> <small><a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-cloud')); ?>">Connect</a> to check for vulnerabilities</small>
                    </div>
                    <?php endif; ?>
                </td>
                <td>
                    <small><?php echo esc_html($plugin['recommendation']); ?></small>
                </td>
                <td>
                    <?php if ($plugin['active'] && $plugin['update_available']): ?>
                    <button class="button button-primary safe-update-btn" data-plugin="<?php echo esc_attr($plugin['path']); ?>">
                        Safe update
                    </button>
                    <?php elseif ($plugin['risk_level'] === 'critical' || $plugin['risk_level'] === 'high'): ?>
                    <a class="button" href="<?php echo esc_url('https://wordpress.org/plugins/search/' . rawurlencode($plugin['name']) . '/'); ?>" target="_blank" rel="noopener">Find alternatives</a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
