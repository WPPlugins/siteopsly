/**
 * SiteOpsly Backups page: run, download, restore and upload backups (admin only).
 * Enqueued on that page only; siteopslyData (nonce) comes from admin.js's localized data.
 */
jQuery(function($) {
    var backupJobTimer = null;

    // The server's message (from a JSON answer or an error response), or the fallback.
    function msg(resp, fallback) {
        return (resp && resp.data && resp.data.message) || (resp && resp.message) || fallback;
    }

    // Run backup
    $('#siteopsly-run-backup').on('click', function() {
        var btn = $(this);
        var type = $('#siteopsly-backup-type').val();

        btn.prop('disabled', true).text('Running...');
        $('#siteopsly-backup-progress').addClass('is-visible');
        $('#siteopsly-backup-result').empty();

        var nonce = siteopslyData.nonce;
        var fail = function(message) {
            if (backupJobTimer) { clearInterval(backupJobTimer); backupJobTimer = null; }
            $('#siteopsly-backup-status').text(message || 'Backup failed');
            btn.prop('disabled', false).text('Run backup');
        };

        // The backup runs in the background on the server; this page only watches it,
        // so a big site is not cut off by the browser or the web server.
        $.post(ajaxurl, { action: 'siteopsly_run_backup', nonce: nonce, type: type }, function(resp) {
            if (!resp || !resp.success) { fail(msg(resp, 'Backup failed')); return; }
            $('#siteopsly-backup-status').text('Backup starting...');
            var errors = 0;
            backupJobTimer = setInterval(function() {
                $.post(ajaxurl, { action: 'siteopsly_backup_status', nonce: nonce }, function(st) {
                    if (!st || !st.success) return;
                    errors = 0;
                    var d = st.data;
                    $('#siteopsly-backup-bar').css('width', Math.max(3, d.progress || 0) + '%');
                    if (d.message) $('#siteopsly-backup-status').text(d.message);
                    if (d.status === 'COMPLETED' || d.status === 'COMPLETED_LOCAL') {
                        clearInterval(backupJobTimer); backupJobTimer = null;
                        $('#siteopsly-backup-bar').css('width', '100%');
                        if (d.status === 'COMPLETED') {
                            $('#siteopsly-backup-result').html('<div class="siteopsly-backup-feedback is-success"></div>');
                            $('#siteopsly-backup-result div').text('Backup saved and stored in SiteOpsly.');
                            setTimeout(function() { location.reload(); }, 2000);
                        } else {
                            // Kept on this server only (not connected, upload failed, or the plan's
                            // offsite copy is not due yet): leave the reason on screen until the
                            // admin reloads the list.
                            $('#siteopsly-backup-result').html('<div class="siteopsly-backup-feedback is-info"><p></p><button type="button" class="button siteopsly-backup-reload">Show the new backup</button></div>');
                            $('#siteopsly-backup-result p').text(d.message || 'Backup saved on this site only.');
                            $('#siteopsly-backup-result .siteopsly-backup-reload').on('click', function() { location.reload(); });
                            btn.prop('disabled', false).text('Run backup');
                        }
                    } else if (d.status === 'FAILED') {
                        fail(d.message);
                    }
                }, 'json').fail(function() {
                    if (++errors >= 10) fail('Lost contact with the site. The backup may still be running; reload this page in a few minutes.');
                });
            }, 3000);
        }, 'json').fail(function(xhr) {
            fail(msg(xhr && xhr.responseJSON, 'Connection error'));
        });
    });

    // Download backup
    $(document).on('click', '.siteopsly-download-backup', function() {
        var btn = $(this);
        var snapshotId = btn.data('snapshot-id') || '';
        btn.prop('disabled', true).text('Downloading...');

        var field = function(name, value) {
            return $('<input type="hidden">').attr('name', name).val(value);
        };
        var form = $('<form method="post" class="is-hidden"></form>').attr('action', ajaxurl)
            .append(field('action', 'siteopsly_download_backup'))
            .append(field('nonce', siteopslyData.nonce))
            .append(field('snapshot_id', snapshotId));
        $('body').append(form);
        form.submit();
        setTimeout(function() { form.remove(); btn.prop('disabled', false).text('Download'); }, 2000);
    });

    // Restore backup
    $(document).on('click', '.siteopsly-restore-backup', function() {
        if (!confirm('Restoring will overwrite your database and files. Continue?')) return;

        var btn = $(this);
        var snapshotId = btn.data('snapshot-id') || '';
        btn.prop('disabled', true).text('Restoring...');
        $('#siteopsly-restore-status').addClass('is-visible');
        $('#siteopsly-restore-message').text('Queuing restore request...');
        $('#siteopsly-restore-bar').css('width', '5%');

        var maxPolls = 120;     // ~6 minutes max
        var pollCount = 0;
        var lastProgress = 0;
        var stuckSince = 0;

        $.post(ajaxurl, {
            action: 'siteopsly_restore_from_file',
            nonce: siteopslyData.nonce,
            snapshot_id: snapshotId
        }, function(restoreResp) {
            if (restoreResp && restoreResp.success) {
                $('#siteopsly-restore-message').text(restoreResp.data.message || 'Restore queued');
                $('#siteopsly-restore-bar').css('width', '30%');

                var pollTimer = setInterval(function() {
                    pollCount++;
                    if (pollCount > maxPolls) {
                        clearInterval(pollTimer);
                        $('#siteopsly-restore-message').text('Restore is taking too long. It may still be running in the background. Refresh the page later or try again if stuck.');
                        btn.prop('disabled', false).text('Restore');
                        return;
                    }

                    $.post(ajaxurl, {
                        action: 'siteopsly_check_restore_status',
                        nonce: siteopslyData.nonce
                    }, function(statusResp) {
                        if (statusResp && statusResp.success && statusResp.data) {
                            var data = statusResp.data;
                            
                            // Detect stuck state (no progress change for 2 min)
                            if (data.progress > lastProgress) {
                                lastProgress = data.progress;
                                stuckSince = pollCount;
                            } else if (pollCount - stuckSince > 40) {
                                clearInterval(pollTimer);
                                $('#siteopsly-restore-message').text('Restore appears stuck. The lock will auto-clear in ~3 minutes. Try again then.');
                                btn.prop('disabled', false).text('Restore');
                                return;
                            }

                            if (data.status === 'completed') {
                                clearInterval(pollTimer);
                                $('#siteopsly-restore-message').text('Restore completed!');
                                $('#siteopsly-restore-bar').css('width', '100%');
                                btn.prop('disabled', false).text('Restore');
                                setTimeout(function() { location.reload(); }, 2000);
                            } else if (data.status === 'idle') {
                                // The job record is gone: the restore ended a while ago. The page shows how it went.
                                clearInterval(pollTimer);
                                $('#siteopsly-restore-message').text('The restore is no longer running. Reloading to show the result...');
                                setTimeout(function() { location.reload(); }, 2000);
                            } else if (data.status === 'failed') {
                                clearInterval(pollTimer);
                                $('#siteopsly-restore-message').text('' + (data.error || data.message || 'Restore failed'));
                                $('#siteopsly-restore-bar').css('background', '#ef4444');
                                btn.prop('disabled', false).text('Restore');
                            } else {
                                $('#siteopsly-restore-message').text(data.message || 'Processing...');
                                $('#siteopsly-restore-bar').css('width', (data.progress || 15) + '%');
                            }
                        }
                    });
                }, 3000);
            } else {
                $('#siteopsly-restore-message').text(msg(restoreResp, 'Restore failed'));
                btn.prop('disabled', false).text('Restore');
            }
        }, 'json').fail(function(xhr) {
            $('#siteopsly-restore-message').text(msg(xhr && xhr.responseJSON, 'Connection error'));
            btn.prop('disabled', false).text('Restore');
        });
    });

    // Upload file handler
    $('#siteopsly-upload-backup').on('change', function() {
        $('#siteopsly-upload-restore').prop('disabled', !this.files.length);
    });

    $('#siteopsly-upload-restore').on('click', function() {
        var file = $('#siteopsly-upload-backup')[0].files[0];
        if (!file) return;

        var btn = $(this);
        btn.prop('disabled', true).text('Uploading...');
        $('#siteopsly-upload-result').empty();

        var formData = new FormData();
        formData.append('action', 'siteopsly_restore_from_file');
        formData.append('nonce', siteopslyData.nonce);
        formData.append('backup_file', file);

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function(resp) {
                var ok = resp && resp.success;
                $('#siteopsly-upload-result').empty().append(
                    $('<span>').addClass(ok ? 'siteopsly-success-text' : 'siteopsly-error-text').text(msg(resp, ok ? 'Restore queued' : 'Upload failed'))
                );
                btn.prop('disabled', false).text('Upload and restore');
            },
            error: function(xhr) {
                $('#siteopsly-upload-result').empty().append(
                    $('<span class="siteopsly-error-text">').text(msg(xhr && xhr.responseJSON, 'Connection error'))
                );
                btn.prop('disabled', false).text('Upload and restore');
            }
        });
    });
});
