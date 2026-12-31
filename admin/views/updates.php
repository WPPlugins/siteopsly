<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Safe updates View
 */
if (!defined('ABSPATH')) exit;

$status_counts = array_fill_keys(['success', 'verified', 'in_progress', 'rolled_back', 'pending'], 0);
foreach ($update_history as $update) {
    $status = strtolower((string) (isset($update['status']) ? $update['status'] : ''));
    if (isset($status_counts[$status])) {
        $status_counts[$status]++;
    }
}
?>

<div class="siteopsly-wrap">
    <div class="siteopsly-header">
        <div class="siteopsly-brand">
            <div class="siteopsly-brand-mark">
                <?php siteopsly_the_icon(); ?>
            </div>
            <div class="siteopsly-brand-text">
                <h1>Safe updates</h1>
                <p class="subtitle">Plugin updates with automatic rollback protection</p>
            </div>
        </div>
        <?php siteopsly_help_link('safe-updates'); ?>
    </div>

    <div class="siteopsly-summary-grid">
        <div class="siteopsly-summary-card">
            <span class="siteopsly-summary-label">Completed</span>
            <span class="siteopsly-summary-value"><?php echo esc_html($status_counts['success'] + $status_counts['verified']); ?></span>
        </div>
        <div class="siteopsly-summary-card">
            <span class="siteopsly-summary-label">In Progress</span>
            <span class="siteopsly-summary-value"><?php echo esc_html($status_counts['in_progress']); ?></span>
        </div>
        <div class="siteopsly-summary-card">
            <span class="siteopsly-summary-label">Rolled Back</span>
            <span class="siteopsly-summary-value"><?php echo esc_html($status_counts['rolled_back']); ?></span>
        </div>
        <div class="siteopsly-summary-card">
            <span class="siteopsly-summary-label">Pending</span>
            <span class="siteopsly-summary-value"><?php echo esc_html($status_counts['pending']); ?></span>
        </div>
    </div>

    <div class="siteopsly-callout">
        <h3>How Safe updates Work</h3>
        <ol>
            <li><strong>Restore Point</strong> - Creates a restore point before any changes</li>
            <li><strong>Update</strong> - Installs the plugin update</li>
            <li><strong>Monitor</strong> - Verifies site stability for 5 minutes</li>
            <li><strong>Rollback</strong> - Automatically reverts if issues detected</li>
        </ol>
    </div>

    <div id="update-action-result" class="siteopsly-backup-result"></div>

    <div class="siteopsly-section">
        <h2>Update History</h2>

        <?php if (empty($update_history)): ?>
        <p>No updates performed yet.</p>
        <?php else: ?>

        <table class="widefat updates-table">
            <thead>
                <tr>
                    <th>Plugin</th>
                    <th>Old Version</th>
                    <th>New Version</th>
                    <th>Status</th>
                    <th>Started</th>
                    <th>Completed</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($update_history as $update): ?>
                <tr>
                    <td>
                        <strong><?php echo esc_html($update['plugin_name'] ?: $update['plugin_slug']); ?></strong>
                        <br><small><?php echo esc_html($update['plugin_slug']); ?></small>
                    </td>
                    <td><?php echo esc_html($update['old_version'] ?: '-'); ?></td>
                    <td><?php echo esc_html($update['new_version']); ?></td>
                    <td>
                        <span class="status-tag <?php echo esc_attr($update['status']); ?>">
                            <?php echo esc_html($update['status']); ?>
                        </span>
                    </td>
                    <td><?php echo esc_html($update['started_at']); ?></td>
                    <td><?php echo esc_html($update['completed_at'] ?: 'In Progress'); ?></td>
                    <td>
                        <?php if ($update['status'] === 'rolled_back' || $update['status'] === 'in_progress'): ?>
                        <button class="button rollback-btn" data-update-id="<?php echo esc_attr($update['id']); ?>">
                            Rollback
                        </button>
                        <?php else: ?>
                        <span class="siteopsly-muted">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php endif; ?>
    </div>
</div>
