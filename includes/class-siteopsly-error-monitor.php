<?php
/**
 * PHP fatal error alerts. Catches fatal errors (the "There has been a critical
 * error on this website" page) and tells SiteOpsly, which emails the owner.
 *
 * - Hooks WordPress's own fatal error handler (wp_should_handle_php_error), and a
 *   shutdown function for sites that turned that handler off.
 * - The same error is sent at most once an hour; repeats in between are counted.
 * - Only the first line of the message goes out (no stack trace or arguments,
 *   which can hold private data), with paths made relative to the site.
 * - Errors wait in a small queue (one row per distinct error) and are sent at
 *   once, or with the hourly check if SiteOpsly couldn't be reached.
 */
if (!defined('ABSPATH')) exit;

class SiteOpsly_Error_Monitor {
    const QUEUE = 'siteopsly_error_queue';
    const MAX_QUEUE = 20;
    const FATAL = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];

    private static $handled = false;

    public static function register() {
        add_filter('wp_should_handle_php_error', [__CLASS__, 'from_wp_handler'], 10, 2);
        register_shutdown_function([__CLASS__, 'on_shutdown']);
        add_action('siteopsly_hourly_health_check', [__CLASS__, 'flush'], 30);
    }

    /** WordPress's fatal error handler runs first and ends the request, so catch the error here. */
    public static function from_wp_handler($should, $error) {
        if (is_array($error)) {
            self::capture($error);
        }
        return $should;
    }

    public static function on_shutdown() {
        $error = error_get_last();
        if (is_array($error)) {
            self::capture($error);
        }
    }

    public static function capture(array $error) {
        if (self::$handled || !isset($error['type']) || !in_array((int) $error['type'], self::FATAL, true)) {
            return;
        }
        self::$handled = true;
        try {
            $entry = self::entry($error);
            if (!$entry || !function_exists('get_option')) {
                return;
            }
            $queue = get_option(self::QUEUE, []);
            $queue = is_array($queue) ? $queue : [];
            if (isset($queue[$entry['signature']])) {
                $queue[$entry['signature']]['count']++;
                $queue[$entry['signature']]['last_at'] = $entry['last_at'];
            } else {
                if (count($queue) >= self::MAX_QUEUE) {
                    array_shift($queue); // keep the newest
                }
                $queue[$entry['signature']] = $entry;
            }
            update_option(self::QUEUE, $queue, false);

            // Send now unless this error was already sent in the last hour.
            $key = 'siteopsly_err_sent_' . $entry['signature'];
            if (function_exists('get_transient') && !get_transient($key)) {
                set_transient($key, 1, HOUR_IN_SECONDS);
                self::flush(3);
            }
        } catch (\Throwable $e) {
            // Never make a broken request worse.
        }
    }

    /** One queue row for an error: first line only, paths relative to the site. */
    public static function entry(array $error) {
        $message = (string) (isset($error['message']) ? $error['message'] : '');
        $message = preg_split('/\R/', $message)[0];           // drop "Stack trace:" and below
        $message = preg_replace('/\s+thrown in\s.*$/', '', $message);
        $file = (string) (isset($error['file']) ? $error['file'] : '');
        $root = defined('ABSPATH') ? rtrim(str_replace('\\', '/', ABSPATH), '/') . '/' : '';
        // The file path uses "/" on every host. The message keeps its backslashes (PHP
        // namespaces: Class "Elementor\Modules\..."); only the site folder is removed,
        // written either way (Windows hosts use "\").
        if ($root !== '') {
            $message = str_replace([$root, str_replace('/', '\\', $root)], '', $message);
        }
        $file = str_replace('\\', '/', $file);
        $file = $root !== '' ? str_replace($root, '', $file) : $file;
        if (function_exists('mb_substr')) {
            $message = mb_substr($message, 0, 500);
        } else {
            $message = substr($message, 0, 500);
        }
        $line = isset($error['line']) ? (int) $error['line'] : 0;
        $url = isset($_SERVER['REQUEST_URI']) ? strtok(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), '?') : '';
        // Same error = same place and same message with numbers taken out. Backslashes
        // count as "/" here, as in 1.0.70 and before, so known errors keep their history.
        $signature = substr(sha1($file . ':' . $line . ':' . preg_replace('/\d+/', 'N', str_replace('\\', '/', $message))), 0, 16);
        return [
            'signature' => $signature,
            'message' => $message,
            'file' => substr($file, 0, 300),
            'line' => $line,
            'url' => substr((string) $url, 0, 300),
            'count' => 1,
            'first_at' => time(),
            'last_at' => time(),
        ];
    }

    /** Send what is queued. Clears the queue once SiteOpsly has it. */
    public static function flush($timeout = 15) {
        if (!class_exists('SiteOpsly_Cloud_Sync') || !function_exists('wp_remote_post')) {
            return false;
        }
        $queue = get_option(self::QUEUE, []);
        if (empty($queue) || !is_array($queue)) {
            return true;
        }
        $ok = SiteOpsly_Cloud_Sync::get_instance()->send_events(['errors' => array_values($queue)], $timeout);
        if ($ok) {
            delete_option(self::QUEUE);
        }
        return $ok;
    }
}
