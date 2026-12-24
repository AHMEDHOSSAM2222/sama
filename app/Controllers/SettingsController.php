<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\EmailTypes;

final class SettingsController
{
    public function index(): void
    {
        Auth::requirePermission('settings');
        if (Settings::get('kiosk_key') === '') {
            Settings::set('kiosk_key', bin2hex(random_bytes(16)));
        }
        view('settings/index', [
            'title' => __('Settings'),
            's' => Settings::all(),
            'employees' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name"),
            'ceo' => ($ceo = \App\Services\Workflow::ceo()) ? DB::one('SELECT id, code, first_name, last_name FROM employees WHERE id = ?', [$ceo]) : null,
            'kioskUrl' => App::origin() . url('/kiosk', ['key' => Settings::get('kiosk_key')]),
            'secure' => App::isHttps() || App::rpId() === 'localhost',
            'browserPunch' => FingerprintController::enabled(),
            'isAdmin' => Auth::isAdmin(),
        ]);
    }

    public function save(): void
    {
        Auth::requirePermission('settings');
        $text = ['company_name' => 120, 'currency' => 10, 'punch_allowed_ips' => 500];
        foreach ($text as $key => $max) {
            Settings::set($key, mb_substr((string) input($key, ''), 0, $max));
        }
        $tz = (string) input('timezone', 'Africa/Cairo');
        if (in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            Settings::set('timezone', $tz);
        }
        $interval = input('min_punch_interval');
        if (is_numeric($interval) && (float) $interval >= 0 && (float) $interval <= 120) {
            Settings::set('min_punch_interval', (string) (float) $interval);
        }
        foreach (['allow_registration', 'allow_self_punch', 'auto_register_devices', 'auto_sync_devices', 'sync_fingerprints', 'device_use_punch_state', 'device_auto_pull',
                  'approval_team_leader', 'approval_head', 'approval_manager', 'approval_hr'] as $key) {
            Settings::set($key, input($key) ? '1' : '0');
        }
        if (Auth::isAdmin()) { // phone / laptop fingerprint is the admin's to turn on
            Settings::set('browser_fingerprint', input('browser_fingerprint') ? '1' : '0');
        }
        Settings::set('webauthn_attachment', input('webauthn_attachment') === 'any' ? 'any' : 'platform');
        $manager = input_int('admin_manager_id');
        Settings::set('admin_manager_id', input('admin_manager_id') === \App\Services\Workflow::ANY_HEAD ? \App\Services\Workflow::ANY_HEAD
            : ($manager && DB::val('SELECT id FROM employees WHERE id = ?', [$manager]) ? (string) $manager : ''));
        flash('success', __('Settings saved.'));
        redirect('/settings');
    }

    /** The numbers of the page "Attendance and pay rules": least, most, what the page calls it. */
    private const RULES = [
        'overtime_rate'              => [0, 10, 'Rate on days off and holidays'],
        'overtime_hour_rate'         => [0, 10, 'Rate after the shift'],
        'overtime_min_minutes'       => [0, 600, 'Least work on a day off to count (min)'],
        'overtime_after_minutes'     => [0, 600, 'Least time after the shift to count (min)'],
        'overtime_half_day_hours'    => [0, 24, 'Less than this many hours is half a day'],
        'late_deduction_rate'        => [0, 10, 'Lateness deduction rate'],
        'early_deduction_rate'       => [0, 10, 'Early leave deduction rate'],
        'early_leave_days'           => [0, 31, 'Leaving early without permission'],
        'early_leave_grace'          => [0, 240, 'Minutes of leaving early that cost nothing'],
        'missing_punch_days'         => [0, 31, 'One punch only (the check-in or the check-out is missing)'],
        'absence_deduction_rate'     => [0, 31, 'Absent without permission or leave'],
        'absence_repeat_from'        => [0, 31, 'Repeated from absence number'],
        'absence_repeat_days'        => [0, 31, 'Absent again in the same month'],
        'tampering_days'             => [0, 31, 'Tampering with the attendance'],
        'day_divisor'                => [1, 31, 'Day divisor'],
        'pay_day_hours'              => [0, 24, 'Hours in a day\'s pay'],
        'permission_max_per_month'   => [0, 31, 'Max permissions per month'],
        'permission_max_hours_each'  => [0, 24, 'Longest permission (hours)'],
        'permission_max_hours_month' => [0, 200, 'Max permission hours per month'],
        'mission_max_hours_month'    => [0, 744, 'Max mission hours per month'],
        'absence_streak_days'        => [2, 60, 'Days absent in a row that count as an absence streak'],
        'leave_senior_years'         => [0, 60, 'Years of service completed'],
        'leave_senior_age'           => [0, 100, 'Age in years'],
    ];

    /** What changes a payslip: a draft payroll is worked out again when one of these changes. */
    private const PAY_RULES = ['overtime_mode', 'overtime_rate', 'overtime_hour_rate', 'overtime_min_minutes', 'overtime_after_minutes', 'overtime_half_day_hours',
        'overtime_round_minutes', 'overtime_round_way', 'late_mode', 'late_show_free', 'late_after_grace', 'late_deduction_rate', 'early_deduction_rate', 'early_leave_days', 'early_leave_grace',
        'missing_punch_days', 'absence_deduction_rate', 'absence_repeat_from', 'absence_repeat_days', 'day_divisor', 'day_rate_allowances', 'pay_day_hours', 'default_shift_id'];

    public const OVERTIME_MODES = ['days', 'hours', 'both', 'off'];
    public const OVERTIME_ROUNDS = [1, 15, 30, 60];
    /** Settings that are one of a few words. */
    private const WORDS = ['overtime_mode' => self::OVERTIME_MODES, 'overtime_round_way' => ['near', 'down'], 'late_mode' => ['table', 'minutes']];

    /** Everything HR sets for working out attendance and pay, on one page. */
    public function rules(): void
    {
        Auth::requirePermission('settings');
        view('settings/rules', [
            'title' => __('Attendance and pay rules'),
            's' => Settings::all(),
            'shifts' => SetupController::shiftRows(),
            'shiftHours' => round(AttendanceEngine::shiftInfo(AttendanceEngine::defaultShift())['minutes'] / 60, 2),
            'drafts' => array_column(DB::all("SELECT period FROM payroll_runs WHERE status = 'draft' ORDER BY period"), 'period'),
            'canOrganize' => Auth::can('organization'),
            'groups' => SetupController::shiftGroups(),
        ]);
    }

    public function saveRules(): void
    {
        Auth::requirePermission('settings');
        $before = Settings::all();
        $wrong = [];
        foreach (self::RULES as $key => [$min, $max, $label]) {
            $v = input($key);
            if (is_numeric($v) && (float) $v >= $min && (float) $v <= $max) {
                Settings::set($key, (string) (float) $v);
            } else {
                $wrong[] = __(':label (from :min to :max)', [':label' => __($label), ':min' => $min, ':max' => $max]);
            }
        }
        foreach (self::WORDS as $key => $words) {
            if (in_array(input($key), $words, true)) {
                Settings::set($key, (string) input($key));
            }
        }
        if (in_array(input_int('overtime_round_minutes'), self::OVERTIME_ROUNDS, true)) {
            Settings::set('overtime_round_minutes', (string) input_int('overtime_round_minutes'));
        }
        foreach (['late_show_free', 'late_after_grace', 'day_rate_allowances', 'payroll_finance_approval', 'mission_requires_attachment'] as $key) {
            Settings::set($key, input($key) ? '1' : '0');
        }
        $shift = input_int('default_shift_id');
        Settings::set('default_shift_id', $shift && DB::val('SELECT id FROM shifts WHERE id = ?', [$shift]) ? (string) $shift : '');

        $after = Settings::all();
        $changed = array_filter(self::PAY_RULES, static fn ($k) => (string) ($before[$k] ?? '') !== (string) ($after[$k] ?? ''));
        $again = $changed ? \App\Services\PayrollService::recalculateDrafts() : [];
        flash('success', __('Settings saved.') . ($again ? ' ' . __('The draft payroll of :months was worked out again.', [':months' => implode(', ', $again)]) : ''));
        if ($wrong) {
            flash('error', __('Not changed, the number is not allowed: :list', [':list' => implode(' · ', $wrong)]));
        }
        redirect('/settings/rules');
    }

    public function email(): void
    {
        Auth::requirePermission('settings');
        view('settings/email', [
            'title' => __('Email notifications'),
            's' => Settings::all(),
            'queue' => DB::all('SELECT id, to_email, to_name, subject, status, send_after, attempts, last_error, created_at, sent_at FROM email_queue ORDER BY id DESC LIMIT 30'),
            'counts' => array_column(DB::all('SELECT status, COUNT(*) AS n FROM email_queue GROUP BY status'), 'n', 'status'),
            'enabled' => \App\Services\Mailer::enabled(),
            'missing' => DB::all(
                "SELECT DISTINCT e.id, e.code, e.first_name, e.last_name FROM employees e
                  WHERE e.status = 'active' AND (e.email IS NULL OR e.email = '')
                    AND (e.id IN (SELECT team_leader_id FROM employees WHERE team_leader_id IS NOT NULL)
                         OR e.id IN (SELECT manager_id FROM departments WHERE manager_id IS NOT NULL)
                         OR e.id IN (SELECT team_leader_id FROM departments WHERE team_leader_id IS NOT NULL)
                         OR e.id IN (SELECT team_leader_id FROM teams WHERE team_leader_id IS NOT NULL)
                         OR e.id IN (SELECT head_id FROM teams WHERE head_id IS NOT NULL) OR e.id = ?)
                  ORDER BY e.first_name",
                [(int) Settings::get('admin_manager_id')]
            ),
            'noEmailCount' => (int) DB::val("SELECT COUNT(*) FROM employees WHERE status = 'active' AND (email IS NULL OR email = '')"),
            'noEmail' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' AND (email IS NULL OR email = '') ORDER BY first_name, last_name LIMIT 40"),
        ]);
    }

    public function saveEmail(): void
    {
        Auth::requirePermission('settings');
        Settings::set('mail_enabled', input('mail_enabled') ? '1' : '0');
        Settings::set('mail_driver', in_array(input('mail_driver'), ['smtp', 'mail', 'log'], true) ? (string) input('mail_driver') : 'smtp');
        Settings::set('smtp_encryption', in_array(input('smtp_encryption'), ['tls', 'ssl', 'none'], true) ? (string) input('smtp_encryption') : 'tls');
        Settings::set('mail_language', input('mail_language') === 'en' ? 'en' : 'ar');
        $port = input_int('smtp_port');
        Settings::set('smtp_port', (string) ($port && $port > 0 && $port < 65536 ? $port : 587));
        foreach (['smtp_host' => 190, 'smtp_username' => 190, 'mail_from_name' => 120] as $key => $max) {
            Settings::set($key, mb_substr((string) input($key, ''), 0, $max));
        }
        $from = (string) input('mail_from_address', '');
        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            flash('error', __('Enter a valid email address.'));
            redirect('/settings/email');
        }
        Settings::set('mail_from_address', $from);
        $hr = array_filter(preg_split('/[\s,;]+/', (string) input('hr_notify_emails', '')), static fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
        Settings::set('hr_notify_emails', implode(', ', $hr));
        $password = (string) ($_POST['smtp_password'] ?? '');
        if ($password !== '') {
            Settings::set('smtp_password', $password);
        } elseif (input('clear_password')) {
            Settings::set('smtp_password', '');
        }
        flash('success', __('Settings saved.'));
        redirect('/settings/email');
    }

    public function testEmail(): void
    {
        $user = Auth::requirePermission('settings');
        $to = (string) input('test_to', '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            flash('error', __('Enter a valid email address.'));
            redirect('/settings/email');
        }
        $company = (string) Settings::get('company_name');
        $html = '<div style="font-family:Tahoma,Arial,sans-serif;padding:16px"><h2 style="color:#7a5c00">' . e($company) . '</h2><p>'
            . e(__('This is a test email from the HR system. If you can read it, email notifications are working.')) . '</p><p style="color:#8a95a3">'
            . e(now()) . ' · ' . e($user['username']) . '</p></div>';
        try {
            \App\Services\Mailer::sendNow($to, '[' . $company . '] ' . __('Test email'), $html);
            flash('success', __('Test email sent to :to. Check the inbox (and the spam folder).', [':to' => $to]));
        } catch (\Throwable $e) {
            flash('error', __('Sending failed: :error', [':error' => $e->getMessage()]));
        }
        redirect('/settings/email');
    }

    /** Settings → Emails: when and to whom, and the emails waiting for HR's approval. */
    public function emails(): void
    {
        Auth::requirePermission('settings');
        view('settings/emails', [
            'title' => __('Emails: when and to whom'),
            'enabled' => \App\Services\Mailer::enabled(),
            'held' => EmailTypes::held(),
            'hrEmails' => EmailTypes::hrEmails(),
            'scheduled' => DB::all("SELECT kind, send_after, COUNT(*) AS n FROM email_queue WHERE status = 'pending' AND send_after > ? GROUP BY kind, send_after ORDER BY send_after", [now()]),
        ]);
    }

    public function saveEmailTypes(): void
    {
        Auth::requirePermission('settings');
        EmailTypes::save($_POST);
        flash('success', __('Settings saved.'));
        redirect('/settings/emails');
    }

    /** HR sends or drops the ticked emails that wait for approval. */
    public function decideEmails(): void
    {
        $user = Auth::requirePermission('settings');
        $ids = array_map('intval', (array) ($_POST['ids'] ?? []));
        $send = input('action') === 'send';
        $n = $ids ? EmailTypes::decide($ids, $send, (int) $user['id']) : 0;
        flash($n ? 'success' : 'error', $n
            ? ($send ? __(':n email(s) will be sent.', [':n' => $n]) : __(':n email(s) will not be sent.', [':n' => $n]))
            : __('Tick the emails first.'));
        redirect('/settings/emails');
    }

    /** One queued email as it will look (to check before sending it). */
    public function previewEmail(string $id): void
    {
        Auth::requirePermission('settings');
        $html = DB::val('SELECT body_html FROM email_queue WHERE id = ?', [(int) $id]);
        if ($html === null) {
            abort(404);
        }
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }

    public function processEmails(): void
    {
        Auth::requirePermission('settings');
        $r = \App\Services\Mailer::processQueue(50);
        flash($r['failed'] ? 'error' : 'success', __('Sent: :sent, failed: :failed.', [':sent' => $r['sent'], ':failed' => $r['failed']]));
        redirect('/settings/email');
    }

    public function regenerateKioskKey(): void
    {
        Auth::requirePermission('settings');
        Settings::set('kiosk_key', bin2hex(random_bytes(16)));
        flash('success', __('New kiosk link created. Open it again on your kiosk devices.'));
        redirect('/settings');
    }

    /** Users and their permissions: only the admin. */
    public function users(): void
    {
        Auth::requireRole('admin');
        $role = in_array(input('role'), \App\Services\LoginRole::ALL, true) ? (string) input('role') : '';
        $q = trim((string) input('q', ''));
        $where = ['1 = 1'];
        $params = [];
        if ($role !== '') {
            $where[] = 'u.role = ?';
            $params[] = $role;
        }
        if ($q !== '') {
            $where[] = "(u.username LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR e.code = ?)";
            array_push($params, "%$q%", "%$q%", $q);
        }
        [$users, $pager] = paginate(DB::all(
            'SELECT u.*, e.first_name, e.last_name, e.code FROM users u LEFT JOIN employees e ON e.id = u.employee_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY u.role, u.username',
            $params
        ));
        view('settings/users', [
            'title' => __('Users and permissions'),
            'users' => $users,
            'pager' => $pager,
            'role' => $role,
            'q' => $q,
            'employees' => DB::all('SELECT e.id, e.code, e.first_name, e.last_name FROM employees e LEFT JOIN users u ON u.employee_id = e.id WHERE u.id IS NULL ORDER BY e.first_name'),
            'notCodes' => count(\App\Services\Username::notCodes()),
            'withoutAccount' => \App\Services\Registration::withoutAccount(),
            'missingNationalId' => \App\Services\Registration::missingNationalId(),
        ]);
    }

    /** Logins still named after another number get their employee code as username. */
    public function useCodes(): void
    {
        Auth::requireRole('admin');
        $n = \App\Services\Username::useCodes();
        flash('success', __(':n users now sign in with their employee code. Their passwords stay the same.', [':n' => $n]));
        redirect('/users');
    }

    public function saveUser(?string $id = null): void
    {
        $me = Auth::requireRole('admin');
        $username = trim((string) input('username', ''));
        $password = (string) ($_POST['password'] ?? '');
        $role = (string) input('role', 'employee');
        $existing = $id ? DB::one('SELECT * FROM users WHERE id = ?', [(int) $id]) : null;
        if ($id && !$existing) {
            abort(404);
        }
        $empId = $existing ? (int) $existing['employee_id'] : (int) input_int('employee_id');
        $emp = $empId ? DB::one('SELECT id, code, device_pin FROM employees WHERE id = ?', [$empId]) : null;
        if ($username === '' && !$existing && $emp) {
            $username = \App\Services\Username::forEmployee($emp);   // their employee code
        }
        $error = null;
        if (!\App\Services\Username::valid($username, $emp)) {
            $error = __('Username must be 3–60 characters (letters, numbers, . _ - @).');
        } elseif (\App\Services\Username::taken($username, (int) ($existing['id'] ?? 0))) {
            $error = __('This username is taken.');
        } elseif ((!$existing || $password !== '') && strlen($password) < 8) {
            $error = __('Password must be at least 8 characters.');
        } elseif (!in_array($role, \App\Services\LoginRole::ALL, true)) {
            $error = __('Invalid role.');
        } elseif ($role === 'ceo' && !$emp && !($existing && (int) $existing['id'] === (int) $me['id'])) {
            $error = __('Link the CEO\'s login to their employee.');
        }
        if ($error) {
            flash('error', $error);
            redirect('/users');
        }
        $chosen = array_map('strval', (array) ($_POST['permissions'] ?? []));
        $permissions = array_values(array_intersect(array_keys(Auth::PERMISSIONS), $chosen)); // only known pages, in menu order
        $data = ['username' => $username, 'role' => $role, 'permissions' => $role === 'admin' ? null : implode(',', $permissions),
                 'active' => input('active') || !$existing ? 1 : 0];
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        if ($existing && (int) $existing['id'] === (int) $me['id']) {
            $data['role'] = $existing['role']; // you cannot lock yourself out
            $data['permissions'] = $existing['permissions'];
            $data['active'] = 1;
        }
        if ($existing) {
            DB::update('users', $data, 'id = ?', [$existing['id']]);
        } else {
            $emp = input_int('employee_id');
            if ($emp && !DB::val('SELECT id FROM users WHERE employee_id = ?', [$emp])) {
                $data['employee_id'] = $emp;
            }
            DB::insert('users', $data);
        }
        flash('success', __('User saved.'));
        $saved = DB::one('SELECT employee_id, role FROM users WHERE username = ?', [$username]);
        \App\Services\LoginRole::ceoReplaced(\App\Services\LoginRole::ceoSaved($saved && $saved['employee_id'] ? (int) $saved['employee_id'] : null, (string) ($saved['role'] ?? ''), $existing['role'] ?? null));
        redirect('/users');
    }

    public function deleteUser(string $id): void
    {
        $me = Auth::requireRole('admin');
        if ((int) $id === (int) $me['id']) {
            flash('error', __('You cannot delete your own account.'));
        } else {
            $gone = DB::one('SELECT employee_id, role FROM users WHERE id = ?', [(int) $id]);
            DB::run('DELETE FROM users WHERE id = ?', [(int) $id]);
            if ($gone) {
                \App\Services\LoginRole::ceoSaved($gone['employee_id'] ? (int) $gone['employee_id'] : null, '', $gone['role']); // deleting the CEO's login leaves no CEO
            }
            flash('success', __('User deleted.'));
        }
        redirect('/users');
    }
}
