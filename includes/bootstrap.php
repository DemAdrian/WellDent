<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

$GLOBALS['config'] = require APP_ROOT . '/config/config.php';
if (is_file(APP_ROOT . '/config/config.local.php')) {
    $GLOBALS['config'] = array_replace_recursive($GLOBALS['config'], require APP_ROOT . '/config/config.local.php');
}
date_default_timezone_set($GLOBALS['config']['timezone']);

// Errors go to storage/php-errors.log, never to the screen, so a crash can't show SQL, file
// paths or patient details. Set security.debug to true while developing to see them again.
$debug = (bool) ($GLOBALS['config']['security']['debug'] ?? false);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('display_startup_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', APP_ROOT . '/storage/php-errors.log');
ini_set('zend.exception_ignore_args', '1'); // keep argument values (patient data) out of stack traces
if (!$debug && PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $ex): void {
        error_log((string) $ex);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo 'Something went wrong. Go back and try again; if it keeps happening, ask your administrator to check storage/php-errors.log.';
    });
}

require __DIR__ . '/helpers.php';
require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/appointments.php';
require __DIR__ . '/reminders.php';
require __DIR__ . '/patient_record.php';
require __DIR__ . '/web_requests.php';
require __DIR__ . '/backup.php';
require __DIR__ . '/layout.php';

// After anything is saved, send the schedule's booked times to the website straight away, so it
// can't take a booking that overlaps. push_busy_times() does nothing unless the times changed.
// If the website can't be reached, wait 5 minutes before trying again here (the minute sync
// on the dashboard keeps retrying).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    register_shutdown_function(function () {
        $failed = APP_ROOT . '/storage/web_busy_failed.txt';
        if (time() - (int) @file_get_contents($failed) < 300) return;
        try {
            if (push_busy_times(false, 4) !== null) @file_put_contents($failed, (string) time());
        } catch (Throwable $e) {
            error_log('Booked times push failed: ' . $e->getMessage());
        }
    });
}

if (PHP_SAPI !== 'cli') {
    if (config('security.force_https') && !is_https()) {
        // Only to a host we recognise: a forged Host header must not redirect people to another site.
        $host = trusted_request_host();
        if ($host === null) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Open WellDent+ using this computer\'s name or IP address, or the address set as app_url in config.local.php.');
        }
        redirect('https://' . $host . '/' . ltrim((string) ($_SERVER['REQUEST_URI'] ?? ''), '/'));
    }
    header_remove('X-Powered-By');

    $idle = (int) config('security.idle_minutes', 0);
    ini_set('session.use_strict_mode', '1'); // ignore session IDs the server never issued
    // With no idle limit, keep session files for 30 days so PHP's cleanup
    // (24 minutes by default) doesn't sign people out anyway.
    ini_set('session.gc_maxlifetime', (string) ($idle > 0 ? max(1440, $idle * 60) : 30 * 86400));
    session_name('welldent');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
    session_start();
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
}
