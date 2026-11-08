<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\AttendanceEngine;
use App\Services\DeviceService;
use App\Services\LeaveService;

final class EmployeeController
{
    private const FIELDS = ['code', 'first_name', 'last_name', 'email', 'phone', 'national_id', 'job_title',
        'department_id', 'shift_id', 'hire_date', 'base_salary', 'allowances', 'device_pin', 'card_number', 'status'];

    public function index(): void
    {
        Auth::requireRole('admin', 'hr');
        $q = (string) input('q', '');
        $dept = input_int('department_id');
        $status = (string) input('status', 'active');

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = "(e.first_name LIKE ? OR e.last_name LIKE ? OR e.code LIKE ? OR e.email LIKE ? OR e.phone LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ?)";
            array_push($params, ...array_fill(0, 6, '%' . $q . '%'));
        }
        if ($dept) {
            $where[] = 'e.department_id = ?';
            $params[] = $dept;
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $where[] = 'e.status = ?';
            $params[] = $status;
        }
        $employees = DB::all(
            'SELECT e.*, d.name AS department, s.name AS shift_name, u.username, u.role,
                    (SELECT COUNT(*) FROM webauthn_credentials c WHERE c.employee_id = e.id) AS passkeys,
                    (SELECT COUNT(*) FROM fingerprint_templates t WHERE t.employee_id = e.id) AS templates
               FROM employees e
               LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN shifts s ON s.id = e.shift_id
               LEFT JOIN users u ON u.employee_id = e.id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY e.first_name, e.last_name',
            $params
        );
        if (input('export') === 'csv') {
            csv_download('employees.csv',
                ['Code', 'First name', 'Last name', 'Email', 'Phone', 'Job title', 'Department', 'Shift', 'Hire date', 'Base salary', 'Allowances', 'Device PIN', 'Status'],
                array_map(static fn ($e) => [$e['code'], $e['first_name'], $e['last_name'], $e['email'], $e['phone'], $e['job_title'],
                    $e['department'], $e['shift_name'], $e['hire_date'], $e['base_salary'], $e['allowances'], $e['device_pin'], $e['status']], $employees));
        }
        view('employees/index', [
            'title' => __('Employees'),
            'employees' => $employees,
            'departments' => DB::all('SELECT * FROM departments ORDER BY name'),
            'filters' => ['q' => $q, 'department_id' => $dept, 'status' => $status],
        ]);
    }

    public function create(): void
    {
        Auth::requireRole('admin', 'hr');
        $this->form(['status' => 'active', 'hire_date' => today(), 'base_salary' => 0, 'allowances' => 0]);
    }

    public function store(): void
    {
        Auth::requireRole('admin', 'hr');
        [$data, $errors] = $this->validate(null);
        $login = $this->loginInput($errors, null);
        if ($errors) {
            $this->form($_POST, $errors);
        }
        $id = DB::tx(function () use ($data, $login): int {
            $id = DB::insert('employees', $data);
            if (empty($data['device_pin']) && !DB::val('SELECT 1 FROM employees WHERE device_pin = ?', [(string) $id])) {
                DB::update('employees', ['device_pin' => (string) $id], 'id = ?', [$id]);
            }
            if ($login) {
                DB::insert('users', $login + ['employee_id' => $id]);
            }
            return $id;
        });
        $emp = $this->find($id);
        $this->linkLogs($emp);
        DeviceService::syncEmployee($emp);
        flash('success', __('Employee :name added.', [':name' => full_name($emp)]));
        redirect('/employees/' . $id);
    }

    public function show(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $emp = $this->find((int) $id);
        $month = date('Y-m');
        [$from, $to] = month_bounds($month);
        $att = AttendanceEngine::compute($from, $to, ['employee_id' => $emp['id']]);
        view('employees/show', [
            'title'     => full_name($emp),
            'emp'       => $emp,
            'user'      => DB::one('SELECT * FROM users WHERE employee_id = ?', [$emp['id']]),
            'passkeys'  => DB::all('SELECT * FROM webauthn_credentials WHERE employee_id = ? ORDER BY created_at', [$emp['id']]),
            'templates' => DB::all('SELECT t.*, d.name AS device_name FROM fingerprint_templates t LEFT JOIN devices d ON d.id = t.source_device_id WHERE t.employee_id = ? ORDER BY finger_index', [$emp['id']]),
            'devices'   => DB::all('SELECT * FROM devices WHERE approved = 1 ORDER BY name'),
            'summary'   => isset($att[$emp['id']]) ? AttendanceEngine::summarize($att[$emp['id']]['days']) : null,
            'shift'     => $att[$emp['id']]['employee']['shift'] ?? null,
            'balances'  => LeaveService::balances((int) $emp['id'], (int) date('Y')),
            'leaves'    => DB::all('SELECT lr.*, lt.name AS type_name, lt.color FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id WHERE lr.employee_id = ? ORDER BY lr.start_date DESC LIMIT 10', [$emp['id']]),
        ]);
    }

    public function edit(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $this->form($this->find((int) $id));
    }

    public function update(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $old = $this->find((int) $id);
        [$data, $errors] = $this->validate((int) $id);
        if ($errors) {
            $this->form(['id' => $old['id']] + $_POST, $errors);
        }
        if (empty($data['device_pin'])) {
            $data['device_pin'] = $old['device_pin'];
        }
        DB::update('employees', $data, 'id = ?', [$old['id']]);
        $emp = $this->find((int) $id);
        $this->linkLogs($emp);
        DeviceService::syncEmployee($emp, $old['device_pin']);
        flash('success', __('Employee updated.'));
        redirect('/employees/' . $id);
    }

    public function destroy(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $emp = $this->find((int) $id);
        if (DB::val('SELECT COUNT(*) FROM payslips WHERE employee_id = ?', [$emp['id']])) {
            flash('error', __('This employee has payroll history. Set the status to Inactive instead of deleting.'));
            redirect('/employees/' . $id);
        }
        DB::run('DELETE FROM employees WHERE id = ?', [$emp['id']]);
        if ($emp['device_pin']) {
            DeviceService::syncEmployee(['device_pin' => $emp['device_pin'], 'status' => 'inactive']);
        }
        flash('success', __('Employee deleted.'));
        redirect('/employees');
    }

    public function account(string $id): void
    {
        $me = Auth::requireRole('admin', 'hr');
        $emp = $this->find((int) $id);
        $user = DB::one('SELECT * FROM users WHERE employee_id = ?', [$emp['id']]);
        $errors = [];
        $login = $this->loginInput($errors, $user, true);
        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect('/employees/' . $id);
        }
        if ($user) {
            if ($user['role'] === 'admin' && $me['role'] !== 'admin') {
                abort(403);
            }
            $login['active'] = input('active') ? 1 : 0;
            if ((int) $user['id'] === (int) $me['id']) {
                $login['active'] = 1;
                $login['role'] = $user['role'];
            }
            DB::update('users', $login, 'id = ?', [$user['id']]);
        } else {
            DB::insert('users', $login + ['employee_id' => $emp['id']]);
        }
        flash('success', __('Login account saved.'));
        redirect('/employees/' . $id);
    }

    public function enrollOnDevice(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $emp = $this->find((int) $id);
        $device = DB::one('SELECT * FROM devices WHERE id = ? AND approved = 1', [input_int('device_id')]);
        $finger = input_int('finger') ?? 6;
        if (!$device || !$emp['device_pin'] || $finger < 0 || $finger > 9) {
            flash('error', __('Choose an approved terminal and a finger.'));
            redirect('/employees/' . $id);
        }
        DeviceService::queue((int) $device['id'], DeviceService::userCommand($emp));
        DeviceService::queue((int) $device['id'], DeviceService::enrollCommand($emp['device_pin'], $finger));
        flash('success', __('Enrollment sent to :device. Ask :name to place their finger on the terminal 3 times.', [
            ':device' => $device['name'], ':name' => $emp['first_name'],
        ]));
        redirect('/employees/' . $id);
    }

    public function syncToDevices(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $emp = $this->find((int) $id);
        if (!$emp['device_pin'] || $emp['status'] !== 'active') {
            flash('error', __('Only active employees with a device PIN can be sent to terminals.'));
            redirect('/employees/' . $id);
        }
        $n = DeviceService::queueAll(DeviceService::userCommand($emp));
        foreach (DB::all('SELECT * FROM fingerprint_templates WHERE employee_id = ? AND valid = 1', [$emp['id']]) as $t) {
            DeviceService::queueAll(DeviceService::templateCommand($emp['device_pin'], $t));
        }
        flash('success', __('Queued for :n terminal(s).', [':n' => $n]));
        redirect('/employees/' . $id);
    }

    public function deleteTemplate(string $id, string $tid): void
    {
        Auth::requireRole('admin', 'hr');
        $emp = $this->find((int) $id);
        $t = DB::one('SELECT * FROM fingerprint_templates WHERE id = ? AND employee_id = ?', [(int) $tid, $emp['id']]);
        if ($t) {
            DB::run('DELETE FROM fingerprint_templates WHERE id = ?', [$t['id']]);
            if ($emp['device_pin']) {
                DeviceService::queueAll(sprintf("DATA DELETE FINGERTMP PIN=%s\tFID=%d", DeviceService::clean($emp['device_pin']), $t['finger_index']));
            }
            flash('success', __('Fingerprint removed from all terminals.'));
        }
        redirect('/employees/' . $id);
    }

    // ------------------------------------------------------------------ helpers

    private function find(int $id): array
    {
        $emp = DB::one(
            'SELECT e.*, d.name AS department, s.name AS shift_name FROM employees e
               LEFT JOIN departments d ON d.id = e.department_id LEFT JOIN shifts s ON s.id = e.shift_id
              WHERE e.id = ?',
            [$id]
        );
        if (!$emp) {
            abort(404, __('Employee not found.'));
        }
        return $emp;
    }

    private function form(array $employee, array $errors = []): never
    {
        view('employees/form', [
            'title' => isset($employee['id']) ? __('Edit employee') : __('New employee'),
            'emp' => $employee,
            'errors' => $errors,
            'departments' => DB::all('SELECT * FROM departments ORDER BY name'),
            'shifts' => DB::all('SELECT * FROM shifts ORDER BY name'),
        ]);
    }

    /** @return array{0:array<string,mixed>,1:array<string,string>} */
    private function validate(?int $id): array
    {
        $d = [];
        foreach (self::FIELDS as $f) {
            $v = input($f, '');
            $d[$f] = is_string($v) ? $v : '';
        }
        $e = [];
        if ($d['code'] === '') {
            $e['code'] = __('Employee code is required.');
        } elseif (DB::val('SELECT id FROM employees WHERE code = ? AND id <> ?', [$d['code'], $id ?? 0])) {
            $e['code'] = __('This employee code is already used.');
        }
        if ($d['first_name'] === '') {
            $e['first_name'] = __('First name is required.');
        }
        if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            $e['email'] = __('Enter a valid email address.');
        }
        if ($d['hire_date'] !== '' && !valid_date($d['hire_date'])) {
            $e['hire_date'] = __('Enter a valid date.');
        }
        foreach (['base_salary', 'allowances'] as $f) {
            if ($d[$f] === '') {
                $d[$f] = '0';
            }
            if (!is_numeric($d[$f]) || (float) $d[$f] < 0) {
                $e[$f] = __('Enter a positive number.');
            }
        }
        if ($d['device_pin'] !== '') {
            if (!preg_match('/^[A-Za-z0-9]{1,24}$/', $d['device_pin'])) {
                $e['device_pin'] = __('Device PIN may contain only letters and numbers (max 24).');
            } elseif (DB::val('SELECT id FROM employees WHERE device_pin = ? AND id <> ?', [$d['device_pin'], $id ?? 0])) {
                $e['device_pin'] = __('This device PIN is already used by another employee.');
            }
        }
        foreach (['department_id' => 'departments', 'shift_id' => 'shifts'] as $f => $table) {
            if ($d[$f] !== '' && !DB::val("SELECT id FROM `$table` WHERE id = ?", [(int) $d[$f]])) {
                $e[$f] = __('Invalid selection.');
            }
        }
        $d['status'] = $d['status'] === 'inactive' ? 'inactive' : 'active';
        foreach (['email', 'phone', 'national_id', 'job_title', 'hire_date', 'device_pin', 'card_number', 'department_id', 'shift_id'] as $f) {
            if ($d[$f] === '') {
                $d[$f] = null;
            }
        }
        return [$d, $e];
    }

    /** Reads optional login fields. Returns user row data, or null when no login requested. */
    private function loginInput(array &$errors, ?array $existing, bool $required = false): ?array
    {
        $username = (string) input('username', '');
        $password = (string) ($_POST['password'] ?? '');
        if ($username === '' && !$required) {
            return null;
        }
        if (!preg_match('/^[A-Za-z0-9_.\-@]{3,60}$/', $username)) {
            $errors['username'] = __('Username must be 3–60 characters (letters, numbers, . _ - @).');
        } elseif (DB::val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $existing['id'] ?? 0])) {
            $errors['username'] = __('This username is taken.');
        }
        if (($existing === null || $password !== '') && strlen($password) < 8) {
            $errors['password'] = __('Password must be at least 8 characters.');
        }
        $role = (string) input('role', 'employee');
        $allowed = Auth::is('admin') ? ['employee', 'hr', 'admin'] : ['employee', 'hr'];
        if (!in_array($role, $allowed, true)) {
            $role = 'employee';
        }
        $data = ['username' => $username, 'role' => $role];
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        return $data;
    }

    /** Attaches terminal punches that arrived before the PIN was assigned to this employee. */
    private function linkLogs(array $emp): void
    {
        if ($emp['device_pin']) {
            DB::run('UPDATE attendance_logs SET employee_id = ? WHERE employee_id IS NULL AND device_pin = ?', [$emp['id'], $emp['device_pin']]);
        }
    }
}
