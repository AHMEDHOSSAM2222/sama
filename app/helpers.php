<?php
declare(strict_types=1);

use App\Core\App;
use App\Core\HttpException;
use App\Core\Lang;
use App\Core\Settings;

// ---------------------------------------------------------------- output

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function __(string $text, array $replace = []): string
{
    return Lang::translate($text, $replace);
}

function url(string $path = '/', array $query = []): string
{
    $q = array_filter($query, static fn ($v) => $v !== null && $v !== '');
    return App::basePath() . '/' . ltrim($path, '/') . ($q ? '?' . http_build_query($q) : '');
}

/** The commit of the code on the disk right now (7 characters), '' when it is not a git checkout. */
function code_version(): string
{
    $git = BASE_PATH . '/.git';
    $head = is_file("$git/HEAD") ? trim((string) @file_get_contents("$git/HEAD")) : '';
    $hash = '';
    if (preg_match('#^ref: (refs/\S+)$#', $head, $m)) {
        $ref = $m[1];
        if (is_file("$git/$ref")) {
            $hash = trim((string) @file_get_contents("$git/$ref"));
        } elseif (is_file("$git/packed-refs") && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', (string) @file_get_contents("$git/packed-refs"), $p)) {
            $hash = $p[1];
        }
    } elseif (preg_match('/^[0-9a-f]{40}$/', $head)) {
        $hash = $head;
    }
    return preg_match('/^[0-9a-f]{7,40}$/', $hash) ? substr($hash, 0, 7) : '';
}

/** The code's version (the git commit and the database), so support can see that an update reached this server. */
function app_version(): string
{
    static $v = null;
    if ($v !== null) {
        return $v;
    }
    $parts = array_filter([code_version()]);
    if (($schema = (string) \App\Core\Settings::get('schema_version', '')) !== '') {
        $parts[] = __('database :n', [':n' => $schema]);
    }
    return $v = implode(' · ', $parts) ?: '—';
}

function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . $path;
    $v = is_file($file) ? substr((string) filemtime($file), -6) : '1';
    return url('/assets/' . $path) . '?v=' . $v;
}

/**
 * The file uploaded in $field as ['tmp' => …, 'name' => …], or null when none was chosen.
 * @throws \DomainException when the upload failed (too large, interrupted …)
 */
function uploaded_file(string $field): ?array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $error = \App\Services\DocumentService::uploadError((int) $f['error']);
    if ($error === null && !is_uploaded_file((string) $f['tmp_name'])) {
        $error = __('The upload failed. Please try again.');
    }
    if ($error !== null) {
        throw new \DomainException($error);
    }
    return ['tmp' => (string) $f['tmp_name'], 'name' => (string) $f['name']];
}

/** Sends a stored PDF / image to the browser (inline, or as a download) and stops. */
function send_file(string $path, string $mime, string $name, bool $download = false): never
{
    $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header_remove('X-Frame-Options');
    header('X-Frame-Options: SAMEORIGIN');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    readfile($path);
    exit;
}

/** Link to the photo / PDF sent with a leave request or a mission ('' when there is none). */
function leave_attachment(array $leave, string $type = 'leave'): string
{
    if (empty($leave['attachment'])) {
        return '';
    }
    return '<a class="attach-link" href="' . e(url(($type === 'mission' ? '/missions/' : '/leaves/') . (int) $leave['id'] . '/attachment')) . '" target="_blank" rel="noopener">'
        . icon('clip') . '<span>' . e(__('Attachment')) . '</span></a>';
}

/** <option>s for a leave type <select>; types that need an attachment are marked for the form script. */
function leave_type_options(array $types): string
{
    $html = '';
    foreach ($types as $t) {
        $html .= '<option value="' . (int) $t['id'] . '"' . (!empty($t['requires_attachment']) ? ' data-requires-attachment="1"' : '') . '>'
            . e($t['name']) . (!empty($t['requires_attachment']) ? ' 📎' : '') . '</option>';
    }
    return $html;
}

/** Browser-tab icon, home-screen icon and theme colour, shared by every layout. */
function brand_head(): string
{
    return '<link rel="icon" type="image/png" href="' . e(asset('img/favicon.png')) . '">' . "\n"
        . '<link rel="apple-touch-icon" href="' . e(asset('img/apple-touch-icon.png')) . '">' . "\n"
        . '<meta name="theme-color" content="#161512">';
}

/** The look this browser chose with the light/dark button: 'light', 'dark', or '' to follow the device. */
function theme(): string
{
    $mode = $_COOKIE['theme'] ?? '';
    return $mode === 'light' || $mode === 'dark' ? $mode : '';
}

/** data-theme for <html>; without a choice, the script from theme_script() fills it in from the device setting. */
function theme_attr(): string
{
    return theme() !== '' ? ' data-theme="' . theme() . '"' : '';
}

/**
 * Runs in <head> before the page is drawn, so it never flashes the wrong colours: follows the device's light/dark
 * setting (also when it changes) until the visitor picks one with the button.
 */
function theme_script(): string
{
    return "<script>(function(d){var m=matchMedia('(prefers-color-scheme: dark)'),f=function(){if(!/(^|; )theme=(light|dark)/.test(document.cookie))d.dataset.theme=m.matches?'dark':'light'};f();m.addEventListener&&m.addEventListener('change',f)})(document.documentElement)</script>";
}

/** Two links, one shown at a time by the CSS: go dark (moon) or go light (sun). app.js switches without a reload. */
function theme_toggle(string $class = 'icon-btn', bool $text = false): string
{
    $link = static fn (string $mode, string $icon, string $label): string => '<a class="' . e($class) . ' theme-to-' . $mode
        . '" href="' . e(url('/theme/' . $mode)) . '" data-theme-set="' . $mode . '" title="' . e(__($label)) . '" aria-label="'
        . e(__($label)) . '">' . icon($icon) . ($text ? ' ' . e(__($label)) : '') . '</a>';
    return $link('dark', 'moon', 'Dark mode') . $link('light', 'sun', 'Light mode');
}

/**
 * The company logo. $on says what it sits on: 'light' (original colours), 'dark' (light lettering),
 * or 'auto' to follow the visitor's light/dark mode.
 */
function logo_img(string $class = 'logo', string $on = 'auto'): string
{
    $img = static fn (string $file): string => '<img class="' . e($class) . '" src="' . e(asset('img/' . $file)) . '" alt="'
        . e(Settings::get('company_name')) . '" width="560" height="421">';
    return match ($on) {
        'dark'  => $img('logo-light.png'),
        'light' => $img('logo.png'),
        default => str_replace('<img class="', '<img class="logo-on-light ', $img('logo.png'))
            . str_replace('<img class="', '<img class="logo-on-dark ', $img('logo-light.png')), // CSS shows the one for the current look
    };
}

/** Renders views/{name}.php inside the layout. */
function view(string $name, array $data = [], ?string $layout = 'layout'): never
{
    $content = render($name, $data);
    if ($layout !== null) {
        $content = render($layout, $data + ['content' => $content]);
    }
    header('Content-Type: text/html; charset=utf-8');
    echo $content;
    exit;
}

function render(string $name, array $data = []): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require BASE_PATH . '/views/' . $name . '.php';
    return (string) ob_get_clean();
}

function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function redirect(string $path, array $query = []): never
{
    header('Location: ' . (preg_match('#^https?://#', $path) ? $path : url($path, $query)));
    exit;
}

function back(string $fallback = '/'): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url(App::origin(), PHP_URL_HOST)) {
        header('Location: ' . $ref);
        exit;
    }
    redirect($fallback);
}

function abort(int $status, string $message = ''): never
{
    throw new HttpException($status, $message);
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function old(string $key, mixed $default = ''): mixed
{
    return $_SESSION['old'][$key] ?? $default;
}

function csv_download(string $filename, array $headers, iterable $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel opens UTF-8 (Arabic) correctly
    fputcsv($out, $headers, ',', '"', '\\');
    foreach ($rows as $row) {
        fputcsv($out, array_values($row), ',', '"', '\\');
    }
    fclose($out);
    exit;
}

/** The file asked for with ?export=: 'pdf' or 'xlsx'; null: show the page. */
function export_format(): ?string
{
    $format = (string) input('export', '');
    return $format === '' ? null : ($format === 'pdf' ? 'pdf' : 'xlsx');
}

/** The Excel and PDF buttons of a page: the same address with ?export=. */
function export_buttons(string $path, array $query = [], bool $small = false): string
{
    $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
    $html = '';
    foreach (['xlsx' => 'Excel', 'pdf' => 'PDF'] as $format => $label) {
        $html .= '<a class="btn' . ($small ? ' btn-sm' : '') . '" href="' . e(url($path, ['export' => $format] + $query)) . '" download>' . icon('download') . ' ' . $label . '</a> ';
    }
    return '<span class="export-buttons">' . trim($html) . '</span>';
}

/** Sends a table of a page as Excel or PDF (what ?export= asks for) with the company's logo. $sheets: one sheet or a list, as ReportFile takes them. */
function report_download(string $file, string $title, array $sheets, array $info = []): never
{
    \App\Services\ReportFile::send(['title' => $title, 'file' => $file, 'info' => $info, 'sheets' => isset($sheets['headers']) ? [['name' => $title] + $sheets] : $sheets], export_format() ?? 'xlsx');
}

/** A plain Excel file to fill in and import (the first sheet as CSV when the zip extension is missing). Headers are translated. @param list<array{name:string,headers:list<string>,rows:iterable}> $sheets */
function excel_download_sheets(string $filename, array $sheets): never
{
    if (!\App\Services\Xlsx::available()) {
        csv_download(preg_replace('/\.xlsx$/', '.csv', $filename), array_map('__', $sheets[0]['headers']), $sheets[0]['rows']);
    }
    foreach ($sheets as &$sheet) {
        $sheet['name'] = __($sheet['name']);
        $sheet['headers'] = array_map('__', $sheet['headers']);
    }
    $data = \App\Services\Xlsx::write($sheets, Lang::current() === 'ar');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($data));
    echo $data;
    exit;
}

// ---------------------------------------------------------------- request

function input(string $key, mixed $default = null): mixed
{
    static $json = null;
    if ($json === null) {
        $json = [];
        if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $json = json_decode((string) file_get_contents('php://input'), true) ?: [];
        }
    }
    $v = $_POST[$key] ?? $json[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function input_int(string $key): ?int
{
    $v = input($key);
    return ($v === null || $v === '' || !is_numeric($v)) ? null : (int) $v;
}

function is_json_request(): bool
{
    return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
        || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');
}

// ---------------------------------------------------------------- CSRF

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        abort(419, __('Your session expired. Please reload the page and try again.'));
    }
}

// ---------------------------------------------------------------- dates & numbers

function now(): string
{
    return date('Y-m-d H:i:s');
}

function today(): string
{
    return date('Y-m-d');
}

function valid_date(?string $d): bool
{
    if (!$d || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    return checkdate($m, $day, $y);
}

function valid_month(?string $m): bool
{
    return (bool) ($m && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m));
}

/** A leave year as people read it: "1 Oct 2026 – 30 Sep 2027 · first year". @param array $year LeaveService::leaveYear() */
function leave_year_text(array $year): string
{
    $why = !empty($year['senior']) ? leave_senior_label($year['senior']) : ($year['number'] === 1 ? __('first year') : '');
    return fmt_date($year['from']) . ' – ' . fmt_date($year['to']) . ($why !== '' ? ' · ' . $why : '');
}

/** Why an employee has the leave of long service. @param string $senior LeaveService::senior() */
function leave_senior_label(string $senior): string
{
    return $senior === 'service'
        ? __('completed :n years', [':n' => (int) Settings::get('leave_senior_years')])
        : __('over :n years old', [':n' => (int) Settings::get('leave_senior_age')]);
}

/** Who has the leave of long service, as HR set it: "After 10 years or over age 50" ('' = nobody). */
function leave_senior_rule(): string
{
    [$years, $age] = [(int) Settings::get('leave_senior_years'), (int) Settings::get('leave_senior_age')];
    return match (true) {
        $years > 0 && $age > 0 => __('After :y years or over age :a', [':y' => $years, ':a' => $age]),
        $years > 0 => __('After :y years', [':y' => $years]),
        $age > 0 => __('Over age :a', [':a' => $age]),
        default => '',
    };
}

/** Date of birth: the one HR saved, else the one inside an Egyptian national ID (14 digits: 2 = 19xx or 3 = 20xx, then YYMMDD). */
function birth_date(array $employee): ?string
{
    if (!empty($employee['birth_date'])) {
        return $employee['birth_date'];
    }
    $id = preg_replace('/\D+/', '', \App\Services\Importer::latinDigits((string) ($employee['national_id'] ?? '')));
    if (!preg_match('/^([23])(\d\d)(\d\d)(\d\d)\d{7}$/', $id, $m)) {
        return null;
    }
    $year = ($m[1] === '2' ? 1900 : 2000) + (int) $m[2];
    $date = sprintf('%04d-%02d-%02d', $year, $m[3], $m[4]);
    return checkdate((int) $m[3], (int) $m[4], $year) && $date < today() ? $date : null;
}

function add_days(string $date, int $days): string
{
    return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $days * 86400);
}

/** Inclusive list of Y-m-d dates. */
function date_range(string $from, string $to): array
{
    $out = [];
    for ($d = $from; $d <= $to; $d = add_days($d, 1)) {
        $out[] = $d;
    }
    return $out;
}

function month_bounds(string $month): array
{
    $from = $month . '-01';
    return [$from, gmdate('Y-m-t', strtotime($from . ' UTC'))];
}

/** Wall-clock "Y-m-d H:i:s" to seconds, without time-zone/DST shifts (for durations only). */
function wall_ts(string $datetime): int
{
    return (int) strtotime($datetime . ' UTC');
}

function wall_date(int $ts): string
{
    return gmdate('Y-m-d H:i:s', $ts);
}

function fmt_time(?string $datetime): string
{
    return $datetime ? time12(substr($datetime, 11)) : '—';
}

/**
 * A time of day the way people read it, on the 12-hour clock: "17:05" → "5:05 PM" ("5:05 م" in Arabic).
 * Only for showing: the database, the form fields (<input type="time">) and the terminals keep "17:05".
 * The Arabic text starts with a right-to-left mark, or "General · 9:00 ص" would show the 9:00 on the wrong side of the name.
 */
function time12(?string $time, bool $seconds = false): string
{
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', (string) $time, $m)) {
        return (string) $time;
    }
    return (Lang::current() === 'ar' ? "\u{200F}" : '') . ((int) $m[1] % 12 ?: 12) . ':' . $m[2] . ($seconds && isset($m[3]) ? ':' . $m[3] : '') . ' ' . __((int) $m[1] % 24 < 12 ? 'AM' : 'PM');
}

/** "9:00 AM – 5:00 PM" for two times of day. */
function time_range(?string $from, ?string $to): string
{
    return time12($from) . ' – ' . time12($to);
}

/** Every "17:05" inside a text on the 12-hour clock (hours kept with a notification). */
function times12(string $text): string
{
    return preg_replace_callback('/\b\d{2}:\d{2}\b(?! ?[AP]M)/', static fn ($m) => time12($m[0]), str_replace('–', ' – ', $text));
}

/** "22 Dec 2026 5:05 PM" */
function fmt_moment(?string $datetime): string
{
    return $datetime ? fmt_date($datetime) . ' ' . fmt_time($datetime) : '—';
}

/** "2026-12-22 5:05 PM", for lists of punches and logs. */
function fmt_stamp(?string $datetime, bool $seconds = false): string
{
    return $datetime ? substr($datetime, 0, 10) . ' ' . time12(substr($datetime, 11), $seconds) : '—';
}

/** The time of a time or a date and time for Excel, which reads "5:05 PM" as a time in any language; "$date" keeps the date and the seconds. */
function excel_time(?string $value, bool $date = false): string
{
    if ((string) $value === '') {
        return '';
    }
    $day = strlen($value) > 10 ? substr($value, 0, 10) . ' ' : '';
    if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $day === '' ? $value : substr($value, 11), $m)) {
        return ($date ? $day : '') . ($day === '' ? $value : substr($value, 11));
    }
    // AM and PM as Excel knows them, whatever the pages say
    return ($date ? $day : '') . ((int) $m[1] % 12 ?: 12) . ':' . $m[2] . ($date && isset($m[3]) ? ':' . $m[3] : '') . ((int) $m[1] % 24 < 12 ? ' AM' : ' PM');
}

/** A date as people say it: without the year when it is this year. */
function fmt_day(?string $date): string
{
    return $date && substr($date, 0, 4) === date('Y') ? preg_replace('/,? \d{4}$/', '', fmt_date($date)) : fmt_date($date);
}

function fmt_date(?string $date): string
{
    if (!$date) {
        return '—';
    }
    $ts = strtotime(substr($date, 0, 10));
    if (Lang::current() === 'ar') {
        $months = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
        return date('j', $ts) . ' ' . $months[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
    }
    return date('d M Y', $ts);
}

/** "Dec 2026" for "2026-12". */
function fmt_month(string $month): string
{
    return (string) preg_replace('/^\d+ /', '', fmt_date($month . '-01'));
}

function days_label(float|int|string $n): string
{
    $n = (float) $n;
    return $n == 1 ? __(':n day', [':n' => 1]) : __(':n days', [':n' => rtrim(rtrim(number_format($n, 1), '0'), '.')]);
}

/** A deduction as an office says it: a quarter of a day, half a day, a day and a quarter, 3 days. */
function day_part(float|int|string $days): string
{
    $n = rtrim(rtrim(number_format((float) $days, 2, '.', ''), '0'), '.');
    return match ($n) {
        '0' => __('No deduction'),
        '0.25' => __('A quarter of a day'),
        '0.5' => __('Half a day'),
        '0.75' => __('Three quarters of a day'),
        '1' => __('One day'),
        '1.25' => __('A day and a quarter'),
        '1.5' => __('A day and a half'),
        '1.75' => __('A day and three quarters'),
        '2' => __('Two days'),
        '2.5' => __('Two days and a half'),
        default => __(':n days', [':n' => $n]),
    };
}

/** What lateness and violations take off a month, in days, "0.75"; with lateness by the minute the minutes follow, "0.5 + 0:55". */
function late_cut_text(array $total): string
{
    $cut = round($total['cut_days'] - $total['cut']['absent'], 3);
    $days = rtrim(rtrim(number_format($cut, 2, '.', ''), '0'), '.');
    $minutes = (int) round($total['cut_minutes']);
    return $minutes ? ($cut > 0 ? $days . ' + ' : '') . fmt_minutes($minutes) : $days;
}

/** Under a month's absent days: what they cost when that is another number (the second absence costs 3 days). */
function absence_cost(array $total): string
{
    return abs($total['cut']['absent'] - $total['absent']) < 0.005 ? ''
        : '<br><small class="muted nowrap">' . e(__('deducted: :days', [':days' => day_part($total['cut']['absent'])])) . '</small>';
}

/**
 * How the absence of a payslip was worked out: "One day × 40.00", or "2 absent · 4 days × 40.00" when the days deducted
 * are not the days absent; '' with no deduction. Without $money only the days: "2 absent · 4 days".
 */
function absence_text(array $slip, bool $money = true): string
{
    $days = ((array) json_decode((string) ($slip['cuts'] ?? ''), true))['absent'] ?? deduction_days($slip, 'absence_deduction');
    if ((float) $slip['absence_deduction'] <= 0 || !$days) {
        return '';
    }
    $absent = (float) $slip['absent_days'];
    return (abs($days - $absent) < 0.005 ? '' : __(':n absent', [':n' => $absent]) . ' · ')
        . day_part($days) . ($money ? ' × ' . money($slip['daily_rate'], false) : '');
}

/** What is behind the lateness and violations of a payslip: "Lateness 0.75 · Missing punch 0.5" in days; '' on older ones. */
function cuts_text(?string $json): string
{
    $cuts = (array) json_decode((string) $json, true);
    $parts = [];
    foreach (['late' => 'Lateness', 'early' => 'Early leave', 'missing' => 'Missing punch', 'penalty' => 'Violations'] as $key => $label) {
        if (!empty($cuts[$key])) {
            $parts[] = __($label) . ' ' . rtrim(rtrim(number_format((float) $cuts[$key], 2, '.', ''), '0'), '.');
        }
    }
    return implode(' · ', $parts);
}

/** The choices of a deduction for a select, with the value it has now even when it is not one of them. */
function day_part_options(float|int|string|null $now, array $parts = \App\Services\AttendancePolicy::PARTS): string
{
    $now = $now === null || $now === '' ? null : round((float) $now, 2);
    if ($now !== null && !in_array($now, array_map('floatval', $parts), true)) {
        $parts[] = $now;
        sort($parts);
    }
    return implode('', array_map(static fn ($p) => '<option value="' . (float) $p . '"' . ($now !== null && (float) $p === $now ? ' selected' : '') . '>' . e(day_part($p)) . '</option>', $parts));
}

function fmt_minutes(?int $minutes): string
{
    if (!$minutes) {
        return '—';
    }
    return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
}

/** fmt_minutes() where nothing used yet is 0:00, not a dash (limits). */
function fmt_used(int $minutes): string
{
    return $minutes ? fmt_minutes($minutes) : '0:00';
}

function money(float|string|null $amount, bool $withCurrency = true): string
{
    $s = number_format((float) $amount, 2);
    return $withCurrency ? $s . ' ' . Settings::get('currency') : $s;
}

/** A payslip deduction in days of pay (its amount ÷ the payslip's daily rate); null when there is no salary to divide by. */
function deduction_days(array $slip, string $field): ?float
{
    $rate = (float) ($slip['daily_rate'] ?? 0);
    return $rate > 0 ? round((float) ($slip[$field] ?? 0) / $rate, 2) : null;
}

/** Overtime days (a day worked on a day off or a holiday) as "2", none as "—". */
function fmt_overtime(float|int|string|null $days): string
{
    $d = (float) $days;
    return $d < 0.05 ? '—' : rtrim(rtrim(number_format($d, 1, '.', ''), '0'), '.');
}

/** Overtime of a day, a month or what HR took off it, in hours for Excel (90 minutes = 1.5). */
function overtime_hours(array $t): float
{
    return round(($t['overtime_off'] + $t['overtime_after']) / 60, 2);
}

/**
 * Overtime as people read it: "2" when it is counted in days, "7:30" in hours; with the units ("2 days + 7:30 hours")
 * when both can appear, and always on a payslip, which keeps what the rules were then.
 */
function fmt_ot(float|int|string|null $days, int|string|null $minutes, ?bool $units = null): string
{
    $units ??= Settings::get('overtime_mode') === 'both';
    $parts = array_filter([
        (float) $days ? ($units ? days_label($days) : fmt_overtime($days)) : '',
        (int) $minutes ? ($units ? __(':t hours', [':t' => fmt_minutes((int) $minutes)]) : fmt_minutes((int) $minutes)) : '',
    ]);
    return $parts ? implode(' + ', $parts) : '—';
}

/** fmt_ot() of a day or a month from the attendance engine. */
function overtime_text(array $t): string
{
    return fmt_ot($t['overtime'], ($t['overtime_off'] ?? 0) + ($t['overtime_after'] ?? 0));
}

/** What the overtime column is called, as Settings count it. */
function overtime_label(): string
{
    return __(match (Settings::get('overtime_mode')) { 'days' => 'Overtime days', 'hours' => 'Overtime hours', default => 'Overtime' });
}

/** taken_off() for a month's overtime, in days and in hours. */
function overtime_taken_off(array $total): string
{
    $off = $total['removed'];
    $minutes = $off['overtime_off'] + $off['overtime_after'];
    return taken_off($total['overtime'], $off['overtime'])
        . ($minutes ? ' <small class="muted" dir="ltr" title="' . e(__('HR took off :n', [':n' => fmt_minutes($minutes)])) . '">('
            . e(fmt_minutes($total['overtime_off'] + $total['overtime_after'] + $minutes)) . ' − ' . e(fmt_minutes($minutes)) . ')</small>' : '');
}

/** After a month's figure: what it was and what HR took off, "(5 − 2)"; nothing when HR took nothing off. */
function taken_off(int|float $left, int|float $removed): string
{
    return $removed ? ' <small class="muted" dir="ltr" title="' . e(__('HR took off :n', [':n' => $removed])) . '">(' . e($left + $removed) . ' − ' . e($removed) . ')</small>' : '';
}

/** Days taken off as "−0.5" (none: "0", no salary: "—"). */
function fmt_days(?float $days): string
{
    if ($days === null) {
        return '—';
    }
    if (abs($days) < 0.005) {
        return '0';
    }
    return '−' . rtrim(rtrim(number_format(abs($days), 2, '.', ''), '0'), '.');
}

/** fmt_days() for a table cell: left-to-right so the minus stays in front in Arabic, and muted when nothing was taken. */
function days_html(?float $days, bool $bold = false): string
{
    $text = e(fmt_days($days));
    if ($days === null || abs($days) < 0.005) {
        return '<span class="muted">' . $text . '</span>';
    }
    $text = '<span dir="ltr">' . $text . '</span>';
    return $bold ? '<b>' . $text . '</b>' : $text;
}

/** A day's hours from AttendanceEngine::compute(): "09:00–17:00", or "Off" / the holiday's name on a day off. */
function day_hours(array $d): string
{
    if ($d['extra']) {
        return fmt_time($d['plan_start']) . ' – ' . fmt_time($d['plan_end']);
    }
    if (!empty($d['holiday'])) {
        return (string) $d['holiday'];
    }
    if ($d['gift']) {
        return __('Company day off');
    }
    return $d['offday'] ? __('Day off') : fmt_time($d['shift_start']) . ' – ' . fmt_time($d['shift_end']);
}

/** What was changed about a day for the team: "Overtime until 7:00 PM", "Overtime day · did not come", "Special day"; '' on a usual day. */
function special_note(array $d): string
{
    if (!$d['special'] || $d['gift']) { // the hours say "Company day off"
        return '';
    }
    if (!$d['extra']) {
        return __('Special day');
    }
    $note = match (true) {
        $d['offday'] => __('Overtime day'),
        $d['plan_start'] < $d['shift_start'] => __('Overtime: :hours', [':hours' => fmt_time($d['plan_start']) . ' – ' . fmt_time($d['plan_end'])]),
        default => __('Overtime until :t', [':t' => fmt_time($d['plan_end'])]),
    };
    return $note . ($d['extra_done'] === false ? ' · ' . __($d['offday'] ? 'did not come' : ($d['plan_start'] < $d['shift_start'] ? 'not done' : 'did not stay')) : '');
}

/** "9:00 AM – 5:00 PM" for [start, end] in minutes. */
function hours_label(array $hours): string
{
    return time_range(\App\Services\AttendanceEngine::clock((int) $hours[0]), \App\Services\AttendanceEngine::clock((int) $hours[1]));
}

/**
 * Weekly hours in a few words, e.g. "Sun–Thu 9:00 AM – 5:00 PM · Fri 10:00 AM – 4:00 PM": days with the same hours together,
 * neighbouring days (Saturday first) as a range. $days: day of week (0 = Sunday) => [start, end] in minutes.
 */
function schedule_label(array $days): string
{
    $groups = []; // hours => list of [first day, last day]
    $last = null;
    foreach (\App\Services\AttendanceEngine::WEEK as $dow) {
        $key = isset($days[$dow]) ? hours_label($days[$dow]) : null;
        if ($key !== null && $key === $last) {
            $groups[$key][count($groups[$key]) - 1][1] = $dow;
        } elseif ($key !== null) {
            $groups[$key][] = [$dow, $dow];
        }
        $last = $key;
    }
    $parts = [];
    foreach ($groups as $hours => $ranges) {
        $names = array_map(static fn ($r) => day_name($r[0]) . ($r[1] !== $r[0] ? '–' . day_name($r[1]) : ''), $ranges);
        $parts[] = implode(__(', '), $names) . ' ' . $hours;
    }
    return implode(' · ', $parts);
}

function day_name(int $dow, bool $short = true): string
{
    $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $n = __($names[$dow]);
    return $short && Lang::current() === 'en' ? substr($n, 0, 3) : $n;
}

// ---------------------------------------------------------------- misc

function base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string
{
    $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
    if ($decoded === false) {
        throw new InvalidArgumentException('Invalid base64url data');
    }
    return $decoded;
}

/** Checks an IP against a comma separated list of IPs / IPv4 CIDR ranges. */
function ip_allowed(string $ip, string $list): bool
{
    $list = trim($list);
    if ($list === '') {
        return true;
    }
    foreach (preg_split('/[\s,]+/', $list) as $rule) {
        if ($rule === '') {
            continue;
        }
        if (!str_contains($rule, '/')) {
            if ($rule === $ip) {
                return true;
            }
            continue;
        }
        [$net, $bits] = explode('/', $rule, 2);
        $ipLong = ip2long($ip);
        $netLong = ip2long($net);
        $bits = (int) $bits;
        if ($ipLong === false || $netLong === false || $bits < 0 || $bits > 32) {
            continue;
        }
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        if (($ipLong & $mask) === ($netLong & $mask)) {
            return true;
        }
    }
    return false;
}

function full_name(array $row): string
{
    return trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
}

function status_badge(string $status): string
{
    $labels = [
        'present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave',
        'weekend' => 'Weekend', 'company_off' => 'Company day off', 'holiday' => 'Holiday', 'pending' => 'Not yet', 'upcoming' => '—',
        'not_hired' => '—', 'mission' => 'Mission', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled',
        'draft' => 'Draft', 'submitted' => 'Waiting for Finance', 'finalized' => 'Finalized', 'active' => 'Active', 'inactive' => 'Inactive', 'left' => 'Left',
        'done' => 'Done', 'sent' => 'Sent', 'failed' => 'Failed', 'open' => 'Ongoing', 'closed' => 'Closed',
    ];
    $label = $labels[$status] ?? ucfirst($status);
    return '<span class="badge badge-' . e($status) . '">' . e(__($label)) . '</span>';
}

/** The status of a day as a coloured dot and its name: quieter than a badge in a long table. */
function day_state(array $day): string
{
    $colour = ['present' => 'present', 'late' => 'late', 'absent' => 'absent', 'leave' => 'leave', 'mission' => 'leave', 'pending' => 'pending'][$day['status']] ?? 'off';
    $label = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'mission' => 'Mission', 'pending' => 'Not yet',
        'weekend' => 'Weekend', 'company_off' => 'Company day off', 'holiday' => 'Holiday'][$day['status']] ?? '—';
    return '<span class="state"><i style="background:var(--c-' . $colour . ')"></i>' . e(__($label)) . '</span>';
}

function source_label(string $source): string
{
    return __([
        'device'   => 'Fingerprint terminal',
        'webauthn' => 'Phone / laptop fingerprint',
        'kiosk'    => 'Fingerprint kiosk',
        'manual'   => 'Manual entry',
        'import'   => 'Excel import',
    ][$source] ?? $source);
}

/**
 * Which page of a list of $total rows to show (?page=), for pager() and SQL LIMIT/OFFSET.
 * @return array{page:int,pages:int,total:int,from:int,to:int,offset:int,per:int}
 */
function page_info(int $total, int $perPage = 100): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($pages, max(1, input_int('page') ?? 1));
    $offset = ($page - 1) * $perPage;
    return ['page' => $page, 'pages' => $pages, 'total' => $total, 'from' => $total ? $offset + 1 : 0,
            'to' => min($total, $offset + $perPage), 'offset' => $offset, 'per' => $perPage];
}

/**
 * One page of a long list, so pages stay quick in the browser with thousands of employees.
 * Exports and counts should use the full list.
 * @return array{0: list<mixed>, 1: array} the page's rows and page_info()
 */
function paginate(array $rows, int $perPage = 100): array
{
    $p = page_info(count($rows), $perPage);
    return [array_slice(array_values($rows), $p['offset'], $perPage), $p];
}

/** Page links under a paginated table; they keep the current filters. Empty when everything fits on one page. */
function pager(array $p): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $query = array_filter($_GET, static fn ($v) => is_string($v) && $v !== '');
    unset($query['page']);
    $href = static fn (int $n) => e('?' . http_build_query($query + ['page' => $n]));
    $shown = array_unique(array_filter([1, $p['page'] - 2, $p['page'] - 1, $p['page'], $p['page'] + 1, $p['page'] + 2, $p['pages']], static fn ($n) => $n >= 1 && $n <= $p['pages']));
    sort($shown);
    $links = [];
    $links[] = $p['page'] > 1
        ? '<a class="btn btn-sm" rel="prev" href="' . $href($p['page'] - 1) . '">' . e(__('Previous')) . '</a>'
        : '<span class="btn btn-sm" aria-disabled="true">' . e(__('Previous')) . '</span>';
    $last = 0;
    foreach ($shown as $n) {
        if ($n > $last + 1) {
            $links[] = '<span class="pager-gap">…</span>';
        }
        $links[] = $n === $p['page']
            ? '<span class="btn btn-sm pager-current" aria-current="page">' . $n . '</span>'
            : '<a class="btn btn-sm" href="' . $href($n) . '">' . $n . '</a>';
        $last = $n;
    }
    $links[] = $p['page'] < $p['pages']
        ? '<a class="btn btn-sm" rel="next" href="' . $href($p['page'] + 1) . '">' . e(__('Next')) . '</a>'
        : '<span class="btn btn-sm" aria-disabled="true">' . e(__('Next')) . '</span>';
    return '<nav class="pager" aria-label="' . e(__('Pages')) . '"><span class="muted">'
        . e(__('Showing :from–:to of :total', [':from' => number_format($p['from']), ':to' => number_format($p['to']), ':total' => number_format($p['total'])]))
        . '</span><span class="pager-links">' . implode('', $links) . '</span></nav>';
}

function selected(mixed $a, mixed $b): string
{
    return (string) $a === (string) $b ? ' selected' : '';
}

function checked(mixed $v): string
{
    return $v ? ' checked' : '';
}

function icon(string $name): string
{
    static $paths = [
        'dashboard'   => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'users'       => '<circle cx="9" cy="7" r="4"/><path d="M2 21v-1a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v1"/><path d="M16 3.5a4 4 0 0 1 0 7"/><path d="M22 21v-1a6 6 0 0 0-4-5.6"/>',
        'clock'       => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'calendar'    => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'money'       => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M6 10v4M18 10v4"/>',
        'device'      => '<rect x="5" y="2" width="14" height="20" rx="2"/><rect x="8" y="5" width="8" height="5" rx="1"/><circle cx="12" cy="16" r="2.5"/>',
        'bank'        => '<path d="M12 3 3 8h18z"/><path d="M5 11v7M9.5 11v7M14.5 11v7M19 11v7M3 21h18"/>',
        'building'    => '<rect x="4" y="3" width="16" height="18" rx="1"/><path d="M9 7h1M14 7h1M9 11h1M14 11h1M9 15h1M14 15h1M10 21v-3h4v3"/>',
        'settings'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'fingerprint' => '<path d="M12 11a2 2 0 0 0-2 2c0 3-.5 5.5-1.5 7.5"/><path d="M14 13c0 3.5-.4 6-1.2 8"/><path d="M6.5 7.5A7 7 0 0 1 19 12c0 1.5-.1 3-.3 4.5"/><path d="M5 12a7 7 0 0 1 .4-2.3M5 15.5c.3-1 .5-2.2.5-3.5"/><path d="M8.5 4.2A9 9 0 0 1 21 12"/><path d="M3.2 9.5A9 9 0 0 1 5.5 5.6"/><path d="M10 13c0 2.6-.4 4.6-1 6.2M16.5 15.5c-.1 1.6-.4 3.2-.8 4.5"/>',
        'logout'      => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 17l-5-5 5-5M5 12h11"/>',
        'plus'        => '<path d="M12 5v14M5 12h14"/>',
        'report'      => '<path d="M6 3h8l5 5v13H6z"/><path d="M14 3v5h5M9 17v-3M12.5 17v-6M16 17v-2"/>',
        'download'    => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
        'user'        => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a7 7 0 0 1 7-7h2a7 7 0 0 1 7 7v1"/>',
        'check'       => '<path d="M5 12l5 5 9-10"/>',
        'x'           => '<path d="M6 6l12 12M18 6L6 18"/>',
        'leave'       => '<path d="M4 20c4-1 7-4 8-9 1 5 4 8 8 9"/><path d="M12 11V3"/><path d="M8 7l4-4 4 4"/>',
        'search'      => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'menu'        => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'sync'        => '<path d="M20 11a8 8 0 0 0-14.3-4.9L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.3 4.9L20 16"/><path d="M20 20v-4h-4"/>',
        'globe'       => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
        'print'       => '<path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/>',
        'pin'         => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'clip'        => '<path d="M21 11.5l-8.6 8.6a5 5 0 0 1-7.1-7.1l8.6-8.6a3.3 3.3 0 0 1 4.7 4.7l-8.6 8.6a1.7 1.7 0 0 1-2.4-2.4l7.9-7.9"/>',
        'moon'        => '<path d="M20.5 14.1A8.5 8.5 0 1 1 9.9 3.5a7 7 0 0 0 10.6 10.6z"/>',
        'sun'         => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M4.6 4.6l1.4 1.4M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4"/>',
        'bell'        => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'mail'        => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'edit'        => '<path d="M4 20h4L19 9a2.1 2.1 0 0 0-3-3L5 17z"/><path d="M14.5 7.5l3 3"/>',
        'chat'        => '<path d="M21 11.5a8.4 8.4 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.4 8.4 0 0 1-3.8-.9L3 21l1.9-5.7a8.4 8.4 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.4 8.4 0 0 1 3.8-.9h.5a8.5 8.5 0 0 1 8 8z"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$name] ?? '') . '</svg>';
}

/**
 * The logo's ring as a chart: the parts of a day follow each other around it, with the headline number inside.
 * @param list<array{0:int|float, 1:string, 2?:string}> $parts how many, the colour's CSS variable, and what they are (the tooltip)
 */
function ring(array $parts, string $inner, string $class = '', string $label = ''): string
{
    $total = array_sum(array_column($parts, 0));
    $shown = array_values(array_filter($parts, static fn ($p) => $p[0] > 0));
    $gap = count($shown) > 1 ? 1.1 : 0; // of 100, the way around
    $at = 0.0;
    $arcs = $shown ? '' : '<circle class="ring-track" cx="100" cy="100" r="88"/>';
    foreach ($shown as $p) {
        $len = $p[0] / $total * 100;
        $arcs .= '<circle cx="100" cy="100" r="88" pathLength="100" stroke="var(' . e($p[1]) . ')" stroke-dasharray="' . round(max(0.5, $len - $gap), 3) . ' 100" stroke-dashoffset="' . round(-$at - $gap / 2, 3) . '"'
            . (isset($p[2]) ? ' data-tip="' . e((string) $p[0]) . '" data-tip-label="' . e($p[2]) . '"' : '') . '/>';
        $at += $len;
    }
    return '<div class="ring ' . e($class) . '"' . ($label !== '' ? ' role="img" aria-label="' . e($label) . '"' : '') . '><svg viewBox="0 0 200 200" aria-hidden="true">' . $arcs
        . '<circle class="ring-hair" cx="100" cy="100" r="77"/></svg><div class="ring-inner">' . $inner . '</div></div>';
}

/** Strings used by the JavaScript files, translated for the current language. */
function js_strings(): array
{
    $keys = [
        'No punches yet', 'Online', 'Offline', 'Fingerprint cancelled or timed out.',
        'This device is already registered for this employee.', 'This device has no supported fingerprint sensor.',
        'Fingerprint needs HTTPS (or localhost).', 'Something went wrong.',
        'Name this device (e.g. "Office kiosk", "My phone")', 'Touch the fingerprint sensor…', 'Welcome', 'Goodbye',
        'No notifications yet.', 'Goes to', ':n employees', ':m by email',
        'No employee with this code or name', ':n changed, not saved yet',
    ];
    $out = [];
    foreach ($keys as $k) {
        $out[$k] = __($k);
    }
    return $out;
}

function js_i18n_tag(): string
{
    return '<script>window.I18N = ' . json_encode(js_strings(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
}

/** Lets a view ask the layout to load an extra script (e.g. js/fingerprint.js). */
function push_script(?string $path = null): array
{
    static $scripts = [];
    if ($path !== null && !in_array($path, $scripts, true)) {
        $scripts[] = $path;
    }
    return $scripts;
}

/** Approval chain as a row of chips: ✓ Team leader › ⏳ Administrative manager › HR. */
function approval_steps(array $steps): string
{
    if (!$steps) {
        return '';
    }
    $icons = ['approved' => '✓', 'rejected' => '✗', 'pending' => '⏳', 'waiting' => '', 'skipped' => ''];
    $html = '<ol class="steps">';
    foreach ($steps as $i => $s) {
        if ($i > 0) {
            $html .= '<li class="sep" aria-hidden="true">›</li>';
        }
        $title = \App\Services\Workflow::stepLabel($s);
        if ($s['acted_at']) {
            $title .= ' · ' . __(ucfirst($s['status'])) . ' ' . __('by') . ' ' . trim((string) ($s['acted_by_full'] ?? $s['acted_by_name'] ?? '')) . ' · ' . fmt_stamp($s['acted_at']);
        }
        if ($s['note']) {
            $title .= ' — ' . $s['note'];
        }
        $label = __(\App\Services\Workflow::ROLES[$s['role']] ?? $s['role']);
        if ($s['role'] !== 'hr' && !empty($s['approver_name'])) {
            $label .= ': ' . trim(explode(' ', trim($s['approver_name']))[0]);
        }
        $html .= '<li class="' . e($s['status']) . '" title="' . e($title) . '">' . e(trim($icons[$s['status']] . ' ' . $label)) . '</li>';
    }
    return $html . '</ol>';
}

/** Status badge plus where a pending request is waiting / who rejected it. */
function request_status(array $request, array $steps = []): string
{
    $html = $request['status'] === 'pending'
        ? '<span class="badge badge-pending">' . e(__('Pending')) . '</span>'
        : status_badge($request['status']);
    foreach ($steps as $s) {
        if ($request['status'] === 'pending' && $s['status'] === 'pending') {
            $html .= '<div class="waiting-at">' . e(__('Waiting for')) . ': <b>' . e(\App\Services\Workflow::stepLabel($s)) . '</b></div>';
            break;
        }
        if ($request['status'] === 'rejected' && $s['status'] === 'rejected') {
            $who = trim((string) ($s['acted_by_full'] ?? $s['acted_by_name'] ?? ''));
            $html .= '<div class="waiting-at">' . e(__('Rejected by')) . ' ' . e($who ?: \App\Services\Workflow::stepLabel($s))
                . ($s['note'] ? ' — ' . e($s['note']) : '') . '</div>';
            break;
        }
    }
    return $html;
}

function permission_kind(string $kind): string
{
    return __(\App\Services\RequestService::PERMISSION_KINDS[$kind] ?? $kind);
}

function file_size_label(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}

/** "just now", "5 min ago", "3 h ago", "2 d ago", or the date. */
function time_ago(string $datetime): string
{
    $seconds = time() - strtotime($datetime);
    return match (true) {
        $seconds < 60 => __('just now'),
        $seconds < 3600 => __(':n min ago', [':n' => intdiv($seconds, 60)]),
        $seconds < 86400 => __(':n h ago', [':n' => intdiv($seconds, 3600)]),
        $seconds < 7 * 86400 => __(':n d ago', [':n' => intdiv($seconds, 86400)]),
        default => fmt_date($datetime),
    };
}

/** Role names; "long" adds what the role opens by default, for role pickers. */
function role_label(string $role, bool $long = false): string
{
    $label = __(['admin' => 'Admin', 'hr' => 'HR', 'finance' => 'Finance', 'ceo' => 'CEO', 'employee' => 'Employee'][$role] ?? ucfirst($role));
    return match (true) {
        $long && $role === 'admin' => $label . ' — ' . __('everything, and gives users their permissions'),
        $long && $role === 'hr' => $label . ' — ' . __('HR pages'),
        $long && $role === 'finance' => $label . ' — ' . __('reviews and approves payroll'),
        $long && $role === 'ceo' => $label . ' — ' . __('sees attendance, leaves, permissions, missions, payroll and the complaints; HR decides'),
        $long && $role === 'employee' => $label . ' — ' . __('self-service only'),
        default => $label,
    };
}

/** Link to an employee: their page (on a tab) for those with the Employees page, else their attendance (e.g. the CEO). */
function employee_url(int|string $id, ?string $tab = null): string
{
    return \App\Core\Auth::can('employees') ? url('/employees/' . $id, $tab ? ['tab' => $tab] : []) : url('/attendance/employee/' . $id);
}

/** Name of a page permission (see Auth::PERMISSIONS). */
function permission_label(string $key): string
{
    return __(\App\Core\Auth::PERMISSIONS[$key][0] ?? $key);
}

/** Where a user lands: the dashboard, their own day, or the first page they may open. */
function home_path(array $user): string
{
    if (\App\Core\Auth::can(\App\Core\Auth::SEE_ATTENDANCE, $user)) {
        return '/';
    }
    if (!empty($user['employee_id'])) {
        return '/me';
    }
    $first = ['employees' => '/employees', 'requests' => '/leaves', 'payroll' => '/payroll', 'payroll_approve' => '/payroll', 'payroll_view' => '/payroll', 'leaves_view' => '/leaves',
              'devices' => '/devices', 'import' => '/import', 'organization' => '/companies', 'settings' => '/settings'];
    foreach (\App\Core\Auth::permissions($user) as $perm) {
        if (isset($first[$perm])) {
            return $first[$perm];
        }
    }
    return \App\Core\Auth::isAdmin($user) ? '/users' : '/account';
}

// ---------------------------------------------------------------- companies, banks and their branches

/** @return list<array{id:int,name:string,kind:string}> */
function company_list(): array
{
    return \App\Core\DB::all('SELECT id, name, kind FROM companies ORDER BY name');
}

/** Branches with their company (our own offices first), optionally only one company's. */
function branch_list(?int $companyId = null): array
{
    return \App\Core\DB::all(
        'SELECT b.id, b.name, b.company_id, c.name AS company FROM branches b LEFT JOIN companies c ON c.id = b.company_id'
        . ($companyId ? ' WHERE b.company_id = ' . $companyId : '')
        . ' ORDER BY c.name IS NOT NULL, c.name, b.name'
    );
}

/** Teams with their company (companies first, our own teams last), optionally only one company's. */
function team_list(?int $companyId = null): array
{
    return \App\Core\DB::all(
        'SELECT t.id, t.name, t.company_id, c.name AS company, t.team_leader_id, t.parent_id, p.name AS parent
           FROM teams t LEFT JOIN companies c ON c.id = t.company_id LEFT JOIN teams p ON p.id = t.parent_id'
        . ($companyId ? ' WHERE t.company_id = ' . $companyId : '')
        . ' ORDER BY c.name IS NULL, c.name, COALESCE(p.name, t.name), t.parent_id IS NOT NULL, t.name' // a team, then the teams inside it
    );
}

/** @return array<int,string> team id => its leader's name (a team inside a team without its own: the outer team's) */
function team_leader_names(): array
{
    return array_column(\App\Core\DB::all(
        "SELECT t.id, CONCAT(e.first_name, ' ', e.last_name) AS name FROM teams t LEFT JOIN teams p ON p.id = t.parent_id
           JOIN employees e ON e.id = COALESCE(t.team_leader_id, p.team_leader_id)"
    ), 'name', 'id');
}

/** <option>s for a team select, grouped by company; each option carries its company (0 = our own staff). */
function team_options(array $teams, mixed $selected): string
{
    $grouped = count(array_unique(array_map(static fn ($t) => (int) ($t['company_id'] ?? 0), $teams))) > 1;
    $html = '';
    $current = false;
    foreach ($teams as $t) {
        $company = $t['company'] ?? null;
        if ($grouped && $company !== $current) {
            $html .= ($current !== false ? '</optgroup>' : '') . '<optgroup label="' . e($company ?? __('Our own staff')) . '">';
            $current = $company;
        }
        $html .= '<option value="' . (int) $t['id'] . '" data-company="' . (int) ($t['company_id'] ?? 0) . '"' . selected($selected, $t['id']) . '>'
            . e(empty($t['parent']) ? $t['name'] : $t['parent'] . ' / ' . $t['name']) . '</option>';
    }
    return $html . ($grouped && $current !== false ? '</optgroup>' : '');
}

function company_kind(string $kind): string
{
    // Own keys, because the plain "Company" key is the settings title ("الشركة") and a type badge needs "شركة"
    $label = $kind === 'bank' ? __('kind:bank') : __('kind:company');
    return str_starts_with($label, 'kind:') ? ($kind === 'bank' ? 'Bank' : 'Company') : $label;
}

/** "CIB · Active · Cairo": company, team and branch, whichever are set. */
function org_label(?string $company, ?string $branch, ?string $team = null): string
{
    return implode(' · ', array_filter([$company, $team, $branch], static fn ($v) => $v !== null && $v !== ''));
}

/** <option>s for a branch select, grouped by company. Each option carries its company for the employee form. */
function branch_options(array $branches, mixed $selected): string
{
    $grouped = (bool) array_filter(array_column($branches, 'company_id'));
    $html = '';
    $current = false;
    foreach ($branches as $b) {
        $company = $b['company'] ?? null;
        if ($grouped && $company !== $current) {
            $html .= ($current !== false ? '</optgroup>' : '') . '<optgroup label="' . e($company ?? \App\Core\Settings::get('company_name')) . '">';
            $current = $company;
        }
        $html .= '<option value="' . (int) $b['id'] . '" data-company="' . (int) ($b['company_id'] ?? 0) . '"' . selected($selected, $b['id']) . '>' . e($b['name']) . '</option>';
    }
    return $html . ($grouped && $current !== false ? '</optgroup>' : '');
}

function company_options(array $companies, mixed $selected): string
{
    $html = '';
    foreach ($companies as $c) {
        $html .= '<option value="' . (int) $c['id'] . '"' . selected($selected, $c['id']) . '>' . e($c['name']) . '</option>';
    }
    return $html;
}

/**
 * Company / team / branch filter from the query string. "none" (when allowed) means "not set".
 * A team of another company is ignored; so is another company's branch (our own offices fit any company).
 * @return array{company_id:int|string|null,team_id:int|string|null,branch_id:int|string|null}
 */
function org_filter(bool $allowNone = false): array
{
    $read = static function (string $key) use ($allowNone): int|string|null {
        $v = (string) input($key, '');
        return $allowNone && $v === 'none' ? 'none' : (ctype_digit($v) && (int) $v > 0 ? (int) $v : null);
    };
    $company = $read('company_id');
    $team = $read('team_id');
    $branch = $read('branch_id');
    if (is_int($team) && $company !== null) {
        $owner = (int) \App\Core\DB::val('SELECT COALESCE(company_id, 0) FROM teams WHERE id = ?', [$team]);
        if ($owner !== ($company === 'none' ? 0 : $company)) {
            $team = null;
        }
    }
    if (is_int($company) && is_int($branch)
        && !in_array((int) \App\Core\DB::val('SELECT COALESCE(company_id, 0) FROM branches WHERE id = ?', [$branch]), [0, $company], true)) {
        $branch = null;
    }
    return ['company_id' => $company, 'team_id' => $team, 'branch_id' => $branch];
}

/** SQL conditions for org_filter() on the employees table aliased $e. @return array{0:list<string>,1:list<int>} */
function org_where(array $filter, string $e = 'e'): array
{
    $where = [];
    $params = [];
    foreach (['company_id', 'team_id', 'branch_id'] as $key) {
        if (!array_key_exists($key, $filter)) {
            continue;
        }
        if ($filter[$key] === 'none') {
            $where[] = "$e.$key IS NULL";
        } elseif ($key === 'team_id' && is_int($filter[$key])) { // a team with the teams inside it
            $where[] = "($e.team_id = ? OR $e.team_id IN (SELECT id FROM teams WHERE parent_id = ?))";
            array_push($params, $filter[$key], $filter[$key]);
        } elseif (is_int($filter[$key])) {
            $where[] = "$e.$key = ?";
            $params[] = $filter[$key];
        }
    }
    return [$where, $params];
}
