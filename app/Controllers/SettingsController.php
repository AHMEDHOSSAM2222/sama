<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

final class SettingsController
{
    public function index(): void
    {
        Auth::requireRole('admin');
        if (Settings::get('kiosk_key') === '') {
            Settings::set('kiosk_key', bin2hex(random_bytes(16)));
        }
        view('settings/index', [
            'title' => __('Settings'),
            's' => Settings::all(),
            'shifts' => DB::all('SELECT id, name FROM shifts ORDER BY name'),
            'employees' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name"),
            'kioskUrl' => App::origin() . url('/kiosk', ['key' => Settings::get('kiosk_key')]),
            'secure' => App::isHttps() || App::rpId() === 'localhost',
        ]);
    }

    public function save(): void
    {
        Auth::requireRole('admin');
        $text = ['company_name' => 120, 'currency' => 10, 'punch_allowed_ips' => 500];
        foreach ($text as $key => $max) {
            Settings::set($key, mb_substr((string) input($key, ''), 0, $max));
        }
        $tz = (string) input('timezone', 'Africa/Cairo');
        if (in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            Settings::set('timezone', $tz);
        }
        $numbers = [
            'day_divisor' => [1, 31], 'overtime_rate' => [0, 10], 'overtime_min_minutes' => [0, 600],
            'late_deduction_rate' => [0, 10], 'absence_deduction_rate' => [0, 10], 'min_punch_interval' => [0, 120],
            'permission_max_per_month' => [0, 31], 'permission_max_hours_month' => [0, 200],
        ];
        foreach ($numbers as $key => [$min, $max]) {
            $v = input($key);
            if (is_numeric($v) && (float) $v >= $min && (float) $v <= $max) {
                Settings::set($key, (string) (float) $v);
            }
        }
        foreach (['allow_self_punch', 'auto_register_devices', 'auto_sync_devices', 'sync_fingerprints', 'device_use_punch_state',
                  'approval_team_leader', 'approval_manager', 'approval_hr'] as $key) {
            Settings::set($key, input($key) ? '1' : '0');
        }
        Settings::set('webauthn_attachment', input('webauthn_attachment') === 'any' ? 'any' : 'platform');
        $shift = input_int('default_shift_id');
        Settings::set('default_shift_id', $shift && DB::val('SELECT id FROM shifts WHERE id = ?', [$shift]) ? (string) $shift : '');
        $manager = input_int('admin_manager_id');
        Settings::set('admin_manager_id', $manager && DB::val('SELECT id FROM employees WHERE id = ?', [$manager]) ? (string) $manager : '');
        flash('success', __('Settings saved.'));
        redirect('/settings');
    }

    public function regenerateKioskKey(): void
    {
        Auth::requireRole('admin');
        Settings::set('kiosk_key', bin2hex(random_bytes(16)));
        flash('success', __('New kiosk link created. Open it again on your kiosk devices.'));
        redirect('/settings');
    }

    public function users(): void
    {
        Auth::requireRole('admin');
        view('settings/users', [
            'title' => __('Users'),
            'users' => DB::all(
                'SELECT u.*, e.first_name, e.last_name, e.code FROM users u LEFT JOIN employees e ON e.id = u.employee_id ORDER BY u.role, u.username'
            ),
            'employees' => DB::all('SELECT e.id, e.code, e.first_name, e.last_name FROM employees e LEFT JOIN users u ON u.employee_id = e.id WHERE u.id IS NULL ORDER BY e.first_name'),
        ]);
    }

    public function saveUser(?string $id = null): void
    {
        $me = Auth::requireRole('admin');
        $username = (string) input('username', '');
        $password = (string) ($_POST['password'] ?? '');
        $role = (string) input('role', 'employee');
        $existing = $id ? DB::one('SELECT * FROM users WHERE id = ?', [(int) $id]) : null;
        if ($id && !$existing) {
            abort(404);
        }
        $error = null;
        if (!preg_match('/^[A-Za-z0-9_.\-@]{3,60}$/', $username)) {
            $error = __('Username must be 3–60 characters (letters, numbers, . _ - @).');
        } elseif (DB::val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $existing['id'] ?? 0])) {
            $error = __('This username is taken.');
        } elseif ((!$existing || $password !== '') && strlen($password) < 8) {
            $error = __('Password must be at least 8 characters.');
        } elseif (!in_array($role, ['admin', 'hr', 'employee'], true)) {
            $error = __('Invalid role.');
        }
        if ($error) {
            flash('error', $error);
            redirect('/users');
        }
        $data = ['username' => $username, 'role' => $role, 'active' => input('active') || !$existing ? 1 : 0];
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        if ($existing && (int) $existing['id'] === (int) $me['id']) {
            $data['role'] = 'admin';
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
        redirect('/users');
    }

    public function deleteUser(string $id): void
    {
        $me = Auth::requireRole('admin');
        if ((int) $id === (int) $me['id']) {
            flash('error', __('You cannot delete your own account.'));
        } else {
            DB::run('DELETE FROM users WHERE id = ?', [(int) $id]);
            flash('success', __('User deleted.'));
        }
        redirect('/users');
    }
}
