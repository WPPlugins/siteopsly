<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view loaded from inside a class method; its variables are local.
/**
 * Backups View
 * Shows backup snapshots, trigger/restore controls.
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
                <h1>Backups</h1>
                <p class="subtitle">Create and restore backup snapshots</p>
            </div>
        </div>
        <?php siteopsly_help_link('backups'); ?>
    </div>

    <div class="siteopsly-backup-meta-grid">
        <div class="siteopsly-backup-meta-card">
            <div class="siteopsly-backup-meta-label">Last Backup</div>
            <div class="siteopsly-backup-meta-value">
                <?php echo $last_backup_at ? esc_html(wp_date('M j, Y g:i a', $last_backup_at)) : 'Never'; ?>
            </div>
        </div>
    </div>

    <!-- Site size: what a full backup holds, against the plan's storage -->
    <div class="siteopsly-backup-panel siteopsly-size-panel">
        <div class="siteopsly-backup-panel-header">
            <div>
                <h2>Site size</h2>
                <p>
                    What a full backup holds (cache and other backup tools' folders are left out).
                    <?php if ($site_size): ?>
                        Measured <?php echo esc_html(human_time_diff((int) $site_size['measured_at'])); ?> ago.
                    <?php endif; ?>
                </p>
            </div>
            <div class="siteopsly-backup-panel-actions">
                <button type="button" class="button" id="siteopsly-measure-size"><?php echo $site_size ? 'Measure again' : 'Measure now'; ?></button>
            </div>
        </div>

        <?php foreach ($size_warnings as $w): ?>
            <div class="siteopsly-size-warning siteopsly-size-warning-<?php echo esc_attr($w['level']); ?>"><?php echo esc_html($w['text']); ?></div>
        <?php endforeach; ?>

        <?php if ($site_size): ?>
            <?php
            $size_total = max(1, (int) $site_size['total']);
            $size_rows = [
                'Media (uploads)' => (int) $site_size['uploads'],
                'Database' => $site_size['database'] === null ? null : (int) $site_size['database'],
                'Plugins' => (int) $site_size['plugins'],
                'Themes' => (int) $site_size['themes'],
                'Other files' => (int) $site_size['other'],
            ];
            ?>
            <div class="siteopsly-size-total">
                <?php echo esc_html(SiteOpsly_Backup_Manager::human_bytes((int) $site_size['total'])); ?><?php echo !empty($site_size['partial']) ? ' or more' : ''; ?>
            </div>
            <div class="siteopsly-size-rows">
                <?php foreach ($size_rows as $label => $bytes): ?>
                    <div class="siteopsly-size-row">
                        <span class="siteopsly-size-label"><?php echo esc_html($label); ?></span>
                        <span class="siteopsly-size-bar"><span style="width: <?php echo (int) ($bytes === null ? 0 : max(1, min(100, round(100 * $bytes / $size_total)))); ?>%"></span></span>
                        <span class="siteopsly-size-value"><?php echo $bytes === null ? 'not measured' : esc_html(SiteOpsly_Backup_Manager::human_bytes($bytes)); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($cloud_storage && isset($cloud_storage['usedBytes'], $cloud_storage['allowanceBytes'])): ?>
                <p class="siteopsly-size-note">
                    Backup storage in SiteOpsly: <?php echo esc_html(SiteOpsly_Backup_Manager::human_bytes((int) $cloud_storage['usedBytes'])); ?>
                    of <?php echo esc_html(SiteOpsly_Backup_Manager::human_bytes((int) $cloud_storage['allowanceBytes'])); ?> used, shared by all your sites.
                    When it's full, the oldest backups make room; each site's newest backup is always kept.
                    <a href="<?php echo esc_url(SiteOpsly_Cloud_Sync::get_instance()->get_dashboard_url() . '/dashboard/billing#storage'); ?>" target="_blank" rel="noopener">More storage</a>
                </p>
            <?php endif; ?>
            <?php if (!empty($site_size['disk_free'])): ?>
                <p class="siteopsly-size-note">Free disk space on this server: <?php echo esc_html(SiteOpsly_Backup_Manager::human_bytes((int) $site_size['disk_free'])); ?>.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="siteopsly-size-note">Not measured yet. It's measured automatically within the hour, or click Measure now.</p>
        <?php endif; ?>
    </div>

    <!-- Backup trigger -->
    <div class="siteopsly-backup-panel">
        <div class="siteopsly-backup-panel-header">
            <div>
                <h2>Create Backup</h2>
                <p>Snapshot your database and files.</p>
                <p class="siteopsly-backup-toggle-note">
                    This server keeps the newest 2 backups (1 for sites over 500 MB). On a connected site, a backup that reaches SiteOpsly is stored there and removed here, along with older backups that were kept only here.
                </p>
            </div>
            <div class="siteopsly-backup-panel-actions">
                <select id="siteopsly-backup-type" class="siteopsly-backup-select">
                    <option value="FULL">Full (DB + Files)</option>
                    <option value="DATABASE">Database Only</option>
                    <option value="FILES">Files Only</option>
                </select>
                <button id="siteopsly-run-backup" class="button button-primary">
                    Run backup
                </button>
            </div>
        </div>
        <div id="siteopsly-backup-progress" class="siteopsly-backup-progress">
            <div id="siteopsly-backup-status" class="siteopsly-backup-status-text"></div>
            <div class="siteopsly-backup-bar-wrap">
                <div id="siteopsly-backup-bar" class="siteopsly-backup-bar"></div>
            </div>
        </div>
        <div id="siteopsly-backup-result" class="siteopsly-backup-result-area"></div>
    </div>

    <!-- Local snapshots -->
    <div class="siteopsly-snapshot-panel">
        <h2>Snapshots</h2>
        <?php if (empty($local_backups)): ?>
            <div class="siteopsly-empty-state">
                <div class="siteopsly-empty-state-icon dashicons dashicons-database" aria-hidden="true"></div>
                <p>No backups yet.</p>
                <p class="siteopsly-empty-state-note">Backups you run appear here, both copies on this server and copies stored in SiteOpsly.</p>
            </div>
        <?php else: ?>
            <?php if (count(array_filter($local_backups, function($b) { return isset($b['confirmed']) && $b['confirmed'] === false; }))): ?>
            <p class="description">Couldn't reach SiteOpsly, so this list comes from this site's own records and may include backups that have already expired.</p>
            <?php endif; ?>
            <table class="widefat">
                <thead>
                    <tr>
                        <th>Backup</th>
                        <th>Date</th>
                        <th>Type</th>
                        <th>Size</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($local_backups as $bk): ?>
                    <tr>
                        <td>
                            <div><strong><?php echo esc_html(isset($bk['name']) ? $bk['name'] : 'Site backup'); ?></strong></div>
                            <div class="description">
                                <code class="siteopsly-id-code"><?php echo esc_html(substr($bk['id'], 0, 8)); ?>…</code>
                                <span> · <?php echo esc_html(isset($bk['filename']) ? $bk['filename'] : 'backup.zip'); ?></span>
                            </div>
                        </td>
                        <td>
                            <div><?php echo esc_html(isset($bk['created_at_human']) ? $bk['created_at_human'] : '—'); ?></div>
                            <?php if (!empty($bk['expires_human'])): ?><div class="description">Expires <?php echo esc_html($bk['expires_human']); ?></div><?php endif; ?>
                        </td>
                        <td><span class="siteopsly-backup-chip <?php echo esc_attr(strtolower(isset($bk['type']) ? $bk['type'] : 'full')); ?>"><?php echo esc_html(isset($bk['type']) ? $bk['type'] : 'FULL'); ?></span></td>
                        <td><?php echo !empty($bk['size']) ? esc_html(size_format($bk['size'])) : '—'; ?></td>
                        <td>
                            <?php if (isset($bk['where']) && $bk['where'] === 'cloud'): ?>
                            <div class="description"><span class="dashicons dashicons-cloud" aria-hidden="true"></span> Stored in SiteOpsly (encrypted)</div>
                            <?php endif; ?>
                            <button class="button siteopsly-download-backup" data-snapshot-id="<?php echo esc_attr($bk['id']); ?>" title="Download">Download</button>
                            <button class="button siteopsly-restore-backup" data-snapshot-id="<?php echo esc_attr($bk['id']); ?>" title="Restore site from this backup">Restore</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- Restore History -->
    <div class="siteopsly-snapshot-panel">
        <h2>Restore History</h2>
        <?php if (empty($restore_history)): ?>
            <div class="siteopsly-empty-state">
                <div class="siteopsly-empty-state-icon dashicons dashicons-backup" aria-hidden="true"></div>
                <p>No restore history yet.</p>
            </div>
        <?php else: ?>
            <table class="widefat">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Source</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($restore_history as $rh): ?>
                    <tr>
                        <td>
                            <?php
                            $rh_ts = !empty($rh['restored_at']) && is_numeric($rh['restored_at']) ? (int) $rh['restored_at'] : 0;
                            echo esc_html($rh_ts ? wp_date('M j, Y g:i a', $rh_ts) : '—');
                            ?>
                        </td>
                        <td>
                            <div><strong><?php echo esc_html(isset($rh['snapshot_name']) ? $rh['snapshot_name'] : 'Unknown'); ?></strong></div>
                            <div class="description">
                                <?php echo esc_html(isset($rh['snapshot_type']) ? strtoupper($rh['snapshot_type']) : 'FILE'); ?>
                                <?php if (!empty($rh['snapshot_id'])): ?>
                                    · <code class="siteopsly-id-code"><?php echo esc_html(substr($rh['snapshot_id'], 0, 8)); ?>…</code>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($rh['error']) && isset($rh['status']) && $rh['status'] !== 'completed'): ?>
                                <div class="description"><?php echo esc_html($rh['error']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (isset($rh['status']) && $rh['status'] === 'completed'): ?>
                                <span class="siteopsly-backup-chip">Completed</span>
                            <?php else: ?>
                                <span class="siteopsly-backup-chip failed">Failed</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- Restore Status -->
    <div id="siteopsly-restore-status" class="siteopsly-restore-status">
        <h3>Restore in Progress</h3>
        <div id="siteopsly-restore-message" class="siteopsly-restore-message"></div>
        <div class="siteopsly-restore-bar-wrap">
            <div id="siteopsly-restore-bar" class="siteopsly-restore-bar"></div>
        </div>
    </div>

    <!-- Upload backup -->
    <div class="siteopsly-upload-details">
        <details>
            <summary>Upload backup file</summary>
            <div class="siteopsly-upload-body">
                <p>Upload a backup ZIP file from your computer to restore from.</p>
                <input type="file" id="siteopsly-upload-backup" accept=".zip">
                <button id="siteopsly-upload-restore" class="button button-secondary" disabled>Upload and restore</button>
                <div id="siteopsly-upload-result" class="siteopsly-upload-result"></div>
            </div>
        </details>
    </div>
</div>
