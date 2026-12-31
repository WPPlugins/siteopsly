<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Dashboard View — Card-based layout
 */
if (!defined('ABSPATH')) exit;
?>

<div class="siteopsly-wrap">
    <!-- Header -->
    <div class="siteopsly-header">
        <div class="siteopsly-brand">
            <div class="siteopsly-brand-mark">
                <?php siteopsly_the_icon(); ?>
            </div>
            <div class="siteopsly-brand-text">
                <h1>Dashboard</h1>
                <p class="subtitle">Security, backups and monitoring for your site</p>
            </div>
        </div>
        <div class="siteopsly-header-actions">
            <?php if (!empty($cloud_connected)): ?>
                <?php $siteopsly_last_sync = (int) get_option('siteopsly_last_cloud_sync', 0); ?>
                <span class="siteopsly-last-sync">
                    <?php echo $siteopsly_last_sync ? esc_html('Synced ' . human_time_diff($siteopsly_last_sync, time()) . ' ago') : 'Not synced yet'; ?>
                </span>
                <button type="button" class="button" id="sync-now-btn">Sync now</button>
            <?php endif; ?>
            <?php siteopsly_help_link('wordpress-plugin'); ?>
        </div>
    </div>
    <?php if (!empty($cloud_connected)): ?>
        <div id="connection-result" class="siteopsly-result"></div>
    <?php endif; ?>

    <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/wporg-checks.php'; ?>

    <!-- Health Score Cards -->
    <div class="siteopsly-card siteopsly-card--gradient">
        <div class="siteopsly-card-header">
            <h2>Plugin Health Overview</h2>
            <span class="siteopsly-badge siteopsly-badge--local">Local Risk Score</span>
        </div>

        <div class="siteopsly-metric-grid">
            <div class="siteopsly-metric siteopsly-metric--primary">
                <span class="siteopsly-metric-value siteopsly-metric-value--<?php echo $avg_health >= 80 ? 'good' : ($avg_health >= 50 ? 'fair' : 'poor'); ?>"><?php echo esc_html(round($avg_health)); ?></span>
                <span class="siteopsly-metric-label">Avg Health Score</span>
            </div>
            <div class="siteopsly-metric siteopsly-metric--success">
                <span class="siteopsly-metric-value"><?php echo esc_html(count($healthy)); ?></span>
                <span class="siteopsly-metric-label">Healthy (80+)</span>
            </div>
            <div class="siteopsly-metric siteopsly-metric--warning">
                <span class="siteopsly-metric-value"><?php echo esc_html(count($fair)); ?></span>
                <span class="siteopsly-metric-label">Fair (50-79)</span>
            </div>
            <div class="siteopsly-metric siteopsly-metric--danger">
                <span class="siteopsly-metric-value"><?php echo esc_html(count($at_risk)); ?></span>
                <span class="siteopsly-metric-label">At Risk (<50)</span>
            </div>
        </div>

        <?php if (!$cloud_connected): ?>
        <p class="siteopsly-hint">Connect to SiteOpsly for uptime monitoring, vulnerability checks and offsite backups</p>
        <?php endif; ?>
    </div>

    <!-- Cloud Banner -->
    <?php if (!$cloud_connected): ?>
    <div class="siteopsly-banner siteopsly-banner--gradient">
        <div class="siteopsly-banner-content">
            <div class="siteopsly-banner-icon dashicons dashicons-cloud" aria-hidden="true"></div>
            <div>
                <h3>Connect to SiteOpsly</h3>
                <p>Uptime checks every 5 minutes, vulnerability alerts from Wordfence Intelligence, offsite backups, and all your sites in one dashboard. Free for one site.</p>
            </div>
        </div>
        <a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-cloud')); ?>" class="button siteopsly-banner-btn">Connect →</a>
    </div>
    <?php else: ?>
    <div class="siteopsly-connected-bar">
        <span class="siteopsly-connected-bar__icon dashicons dashicons-yes-alt" aria-hidden="true"></span>
        <strong>Connected</strong>
        <span class="siteopsly-connected-bar__sep">—</span>
        <a href="<?php echo esc_url(SiteOpsly_Cloud_Sync::get_instance()->get_dashboard_url()); ?>/dashboard" target="_blank" rel="noopener">Open dashboard →</a>
    </div>
    <?php endif; ?>

    <!-- Quick Actions -->
    <div class="siteopsly-actions">
        <button id="siteopsly-run-scan" class="button button-primary">Run full scan</button>
        <a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-plugins')); ?>" class="button">All plugins</a>
        <a href="<?php echo esc_url(admin_url('admin.php?page=siteopsly-settings')); ?>" class="button">Settings</a>
    </div>

    <!-- Scan Info Card -->
    <div class="siteopsly-card siteopsly-card--info">
        <div class="siteopsly-card-header">
            <h2>Site Overview</h2>
        </div>
        <div class="siteopsly-info-grid">
            <div class="siteopsly-info-item">
                <span class="siteopsly-info-icon dashicons dashicons-clock" aria-hidden="true"></span>
                <div>
                    <span class="siteopsly-info-label">Last Scan</span>
                    <span class="siteopsly-info-value"><?php echo esc_html($last_scan); ?></span>
                </div>
            </div>
            <div class="siteopsly-info-item">
                <span class="siteopsly-info-icon dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
                <div>
                    <span class="siteopsly-info-label">WordPress</span>
                    <span class="siteopsly-info-value"><?php echo esc_html(isset($health['wordpress_version']) ? $health['wordpress_version'] : 'N/A'); ?></span>
                </div>
            </div>
            <div class="siteopsly-info-item">
                <span class="siteopsly-info-icon dashicons dashicons-admin-generic" aria-hidden="true"></span>
                <div>
                    <span class="siteopsly-info-label">PHP</span>
                    <span class="siteopsly-info-value"><?php echo esc_html(isset($health['php_version']) ? $health['php_version'] : 'N/A'); ?></span>
                </div>
            </div>
            <div class="siteopsly-info-item">
                <span class="siteopsly-info-icon dashicons dashicons-admin-plugins" aria-hidden="true"></span>
                <div>
                    <span class="siteopsly-info-label">Active Plugins</span>
                    <span class="siteopsly-info-value"><?php echo esc_html(isset($health['active_plugins_count']) ? $health['active_plugins_count'] : 0); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Critical Plugins -->
    <?php if (!empty($critical)): ?>
    <div class="siteopsly-card siteopsly-card--danger">
        <div class="siteopsly-card-header">
            <span class="siteopsly-card-icon dashicons dashicons-warning" aria-hidden="true"></span>
            <h2>Critical Risk Plugins</h2>
        </div>
        <table class="siteopsly-table">
            <thead>
                <tr><th>Plugin</th><th>Version</th><th>Score</th><th>Issues</th><th>Action</th></tr>
            </thead>
            <tbody>
                <?php foreach ($critical as $plugin): ?>
                <tr>
                    <td><strong><?php echo esc_html($plugin['name']); ?></strong></td>
                    <td><?php echo esc_html($plugin['version']); ?></td>
                    <td><span class="siteopsly-pill siteopsly-pill--danger"><?php echo esc_html($plugin['risk_score']); ?></span></td>
                    <td><?php echo esc_html(implode(', ', $plugin['risk_factors'] ?: ['Unknown'])); ?></td>
                    <td><?php echo esc_html($plugin['recommendation']); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>


</div>
