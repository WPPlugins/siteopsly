/**
 * SiteOpsly Admin JavaScript
 */

(function($) {
    'use strict';

    // The server's message, or the fallback when the answer has none (or was not JSON).
    function msg(resp, fallback) {
        return (resp && resp.data && resp.data.message) || fallback;
    }

    // Run scan
    $('#siteopsly-run-scan').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true).text('Scanning...');
        
        $.post(siteopslyData.ajaxUrl, {
            action: 'siteopsly_run_scan',
            nonce: siteopslyData.nonce
        }, function(response) {
            if (response && response.success) {
                showNotice('success', 'Scan completed: ' + response.data.plugins_scanned + ' plugins checked, ' + response.data.critical_count + ' at critical risk.');
                setTimeout(function() { location.reload(); }, 1000);
            } else {
                showNotice('error', 'Scan failed: ' + msg(response, 'unknown error'));
                btn.prop('disabled', false).text('Run full scan');
            }
        }).fail(function(xhr) {
            showNotice('error', 'Scan failed: ' + msg(xhr.responseJSON, 'the request did not finish'));
            btn.prop('disabled', false).text('Run full scan');
        });
    });
    
    // WordPress.org checks: the "Turn on" card (Dashboard, Plugins) and the Settings checkbox
    function setWporgChecks(enabled) {
        return $.post(siteopslyData.ajaxUrl, {
            action: 'siteopsly_wporg_checks',
            nonce: siteopslyData.nonce,
            enabled: enabled ? '1' : '0'
        });
    }

    $('.siteopsly-wporg-on').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true).text('Checking plugins and themes...');
        $('.siteopsly-wporg-no').prop('disabled', true);
        setWporgChecks(true).done(function(response) {
            if (response && response.success) {
                location.reload();
            } else {
                btn.prop('disabled', false).text('Turn on');
                $('.siteopsly-wporg-no').prop('disabled', false);
                showNotice('error', 'Could not turn on WordPress.org checks.');
            }
        }).fail(function() {
            btn.prop('disabled', false).text('Turn on');
            $('.siteopsly-wporg-no').prop('disabled', false);
            showNotice('error', 'Could not turn on WordPress.org checks.');
        });
    });

    // No thanks: saved as "off", so the question is not asked again (Settings can still turn them on).
    $('.siteopsly-wporg-no').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true);
        setWporgChecks(false).done(function(response) {
            if (response && response.success) {
                $('.siteopsly-wporg-ask').remove();
            } else {
                btn.prop('disabled', false);
                showNotice('error', 'Could not save your choice.');
            }
        }).fail(function() {
            btn.prop('disabled', false);
            showNotice('error', 'Could not save your choice.');
        });
    });

    $('#siteopsly-wporg-checks').on('change', function() {
        var box = $(this);
        var enabled = box.is(':checked');
        box.prop('disabled', true);
        setWporgChecks(enabled).done(function(response) {
            if (response && response.success) {
                showNotice('success', enabled ? 'WordPress.org checks are on.' : 'WordPress.org checks are off.');
            } else {
                box.prop('checked', !enabled);
                showNotice('error', 'Could not save the setting.');
            }
        }).fail(function() {
            box.prop('checked', !enabled);
            showNotice('error', 'Could not save the setting.');
        }).always(function() {
            box.prop('disabled', false);
        });
    });

    // Measure the site's size again (Backups page)
    $('#siteopsly-measure-size').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true).text('Measuring...');
        $.post(siteopslyData.ajaxUrl, {
            action: 'siteopsly_measure_site_size',
            nonce: siteopslyData.nonce
        }, function(response) {
            if (response && response.success) {
                location.reload();
            } else {
                btn.prop('disabled', false).text('Measure again');
                showNotice('error', 'Could not measure the site.');
            }
        }).fail(function() {
            btn.prop('disabled', false).text('Measure again');
            showNotice('error', 'Could not measure the site.');
        });
    });

    // Safe update
    $('.safe-update-btn').on('click', function() {
        var btn = $(this);
        var plugin = btn.data('plugin');
        
        if (!confirm('SiteOpsly keeps a copy of the current version first, and rolls back if the update fails. Update now?')) {
            return;
        }
        
        btn.prop('disabled', true).html('⏳ Updating...');
        
        $.post(siteopslyData.ajaxUrl, {
            action: 'siteopsly_safe_update',
            nonce: siteopslyData.nonce,
            plugin_path: plugin
        }, function(response) {
            if (response.success) {
                showNotice('success', 'Update successful! Monitoring for stability.');
                setTimeout(function() { location.reload(); }, 2000);
            } else {
                showNotice('error', 'Update failed: ' + msg(response, 'unknown error'));
                btn.prop('disabled', false).text('Safe update');
            }
        });
    });
    
    // Rollback
    $('.rollback-btn').on('click', function() {
        var btn = $(this);
        var updateId = btn.data('update-id');
        
        if (!confirm('Put back the previous version of this plugin?')) {
            return;
        }
        
        btn.prop('disabled', true).text('Rolling back...');
        
        $.post(siteopslyData.ajaxUrl, {
            action: 'siteopsly_rollback_plugin',
            nonce: siteopslyData.nonce,
            update_id: updateId
        }, function(response) {
            if (response.success) {
                showNotice('success', 'Rollback completed successfully.');
                setTimeout(function() { location.reload(); }, 1000);
            } else {
                showNotice('error', 'Rollback failed: ' + msg(response, 'unknown error'));
                btn.prop('disabled', false).text('Rollback');
            }
        });
    });

    // Toggle auto-updates
    // Show notice
    function showNotice(type, message) {
        var className = type === 'success' ? 'notice-success' : 'notice-error';
        var notice = $('<div class="notice ' + className + ' is-dismissible"></div>');
        $('<p/>').text(message).appendTo(notice);
        
        $('.siteopsly-wrap > .siteopsly-header').after(notice);
        
        setTimeout(function() {
            notice.fadeOut(function() { $(this).remove(); });
        }, 5000);
    }

    function initSettingsPage() {
        var $connectionResult = $('#connection-result');
        function result(cls, text) {
            $connectionResult.empty().append($('<p>').addClass(cls).text(text));
        }

        $(document).on('click', '#connect-site-btn', function() {
            var btn = $(this);
            var key = $('#connection-key-input').val().trim();

            if (!key) {
                result('siteopsly-error-text', 'Paste the key from SiteOpsly first.');
                return;
            }

            btn.prop('disabled', true).text('Connecting...');
            result('siteopsly-muted', 'Checking the key...');

            $.post(siteopslyData.ajaxUrl, {
                action: 'siteopsly_connect_site',
                nonce: siteopslyData.nonce,
                connection_key: key
            }, function(resp) {
                if (resp && resp.success) {
                    result('siteopsly-success-text', msg(resp, 'Connected.'));
                    setTimeout(function() { location.reload(); }, 1500);
                } else {
                    result('siteopsly-error-text', msg(resp, 'Could not connect'));
                    btn.prop('disabled', false).text('Connect');
                }
            }).fail(function(xhr) {
                result('siteopsly-error-text', msg(xhr.responseJSON, 'Request failed. Try again.'));
                btn.prop('disabled', false).text('Connect');
            });
        });

        $(document).on('click', '#sync-now-btn', function() {
            var btn = $(this);
            btn.prop('disabled', true).text('Syncing...');
            result('siteopsly-muted', 'Syncing with SiteOpsly...');

            $.post(siteopslyData.ajaxUrl, {
                action: 'siteopsly_sync_now',
                nonce: siteopslyData.nonce
            }, function(resp) {
                if (resp && resp.success) {
                    result('siteopsly-success-text', msg(resp, 'Synced.'));
                    $('.siteopsly-last-sync').text('Synced just now');
                } else {
                    result('siteopsly-error-text', msg(resp, 'Sync failed'));
                }
                btn.prop('disabled', false).text('Sync now');
            }).fail(function() {
                result('siteopsly-error-text', 'Request failed. Try again.');
                btn.prop('disabled', false).text('Sync now');
            });
        });

        $(document).on('click', '#disconnect-btn', function() {
            if (!confirm('Disconnect this site from SiteOpsly? Uptime checks, vulnerability alerts and offsite backups stop until you connect again.')) return;

            result('siteopsly-muted', 'Disconnecting...');

            $.post(siteopslyData.ajaxUrl, {
                action: 'siteopsly_disconnect',
                nonce: siteopslyData.nonce
            }, function(resp) {
                if (resp && resp.success) {
                    result('siteopsly-success-text', 'Disconnected. Reloading...');
                    setTimeout(function() { location.reload(); }, 1000);
                } else {
                    result('siteopsly-error-text', msg(resp, 'Disconnect failed'));
                }
            }).fail(function(xhr) {
                result('siteopsly-error-text', msg(xhr.responseJSON, 'Disconnect failed. Try again.'));
            });
        });

        $(document).on('click', '#toggle-key-visibility', function() {
            var input = $('#connection-key-display');
            if (input.attr('type') === 'password') {
                input.attr('type', 'text');
                $(this).text('Hide');
            } else {
                input.attr('type', 'password');
                $(this).text('Show');
            }
        });

        $(document).on('keypress', '#connection-key-input', function(e) {
            if (e.which === 13) {
                e.preventDefault();
                $('#connect-site-btn').trigger('click');
            }
        });

    }

    function initHardening() {
        $(document).on('click', '#siteopsly-save-hardening', function() {
            var btn = $(this), status = $('#siteopsly-hardening-status');
            var data = { action: 'siteopsly_save_hardening', nonce: siteopslyData.nonce };
            $('.siteopsly-hardening-switch').each(function() {
                if (!$(this).prop('disabled')) {
                    data['hardening[' + $(this).data('key') + ']'] = $(this).is(':checked') ? '1' : '0';
                }
            });
            btn.prop('disabled', true);
            status.removeClass('is-error').text('Saving...');
            $.post(siteopslyData.ajaxUrl, data).done(function(resp) {
                if (resp && resp.success) {
                    status.text('Saved. Changes apply on the next page load.');
                } else {
                    status.addClass('is-error').text((resp && resp.data && resp.data.message) || 'Could not save.');
                }
            }).fail(function() {
                status.addClass('is-error').text('Could not save. Check your connection and try again.');
            }).always(function() { btn.prop('disabled', false); });
        });
    }

    function initSecurityPage() {
        $(document).on('click', '#siteopsly-take-snapshot', function() {
            var btn = $(this);
            btn.prop('disabled', true).text('⏳ Taking snapshot...');
            $.post(siteopslyData.ajaxUrl, {
                action: 'siteopsly_take_snapshot',
                nonce: siteopslyData.nonce
            }, function(resp) {
                if (resp && resp.success) {
                    alert(resp.data.message);
                } else {
                    alert('Error: ' + msg(resp, 'unknown error'));
                }
                btn.prop('disabled', false).text('Take baseline snapshot');
            });
        });

        $(document).on('click', '#siteopsly-check-integrity', function() {
            var btn = $(this);
            btn.prop('disabled', true).text('⏳ Scanning...');
            $('#siteopsly-integrity-results').text('Scanning files...');
            $.post(siteopslyData.ajaxUrl, {
                action: 'siteopsly_check_integrity',
                nonce: siteopslyData.nonce
            }, function(resp) {
                if (resp.success) {
                    $('#siteopsly-integrity-results').html('<pre style="background:#f1f1f1;padding:15px;max-width:800px;overflow-x:auto;"></pre>');
                    $('#siteopsly-integrity-results pre').text(resp.data.message);
                } else {
                    $('#siteopsly-integrity-results').text('Error: ' + msg(resp, 'unknown error'));
                }
                btn.prop('disabled', false).text('Check files now');
            });
        });

        $(document).on('click', '.siteopsly-unblock', function() {
            var ip = $(this).data('ip');
            if (confirm('Unblock IP ' + ip + '?')) {
                $.post(siteopslyData.ajaxUrl, {
                    action: 'siteopsly_unblock_ip',
                    nonce: siteopslyData.nonce,
                    ip: ip
                }, function(resp) {
                    if (resp.success) {
                        alert('IP unblocked');
                        location.reload();
                    } else {
                        alert('Error: ' + msg(resp, 'Failed'));
                    }
                });
            }
        });
    }

    $(document).on('keyup', '#plugin-search', function() {
        var query = $(this).val().toLowerCase();
        $('#plugins-table tbody tr').each(function() {
            var text = $(this).text().toLowerCase();
            $(this).toggle(text.indexOf(query) > -1);
        });
    });

    $(document).on('change', '#risk-filter', function() {
        var level = $(this).val();
        $('#plugins-table tbody tr').each(function() {
            if (!level || $(this).data('risk') === level) {
                $(this).show();
            } else {
                $(this).hide();
            }
        });
    });

    if ($('#connection-key-input').length || $('#connection-key-display').length || $('#sync-now-btn').length) {
        initSettingsPage();
    }
    if ($('#siteopsly-take-snapshot').length || $('#siteopsly-check-integrity').length || $('.siteopsly-unblock').length) {
        initSecurityPage();
    }
    if ($('#siteopsly-hardening').length) {
        initHardening();
    }
    
})(jQuery);
