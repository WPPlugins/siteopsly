<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Settings: the connection to SiteOpsly (optional; every feature of the plugin
 * works without it), safe updates and the WordPress.org checks switch.
 */
if (!defined('ABSPATH')) exit;

$cloud_sync = SiteOpsly_Cloud_Sync::get_instance();
$is_connected = $cloud_sync->is_connected();
$plan = $cloud_sync->get_plan();
$site_id = $cloud_sync->get_site_id();
$connection_key = get_option('siteopsly_connection_key', '');
$last_sync = get_option('siteopsly_last_cloud_sync', 0);
$dashboard_url = $cloud_sync->get_dashboard_url();

// Plan display config
$plan_config = [
    // Must match siteopsly.com/pricing (frontend/lib/plans-data.ts in siteopsly-cloud).
    'FREE'    => ['label' => 'Free', 'sites' => '1', 'backups' => 'Weekly', 'retention' => '2 weeks'],
    'STARTER' => ['label' => 'Starter', 'sites' => '3 included (up to 5)', 'backups' => 'Daily', 'retention' => '7 days'],
    'PRO'     => ['label' => 'Pro', 'sites' => '20 included (up to 25)', 'backups' => 'Daily', 'retention' => '30 days'],
    'AGENCY'  => ['label' => 'Agency', 'sites' => '50 included (more at $1/month)', 'backups' => 'Daily', 'retention' => '60 days'],
];
$pc = isset($plan_config[$plan]) ? $plan_config[$plan] : $plan_config['FREE'];
?>

<div class="siteopsly-wrap">
    <div class="siteopsly-header">
        <div class="siteopsly-brand">
            <div class="siteopsly-brand-mark siteopsly-brand-mark--centered">
                <?php siteopsly_the_icon(); ?>
            </div>
            <div class="siteopsly-brand-text">
                <h1>Settings</h1>
                <p class="subtitle">Connection, updates and WordPress.org checks</p>
            </div>
        </div>
        <?php siteopsly_help_link('getting-started'); ?>
    </div>

    <!-- Connection -->
    <div class="siteopsly-settings-section siteopsly-settings-section--brand">
        <h2>Connection</h2>
        <p>The connection key links this site to your SiteOpsly account. Everything on these pages works without it; connecting adds what the SiteOpsly service does (uptime checks, vulnerability alerts, offsite backups).</p>

        <?php if ($is_connected): ?>
            <!-- CONNECTED STATE -->
            <div class="siteopsly-connection-connected">
                <div class="siteopsly-connection-flex">
                    <div>
                        <p class="siteopsly-connection-meta">
                            <strong>Connected</strong> —
                            <strong><?php echo esc_html($pc['label']); ?></strong> plan
                        </p>
                        <p class="siteopsly-connection-detail">
                            <strong>Sites:</strong> <?php echo esc_html($pc['sites']); ?>
                            &nbsp;| <strong>Offsite backups:</strong> <?php echo esc_html($pc['backups']); ?>
                            &nbsp;| <strong>Offsite copies kept:</strong> <?php echo esc_html($pc['retention']); ?>
                            &nbsp;|
                            <strong>Site ID:</strong> <code><?php echo esc_html($site_id); ?></code>
                        </p>
                        <?php if ($last_sync): ?>
                        <p class="siteopsly-connection-last-sync">Last synced <?php echo esc_html(human_time_diff($last_sync)); ?> ago</p>
                        <?php endif; ?>
                    </div>
                    <div class="siteopsly-cloud-actions">
                        <button type="button" class="button" id="sync-now-btn">Sync now</button>
                        <a href="<?php echo esc_url($dashboard_url . '/dashboard'); ?>" target="_blank" rel="noopener" class="button button-primary">SiteOpsly dashboard →</a>
                        <button type="button" class="button siteopsly-btn--danger" id="disconnect-btn">Disconnect</button>
                    </div>
                </div>
            </div>

            <!-- Connection key (masked) -->
            <div class="siteopsly-connection-key-display">
                <label for="connection-key-display"><strong>Connection key</strong></label>
                <div class="siteopsly-connection-key-row">
                    <input type="password" id="connection-key-display"
                           value="<?php echo esc_attr($connection_key); ?>"
                           class="regular-text" readonly>
                    <button type="button" class="button button-small" id="toggle-key-visibility">Show</button>
                </div>
            </div>

            <div id="connection-result" class="siteopsly-mt-10"></div>

        <?php else: ?>
            <!-- NOT CONNECTED -->
            <p class="siteopsly-status-line siteopsly-status-line--warn"><strong>Not connected.</strong> Connect to turn on uptime checks, vulnerability alerts and offsite backups.</p>
            <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/connect-steps.php'; ?>
            <h3 class="siteopsly-subhead">Plans</h3>
            <?php include SITEOPSLY_PLUGIN_DIR . 'admin/views/partials/plans.php'; ?>
        <?php endif; ?>
    </div>

    <!-- Updates -->
    <div class="siteopsly-settings-section siteopsly-settings-section--success">
        <h2>Updates</h2>
        <p>A safe update, started from the <strong>Plugins</strong> page here, keeps a copy of the current version first and puts it back if the update fails or the plugin breaks in the next 5 minutes. There is nothing to switch on.</p>
        <p><a class="button" href="<?php echo esc_url(siteopsly_docs_url('safe-updates')); ?>" target="_blank" rel="noopener">How safe updates work &rarr;</a></p>
    </div>

    <!-- WordPress.org checks -->
    <div class="siteopsly-settings-section">
        <h2>WordPress.org checks</h2>
        <p>When this is on, SiteOpsly asks WordPress.org about each installed plugin and theme: when it was last updated, which WordPress and PHP versions it supports, and its rating. That is how it spots abandoned or untested ones. Each request sends the plugin's or theme's slug to api.wordpress.org, along with your site address and WordPress version, which WordPress adds to every request it makes. It is off until you turn it on.</p>
        <p><label><input type="checkbox" id="siteopsly-wporg-checks" <?php checked(SiteOpsly_Scanner::wporg_checks_on()); ?>> Check plugins and themes on WordPress.org</label></p>
    </div>
</div>
