<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Connect view.
 *
 * Not connected: the flow that works today — add the site in the SiteOpsly
 * app, then paste the key it gives you here (same handler as Settings).
 * Connected: status, sync, disconnect, and the plan list with the site's plan.
 */

if (!defined('ABSPATH')) exit;

$cloud_sync = SiteOpsly_Cloud_Sync::get_instance();
$is_connected = $cloud_sync->is_connected();
$site_id = $cloud_sync->get_site_id();
$dashboard_url = $cloud_sync->get_dashboard_url();
$last_sync = get_option('siteopsly_last_cloud_sync', 0);
$siteopsly_current_plan = $is_connected ? $cloud_sync->get_plan() : '';
$siteopsly_billing_url = $is_connected ? $dashboard_url . '/dashboard/billing' : '';
?>

<div class="siteopsly-wrap">
    <div class="siteopsly-header">
        <div class="siteopsly-brand">
            <div class="siteopsly-brand-mark">
                <?php siteopsly_the_icon(); ?>
            </div>
            <div class="siteopsly-brand-text">
                <h1>Connect to SiteOpsly</h1>
                <p class="subtitle">Monitoring, vulnerability checks and offsite backups for this site</p>
            </div>
        </div>
        <?php siteopsly_help_link('getting-started'); ?>
    </div>

    <?php if ($is_connected): ?>
        <div class="siteopsly-settings-section siteopsly-settings-section--success">
            <h2>Connected</h2>
            <p>This site reports to your SiteOpsly dashboard. Uptime checks, vulnerability checks and backups are running.</p>

            <table class="form-table siteopsly-facts">
                <tr><th>Site address</th><td><code><?php echo esc_html(home_url()); ?></code></td></tr>
                <tr><th>Site ID</th><td><code><?php echo esc_html($site_id); ?></code></td></tr>
                <tr>
                    <th>Last sync</th>
                    <td>
                        <?php if ($last_sync): ?>
                            <?php echo esc_html(human_time_diff($last_sync, time()) . ' ago'); ?>
                        <?php else: ?>
                            <span class="siteopsly-text--danger">Not yet. The first sync runs within the hour, or click Sync now.</span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <div class="siteopsly-cloud-actions">
                <a href="<?php echo esc_url($dashboard_url); ?>/dashboard" target="_blank" rel="noopener" class="button button-primary">Open dashboard &rarr;</a>
                <button type="button" class="button" id="sync-now-btn">Sync now</button>
                <button type="button" class="button siteopsly-btn--danger" id="disconnect-btn">Disconnect</button>
            </div>
            <div id="connection-result" class="siteopsly-result"></div>
        </div>

        <div class="siteopsly-settings-section">
            <h2>Plans</h2>
            <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/plans.php'; ?>
        </div>

    <?php else: ?>
        <div class="siteopsly-settings-section siteopsly-settings-section--brand">
            <h2>Connect in two steps</h2>
            <p>Everything this plugin does on the site works without an account. Connecting adds uptime checks every 5 minutes, vulnerability alerts, offsite encrypted backups and email alerts. Free for one site.</p>
            <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/connect-steps.php'; ?>
        </div>

        <div class="siteopsly-settings-section">
            <h2>What you get</h2>
            <table class="widefat siteopsly-compare">
                <thead><tr><th>Feature</th><th>Plugin only</th><th>Connected</th></tr></thead>
                <tbody>
                    <tr><td>Login protection (blocks repeated failed logins)</td><td>Yes</td><td>Yes</td></tr>
                    <tr><td>Plugin risk scores</td><td>Basic, from this site</td><td>With vulnerability data</td></tr>
                    <tr><td>Known vulnerabilities in your installed versions</td><td>No</td><td>Yes (Wordfence feed and NVD)</td></tr>
                    <tr><td>Uptime checks every 5 minutes, with email alerts</td><td>No</td><td>Yes</td></tr>
                    <tr><td>SSL certificate and domain expiry alerts</td><td>No</td><td>Yes</td></tr>
                    <tr><td>Backups stored offsite, encrypted</td><td>No</td><td>Yes (weekly on Free, daily on paid plans)</td></tr>
                    <tr><td>All your sites in one place</td><td>No</td><td>Yes</td></tr>
                </tbody>
            </table>
        </div>

        <div class="siteopsly-settings-section">
            <h2>Plans</h2>
            <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/plans.php'; ?>
        </div>
    <?php endif; ?>
</div>
