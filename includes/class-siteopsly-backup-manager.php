<?php
if (!defined('ABSPATH')) {
    exit;
}
/**
 * Backups: builds the archive (database + wp-content) on this server, and on a
 * connected site uploads it to SiteOpsly (encrypted on this server when the PHP
 * build supports AES-256-GCM, otherwise over HTTPS and encrypted by SiteOpsly).
 * Local backups, downloads and restores work the same with or without an
 * account or plan; only what SiteOpsly stores offsite depends on the plan
 * (the server decides that when it receives an upload).
 */

class SiteOpsly_Backup_Manager {

    private $cloud_sync;
    /** True while a backup builds its archive (not a restore's safety copy). */
    private $keep_alive = false;

    public function __construct() {
        $this->cloud_sync = SiteOpsly_Cloud_Sync::get_instance();
    }

    const OLD_CLOUD_RESTORE_HOOK = 'siteopsly_check_cloud_restores'; // removed in 1.0.72, only unscheduled
    const OPTION_STORAGE_KEY = 'siteopsly_storage_key';
    /** A safety copy whose own rollback failed: kept until a restore succeeds. */
    const OPTION_KEEP_SAFETY_COPY = 'siteopsly_keep_safety_copy';
    const BACKUP_JOB_HOOK = 'siteopsly_run_backup_job';
    const FORMAT_MARKER = '-- SiteOpsly dump format: 2';

    /** Never backed up, and never deleted by a restore (paths from the WordPress root). */
    const EXCLUDED_PREFIXES = [
        'wp-content/cache', 'wp-content/upgrade', 'wp-content/upgrade-temp-backup',
        'wp-content/litespeed', 'wp-content/et-cache', 'wp-content/wflogs',
        // Other backup tools' archives (a backup of backups grows forever).
        'wp-content/backup', 'wp-content/backups', 'wp-content/backuply', 'wp-content/updraft',
        'wp-content/ai1wm-backups', 'wp-content/backups-dup-lite', 'wp-content/backups-dup-pro',
        'wp-content/wpvividbackups', 'wp-content/managewp', 'wp-content/backup-db',
    ];

    /** Where wp-config.php and .htaccess go inside the zip (kept for rebuilding on a new host, never restored automatically). */
    const EXTRA_DIR = 'siteopsly-extra';

    public static function is_excluded_path($relative) {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if ($relative === $prefix || strpos($relative, $prefix . '/') === 0) {
                return true;
            }
        }
        if (preg_match('#(^|/)(\.git|siteopsly-backups|siteopsly-restores)(/|$)#', $relative)) {
            return true;
        }
        // SiteOpsly's private folder (wherever uploads is) and the running plugin.
        foreach (self::own_paths() as $own) {
            if ($relative === $own || strpos($relative, $own . '/') === 0) {
                return true;
            }
        }
        // Multisite: each site's private folder sits in uploads/sites/<n>/siteopsly.
        if (preg_match('#(^|/)uploads/sites/\d+/siteopsly(/|$)#', $relative)) {
            return true;
        }
        // The live database file of SQLite sites (SQLite Database Integration):
        // the database is in database.sql; copying the file back over the
        // running database would undo the restore and can corrupt it.
        if (preg_match('#(^|/)\.ht\.sqlite[^/]*$#', $relative)) {
            return true;
        }
        $uploads = self::content_label(self::uploads_basedir());
        return $uploads !== null && (bool) preg_match('#^' . preg_quote($uploads, '#') . '/backwpup[^/]*(/|$)#', $relative);
    }

    /**
     * A folder as backups name it: "wp-content/..." relative to the content
     * folder, or null when it is outside it (then it is never in a backup).
     */
    public static function content_label($path) {
        $norm = function ($p) {
            return rtrim(str_replace('\\', '/', (string) $p), '/');
        };
        $content_dir = SiteOpsly_Paths::content_dir();
        $pairs = [
            [$norm($content_dir), $norm($path)],
            [$norm(realpath($content_dir)), $norm(realpath((string) $path))], // symlinked folders
        ];
        foreach ($pairs as list($content, $candidate)) {
            if ($content === '' || $candidate === '') {
                continue;
            }
            if ($candidate === $content) {
                return 'wp-content';
            }
            if (strpos($candidate, $content . '/') === 0) {
                return 'wp-content/' . substr($candidate, strlen($content) + 1);
            }
        }
        return null;
    }

    private static function uploads_basedir() {
        $upload_dir = wp_upload_dir(null, false);
        return isset($upload_dir['basedir']) ? $upload_dir['basedir'] : SiteOpsly_Paths::content_dir() . '/uploads';
    }

    /** SiteOpsly's private folder and the running plugin, as backups name them. */
    private static function own_paths() {
        static $paths = null;
        if ($paths === null) {
            $paths = array_values(array_unique(array_filter([
                self::content_label(trailingslashit(self::uploads_basedir()) . 'siteopsly'),
                self::content_label(SITEOPSLY_PLUGIN_DIR),
                // The folder as WordPress sees it (SITEOPSLY_PLUGIN_DIR is the resolved
                // path, which is outside wp-content when the plugin folder is a symlink).
                self::content_label(SiteOpsly_Paths::plugin_file(dirname(plugin_basename(SITEOPSLY_PLUGIN_DIR . 'siteopsly.php')))),
                'wp-content/uploads/siteopsly', // the usual place, also when uploads moved since the backup
            ])));
        }
        return $paths;
    }

    /**
     * Called once by the loader. Scheduled backups are started by SiteOpsly
     * (REST /backup/trigger), so there is no local daily backup hook.
     */
    public function init() {
        add_action(self::BACKUP_JOB_HOOK, [$this, 'run_backup_job'], 10, 1);
        add_action('siteopsly_hourly_health_check', [$this, 'maybe_measure_site_size'], 12, 0);
        add_action('wp_ajax_siteopsly_measure_site_size', [$this, 'ajax_measure_site_size']);
        add_action('wp_ajax_siteopsly_run_backup', [$this, 'ajax_run_backup']);
        add_action('wp_ajax_siteopsly_backup_status', [$this, 'ajax_backup_status']);
        add_action('wp_ajax_siteopsly_download_backup', [$this, 'ajax_download_backup']);
        add_action('wp_ajax_siteopsly_restore_from_file', [$this, 'ajax_restore_from_file']);
        add_action('wp_ajax_siteopsly_check_restore_status', [$this, 'ajax_check_restore_status']);
        add_action('siteopsly_process_restore_job', [$this, 'process_restore_job']);
        add_action('init', [$this, 'tidy_old_schedules']);
    }

    /**
     * One-time tidy-up from older versions. Restores only start from this site's
     * WP admin (1.0.72): the 10-minute check for restores requested from the
     * dashboard is gone, so its schedule is removed.
     */
    public function tidy_old_schedules() {
        if (get_option('siteopsly_restore_engine') === '1.0.72') {
            return;
        }
        wp_clear_scheduled_hook('siteopsly_daily_backup'); // never hooked; the dashboard schedules backups
        wp_unschedule_hook(self::OLD_CLOUD_RESTORE_HOOK);
        wp_unschedule_hook('siteopsly_license_validation'); // never had a handler
        delete_option('siteopsly_deferred_plugin_restore');
        delete_option('siteopsly_cloud_restore_lock');
        update_option('siteopsly_restore_engine', '1.0.72');
    }

    /**
     * Start a backup in the background and answer at once (SiteOpsly's daily
     * run and the dashboard button). The quick check happens now so the caller
     * still hears "already running" right away.
     */
    public function queue_backup($type = 'FULL') {
        $this->clear_stale_backup_lock();
        if (get_transient('siteopsly_backup_running') || wp_next_scheduled(self::BACKUP_JOB_HOOK, [$type])) {
            return new WP_Error('backup_in_progress', 'A backup is already in progress', ['status' => 409]);
        }
        update_option('siteopsly_backup_job', ['status' => 'QUEUED', 'progress' => 1, 'message' => 'Backup starting...', 'started_at' => time(), 'updated_at' => time()]);
        wp_schedule_single_event(time(), self::BACKUP_JOB_HOOK, [$type]);
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }
        return true;
    }

    /** WP-Cron: the queued backup. Failures are reported to SiteOpsly inside. */
    public function run_backup_job($type = 'FULL') {
        @set_time_limit(0);
        ignore_user_abort(true);
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('siteopsly_backup');
        }
        $result = $this->create_and_upload_backup($type);
        // Refused before it began (not enough disk space, archive failed): show why instead of
        // "starting" forever. Not when another backup is running: the progress shown is that one's.
        $job = get_option('siteopsly_backup_job', []);
        $status = isset($job['status']) ? $job['status'] : '';
        if (is_wp_error($result) && $result->get_error_code() !== 'backup_in_progress'
            && !in_array($status, ['COMPLETED', 'COMPLETED_LOCAL', 'FAILED'], true)) {
            $this->update_backup_job('FAILED', 0, $result->get_error_message());
        }
        return $result;
    }

    /** Tell SiteOpsly a backup did not finish (it shows on the dashboard and emails the owner). */
    private function report_backup_failure($message, $type = 'FULL') {
        if (!$this->cloud_sync->is_connected()) {
            return;
        }
        $this->cloud_post('/api/backups/failed/' . rawurlencode($this->cloud_sync->get_site_id()), [
            'error' => substr((string) $message, 0, 400),
            'type' => $type,
        ], 15);
    }

    /** POST JSON to SiteOpsly with this site's key. */
    private function cloud_post($path, $json, $timeout = 30) {
        $connection_key = get_option('siteopsly_connection_key', '');
        if (empty($connection_key)) {
            return new WP_Error('not_connected', 'This site is not connected to SiteOpsly');
        }
        return wp_remote_post(rtrim($this->cloud_sync->get_cloud_url(), '/') . $path, [
            'timeout' => $timeout,
            'headers' => ['X-SiteOpsly-Key' => $connection_key, 'Content-Type' => 'application/json'],
            'body' => wp_json_encode($json),
        ]);
    }

    /** Clear the "backup running" flag if that backup stopped making progress 30 minutes ago (PHP was killed). */
    private function clear_stale_backup_lock() {
        $job = get_option('siteopsly_backup_job', []);
        $last = isset($job['updated_at']) ? (int) $job['updated_at'] : (isset($job['started_at']) ? (int) $job['started_at'] : 0);
        if (get_transient('siteopsly_backup_running') && (!$last || time() - $last >= 30 * MINUTE_IN_SECONDS)) {
            delete_transient('siteopsly_backup_running');
        }
    }

    public function ajax_run_backup() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!SiteOpsly_Admin::can_manage_backups()) {
            wp_send_json_error(['message' => 'You are not allowed to manage backups on this site.'], 403);
        }

        $type = isset($_POST['type']) ? strtoupper(sanitize_text_field(wp_unslash($_POST['type']))) : 'FULL';
        if (!in_array($type, ['FULL', 'DATABASE', 'FILES'], true)) {
            $type = 'FULL';
        }

        // Runs in the background; the page polls siteopsly_backup_status for progress.
        $result = $this->queue_backup($type);
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 500;

            wp_send_json_error([
                'message' => $result->get_error_message(),
                'code' => $result->get_error_code(),
            ], $status);
        }

        wp_send_json_success(['started' => true, 'type' => $type]);
    }

    /**
     * Progress of the backup started from this page. If WP-Cron never picked
     * it up (some hosts block the loopback request), run it here after 45 s.
     */
    public function ajax_backup_status() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        if (!SiteOpsly_Admin::can_manage_backups()) {
            wp_send_json_error(['message' => 'You are not allowed to manage backups on this site.'], 403);
        }
        $job = get_option('siteopsly_backup_job', []);
        $status = isset($job['status']) ? $job['status'] : 'UNKNOWN';
        if ($status === 'QUEUED' && !empty($job['started_at']) && time() - (int) $job['started_at'] > 45) {
            foreach (['FULL', 'DATABASE', 'FILES'] as $type) {
                if (wp_next_scheduled(self::BACKUP_JOB_HOOK, [$type])) {
                    wp_clear_scheduled_hook(self::BACKUP_JOB_HOOK, [$type]);
                    $this->update_backup_job('IN_PROGRESS', 2, 'Starting backup...');
                    $this->respond_then_continue(['success' => true, 'data' => ['status' => 'IN_PROGRESS', 'progress' => 2, 'message' => 'Starting backup...']]);
                    $this->run_backup_job($type);
                    exit;
                }
            }
        }
        $last = get_option('siteopsly_last_backup_response', []);
        wp_send_json_success([
            'status' => $status,
            'progress' => isset($job['progress']) ? (int) $job['progress'] : 0,
            'message' => isset($job['message']) ? $job['message'] : '',
            'cloud_sync' => isset($last['backup']['cloud_sync']) ? $last['backup']['cloud_sync'] : null,
        ]);
    }

    /** Send the JSON answer and close the connection, then let PHP keep working. */
    private function respond_then_continue(array $payload) {
        ignore_user_abort(true);
        @set_time_limit(0);
        $json = wp_json_encode($payload);
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($json));
            header('Connection: close');
        }
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body from wp_json_encode(), sent as application/json
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    public function ajax_download_backup() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!SiteOpsly_Admin::can_manage_backups()) {
            wp_send_json_error(['message' => 'You are not allowed to manage backups on this site.'], 403);
        }

        // A given snapshot (on this server or in SiteOpsly), or else the latest local backup.
        $snapshot_id = (isset($_POST['snapshot_id']) ? sanitize_file_name(wp_unslash($_POST['snapshot_id'])) : '');
        if ($snapshot_id === '') {
            $backup = $this->get_last_backup_response();
            $snapshot_id = isset($backup['backup']['id']) ? sanitize_file_name((string) $backup['backup']['id']) : '';
        }
        if ($snapshot_id === '') {
            $this->download_error_page('No completed backup is available to download yet.', 404);
        }

        $archive = $this->get_archive_file($snapshot_id);
        if (is_wp_error($archive)) {
            $data = $archive->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 500;
            $this->download_error_page($archive->get_error_message(), $status);
        }
        $filename = $archive['temp'] ? 'siteopsly-backup-' . $snapshot_id . '.zip' : basename($archive['path']);
        $filename = sanitize_file_name($filename);
        if (!str_ends_with(strtolower($filename), '.zip')) {
            $filename .= '.zip';
        }

        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($archive['path']));
        readfile($archive['path']); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams a backup zip to the admin's browser
        if ($archive['temp']) {
            wp_delete_file($archive['path']);
        }
        exit;
    }

    /**
     * The Download button posts a normal form (the browser saves the file), so
     * a problem must be a readable page, not raw JSON. Links to the backups
     * stored in SiteOpsly and back to this page.
     */
    private function download_error_page($message, $status = 500) {
        $app = SiteOpsly_Cloud_Sync::get_instance()->get_dashboard_url() . '/dashboard/backups';
        $back = admin_url('admin.php?page=siteopsly-backups');
        $html = '<h1>' . esc_html__('Backup not downloaded', 'siteopsly') . '</h1>'
            . '<p>' . esc_html($message) . '</p>'
            . '<p><a class="button button-primary" href="' . esc_url($app) . '" target="_blank" rel="noopener">' . esc_html__('Open your backups in SiteOpsly', 'siteopsly') . '</a> '
            . '<a class="button" href="' . esc_url($back) . '">' . esc_html__('Back to Backups', 'siteopsly') . '</a></p>';
        wp_die(wp_kses_post($html), esc_html__('Backup not downloaded', 'siteopsly'), ['response' => (int) $status]);
    }

    public function ajax_restore_from_file() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!SiteOpsly_Admin::can_manage_backups()) {
            wp_send_json_error(['message' => 'You are not allowed to manage backups on this site.'], 403);
        }

        // Handle restore from existing snapshot (snapshot_id POST param, no file)
        $snapshot_id = (isset($_POST['snapshot_id']) ? sanitize_file_name(wp_unslash($_POST['snapshot_id'])) : '');
        if (!empty($snapshot_id)) {
            $this->_queue_restore_from_snapshot($snapshot_id);
            return;
        }

        // Handle file upload restore
        if (empty($_FILES['backup_file']) || empty($_FILES['backup_file']['tmp_name'])) {
            wp_send_json_error(['message' => 'Please choose a backup ZIP file or provide a snapshot_id.', 'code' => 'restore_missing_file'], 400);
        }

        $upload = $_FILES['backup_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed to wp_handle_upload(), which validates it
        if (!empty($upload['error']) && (int) $upload['error'] !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => 'Backup file upload failed.', 'code' => 'restore_upload_failed'], 400);
        }

        // Move uploaded file to a stable location for background processing
        $restore_dir = self::storage_dir('restores');

        $job_id = wp_generate_uuid4();
        $archive_path = trailingslashit($restore_dir) . $job_id . '.zip';

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $to_restore_dir = function ($dirs) use ($restore_dir) {
            $dirs['path'] = $restore_dir;
            $dirs['subdir'] = '';
            return $dirs;
        };
        add_filter('upload_dir', $to_restore_dir);
        $moved = wp_handle_upload($upload, [
            'test_form' => false,
            'mimes' => ['zip' => 'application/zip'],
            'unique_filename_callback' => function () use ($job_id) {
                return $job_id . '.zip';
            },
        ]);
        remove_filter('upload_dir', $to_restore_dir);
        if (empty($moved['file']) || !empty($moved['error'])) {
            wp_send_json_error(['message' => 'Failed to stage backup file for restore.' . (!empty($moved['error']) ? ' ' . $moved['error'] : ''), 'code' => 'restore_stage_failed'], 500);
        }
        $archive_path = $moved['file'];

        $this->_queue_and_respond($job_id, $archive_path, true);
    }

    /**
     * Queue restore from an existing snapshot (local or cloud).
     */
    private function _queue_restore_from_snapshot($snapshot_id) {
        // The copy on this server if there is one, otherwise downloaded from SiteOpsly.
        $file = $this->get_archive_file(sanitize_file_name($snapshot_id));
        if (is_wp_error($file)) {
            $data = $file->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 500;
            wp_send_json_error([
                'message' => $file->get_error_message(),
                'code' => $file->get_error_code(),
            ], $status);
            return;
        }
        $this->_queue_and_respond(wp_generate_uuid4(), $file['path'], $file['temp']);
    }

    /**
     * Common restore queue + response logic.
     */
    private function _queue_and_respond($job_id, $archive_path, $cleanup_archive = false) {
        // Queue the restore job immediately
        $job_data = [
            'id'           => $job_id,
            'status'       => 'queued',
            'archive_path' => $archive_path,
            'cleanup_archive' => (bool) $cleanup_archive,
            'started_at'   => time(),
            'progress'     => 5,
            'message'      => 'Restore queued - will begin in a few seconds...',
        ];
        update_option('siteopsly_restore_job', $job_data);

        // Try synchronous restore first
        siteopsly_log('Trying sync restore for job ' . $job_id);
        $sync_result = $this->try_sync_restore($job_id);
        siteopsly_log('Sync restore result: ' . ($sync_result ? 'success' : 'failure/fallback'));
        if ($sync_result === true) {
            wp_send_json_success([
                'message' => 'Restore completed successfully.',
                'job_id'  => $job_id,
            ]);
            return;
        }

        // Fallback: run it as a background job (WP-Cron), started right away.
        wp_schedule_single_event(time(), 'siteopsly_process_restore_job', [$job_id]);
        if (function_exists('spawn_cron')) {
            spawn_cron();
        }

        wp_send_json_success([
            'message' => 'Restore queued - processing begins in the background',
            'job_id'  => $job_id,
        ]);
    }

    public function ajax_check_restore_status() {
        check_ajax_referer('siteopsly-nonce', 'nonce');

        if (!SiteOpsly_Admin::can_manage_backups()) {
            wp_send_json_error(['message' => 'You are not allowed to manage backups on this site.'], 403);
        }

        $job = get_option('siteopsly_restore_job', []);
        if (empty($job)) {
            wp_send_json_success([
                'status' => 'idle',
                'progress' => 0,
                'message' => '',
                'error' => null,
            ]);
        }

        $status   = $job['status'];
        $progress = isset($job['progress']) ? $job['progress'] : 0;
        $message  = isset($job['message']) ? $job['message'] : '';
        $error    = isset($job['error']) ? $job['error'] : null;

        // Clean up terminal jobs so they don't persist across page loads
        // but keep them for 60s so the UI has time to show the result
        if ($status === 'completed' || $status === 'failed') {
            $last_updated = isset($job['updated_at']) ? $job['updated_at'] : 0;
            if ((time() - $last_updated) > 60) {
                delete_option('siteopsly_restore_job');
            }
        }

        wp_send_json_success([
            'status'   => $status,
            'progress' => $progress,
            'message'  => $message,
            'error'    => $error,
        ]);
    }

    public function process_restore_job($job_id) {
        $job = get_option('siteopsly_restore_job', []);
        if (empty($job) || $job['id'] !== $job_id || $job['status'] === 'completed' || $job['status'] === 'failed') {
            siteopsly_log('process_restore_job: early exit - job empty/mismatch/terminal');
            return;
        }

        // Prevent concurrent runs
        if (get_transient('siteopsly_restore_processing')) {
            siteopsly_log('process_restore_job: another restore is already running');
            wp_schedule_single_event(time() + 30, 'siteopsly_process_restore_job', [$job_id]);
            return;
        }
        set_transient('siteopsly_restore_processing', 1, 30 * MINUTE_IN_SECONDS);

        // Prevent PHP timeout
        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }
        if (function_exists('ini_set')) {
            wp_raise_memory_limit('siteopsly_backup');
        }

        try {
            $archive_path = $job['archive_path'];
            siteopsly_log('process_restore_job: starting, archive=' . basename($archive_path));
            if (!file_exists($archive_path)) {
                throw new Exception('Restore archive not found.');
            }

            $this->update_restore_progress('extracting', 5, 'Starting restore...');

            $restore = $this->process_archive_restore($archive_path);

            if (is_wp_error($restore)) {
                throw new Exception($restore->get_error_message());
            }

            siteopsly_log('process_restore_job: archive restore succeeded');
            $this->update_restore_progress('completed', 100, 'Restore completed successfully.');
            $this->log_restore_history(isset($job['archive_path']) ? $job['archive_path'] : '', 'completed');
            siteopsly_log('process_restore_job: marked completed');

        } catch (Exception $e) {
            siteopsly_log('process_restore_job: ERROR - ' . $e->getMessage());
            $this->update_restore_progress('failed', 0, 'Restore failed.');
            $this->log_restore_history(isset($job['archive_path']) ? $job['archive_path'] : '', 'failed', $e->getMessage());
            $job = get_option('siteopsly_restore_job', []);
            $job['error'] = $e->getMessage();
            update_option('siteopsly_restore_job', $job);
        }

        if (!empty($job['archive_path']) && !empty($job['cleanup_archive']) && file_exists($job['archive_path'])) {
            wp_delete_file($job['archive_path']);
        }

        delete_transient('siteopsly_restore_processing');
    }

    /**
     * Try synchronous restore (returns true on success, false to fall back to cron)
     */
    private function try_sync_restore($job_id) {
        try {
            $this->process_restore_job($job_id);
            $job = get_option('siteopsly_restore_job', []);
            return isset($job['status']) && $job['status'] === 'completed';
        } catch (Exception $e) {
            siteopsly_log('Sync restore failed: ' . $e->getMessage());
            return false;
        }
    }

    private function get_last_backup_response() {
        $last = get_option('siteopsly_last_backup_response', []);
        if (is_string($last)) {
            $decoded = json_decode($last, true);
            if (is_array($decoded)) {
                $last = $decoded;
            }
        }

        return is_array($last) ? $last : [];
    }

    /**
     * Return the stored backup history, newest-first.
     */
    private function get_backup_history() {
        $history = get_option('siteopsly_backup_history', []);
        $history = is_array($history) ? $history : [];

        usort($history, function($a, $b) {
            $a_ts = !empty($a['created_at']) ? (int) $a['created_at'] : 0;
            $b_ts = !empty($b['created_at']) ? (int) $b['created_at'] : 0;
            return $b_ts <=> $a_ts;
        });

        return $history;
    }

    /**
     * Remember a successful backup (for the list on the Backups page), whether
     * or not the local ZIP is still on disk.
     */
    private function record_backup_history(array $backup_response) {
        delete_transient(self::CLOUD_LIST_CACHE);
        $history = $this->get_backup_history();
        $created_at = time();

        $entry = [
            'id' => isset($backup_response['id']) ? sanitize_text_field($backup_response['id']) : '',
            'filename' => isset($backup_response['filename']) ? sanitize_file_name($backup_response['filename']) : '',
            'type' => isset($backup_response['type']) ? strtoupper(sanitize_text_field($backup_response['type'])) : 'FULL',
            'storage' => isset($backup_response['storage']) ? sanitize_text_field($backup_response['storage']) : 'local',
            'status' => isset($backup_response['cloud_sync']) && $backup_response['cloud_sync'] === 'completed' ? 'completed' : 'completed_local',
            'size' => isset($backup_response['size']) ? (int) $backup_response['size'] : 0,
            'created_at' => $created_at,
            'created_at_human' => wp_date('M j, Y g:i a', $created_at),
        ];

        array_unshift($history, $entry);
        $history = array_slice($history, 0, 100);
        update_option('siteopsly_backup_history', $history);
    }

    /**
     * Backups for the plugin's Snapshots list: copies still on this server plus
     * recent backups stored in SiteOpsly (their local copy is deleted after
     * upload, so they used to vanish from the list). Newest first.
     */
    public function get_snapshot_rows() {
        $rows = [];
        $seen = [];
        foreach ($this->get_local_backups() as $bk) {
            $bk['where'] = 'local';
            $rows[] = $bk;
            $seen[(string) $bk['id']] = true;
        }
        $cloud = $this->fetch_cloud_backups();
        if ($cloud !== null) {
            foreach ($cloud['backups'] as $b) {
                $id = isset($b['id']) ? (string) $b['id'] : '';
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $created = !empty($b['createdAt']) ? (int) strtotime($b['createdAt']) : 0;
                $expires = !empty($b['expiresAt']) ? (int) strtotime($b['expiresAt']) : 0;
                $rows[] = [
                    'id' => $id,
                    'filename' => isset($b['filename']) ? (string) $b['filename'] : '',
                    'size' => isset($b['sizeBytes']) ? (int) $b['sizeBytes'] : 0,
                    'created_at' => $created,
                    'created_at_human' => $created ? wp_date('M j, Y g:i a', $created) : '—',
                    'expires_human' => $expires ? wp_date('M j, Y g:i a', $expires) : '',
                    'type' => strtoupper(isset($b['backupType']) ? (string) $b['backupType'] : 'FULL'),
                    'name' => get_bloginfo('name') ?: 'Site backup',
                    'where' => 'cloud',
                    'confirmed' => true,
                ];
            }
            usort($rows, function($a, $b) { return (int) $b['created_at'] <=> (int) $a['created_at']; });
            return $rows;
        }

        // SiteOpsly not reachable: fall back to this site's own records (may
        // include backups that have since expired; the longest offsite keep is 60 days).
        $keep_days = 60;
        foreach ($this->get_backup_history() as $h) {
            $id = isset($h['id']) ? (string) $h['id'] : '';
            $created = isset($h['created_at']) ? (int) $h['created_at'] : 0;
            $in_cloud = isset($h['storage']) && $h['storage'] === 'cloud';
            if (!$in_cloud || $id === '' || isset($seen[$id]) || !$created || (time() - $created) > $keep_days * DAY_IN_SECONDS) {
                continue; // local-only entries are listed from disk; expired cloud copies are gone
            }
            $seen[$id] = true;
            $rows[] = [
                'id' => $id,
                'filename' => isset($h['filename']) ? $h['filename'] : '',
                'size' => isset($h['size']) ? (int) $h['size'] : 0,
                'created_at' => $created,
                'created_at_human' => wp_date('M j, Y g:i a', $created),
                'type' => isset($h['type']) ? $h['type'] : 'FULL',
                'name' => get_bloginfo('name') ?: 'Site backup',
                'where' => 'cloud',
                'confirmed' => false,
            ];
        }
        usort($rows, function($a, $b) { return (int) $b['created_at'] <=> (int) $a['created_at']; });
        return $rows;
    }

    const CLOUD_LIST_CACHE = 'siteopsly_cloud_backups';
    /** Measured site size (what a full backup would hold), refreshed every 12 hours. */
    const SITE_SIZE_OPTION = 'siteopsly_site_size';
    /** Local copies kept after a failed upload: 2, or 1 for archives this big. */
    const BIG_ARCHIVE_BYTES = 524288000; // 500 MB

    /**
     * This site's backups as SiteOpsly has them: 'backups' (copies that still
     * exist) and 'storage' (space used and allowed). Cached for 5 minutes.
     * Null when not connected or the app can't be reached (callers fall back
     * to the plugin's own records).
     */
    public function fetch_cloud_backups($fresh = false) {
        if (!$this->cloud_sync || !$this->cloud_sync->is_connected()) {
            return null;
        }
        if (!$fresh) {
            $cached = get_transient(self::CLOUD_LIST_CACHE);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $url = rtrim($this->cloud_sync->get_cloud_url(), '/') . '/api/backups/plugin-list/' . rawurlencode($this->cloud_sync->get_site_id());
        $response = wp_remote_get($url, [
            'timeout' => 8,
            'headers' => ['X-SiteOpsly-Key' => get_option('siteopsly_connection_key', '')],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !isset($body['backups']) || !is_array($body['backups'])) {
            return null; // an older app without this list
        }
        $list = self::clean_cloud_list($body);
        set_transient(self::CLOUD_LIST_CACHE, $list, 5 * MINUTE_IN_SECONDS);
        return $list;
    }

    /** Keep only the fields the Backups page uses from SiteOpsly's list, as clean values. */
    private static function clean_cloud_list(array $body) {
        $date = function ($value) {
            return is_string($value) && strtotime($value) ? sanitize_text_field($value) : '';
        };
        $backups = [];
        foreach ($body['backups'] as $b) {
            if (!is_array($b) || empty($b['id']) || !is_scalar($b['id'])) {
                continue;
            }
            $backups[] = [
                'id' => sanitize_text_field((string) $b['id']),
                'filename' => isset($b['filename']) && is_string($b['filename']) ? sanitize_file_name($b['filename']) : '',
                'sizeBytes' => isset($b['sizeBytes']) ? absint($b['sizeBytes']) : 0,
                'createdAt' => isset($b['createdAt']) ? $date($b['createdAt']) : '',
                'expiresAt' => isset($b['expiresAt']) ? $date($b['expiresAt']) : '',
                'backupType' => isset($b['backupType']) && is_string($b['backupType']) ? strtoupper(sanitize_key($b['backupType'])) : 'FULL',
            ];
        }
        $storage = null;
        if (isset($body['storage']) && is_array($body['storage'])) {
            $storage = [];
            foreach (['usedBytes', 'allowanceBytes', 'maxBackupBytes', 'retentionDays', 'daysOfHistory'] as $key) {
                if (isset($body['storage'][$key]) && is_numeric($body['storage'][$key])) {
                    $storage[$key] = absint($body['storage'][$key]);
                }
            }
        }
        return ['backups' => $backups, 'storage' => $storage];
    }

    /**
     * Scan the local backup store and return a normalized list sorted newest-first.
     */
    public function get_local_backups() {
        $backup_root = $this->backup_root();
        $local_backups = [];

        if (is_dir($backup_root)) {
            $dirs = glob($backup_root . '/*', GLOB_ONLYDIR);
            foreach ($dirs as $dir) {
                if (basename($dir) === 'pre-restore') continue; // safety copy, not a backup
                $files = glob($dir . '/*.zip');
                foreach ($files as $f) {
                    $snap_id = basename($dir);
                    $meta_file = trailingslashit($dir) . '.backup-meta.json';
                    $backup_type = 'FULL';
                    $backup_name = get_bloginfo('name') ?: 'Site backup';
                    $created_at = filemtime($f);

                    if (file_exists($meta_file)) {
                        $meta = json_decode(file_get_contents($meta_file), true);
                        if (!empty($meta['type'])) {
                            $backup_type = strtoupper($meta['type']);
                        }
                        if (!empty($meta['site'])) {
                            $backup_name = $meta['site'];
                        }
                        if (!empty($meta['created_at'])) {
                            $meta_ts = strtotime($meta['created_at']);
                            if ($meta_ts) {
                                $created_at = $meta_ts;
                            }
                        }
                    }

                    $local_backups[] = [
                        'id' => $snap_id,
                        'filename' => basename($f),
                        'size' => filesize($f),
                        'created_at' => $created_at,
                        'created_at_human' => $created_at ? wp_date('M j, Y g:i a', $created_at) : '—',
                        'path' => $f,
                        'type' => $backup_type,
                        'name' => $backup_name,
                    ];
                }
            }
        }

        usort($local_backups, function($a, $b) {
            $a_ts = isset($a['created_at']) ? (int) $a['created_at'] : 0;
            $b_ts = isset($b['created_at']) ? (int) $b['created_at'] : 0;
            return $b_ts <=> $a_ts;
        });

        return $local_backups;
    }

    /**
     * Return restore history sorted newest-first.
     */
    public function get_restore_history() {
        $restore_history = get_option('siteopsly_restore_history', []);
        $restore_history = is_array($restore_history) ? $restore_history : [];

        usort($restore_history, function($a, $b) {
            $a_ts = !empty($a['restored_at']) ? (int) $a['restored_at'] : 0;
            $b_ts = !empty($b['restored_at']) ? (int) $b['restored_at'] : 0;
            return $b_ts <=> $a_ts;
        });

        return $restore_history;
    }

    /**
     * The backup zip as a file on disk: the local copy if there is one,
     * otherwise downloaded from SiteOpsly straight to disk (never into memory)
     * and checked against the fingerprint SiteOpsly stored.
     * Returns ['path' => ..., 'temp' => bool] or WP_Error. Delete temp files after use.
     */
    public function get_archive_file($snapshot_id) {
        $backup_root = $this->backup_root();
        $snapshot_dir = trailingslashit($backup_root) . sanitize_file_name($snapshot_id);
        if (is_dir($snapshot_dir)) {
            $matches = glob($snapshot_dir . '/*.zip');
            if (!empty($matches)) {
                return ['path' => $matches[0], 'temp' => false];
            }
        }
        $legacy_path = $backup_root . '/' . sanitize_file_name($snapshot_id) . '.zip';
        if (file_exists($legacy_path)) {
            return ['path' => $legacy_path, 'temp' => false];
        }

        $cloud_url = rtrim($this->cloud_sync->get_cloud_url(), '/');
        $site_id = $this->cloud_sync->get_site_id();
        $connection_key = get_option('siteopsly_connection_key', '');
        if (empty($connection_key)) {
            return new WP_Error('not_connected', 'This site is not connected to SiteOpsly');
        }

        $dir = self::storage_dir('restores');
        $path = trailingslashit($dir) . 'download-' . sanitize_file_name($snapshot_id) . '-' . wp_generate_password(8, false) . '.zip';

        $response = wp_remote_get($cloud_url . '/api/backups/' . rawurlencode($site_id) . '/' . rawurlencode($snapshot_id) . '/plugin-download', [
            'timeout' => 900,
            'stream' => true,
            'filename' => $path,
            'headers' => ['X-SiteOpsly-Key' => $connection_key],
        ]);
        if (is_wp_error($response)) {
            wp_delete_file($path);
            return new WP_Error('download_failed', 'Unable to download the backup: ' . $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            $body = file_exists($path) && filesize($path) < 65536 ? (string) file_get_contents($path) : '';
            wp_delete_file($path);
            $data = json_decode($body, true);
            if ($code === 404 && isset($data['error']) && $data['error'] === 'Backup snapshot not found') {
                // A copy that only lived on this server, removed after a newer backup was stored in SiteOpsly.
                return new WP_Error('backup_gone', 'This backup copy is no longer on this server. It was removed after a newer backup was stored safely in SiteOpsly. Reload the Backups page and use the backups stored in SiteOpsly.', ['status' => 404]);
            }
            $message = isset($data['error']) ? sanitize_text_field((string) $data['error']) : 'Server returned HTTP ' . $code;
            return new WP_Error('download_failed', 'Unable to download the backup: ' . $message, ['status' => $code]);
        }
        $expected = strtolower((string) wp_remote_retrieve_header($response, 'x-backup-checksum'));
        if ($expected !== '' && !hash_equals($expected, (string) hash_file('sha256', $path))) {
            wp_delete_file($path);
            return new WP_Error('download_damaged', 'The downloaded backup does not match the stored copy (damaged in transit). Nothing was changed; please try again.');
        }
        return ['path' => $path, 'temp' => true];
    }

    private function rrmdir($dir) {
        if (!is_dir($dir)) return;
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            // The path itself, not where a symlink points: only the link is removed.
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes the plugin's own temporary folders
            } else {
                wp_delete_file($path);
            }
        }
        @rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes the plugin's own temporary folders
    }

    /**
     * Put wp-content back as it was in the backup: copy the backup's wp-content/
     * folder from $source (the unpacked zip) into $target (the content folder), then
     * remove files added since (a restore after a hack must not keep the
     * attacker's files). Paths are compared as wp-content/... so the exclusion
     * list works the same for backup and restore; excluded paths (caches, backup
     * folders, SiteOpsly itself) are never touched. Returns WP_Error if files
     * could not be written.
     */
    private function copy_extracted_tree($source, $target) {
        $source = rtrim(str_replace('\\', '/', $source), '/') . '/';
        $target = rtrim(str_replace('\\', '/', $target), '/') . '/';
        if (!is_dir($source . 'wp-content')) {
            return true; // database-only backup: files stay as they are
        }

        $in_backup = [];
        $failed = [];
        $skipped = [];
        $roots = self::restore_roots($target);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source . 'wp-content', RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relative = substr(str_replace('\\', '/', $item->getPathname()), strlen($source));
            if (self::is_excluded_path($relative)) continue;
            $in_backup[$relative] = true;
            $dest_path = $target . substr($relative, strlen('wp-content/'));
            // A symlink on the site is never followed: a link in place of a file is
            // replaced by the file, and nothing is written into a linked folder that
            // leads outside the content folder (or the uploads, plugins and themes
            // folders WordPress is set up with).
            if (is_link($dest_path) && !$item->isDir()) {
                wp_delete_file($dest_path);
            }
            if (!self::inside_roots($item->isDir() ? $dest_path : dirname($dest_path), $roots)) {
                $skipped[] = $relative;
                continue;
            }
            if ($item->isDir()) {
                if (!is_dir($dest_path) && !wp_mkdir_p($dest_path)) {
                    $failed[] = $relative;
                }
            } else {
                if (!is_dir(dirname($dest_path))) {
                    wp_mkdir_p(dirname($dest_path));
                }
                if (!@copy($item->getPathname(), $dest_path)) {
                    $err = error_get_last();
                    $failed[] = $relative . (isset($err['message']) ? ' (' . $err['message'] . ')' : '');
                }
            }
        }
        if ($skipped) {
            siteopsly_log(sprintf('Restore skipped %d item(s) behind symbolic links that lead outside the content folder, e.g. %s', count($skipped), $skipped[0]));
        }
        if ($failed) {
            return new WP_Error('files_failed', sprintf('%d file(s) could not be written, e.g. %s (check file permissions)', count($failed), $failed[0]));
        }

        // Remove what was added after the backup, only inside folders the backup has.
        $removed = 0;
        foreach (glob($source . 'wp-content/*', GLOB_ONLYDIR) ?: [] as $top) {
            $live_top = $target . basename($top);
            if (!is_dir($live_top) || !self::inside_roots($live_top, $roots)) continue;
            $live = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($live_top, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($live as $item) {
                $relative = 'wp-content/' . substr(str_replace('\\', '/', $item->getPathname()), strlen($target));
                if (isset($in_backup[$relative]) || self::is_excluded_path($relative)) continue;
                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($item->getPathname()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only succeeds when empty
                } else {
                    wp_delete_file($item->getPathname());
                    if (!file_exists($item->getPathname())) {
                        $removed++;
                    }
                }
            }
        }
        if ($removed) {
            siteopsly_log('Restore removed ' . $removed . ' file(s) added after the backup.');
        }
        return true;
    }

    /**
     * Real folders a restore may write into: the content folder and, when the host
     * keeps them elsewhere through a symlink, the uploads, plugins and themes
     * folders WordPress is set up with.
     */
    private static function restore_roots($target) {
        $roots = [];
        foreach ([$target, self::uploads_basedir(), SiteOpsly_Paths::plugins_dir(), get_theme_root()] as $dir) {
            $real = realpath((string) $dir);
            if ($real !== false) {
                $roots[] = rtrim(str_replace('\\', '/', $real), '/') . '/';
            }
        }
        return array_values(array_unique($roots));
    }

    /** True when $path, or the nearest folder above it that exists, really is inside one of $roots. */
    private static function inside_roots($path, $roots) {
        $dir = rtrim(str_replace('\\', '/', (string) $path), '/');
        while ($dir !== '' && !file_exists($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }
        $real = realpath($dir);
        if ($real === false) {
            return false;
        }
        $real = rtrim(str_replace('\\', '/', $real), '/') . '/';
        foreach ($roots as $root) {
            if (strpos($real, $root) === 0) {
                return true;
            }
        }
        return false;
    }

    private function restore_database_dump($sql_path) {
        global $wpdb;

        $fh = file_exists($sql_path) ? @fopen($sql_path, 'rb') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        if (!$fh) {
            return new WP_Error('sql_missing', 'Backup database dump was not found');
        }
        $size = max(1, (int) filesize($sql_path));
        // Dumps made before 1.0.59 hold "%" as WordPress placeholder codes.
        $legacy = strpos((string) fread($fh, 8192), self::FORMAT_MARKER) === false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        rewind($fh);

        $done = 0;
        $error = null;
        $run = function ($stmt) use (&$done, &$error, $wpdb, $legacy, $fh, $size) {
            if ($legacy) {
                $stmt = self::repair_legacy_dump($stmt);
            }
            // The backup's row wins over one another request wrote meanwhile (a cron lock,
            // a transient): a plain INSERT would stop the restore on the duplicate key.
            if (strncasecmp($stmt, 'INSERT INTO ', 12) === 0) {
                $stmt = 'REPLACE INTO ' . substr($stmt, 12);
            }
            $wpdb->query($stmt); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- restore replays statements from this site's own backup file
            if (!empty($wpdb->last_error)) {
                $why = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($wpdb->last_error)));
                $error = new WP_Error('sql_failed', sprintf('Database step %d failed: %s', $done + 1, substr($why, 0, 300)));
                return false;
            }
            $done++;
            if ($done % 200 === 0) {
                $pct = 20 + (int) round(60 * min(1, ftell($fh) / $size));
                $this->update_restore_progress('running', $pct, 'Restoring database... (' . $done . ' steps)');
            }
            return true;
        };

        $ok = self::each_sql_statement($fh, $run);
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        if (!$ok) {
            return $error ?: new WP_Error('sql_failed', 'Database restore stopped');
        }
        return true;
    }

    /**
     * Read SQL statements one at a time (never the whole file), splitting on ";"
     * outside quoted text, so text holding ";" or newlines stays intact.
     * Calls $fn for each; stops when it returns false.
     */
    public static function each_sql_statement($fh, callable $fn) {
        $stmt = '';
        $quote = '';
        $esc = false;
        while (($line = fgets($fh)) !== false) {
            if ($quote === '' && !$esc && trim($stmt) === '') {
                $t = ltrim($line);
                if ($t === '' || strncmp($t, '--', 2) === 0 || $t[0] === '#') {
                    continue; // blank line or comment between statements
                }
            }
            $len = strlen($line);
            $i = 0;
            while ($i < $len) {
                if ($esc) {
                    $stmt .= $line[$i++];
                    $esc = false;
                    continue;
                }
                if ($quote !== '') {
                    $span = strcspn($line, $quote . '\\', $i);
                    $stmt .= substr($line, $i, $span);
                    $i += $span;
                    if ($i >= $len) break;
                    $c = $line[$i++];
                    $stmt .= $c;
                    if ($c === '\\') $esc = true; else $quote = '';
                    continue;
                }
                $span = strcspn($line, "'\"`;", $i);
                $stmt .= substr($line, $i, $span);
                $i += $span;
                if ($i >= $len) break;
                $c = $line[$i++];
                if ($c === ';') {
                    $one = trim($stmt);
                    $stmt = '';
                    if ($one !== '' && $fn($one) === false) return false;
                    continue;
                }
                $stmt .= $c;
                $quote = $c;
            }
        }
        $one = trim($stmt);
        if ($one !== '' && $fn($one) === false) return false;
        return true;
    }

    /**
     * SiteOpsly's own connection and records, which a restore must not roll
     * back: restoring an older backup used to bring back an old connection key
     * and plan, and wipe the record of backups (and restores) made since.
     */
    private function plugin_state_options() {
        return [
            'siteopsly_connection_key', 'siteopsly_cloud_api_key', 'siteopsly_site_id', 'siteopsly_cloud_url',
            'siteopsly_plan', 'siteopsly_plan_checked_at', 'siteopsly_connector',
            'siteopsly_backup_history', 'siteopsly_last_backup_at', 'siteopsly_last_backup_response',
            'siteopsly_backup_job', 'siteopsly_restore_job', 'siteopsly_restore_history',
            // Where this site's backups live, and whether the admin allowed WordPress.org checks:
            // both belong to the site as it is now, not to the backup being restored.
            self::OPTION_STORAGE_KEY, SiteOpsly_Scanner::OPTION_WPORG_CHECKS,
            // The "running" locks as they are now. A backup's dump is made while its own lock
            // is set: restoring it would bring the lock back and refuse backups for 2 hours.
            '_transient_siteopsly_backup_running', '_transient_timeout_siteopsly_backup_running',
            '_transient_siteopsly_restore_processing', '_transient_timeout_siteopsly_restore_processing',
        ];
    }

    private function capture_plugin_state() {
        $missing = new stdClass();
        $state = [];
        foreach ($this->plugin_state_options() as $name) {
            $value = get_option($name, $missing);
            $state[$name] = $value === $missing ? null : ['v' => $value];
        }
        return $state;
    }

    private function put_back_plugin_state(array $state) {
        // The restored tables changed under WordPress's option cache; without a
        // flush, update_option() would see "no change" and skip the write.
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        foreach ($state as $name => $kept) {
            if ($kept === null) {
                delete_option($name);
            } else {
                update_option($name, $kept['v']);
            }
        }
    }

    /**
     * Housekeeping after a restore. Saved values are left exactly as they were
     * in the backup (up to 1.0.59 this step "unwrapped" serialized values, which
     * changed what some plugins read back).
     */
    private function normalize_restored_rows() {
        global $wpdb;

        // Clear the specific cached notices that tend to re-break admin after restores.
        $wpdb->delete($wpdb->options, [ 'option_name' => 'recently_activated' ], [ '%s' ]);
        $wpdb->delete($wpdb->options, [ 'option_name' => 'wp_force_deactivated_plugins' ], [ '%s' ]);
        $like = function ($prefix) use ($wpdb) { return $wpdb->esc_like($prefix) . '%'; };
        $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
            $wpdb->options,
            $like('_site_transient_browser_'),
            $like('_site_transient_timeout_browser_'),
            $like('_site_transient_php_check_'),
            $like('_site_transient_timeout_php_check_')
        ));

        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    private function update_restore_progress($status, $progress, $message = '') {
        $job = get_option('siteopsly_restore_job', []);
        if (empty($job)) return;
        $job['status'] = $status;
        $job['progress'] = max(0, min(100, (int) $progress));
        $job['message'] = $message;
        $job['updated_at'] = time();
        update_option('siteopsly_restore_job', $job);
    }

    /**
     * Backups made before 1.0.59 stored every "%" as WordPress's per-request
     * placeholder ({64 hex characters}), which no later request can undo.
     * Put the "%" back. New dumps carry FORMAT_MARKER and are left alone.
     */
    public static function repair_legacy_dump($sql) {
        if (strpos($sql, self::FORMAT_MARKER) !== false) {
            return $sql;
        }
        return preg_replace('/\{[a-f0-9]{64}\}/', '%', $sql);
    }

    protected function apply_restore_archive(string $archive_path) {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive is required to restore backups');
        }

        $this->update_restore_progress('extracting', 2, 'Opening backup archive...');

        // Extract next to the site (the system temp folder is often small on shared hosting).
        $restore_root = trailingslashit($this->backup_root()) . 'restore-tmp-' . wp_generate_uuid4();
        wp_mkdir_p($restore_root);

        $zip = new ZipArchive();
        if ($zip->open($archive_path) !== true) {
            $this->rrmdir($restore_root);
            return new WP_Error('zip_open_failed', 'Unable to open backup archive');
        }

        // Count entries for extract progress
        $total_entries = $zip->numFiles;
        $zip->close();

        $this->update_restore_progress('extracting', 5, 'Extracting ' . $total_entries . ' files...');

        $zip = new ZipArchive();
        $zip->open($archive_path);
        $extracted = $zip->extractTo($restore_root);
        $zip->close();
        if (!$extracted) {
            $this->rrmdir($restore_root);
            return new WP_Error('zip_extract_failed', 'The backup could not be unpacked (damaged file, or not enough disk space)');
        }

        $this->update_restore_progress('extracting', 15, 'Extraction complete. Preparing database...');

        $db_dump = trailingslashit($restore_root) . 'database.sql';
        if (!file_exists($db_dump) && self::archive_type($restore_root) === 'FILES') {
            $this->update_restore_progress('running', 80, 'Files-only backup: the database stays as it is.');
        } else {
            $plugin_state = $this->capture_plugin_state();
            $db_restore = $this->restore_database_dump($db_dump);
            $this->put_back_plugin_state($plugin_state); // also after a failed step: the tables may be half-written
            delete_transient(self::CLOUD_LIST_CACHE);
            if (is_wp_error($db_restore)) {
                $this->rrmdir($restore_root);
                return $db_restore;
            }
        }

        $this->update_restore_progress('running', 85, 'Database restored. Copying files...');

        // Files: wp-content as it was in the backup, written to this site's
        // content folder. The installed SiteOpsly stays.
        $files = $this->copy_extracted_tree($restore_root, SiteOpsly_Paths::content_dir());
        if (is_wp_error($files)) {
            $this->rrmdir($restore_root);
            return $files;
        }

        $this->update_restore_progress('running', 95, 'Finalizing restore...');

        $this->normalize_restored_rows();

        $this->update_restore_progress('running', 99, 'Cleaning up temporary files...');

        $this->rrmdir($restore_root);
        return true;
    }

    /** FULL, DATABASE or FILES, from the manifest inside an unpacked backup ('' if unknown). */
    private static function archive_type($restore_root) {
        $file = trailingslashit($restore_root) . 'manifest.json';
        $manifest = file_exists($file) ? json_decode((string) file_get_contents($file), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small JSON file inside the unpacked backup
        return is_array($manifest) && isset($manifest['backup_type']) && is_string($manifest['backup_type']) ? strtoupper($manifest['backup_type']) : '';
    }

    /**
     * Restore with a way back: save the current site first, and put it back if
     * any step fails (a half-restored site is worse than the old one).
     */
    private function process_archive_restore($archive_path, $snapshot_id = null) {
        $space = $this->check_restore_space($archive_path);
        if (is_wp_error($space)) {
            return $space;
        }
        $this->update_restore_progress('running', 1, 'Saving a safety copy of the site as it is now...');
        $safety = $this->create_safety_copy();
        if (is_wp_error($safety)) {
            return new WP_Error('safety_copy_failed', 'Restore not started: a safety copy of the current site could not be saved first (' . $safety->get_error_message() . '). Nothing was changed.');
        }

        $restore = $this->apply_restore_archive($archive_path);
        if (is_wp_error($restore)) {
            siteopsly_log('Restore failed, rolling back: ' . $restore->get_error_message());
            $this->update_restore_progress('running', 50, 'Restore failed. Putting the site back as it was...');
            $back = $this->apply_restore_archive($safety);
            if (is_wp_error($back)) {
                // Keep this safety copy: the next restore must not replace it with a copy of the broken site.
                update_option(self::OPTION_KEEP_SAFETY_COPY, basename($safety), false);
                return new WP_Error('restore_failed', $restore->get_error_message() . ' Putting the site back also failed (' . $back->get_error_message() . '). The safety copy is in the pre-restore folder of SiteOpsly\'s backup folder in uploads.');
            }
            // The site is as it was, so older safety copies aren't needed (one kept
            // from an earlier failed put-back stays).
            $this->prune_safety_copies(basename($safety));
            return new WP_Error('restore_failed', $restore->get_error_message() . ' The site was put back as it was before the restore.');
        }

        delete_option(self::OPTION_KEEP_SAFETY_COPY);
        $this->prune_safety_copies(basename($safety));
        update_option('siteopsly_last_backup_status', 'RESTORED');
        update_option('siteopsly_last_backup_at', time());
        return true;
    }

    /**
     * A restore needs room for the safety copy plus the unpacked backup.
     * Refuse up front (nothing changed) rather than fail halfway.
     */
    private function check_restore_space($archive_path) {
        if (!class_exists('ZipArchive') || !function_exists('disk_free_space')) {
            return true;
        }
        $free = @disk_free_space($this->backup_root());
        if (!is_numeric($free)) {
            return true; // host hides it: go ahead, failures are still rolled back
        }
        $zip = new ZipArchive();
        if ($zip->open($archive_path) !== true) {
            return new WP_Error('zip_open_failed', 'Unable to open backup archive');
        }
        $unpacked = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $unpacked += $st ? (int) $st['size'] : 0;
        }
        $zip->close();
        $needed = (int) ($unpacked * 2 + 50 * MB_IN_BYTES); // unpacked backup + safety copy (about the same size) + margin
        if ($free < $needed) {
            return new WP_Error('no_space', sprintf('Not enough disk space to restore safely: about %s needed, %s free. Nothing was changed.', size_format($needed), size_format($free)));
        }
        return true;
    }

    /**
     * Full copy of the site as it is now, in the pre-restore folder. The newest one is
     * kept until the next successful restore; older ones are removed only after the new
     * one is written. One whose own rollback failed is never removed automatically.
     */
    protected function create_safety_copy() {
        $dir = trailingslashit($this->backup_root()) . 'pre-restore';
        $this->ensure_dir($dir);
        $path = $this->create_archive($dir, 'before-restore-' . gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(16, false, false)) . '.zip', 'FULL');
        if (is_wp_error($path)) {
            return $path;
        }
        return file_exists($path) ? $path : new WP_Error('safety_copy_missing', 'Safety copy was not written');
    }

    /** Remove the older safety copies, except $keep and one a failed rollback still needs. */
    private function prune_safety_copies($keep) {
        $needed = (string) get_option(self::OPTION_KEEP_SAFETY_COPY, '');
        foreach ((array) glob(trailingslashit($this->backup_root()) . 'pre-restore/before-restore-*.zip') as $file) {
            $name = basename($file);
            if ($name !== $keep && $name !== $needed) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * SiteOpsly's private folder: uploads/siteopsly/<random>/<sub>. The random
     * part is made once per site, so archives (database dumps, wp-config.php
     * copies) can't be found by guessing on servers that ignore .htaccess
     * (nginx). .htaccess, web.config and index.php in each folder are extra locks.
     */
    public static function storage_dir($sub = '') {
        $upload_dir = wp_upload_dir(null, false);
        $base = trailingslashit($upload_dir['basedir']) . 'siteopsly';
        $key = get_option(self::OPTION_STORAGE_KEY);
        if (!is_string($key) || !preg_match('/^[a-z0-9]{24}$/', $key)) {
            $key = self::create_storage_key($base);
        }
        $dir = $base . '/' . $key . ($sub !== '' ? '/' . $sub : '');
        self::protect_dir($base);
        self::protect_dir($base . '/' . $key);
        if ($sub !== '') {
            self::protect_dir($dir);
        }
        return $dir;
    }

    /**
     * Make the folder key once. Two requests at the same moment must agree on it, so it is
     * written with INSERT IGNORE (only the first one wins) and read back from the database.
     * Uninstall deletes the option but keeps the backups: after a reinstall, the one folder
     * that is there is used again.
     */
    private static function create_storage_key($base) {
        global $wpdb;
        $existing = array_values(array_filter((array) glob($base . '/*', GLOB_ONLYDIR), function ($path) {
            return (bool) preg_match('/^[a-z0-9]{24}$/', basename($path));
        }));
        $key = count($existing) === 1 ? basename($existing[0]) : strtolower(wp_generate_password(24, false, false));
        if (get_option(self::OPTION_STORAGE_KEY, null) !== null) {
            delete_option(self::OPTION_STORAGE_KEY); // not a valid key: replace it
        }
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION_STORAGE_KEY, $key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic create, as WP_Upgrader::create_lock() does
        wp_cache_delete(self::OPTION_STORAGE_KEY, 'options');
        wp_cache_delete('notoptions', 'options');
        $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_STORAGE_KEY)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read back what the first request wrote
        return is_string($stored) && preg_match('/^[a-z0-9]{24}$/', $stored) ? $stored : $key;
    }

    /** Local backups: one folder per snapshot (named by wp_generate_uuid4()). */
    public function backup_root() {
        return self::storage_dir('backups');
    }

    private function ensure_dir($path) {
        if (!file_exists($path)) {
            wp_mkdir_p($path);
        }
        self::write_index_file($path);
        return is_dir($path);
    }

    /**
     * Block web access to a SiteOpsly folder inside uploads (backups, restores).
     * .htaccess covers Apache/LiteSpeed, web.config covers IIS, index.php stops
     * folder listing everywhere. On nginx the random snapshot folder names are
     * the remaining protection, which is why archives are removed after upload.
     */
    public static function protect_dir($dir) {
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }
        if (!is_dir($dir)) {
            return false;
        }
        $dir = trailingslashit($dir);
        if (!file_exists($dir . '.htaccess')) {
            @file_put_contents($dir . '.htaccess', "# SiteOpsly: no web access to backup files\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
        }
        if (!file_exists($dir . 'web.config')) {
            @file_put_contents($dir . 'web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
        }
        self::write_index_file($dir);
        return true;
    }

    private static function write_index_file($dir) {
        $index = trailingslashit($dir) . 'index.php';
        if (is_dir($dir) && !file_exists($index)) {
            @file_put_contents($index, "<?php\n// Silence is golden.\n");
        }
    }

    /** Snapshot folders are named by wp_generate_uuid4(); nothing else is touched. */
    private function local_snapshot_dirs() {
        $root = $this->backup_root();
        if (!is_dir($root)) {
            return [];
        }
        $dirs = [];
        foreach ((array) glob(trailingslashit($root) . '*', GLOB_ONLYDIR) as $dir) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', basename($dir))) {
                // Date of the archive itself: the folder's own date changes when
                // index.php is written into it.
                $zips = (array) glob(trailingslashit($dir) . '*.zip');
                $dirs[$dir] = $zips ? max(array_map('filemtime', $zips)) : (int) @filemtime($dir);
            }
        }
        arsort($dirs);
        return array_keys($dirs);
    }

    /**
     * Measure what a full backup would hold: wp-content by part (skipping the
     * same folders backups skip) plus the database. Stops after $budget
     * seconds on very big sites and says the result is a minimum.
     */
    public function measure_site_size($budget = 20) {
        $started = microtime(true);
        $parts = ['uploads' => 0, 'plugins' => 0, 'themes' => 0, 'other' => 0];
        $files = 0;
        $partial = false;
        $content = rtrim(str_replace('\\', '/', SiteOpsly_Paths::content_dir()), '/');
        $upload_dir = wp_upload_dir(null, false);
        $map = [
            'uploads' => rtrim(str_replace('\\', '/', $upload_dir['basedir']), '/'),
            'plugins' => rtrim(str_replace('\\', '/', SiteOpsly_Paths::plugins_dir()), '/'),
            'themes' => rtrim(str_replace('\\', '/', get_theme_root()), '/'),
        ];
        if (is_dir($content)) {
            try {
                $dir = new RecursiveDirectoryIterator($content, FilesystemIterator::SKIP_DOTS);
                $filter = new RecursiveCallbackFilterIterator($dir, function ($item) use ($content) {
                    $path = str_replace('\\', '/', $item->getPathname());
                    return !self::is_excluded_path('wp-content/' . ltrim(substr($path, strlen($content)), '/'));
                });
                $it = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
                foreach ($it as $item) {
                    if (!$item->isFile() || $item->isLink()) {
                        continue;
                    }
                    $size = (int) $item->getSize();
                    $path = str_replace('\\', '/', $item->getPathname());
                    $part = 'other';
                    foreach ($map as $name => $base) {
                        if ($base !== '' && strpos($path, $base . '/') === 0) {
                            $part = $name;
                            break;
                        }
                    }
                    $parts[$part] += $size;
                    if ((++$files % 500) === 0 && microtime(true) - $started > $budget) {
                        $partial = true;
                        break;
                    }
                }
            } catch (Exception $e) {
                $partial = true;
            }
        }
        $database = $this->measure_database_size();
        $free = function_exists('disk_free_space') ? @disk_free_space($content) : false;
        $size = [
            'total' => array_sum($parts) + (int) $database,
            'uploads' => $parts['uploads'],
            'plugins' => $parts['plugins'],
            'themes' => $parts['themes'],
            'other' => $parts['other'],
            'database' => $database,
            'files' => $files,
            'partial' => $partial,
            'disk_free' => $free === false ? null : (int) $free,
            'measured_at' => time(),
        ];
        update_option(self::SITE_SIZE_OPTION, $size, false);
        return $size;
    }

    /** Tables of this site (its prefix) in bytes; null where it can't be read (e.g. SQLite). */
    private function measure_database_size() {
        global $wpdb;
        if (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') {
            return null;
        }
        $like = $wpdb->esc_like($wpdb->prefix) . '%';
        $bytes = $wpdb->get_var($wpdb->prepare(
            'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
            DB_NAME,
            $like
        ));
        return $bytes === null ? null : (int) $bytes;
    }

    /** The last measurement, or null. */
    public function get_site_size() {
        $size = get_option(self::SITE_SIZE_OPTION, null);
        return is_array($size) && isset($size['total']) ? $size : null;
    }

    /** Hourly: measure again when the last one is over 12 hours old. */
    public function maybe_measure_site_size() {
        $size = $this->get_site_size();
        if (!$size || time() - (int) $size['measured_at'] > 12 * HOUR_IN_SECONDS) {
            $this->measure_site_size();
        }
    }

    public function ajax_measure_site_size() {
        check_ajax_referer('siteopsly-nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        wp_send_json_success($this->measure_site_size(25));
    }

    /**
     * Warnings for the Backups page, before a backup fails: too big for one
     * backup, won't fit the storage, storage holds fewer days than the plan
     * keeps, not enough free disk to build the archive.
     * Each: ['level' => 'error'|'warning'|'info', 'text' => ...].
     */
    public function get_size_warnings($size, $storage) {
        $out = [];
        if (!$size) {
            return $out;
        }
        $total = (int) $size['total'];
        $est = self::human_bytes($total) . (!empty($size['partial']) ? '+' : '');
        if (is_array($storage)) {
            $max = isset($storage['maxBackupBytes']) ? (int) $storage['maxBackupBytes'] : 0;
            $allow = isset($storage['allowanceBytes']) ? (int) $storage['allowanceBytes'] : 0;
            if ($max > 0 && $total > $max) {
                $out[] = ['level' => 'error', 'text' => sprintf('This site is about %s, bigger than the largest backup your SiteOpsly storage takes (%s). Backups are still made and kept on this server; only the offsite copy is skipped.', $est, self::human_bytes($max))];
            } elseif ($allow > 0 && $total > $allow) {
                $out[] = ['level' => 'error', 'text' => sprintf('This site is about %s, more than your SiteOpsly backup storage (%s). Backups are still made and kept on this server; add storage or upgrade in SiteOpsly to store them offsite.', $est, self::human_bytes($allow))];
            } elseif (isset($storage['daysOfHistory'], $storage['retentionDays']) && $storage['daysOfHistory'] !== null && (int) $storage['daysOfHistory'] < (int) $storage['retentionDays']) {
                $out[] = ['level' => 'info', 'text' => sprintf('Your SiteOpsly storage holds about %d day%s of offsite backups for this site (your plan keeps offsite copies for %d days). Add storage or upgrade in SiteOpsly to keep them all.', (int) $storage['daysOfHistory'], (int) $storage['daysOfHistory'] === 1 ? '' : 's', (int) $storage['retentionDays'])];
            }
        }
        if (!empty($size['disk_free']) && $total > (int) $size['disk_free']) {
            $out[] = ['level' => 'error', 'text' => sprintf('Your server has %s free, but a backup needs room for about %s while it is built. Free up space or ask your host.', self::human_bytes((int) $size['disk_free']), $est)];
        }
        return $out;
    }

    public static function human_bytes($bytes) {
        $bytes = (float) $bytes;
        if ($bytes >= 1073741824) {
            return ($bytes >= 10737418240 ? round($bytes / 1073741824) : round($bytes / 1073741824, 1)) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576) . ' MB';
        }
        return max(0, round($bytes / 1024)) . ' KB';
    }

    /**
     * Keep only the newest $keep local backup copies. Only snapshot folders are
     * touched (pre-update plugin copies live in the separate updates folder).
     */
    public function prune_local_backups($keep = 2) {
        $removed = 0;
        foreach (array_slice($this->local_snapshot_dirs(), max(0, (int) $keep)) as $dir) {
            $this->rrmdir($dir);
            $removed++;
        }
        return $removed;
    }

    const OLD_STORE_DIRS = ['siteopsly-backups' => 'backups', 'siteopsly-restores' => 'restores'];

    /**
     * Move for sites upgrading from 1.0.71 or older: the old, guessable folders
     * (uploads/siteopsly-backups and uploads/siteopsly-restores) move into the
     * private folder. Snapshot folders and safety copies go to backups/, plugin
     * copies taken before updates go to updates/. Nothing is deleted. If something
     * can't be moved it stays where it is, the Backups page says so, and the
     * move is tried again a day later.
     */
    public function maybe_secure_local_store() {
        if (get_option('siteopsly_backup_store_secured') === '1.0.72' || get_transient('siteopsly_store_move_wait')) {
            return;
        }
        // One request at a time (the first ones after the upgrade may run together).
        global $wpdb;
        $locked = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('siteopsly_store_move_lock', %s, 'no')", (string) time())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic lock, as WP_Upgrader::create_lock() does
        if (!$locked) {
            $since = (int) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteopsly_store_move_lock'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read the lock without the options cache
            if (time() - $since < 10 * MINUTE_IN_SECONDS) {
                return;
            }
            $wpdb->update($wpdb->options, ['option_value' => (string) time()], ['option_name' => 'siteopsly_store_move_lock']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- take over a lock left by a stopped request
        }
        wp_cache_delete('siteopsly_store_move_lock', 'options');
        wp_cache_delete('notoptions', 'options');
        $base = trailingslashit(self::uploads_basedir());
        $left = 0;
        foreach (self::OLD_STORE_DIRS as $old => $new) {
            $from = $base . $old;
            if (!is_dir($from)) {
                continue;
            }
            $moved = 0;
            foreach ((array) glob(trailingslashit($from) . '*') as $item) {
                $name = basename($item);
                if (in_array($name, ['.htaccess', 'web.config', 'index.php'], true)) {
                    continue;
                }
                // Snapshot folders, older flat <id>.zip backups and safety copies are backups;
                // everything else there is a plugin copy taken before an update.
                $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
                $is_snapshot = is_dir($item)
                    ? (preg_match('/^' . $uuid . '$/i', $name) || $name === 'pre-restore')
                    : (bool) preg_match('/^' . $uuid . '\.zip$/i', $name);
                $to = self::storage_dir($new === 'backups' && !$is_snapshot ? 'updates' : $new);
                if (!file_exists($to . '/' . $name) && @rename($item, $to . '/' . $name)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same-disk move inside uploads
                    $moved++;
                } else {
                    siteopsly_log('Could not move uploads/' . $old . '/' . $name . ' into the private backup folder; it stays where it is.');
                }
            }
            $remaining = array_diff((array) scandir($from), ['.', '..', '.htaccess', 'web.config', 'index.php']);
            if (!$remaining) {
                $this->rrmdir($from);
            }
            $left += count($remaining);
            if ($moved) {
                siteopsly_log('Moved ' . $moved . ' item(s) from uploads/' . $old . ' into the private backup folder.');
            }
        }
        delete_option('siteopsly_store_move_lock');
        if ($left) {
            set_transient('siteopsly_store_move_wait', 1, DAY_IN_SECONDS);
            return;
        }
        update_option('siteopsly_backup_store_secured', '1.0.72');
    }

    /** Warnings for the Backups page: old backup folders that could not be moved yet. */
    public function old_store_warnings() {
        $base = trailingslashit(self::uploads_basedir());
        foreach (array_keys(self::OLD_STORE_DIRS) as $old) {
            if (is_dir($base . $old) && array_diff((array) scandir($base . $old), ['.', '..', '.htaccess', 'web.config', 'index.php'])) {
                return [['level' => 'warning', 'text' => sprintf('Some older backup files in uploads/%s could not be moved into SiteOpsly\'s private folder (check the folder\'s file permissions). They are still there and may be reachable from the web on servers that ignore .htaccess. SiteOpsly tries again daily; you can also move or delete them yourself.', $old)]];
            }
        }
        return [];
    }

    private function sql_value($value) {
        if ($value === null) return 'NULL';
        if (is_bool($value)) return $value ? '1' : '0';
        if (is_numeric($value) && !is_string($value)) return (string) $value;
        global $wpdb;
        // esc_sql() swaps "%" for a placeholder that only this request can undo.
        $escaped = esc_sql($value);
        if (method_exists($wpdb, 'remove_placeholder_escape')) {
            $escaped = $wpdb->remove_placeholder_escape($escaped);
        }
        return "'" . $escaped . "'";
    }

    private function dump_database($target_dir) {
        global $wpdb;

        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%'));
        if (empty($tables)) {
            return new WP_Error('no_tables', 'No database tables found for backup');
        }

        $sql_file = trailingslashit($target_dir) . 'database.sql';
        $fh = @fopen($sql_file, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        if (!$fh) {
            return new WP_Error('dump_open_failed', 'Could not write the database file (check disk space and permissions)');
        }
        $write = function ($text) use ($fh) {
            return fwrite($fh, $text) === strlen($text); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        };
        $fail = function ($message) use ($fh, $sql_file) {
            fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
            wp_delete_file($sql_file);
            return new WP_Error('dump_failed', $message);
        };

        $header = "-- SiteOpsly backup database dump\n" . self::FORMAT_MARKER . "\n-- Generated: " . gmdate('c') . "\n\n";
        $header .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
        $header .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";
        if (!$write($header)) {
            return $fail('Could not write the database file (disk full?)');
        }

        // Rows are read in batches so big tables (orders, logs) never sit in memory at once.
        $batch = 1000;
        foreach ($tables as $table) {
            $create_row = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N);
            if (!$create_row || empty($create_row[1])) {
                continue;
            }
            if (!$write("DROP TABLE IF EXISTS `{$table}`;\n" . $create_row[1] . ";\n\n")) {
                return $fail('Could not write the database file (disk full?)');
            }

            $key = $this->single_numeric_key($table);
            $last = null;
            $offset = 0;
            do {
                if ($key && $last === null) {
                    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY %i LIMIT %d', $table, $key, $batch), ARRAY_A);
                } elseif ($key) {
                    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE %i > %d ORDER BY %i LIMIT %d', $table, $key, $last, $key, $batch), ARRAY_A);
                } else {
                    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i LIMIT %d, %d', $table, $offset, $batch), ARRAY_A);
                }
                if (!empty($wpdb->last_error)) {
                    return $fail("Reading table {$table} failed: " . $wpdb->last_error);
                }
                $count = is_array($rows) ? count($rows) : 0;
                if ($count) {
                    $columns = '`' . implode('`, `', array_keys($rows[0])) . '`';
                    $out = '';
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($row as $value) {
                            $values[] = $this->sql_value($value);
                        }
                        $out .= "INSERT INTO `{$table}` ({$columns}) VALUES (" . implode(', ', $values) . ");\n";
                    }
                    if (!$write($out)) {
                        return $fail('Could not write the database file (disk full?)');
                    }
                    if ($key) {
                        $last = (int) $rows[$count - 1][$key];
                    }
                }
                $this->keep_backup_alive();
                $offset += $batch;
                unset($rows, $out);
                $wpdb->flush();
            } while ($count === $batch);
            $write("\n");
        }

        if (!$write("SET FOREIGN_KEY_CHECKS = 1;\n")) {
            return $fail('Could not write the database file (disk full?)');
        }
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        return $sql_file;
    }

    /** The table's primary key when it is one whole-number column (fast paging); otherwise null. */
    private function single_numeric_key($table) {
        global $wpdb;
        $cols = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $table), ARRAY_A);
        $keys = [];
        foreach ((array) $cols as $col) {
            if (isset($col['Key']) && $col['Key'] === 'PRI') {
                $keys[] = $col;
            }
        }
        if (count($keys) !== 1 || !preg_match('/int/i', (string) $keys[0]['Type'])) {
            return null;
        }
        return $keys[0]['Field'];
    }

    /** Adds $source_dir to the zip as $archive_prefix/... (e.g. the content folder as wp-content/...). */
    private function add_directory_to_zip($zip, $source_dir, $archive_prefix) {
        if (!is_dir($source_dir)) return;

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source_dir, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $base = rtrim(str_replace('\\', '/', $source_dir), '/') . '/';

        foreach ($files as $file) {
            $this->keep_backup_alive();
            $path = str_replace('\\', '/', $file->getPathname());
            if (strpos($path, $base) !== 0) continue;
            $relative_path = $archive_prefix . '/' . substr($path, strlen($base));
            if (self::is_excluded_path($relative_path)) continue;

            if ($file->isDir()) {
                $zip->addEmptyDir($relative_path);
            } elseif ($file->isReadable()) {
                $zip->addFile($file->getPathname(), $relative_path);
            }
        }
    }

    /** wp-config.php (may sit one folder up) and .htaccess, for rebuilding on a new host. */
    private function add_site_extras($zip) {
        $config = ABSPATH . 'wp-config.php';
        if (!file_exists($config)) {
            $up = dirname(ABSPATH) . '/wp-config.php';
            if (file_exists($up) && !file_exists(dirname(ABSPATH) . '/wp-settings.php')) {
                $config = $up;
            }
        }
        $added = false;
        foreach (['wp-config.php' => $config, '.htaccess' => ABSPATH . '.htaccess'] as $name => $path) {
            if (is_readable($path)) {
                $zip->addFile($path, self::EXTRA_DIR . '/' . $name);
                $added = true;
            }
        }
        if ($added) {
            $zip->addFromString(self::EXTRA_DIR . '/README.txt',
                "These files are a copy for rebuilding the site on a new host.\n" .
                "SiteOpsly never restores them automatically: wp-config.php holds the database\n" .
                "login of the server the backup was made on.\n");
        }
    }

    private function create_archive($snapshot_dir, $filename, $type = 'FULL') {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive is required to create backups');
        }

        $archive_path = trailingslashit($snapshot_dir) . $filename;

        // Write backup metadata alongside the archive
        $meta_file = trailingslashit($snapshot_dir) . '.backup-meta.json';
        file_put_contents($meta_file, wp_json_encode([
            'id' => basename($snapshot_dir),
            'filename' => $filename,
            'type' => $type,
            'created_at' => gmdate('c'),
            'site' => get_bloginfo('name'),
        ]));
        $zip = new ZipArchive();
        if ($zip->open($archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return new WP_Error('zip_failed', 'Unable to create backup archive');
        }

        $manifest = [
            'site_name' => get_bloginfo('name'),
            'site_url' => home_url(),
            'site_id' => $this->cloud_sync->get_site_id(),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => phpversion(),
            'created_at' => gmdate('c'),
            'backup_type' => $type,
        ];

        $manifest_path = trailingslashit($snapshot_dir) . 'manifest.json';
        file_put_contents($manifest_path, wp_json_encode($manifest, JSON_PRETTY_PRINT));
        $zip->addFile($manifest_path, 'manifest.json');

        if ($type !== 'FILES') {
            $db_sql = $this->dump_database($snapshot_dir);
            if (is_wp_error($db_sql)) {
                $zip->close();
                return $db_sql;
            }
            $zip->addFile($db_sql, 'database.sql');
        }

        if ($type !== 'DATABASE') {
            // Stored as wp-content/... whatever the folder is called or wherever it is.
            $this->add_directory_to_zip($zip, SiteOpsly_Paths::content_dir(), 'wp-content');
            $this->add_site_extras($zip);
        }

        // close() does the compressing, which takes long on a big site.
        if ($this->keep_alive && method_exists($zip, 'registerProgressCallback')) {
            $zip->registerProgressCallback(0.01, function () {
                $this->keep_backup_alive();
            });
        }
        if (!$zip->close()) {
            wp_delete_file($archive_path);
            return new WP_Error('zip_failed', 'Could not finish the backup archive (disk full, or a file could not be read)');
        }

        wp_delete_file($manifest_path);
        if (!empty($db_sql) && file_exists($db_sql)) {
            wp_delete_file($db_sql);
        }

        return $archive_path;
    }

    /** This server can encrypt pieces itself (AES-256-GCM), so they can go straight to storage. */
    private function can_encrypt_pieces() {
        return function_exists('openssl_encrypt') && function_exists('openssl_get_cipher_methods')
            && in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()), true);
    }

    /**
     * One encrypted piece, in SiteOpsly's stored format:
     * header | iv(12) | ciphertext | tag(16), authenticated with header | index | final.
     */
    private function encrypt_piece($header, $key, $index, $final, $data) {
        $iv = random_bytes(12);
        $tag = '';
        $aad = $header . pack('N', $index) . ($final ? "\x01" : "\x00");
        $ct = openssl_encrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($ct === false || strlen($tag) !== 16) {
            return false;
        }
        return $header . $iv . $ct . $tag;
    }

    /**
     * Send the archive to SiteOpsly in pieces (8 MB each by default): only one
     * piece is in memory at a time, each is checked and retried if it fails,
     * and SiteOpsly checks the whole stored copy at the end.
     *
     * With SiteOpsly storage that allows it, each piece is encrypted here with
     * this backup's own key and sent straight to storage, so the backup never
     * passes through the SiteOpsly app. A piece storage won't take (host blocks
     * it, link expired) goes through SiteOpsly instead, as before.
     * Falls back to one request for SiteOpsly servers without pieces.
     */
    private function upload_archive($archive_path, $filename, $type = 'FULL') {
        $site_id = rawurlencode($this->cloud_sync->get_site_id());
        $size = filesize($archive_path);
        $checksum = hash_file('sha256', $archive_path);

        $start = $this->cloud_post('/api/backups/upload/' . $site_id . '/start', [
            'filename' => $filename, 'type' => $type, 'size' => $size, 'checksum' => $checksum,
            'direct' => $this->can_encrypt_pieces(),
        ], 60);
        if (is_wp_error($start)) {
            return $start;
        }
        $code = (int) wp_remote_retrieve_response_code($start);
        $body = json_decode(wp_remote_retrieve_body($start), true);
        if ($code === 404 && empty($body['error'])) {
            return $this->upload_archive_single($archive_path, $filename, $type, $checksum);
        }
        $not_due = $this->offsite_not_due($code, $body);
        if ($not_due) {
            return $not_due;
        }
        if ($code >= 400 || empty($body['uploadId'])) {
            return new WP_Error('upload_failed', isset($body['error']) && is_scalar($body['error']) ? sanitize_text_field((string) $body['error']) : 'SiteOpsly did not accept the backup (HTTP ' . $code . ')', ['status' => $code]);
        }
        $part_size = isset($body['partSize']) ? (int) $body['partSize'] : 0;
        $count = isset($body['partCount']) ? (int) $body['partCount'] : 0;
        if (!is_string($body['uploadId']) || $part_size < 1 || $count < 1) {
            return new WP_Error('upload_failed', 'SiteOpsly sent an upload answer this plugin does not understand.');
        }

        $upload_id = rawurlencode($body['uploadId']);
        $base = rtrim($this->cloud_sync->get_cloud_url(), '/') . '/api/backups/upload/' . $site_id . '/' . $upload_id;
        $connection_key = get_option('siteopsly_connection_key', '');

        // Straight to storage: this backup's key stays in memory only.
        $direct = null;
        if (!empty($body['direct']['header']) && !empty($body['direct']['key'])) {
            $d_header = base64_decode($body['direct']['header'], true);
            $d_key = base64_decode($body['direct']['key'], true);
            if ($d_header !== false && $d_key !== false && strlen($d_key) === 32) {
                $direct = ['header' => $d_header, 'key' => $d_key, 'links' => [], 'links_at' => 0, 'off' => false];
            }
        }
        $via_app = 0;

        $fh = fopen($archive_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        if (!$fh) {
            return new WP_Error('read_failed', 'Unable to read backup archive');
        }
        for ($n = 1; $n <= $count; $n++) {
            $data = '';
            while (strlen($data) < $part_size && !feof($fh)) {
                $chunk = fread($fh, $part_size - strlen($data)); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
                if ($chunk === false || $chunk === '') break;
                $data .= $chunk;
            }
            $sent = false;
            $last_error = '';
            if ($direct && !$direct['off']) {
                $sent = $this->send_piece_direct($direct, $base, $connection_key, $n, $count, $data, $last_error);
                if (!$sent) {
                    $via_app++;
                    if ($via_app >= 3) {
                        $direct['off'] = true; // storage keeps refusing: send the rest through SiteOpsly
                    }
                }
            }
            for ($attempt = 1; $attempt <= 4 && !$sent; $attempt++) {
                $res = wp_remote_request($base . '/part/' . $n, [
                    'method' => 'PUT',
                    'timeout' => 180,
                    'headers' => [
                        'X-SiteOpsly-Key' => $connection_key,
                        'Content-Type' => 'application/octet-stream',
                        'X-Part-Checksum' => hash('sha256', $data),
                    ],
                    'body' => $data,
                ]);
                $rc = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
                if ($rc === 200) {
                    $sent = true;
                    break;
                }
                $rb = is_wp_error($res) ? [] : (array) json_decode(wp_remote_retrieve_body($res), true);
                $last_error = is_wp_error($res) ? $res->get_error_message() : (isset($rb['error']) ? sanitize_text_field((string) $rb['error']) : 'HTTP ' . $rc);
                if ($rc >= 400 && $rc < 500 && $rc !== 408 && $rc !== 422 && $rc !== 429) {
                    break; // refused for good (upload closed, wrong size...): retrying won't help
                }
                sleep(min(30, 3 * $attempt));
            }
            if (!$sent) {
                fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
                return new WP_Error('upload_failed', sprintf('Uploading piece %d of %d failed: %s', $n, $count, $last_error));
            }
            unset($data);
            $this->update_backup_job('UPLOADING', 60 + (int) floor(35 * $n / max(1, $count)), sprintf('Uploading to SiteOpsly (%d of %d)...', $n, $count));
        }
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams large backup files; WP_Filesystem has no streaming API
        if ($direct) {
            $direct['key'] = str_repeat("\0", 32);
            $direct = null;
        }

        $this->update_backup_job('UPLOADING', 96, 'SiteOpsly is checking the stored copy...');
        $done = wp_remote_post($base . '/complete', [
            'timeout' => 900,
            'headers' => ['X-SiteOpsly-Key' => $connection_key, 'Content-Type' => 'application/json'],
            'body' => '{}',
        ]);
        if (is_wp_error($done)) {
            return $done;
        }
        $code = (int) wp_remote_retrieve_response_code($done);
        $resp_body = json_decode(wp_remote_retrieve_body($done), true);
        if ($code >= 400) {
            return new WP_Error('upload_failed', isset($resp_body['error']) ? sanitize_text_field((string) $resp_body['error']) : 'Backup upload failed (HTTP ' . $code . ')');
        }
        return $resp_body;
    }

    /**
     * Encrypt one piece and PUT it straight to storage. Links come from
     * SiteOpsly in batches and are renewed before they expire. Returns false
     * (with the reason) if storage won't take it, so the caller can send the
     * piece through SiteOpsly instead.
     */
    private function send_piece_direct(&$direct, $base, $connection_key, $n, $count, $data, &$last_error) {
        if (empty($direct['links'][$n]) || time() - $direct['links_at'] > 45 * MINUTE_IN_SECONDS) {
            $res = wp_remote_post($base . '/links', [
                'timeout' => 30,
                'headers' => ['X-SiteOpsly-Key' => $connection_key, 'Content-Type' => 'application/json'],
                'body' => wp_json_encode(['from' => $n, 'count' => 50]),
            ]);
            $rb = is_wp_error($res) ? [] : (array) json_decode(wp_remote_retrieve_body($res), true);
            if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200 || empty($rb['links'])) {
                $last_error = is_wp_error($res) ? $res->get_error_message() : (isset($rb['error']) ? sanitize_text_field((string) $rb['error']) : 'no upload links');
                return false;
            }
            $direct['links'] = [];
            foreach ((array) $rb['links'] as $l) {
                // Storage links are plain HTTPS addresses; anything else is ignored.
                if (is_array($l) && isset($l['n'], $l['url']) && is_string($l['url']) && wp_http_validate_url($l['url']) && strpos($l['url'], 'https://') === 0) {
                    $direct['links'][(int) $l['n']] = $l['url'];
                }
            }
            $direct['links_at'] = time();
            if (empty($direct['links'][$n])) {
                $last_error = 'no upload link for piece ' . $n;
                return false;
            }
        }
        $piece = $this->encrypt_piece($direct['header'], $direct['key'], $n - 1, $n === $count, $data);
        if ($piece === false) {
            $last_error = 'could not encrypt the piece';
            return false;
        }
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $res = wp_safe_remote_request($direct['links'][$n], [
                'method' => 'PUT',
                'timeout' => 180,
                'headers' => ['Content-Type' => 'application/octet-stream'],
                'body' => $piece,
            ]);
            $rc = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
            if ($rc === 200) {
                return true;
            }
            $last_error = is_wp_error($res) ? $res->get_error_message() : 'storage answered HTTP ' . $rc;
            if ($rc === 403) {
                $direct['links_at'] = 0; // link expired or refused: get fresh links next time
                break;
            }
            sleep(min(20, 3 * $attempt));
        }
        return false;
    }

    /**
     * SiteOpsly's answer when the plan has had its offsite backup for now (Free:
     * one a week). Not a failure: the backup stays on this server.
     */
    private function offsite_not_due($code, $body) {
        if ($code !== 409 || !is_array($body) || !isset($body['code']) || $body['code'] !== 'offsite_not_due') {
            return null;
        }
        $message = isset($body['error']) && is_scalar($body['error']) ? sanitize_text_field((string) $body['error']) : 'Your plan has already stored its offsite backup for now.';
        return new WP_Error('offsite_not_due', $message);
    }

    /** Older SiteOpsly servers: the whole archive in one request. */
    private function upload_archive_single($archive_path, $filename, $type, $checksum) {
        $cloud_url = rtrim($this->cloud_sync->get_cloud_url(), '/');
        $body = file_get_contents($archive_path);
        if ($body === false) {
            return new WP_Error('read_failed', 'Unable to read backup archive');
        }
        $response = wp_remote_post($cloud_url . '/api/backups/upload/' . rawurlencode($this->cloud_sync->get_site_id()), [
            'timeout' => 300,
            'headers' => [
                'X-SiteOpsly-Key' => get_option('siteopsly_connection_key', ''),
                'Content-Type' => 'application/zip',
                'X-Backup-Filename' => $filename,
                'X-Backup-Type' => $type,
                'X-Backup-Encrypted' => 'false',
                'X-Backup-Checksum' => $checksum,
            ],
            'body' => $body,
        ]);
        unset($body);
        if (is_wp_error($response)) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $resp_body = json_decode(wp_remote_retrieve_body($response), true);
        $not_due = $this->offsite_not_due($code, $resp_body);
        if ($not_due) {
            return $not_due;
        }
        if ($code >= 400) {
            return new WP_Error('upload_failed', isset($resp_body['error']) ? sanitize_text_field((string) $resp_body['error']) : 'Backup upload failed');
        }
        return $resp_body;
    }

    public function create_and_upload_backup($type = 'FULL') {
        // Prevent PHP timeout AND survive client disconnects
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }

        // Prevent concurrent backups
        if (get_transient('siteopsly_backup_running')) {
            return new WP_Error('backup_in_progress', 'A backup is already in progress');
        }
        // Fresh times before the lock: queue_backup() judges a stuck lock by them.
        update_option('siteopsly_backup_job', [
            'status' => 'IN_PROGRESS',
            'progress' => 5,
            'message' => 'Starting backup...',
            'started_at' => time(),
            'updated_at' => time(),
        ]);
        set_transient('siteopsly_backup_running', 1, 2 * HOUR_IN_SECONDS);
        $this->mark_backup_status('IN_PROGRESS');

        $root = $this->backup_root();
        self::protect_dir($root);

        $snapshot_id = wp_generate_uuid4();
        $snapshot_dir = trailingslashit($root) . $snapshot_id;
        $this->ensure_dir($snapshot_dir);

        $site_slug = sanitize_title(get_bloginfo('name') ?: 'site');
        $filename = sprintf('%s-%s.zip', $site_slug, gmdate('Ymd-His'));

        // Not enough free disk to build the archive: say so now instead of failing halfway.
        $measured = $this->get_site_size();
        if ($type === 'FULL' && $measured && function_exists('disk_free_space')) {
            $free = @disk_free_space($root);
            if ($free !== false && (int) $measured['total'] > (int) $free) {
                $why = sprintf('Not enough free disk space on this server for a backup: about %s needed, %s free.', self::human_bytes((int) $measured['total']), self::human_bytes((int) $free));
                $this->rrmdir($snapshot_dir);
                delete_transient('siteopsly_backup_running');
                $this->mark_backup_status('FAILED');
                $this->update_backup_job('FAILED', 0, $why);
                $this->report_backup_failure($why, $type);
                return new WP_Error('disk_full', $why);
            }
        }

        $this->update_backup_job('CREATING_ARCHIVE', 15, 'Creating backup archive...');
        $this->keep_alive = true;
        $archive_path = $this->create_archive($snapshot_dir, $filename, $type);
        $this->keep_alive = false;
        if (is_wp_error($archive_path)) {
            $this->mark_backup_status('FAILED');
            $this->update_backup_job('FAILED', 0, 'Archive creation failed: ' . $archive_path->get_error_message());
            $this->rrmdir($snapshot_dir);
            $this->report_backup_failure('Creating the backup file failed: ' . $archive_path->get_error_message(), $type);
            return $archive_path;
        }

        $this->update_backup_job('UPLOADING', 60, 'Uploading to cloud...');

        $backup_response = [
            'id' => $snapshot_id,
            'filename' => $filename,
            'storage' => 'local',
            'path' => $archive_path,
            'type' => $type,
            'size' => (int) @filesize($archive_path),
        ];

        if ($this->cloud_sync->is_connected()) {
            $upload = $this->upload_archive($archive_path, $filename, $type);
            if (is_wp_error($upload) && $upload->get_error_code() === 'offsite_not_due') {
                $backup_response['cloud_sync'] = 'not_due';
                $backup_response['cloud_error'] = $upload->get_error_message();
                $this->mark_backup_status('COMPLETED_LOCAL');
                $this->update_backup_job('COMPLETED_LOCAL', 100, 'Backup saved on this server. ' . $upload->get_error_message());
            } elseif (is_wp_error($upload)) {
                $backup_response['cloud_sync'] = 'failed';
                $backup_response['cloud_error'] = $upload->get_error_message();
                $this->mark_backup_status('COMPLETED_LOCAL');
                $this->update_backup_job('COMPLETED_LOCAL', 100, 'Backup saved locally. Cloud upload failed: ' . $upload->get_error_message());
                $this->report_backup_failure('Upload to SiteOpsly failed: ' . $upload->get_error_message() . ' (a copy was kept on the website)', $type);
            } else {
                $backup_response['storage'] = 'cloud';
                $backup_response['cloud_sync'] = 'completed';
                if (is_array($upload) && isset($upload['backup']['id']) && is_scalar($upload['backup']['id']) && $upload['backup']['id'] !== '') {
                    $backup_response['id'] = sanitize_text_field((string) $upload['backup']['id']);
                }
                // The copy is safe in SiteOpsly: remove the full-site archives from
                // this server (on nginx, .htaccess does not protect uploads).
                // Downloads and restores from this page use the SiteOpsly copy.
                $this->rrmdir($snapshot_dir);
                $this->prune_local_backups(0);
                $backup_response['path'] = '';
                $this->mark_backup_status('COMPLETED');
                $this->update_backup_job('COMPLETED', 100, 'Backup completed and stored in the cloud.');
            }
        } else {
            $this->mark_backup_status('COMPLETED_LOCAL');
            $this->update_backup_job('COMPLETED_LOCAL', 100, 'Backup saved locally (cloud not connected).');
        }
        if ($backup_response['storage'] === 'local') {
            // A big site's copies fill the host's disk: keep one of those, two of small ones.
            $this->prune_local_backups($backup_response['size'] >= self::BIG_ARCHIVE_BYTES ? 1 : 2);
        }

        update_option('siteopsly_last_backup_at', time());
        update_option('siteopsly_last_backup_response', [
            'success' => true,
            'trigger' => 'cloud',
            'backup' => $backup_response,
        ]);

        $this->record_backup_history($backup_response);

        return $backup_response;
    }

    /**
     * During the long steps (database dump, compressing): mark the backup as
     * still alive, at most once a minute, so queue_backup() never takes it for
     * a stuck one and starts a second backup.
     */
    private function keep_backup_alive() {
        static $last = 0;
        if (!$this->keep_alive || time() - $last < MINUTE_IN_SECONDS) {
            return;
        }
        $last = time();
        $job = get_option('siteopsly_backup_job', []);
        if (is_array($job)) {
            $job['updated_at'] = time();
            update_option('siteopsly_backup_job', $job);
        }
        if (get_transient('siteopsly_backup_running')) {
            set_transient('siteopsly_backup_running', 1, 2 * HOUR_IN_SECONDS);
        }
    }

    private function update_backup_job($status, $progress, $message) {
        $job = get_option('siteopsly_backup_job', []);
        $job['status'] = $status;
        $job['progress'] = max(0, min(100, (int) $progress));
        $job['message'] = $message;
        $job['updated_at'] = time();
        update_option('siteopsly_backup_job', $job);
        // Still alive: extend the running flag (only if a backup set it; never create it here).
        if (!in_array($status, ['COMPLETED', 'COMPLETED_LOCAL', 'FAILED'], true) && get_transient('siteopsly_backup_running')) {
            set_transient('siteopsly_backup_running', 1, 2 * HOUR_IN_SECONDS);
        }
    }

    private function mark_backup_status($status) {
        update_option('siteopsly_last_backup_status', strtoupper($status));
        // Release backup lock when reaching a terminal state
        $terminal = ['COMPLETED', 'COMPLETED_LOCAL', 'FAILED'];
        if (in_array(strtoupper($status), $terminal)) {
            delete_transient('siteopsly_backup_running');
        }
    }

    /**
     * Log restore history for display alongside backups.
     */
    private function log_restore_history($archive_path, $status, $error = '') {
        $history = get_option('siteopsly_restore_history', []);
        if (!is_array($history)) {
            $history = [];
        }

        $snapshot_id = '';
        $snapshot_name = 'Uploaded file';
        $snapshot_type = 'FILE';
        if (!empty($archive_path)) {
            $snapshot_dir = dirname($archive_path);
            $snapshot_id = basename($snapshot_dir);
            // Try to read meta for friendly name
            $meta_file = $snapshot_dir . '/.backup-meta.json';
            if (file_exists($meta_file)) {
                $meta = json_decode(file_get_contents($meta_file), true);
                if (!empty($meta['site'])) {
                    $snapshot_name = $meta['site'];
                }
                if (!empty($meta['type'])) {
                    $snapshot_type = strtoupper($meta['type']);
                }
            }
        }

        $entry = [
            'snapshot_id'    => $snapshot_id,
            'snapshot_name'  => $snapshot_name,
            'snapshot_type'  => $snapshot_type,
            'snapshot_label' => trim($snapshot_name . ' · ' . $snapshot_type),
            'status'         => $status,
            'restored_at'    => time(),
            'error'          => $error,
        ];

        // Prepend (newest first), keep last 20
        array_unshift($history, $entry);
        $history = array_slice($history, 0, 20);

        update_option('siteopsly_restore_history', $history);
    }
}
