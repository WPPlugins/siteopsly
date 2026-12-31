<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Security page: login protection, file checks and hardening switches (no account needed).
 */
if (!defined('ABSPATH')) exit;
?>

<div class="siteopsly-wrap">
    <div class="siteopsly-header">
        <div class="siteopsly-brand">
            <div class="siteopsly-brand-mark">
                <?php siteopsly_the_icon(); ?>
            </div>
            <div class="siteopsly-brand-text">
                <h1>Security</h1>
                <p class="subtitle">Watch logins and block repeated failed attempts</p>
            </div>
        </div>
        <?php siteopsly_help_link('login-protection'); ?>
    </div>

    <!-- Stats Cards -->
    <div class="siteopsly-stats-grid">
        <div class="siteopsly-stat-card <?php echo $login_stats['active_blocks'] > 0 ? 'siteopsly-stat-card--warning' : ''; ?>">
            <h3>Failed Logins (24h)</h3>
            <p><?php echo esc_html($login_stats['total_failed_24h']); ?></p>
            <small><?php echo esc_html($login_stats['unique_ips_24h']); ?> unique IPs</small>
        </div>

        <div class="siteopsly-stat-card <?php echo $login_stats['active_blocks'] > 0 ? 'siteopsly-stat-card--danger' : 'siteopsly-stat-card--success'; ?>">
            <h3>Blocked IPs</h3>
            <p><?php echo esc_html($login_stats['active_blocks']); ?></p>
            <small>Active blocks</small>
        </div>

        <div class="siteopsly-stat-card <?php echo $login_stats['recent_failures_hour'] > $login_stats['hourly_threshold'] ? 'siteopsly-stat-card--danger' : ''; ?>">
            <h3>Last Hour</h3>
            <p><?php echo esc_html($login_stats['recent_failures_hour']); ?></p>
            <small>Failures (threshold: <?php echo esc_html($login_stats['hourly_threshold']); ?>)</small>
        </div>

        <div class="siteopsly-stat-card">
            <h3>File Integrity</h3>
            <p><?php echo esc_html(isset($integrity_stats['current_files']) ? $integrity_stats['current_files'] : $integrity_stats['baseline_files']); ?></p>
            <small>Current files monitored</small>
        </div>
    </div>

    <!-- Hardening switches -->
    <div class="siteopsly-backup-panel siteopsly-hardening" id="siteopsly-hardening">
        <h2>Hardening</h2>
        <p class="description">Close doors attackers commonly try. Each switch is off until you turn it on, and you can turn it back off any time.</p>
        <?php
        $switches = [
            'xmlrpc' => ['Turn off XML-RPC', 'An old remote-login door that bots use to guess passwords. Few sites still need it.'],
            'user_lookup' => ['Hide user names from visitors', 'Stops bots finding your login names through ?author=1, the users list in the REST API and the sitemap. Logged-in users see no change.'],
            'file_editor' => ['Turn off the file editor', 'Removes the theme and plugin code editor from wp-admin, so a stolen admin login can\'t be used to plant code.'],
            'version' => ['Hide the WordPress version', 'Removes the version number from your pages and feeds, so bots can\'t tell which known flaws to try.'],
        ];
        foreach ($switches as $key => $sw):
            $on = !empty($hardening[$key]);
            $locked = !empty($hardening_locked[$key]);
        ?>
        <label class="siteopsly-hardening-row">
            <input type="checkbox" class="siteopsly-hardening-switch" value="1" data-key="<?php echo esc_attr($key); ?>" <?php checked($on || $locked); ?> <?php disabled($locked); ?>>
            <span>
                <strong><?php echo esc_html($sw[0]); ?></strong>
                <span class="description"><?php echo esc_html($sw[1]); ?></span>
                <?php if ($locked): ?>
                <span class="siteopsly-hardening-note">Already off on this site (set in wp-config.php).</span>
                <?php endif; ?>
                <?php if ($key === 'xmlrpc' && !empty($xmlrpc_needed_by)): ?>
                <span class="siteopsly-hardening-warn"><?php echo esc_html(implode(' and ', $xmlrpc_needed_by)); ?> needs XML-RPC to stay connected. Leave this off while <?php echo esc_html(implode(' and ', $xmlrpc_needed_by)); ?> is active.</span>
                <?php endif; ?>
            </span>
        </label>
        <?php endforeach; ?>
        <p>
            <button type="button" class="button button-primary" id="siteopsly-save-hardening">Save</button>
            <span id="siteopsly-hardening-status" class="siteopsly-hardening-status" role="status"></span>
        </p>
    </div>

    <!-- File Integrity Section -->
    <hr>
    <h2>File Integrity Monitor</h2>
    <p>Detect unauthorized file changes in WordPress core, plugins, and themes.</p>
    <button type="button" class="button" id="siteopsly-take-snapshot">Take baseline snapshot</button>
    <button type="button" class="button" id="siteopsly-check-integrity">Check files now</button>
    <div id="siteopsly-integrity-results" class="siteopsly-mt-15"></div>

    <!-- Recent Security Alerts -->
    <?php if (!empty($login_alerts)): ?>
    <hr>
    <h2>Recent Security Alerts</h2>
    <table class="widefat siteopsly-table--medium">
        <thead>
            <tr><th>Time</th><th>Type</th><th>Message</th><th>IP</th></tr>
        </thead>
        <tbody>
            <?php foreach ($login_alerts as $alert): ?>
            <tr>
                <td><?php echo esc_html(wp_date('M j H:i', $alert['timestamp'])); ?></td>
                <td><span class="alert-severity <?php echo esc_attr($alert['severity']); ?>"><?php echo esc_html($alert['type']); ?></span></td>
                <td><?php echo esc_html($alert['message']); ?></td>
                <td><code><?php echo esc_html(isset($alert['ip']) ? $alert['ip'] : 'N/A'); ?></code></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <!-- Blocked IPs -->
    <?php if (!empty($blocked_ips)): ?>
    <hr>
    <h2>Blocked IPs</h2>
    <table class="widefat siteopsly-table--small">
        <thead>
            <tr><th>IP</th><th>Blocked At</th><th>Reason</th><th>Expires</th><th>Action</th></tr>
        </thead>
        <tbody>
            <?php foreach ($blocked_ips as $ip => $data): ?>
            <tr>
                <td><code><?php echo esc_html($ip); ?></code></td>
                <td><?php echo esc_html(wp_date('M j H:i', $data['blocked_at'])); ?></td>
                <td><?php echo esc_html($data['reason']); ?></td>
                <td><?php echo esc_html(wp_date('M j H:i', $data['expires'])); ?></td>
                <td><button type="button" class="button siteopsly-unblock" data-ip="<?php echo esc_attr($ip); ?>">Unblock</button></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
