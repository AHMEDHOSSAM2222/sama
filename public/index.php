<?php
declare(strict_types=1);

// PHP built-in server: let it serve real files (css/js/images) directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($file) && !str_ends_with($file, '.php')) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

ob_start(); // lets queued emails be sent after the response has reached the browser

use App\Core\App;
use App\Core\HttpException;
use App\Core\Settings;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$base = App::basePath();
if ($base !== '' && str_starts_with($path, $base)) {
    $path = substr($path, strlen($base)) ?: '/';
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isDevice = str_starts_with($path, '/iclock/');

try {
    if (\App\Services\Backup::restoring()) { // a copy is being put back (a minute or two); terminals send their punches again later
        header('Retry-After: 30');
        throw new HttpException(503, 'restoring');
    }
    Settings::applyTimezone();
    if (\App\Services\Installer::needsMigration()) {
        \App\Services\Installer::migrate();
    }

    if (!$isDevice) {
        session_name('sama_hr');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => $base === '' ? '/' : $base . '/',
            'httponly' => true,
            'secure'   => App::isHttps(),
            'samesite' => 'Lax',
        ]);
        session_start();
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        if ($method === 'POST') {
            verify_csrf();
        }
        if (\App\Services\AttendanceMail::isDue()) { // yesterday's lateness / absence emails, after this page is sent
            \App\Services\Mailer::afterResponse(static fn () => \App\Services\AttendanceMail::runDue());
        }
        if (\App\Services\Mailer::isDue()) { // emails that waited for their time of day
            \App\Services\Mailer::afterResponse(null);
        }
        if ($method === 'GET' && !str_starts_with($path, '/settings/backup') && \App\Services\Backup::isDue()) { // the day's backup
            \App\Services\Mailer::afterResponse(static fn () => \App\Services\Backup::startDue());
        }
        // Live punches from IP terminals: on Windows the first page starts the program that stays connected to them.
        if (\App\Services\DevicePull::mayStart()) {
            \App\Services\Mailer::afterResponse(static fn () => \App\Services\DevicePull::startWorker());
        } elseif (!preg_match('~^/devices(?:/|$)~', $path) && \App\Services\DevicePull::isDue()) {
            // Where that program does not run: every few minutes, after a page is sent. Not from a terminal's own page, where
            // somebody tests or downloads.
            \App\Services\Mailer::afterResponse(static fn () => \App\Services\DevicePull::runDue());
        }
    }

    $router = require BASE_PATH . '/app/routes.php';
    $router->dispatch($method, $path);
} catch (HttpException $e) {
    http_response_code($e->status);
    if ($isDevice) {
        echo $e->getMessage();
    } elseif ($e->getMessage() === 'restoring') {
        require BASE_PATH . '/views/restoring.php';
    } elseif (is_json_request()) {
        json_response(['error' => $e->getMessage()], $e->status);
    } else {
        view('error', ['status' => $e->status, 'message' => $e->getMessage()], \App\Core\Auth::user() ? 'layout' : 'layout_guest');
    }
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    // The admin (or debug mode) sees the cause, so it can be reported; everyone else a plain message
    $showCause = (bool) App::config('debug');
    if (!$showCause && !$isDevice) {
        try {
            $showCause = \App\Core\Auth::isAdmin();
        } catch (Throwable) {
        }
    }
    $cause = $e->getMessage() . ' @ ' . str_replace(BASE_PATH . DIRECTORY_SEPARATOR, '', $e->getFile()) . ':' . $e->getLine();
    if ($isDevice) {
        echo 'ERROR';
    } elseif (is_json_request()) {
        json_response(['error' => $showCause ? $cause : __('Something went wrong.')], 500);
    } else {
        echo '<!doctype html><html lang="' . e(\App\Core\Lang::current()) . '" dir="' . e(\App\Core\Lang::dir()) . '"><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>500</title>'
            . '<body style="font-family:system-ui,Tahoma,sans-serif;padding:40px 16px;max-width:760px;margin:auto">'
            . '<h1>500 — ' . e(__('Server error')) . '</h1><p>' . e(__('Something went wrong.')) . '</p>'
            . ($showCause ? '<p>' . e(__('Shown only to the admin, to help find the cause:')) . '</p>'
                . '<pre dir="ltr" style="white-space:pre-wrap;background:#f4f1ea;padding:12px;border-radius:8px">' . e($cause) . '</pre>' : '');
    }
}
