<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\Collection;
use App\Services\DeviceService;
use App\Services\DocumentService;
use App\Services\LeaveService;
use App\Services\MonthAdjustment;
use App\Services\LoginRole;
use App\Services\PinLink;
use App\Services\ReportData;
use App\Services\Reports;
use App\Services\RequestService;
use App\Services\Team;
use App\Services\Username;
use App\Services\Workflow;

final class EmployeeController
{
    private const FIELDS = ['code', 'first_name', 'last_name', 'email', 'phone', 'national_id', 'birth_date', 'reference_number', 'address', 'job_title',
        'department_id', 'company_id', 'team_id', 'branch_id', 'shift_id', 'team_leader_id', 'hire_date', 'base_salary', 'allowances', 'device_pin', 'card_number', 'status'];

    /** Why someone left the company. */
    public const LEFT_REASONS = ['resigned' => 'Resigned', 'terminated' => 'Terminated', 'contract_ended' => 'End of contract', 'other' => 'Other'];

    public const TABS = ['overview', 'attendance', 'leaves', 'permissions', 'missions', 'payroll', 'documents', 'access'];

    public function index(): void
    {
        $this->listPage(null);
    }

    /** Core staff: employees with no team (Legal, Accounts, HR, Head Collection, IT…), by department. */
    public function core(): void
    {
        $this->listPage('core');
    }

    /** Collectors: employees in a team (and team leaders), by bank or company and team. */
    public function collectors(): void
    {
        $this->listPage('collectors');
    }

    /** The employees list: everyone, or only core staff, or only collectors (grouped, with a count per group). */
    private function listPage(?string $group): void
    {
        Auth::requirePermission('employees');
        $path = '/employees' . ($group ? '/' . $group : '');
        $q = (string) input('q', '');
        $dept = input_int('department_id');
        $org = org_filter(true); // company / team / branch ids, or "none" for employees without one
        if ($group === 'core') { // no team; usually our own staff
            $org = ['company_id' => null, 'team_id' => null, 'branch_id' => $org['branch_id']];
        }
        $status = (string) input('status', 'active');

        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = "(e.first_name LIKE ? OR e.last_name LIKE ? OR e.code LIKE ? OR e.email LIKE ? OR e.phone LIKE ? OR CONCAT(e.first_name, ' ', e.last_name) LIKE ?)";
            array_push($params, ...array_fill(0, 6, '%' . $q . '%'));
        }
        if ($dept && $group !== 'core') { // the core staff page counts every department, then shows the chosen one
            $where[] = 'e.department_id = ?';
            $params[] = $dept;
        }
        [$orgWhere, $orgParams] = org_where($group === 'collectors' ? ['team_id' => null] + $org : $org); // collectors: the team is chosen below, with the counts
        array_push($where, ...$orgWhere);
        array_push($params, ...$orgParams);
        if ($group) {
            $where[] = ($group === 'core' ? '' : 'NOT ') . Team::CORE;
        }
        if ($status === 'left') { // the filter's old name
            $status = 'inactive';
        }
        if (in_array($status, ['active', 'inactive'], true)) {
            $where[] = 'e.status = ?';
            $params[] = $status;
        }
        // collectors: the team they are in (or lead), the team it sits in, its bank, team leader and head of collection
        $teamCols = $group === 'collectors' ? ",
                    gt.id AS group_team_id, gt.name AS group_team, gp.name AS group_parent, COALESCE(gp.id, gt.id) AS top_team_id,
                    COALESCE(gp.name, gt.name) AS top_team, gc.name AS group_company, gl.id AS group_leader_id,
                    CONCAT(gl.first_name, ' ', gl.last_name) AS group_leader, CONCAT(gh.first_name, ' ', gh.last_name) AS group_head" : '';
        $teamJoins = $group === 'collectors' ? '
               LEFT JOIN teams gt ON gt.id = COALESCE(e.team_id, (SELECT lt.id FROM teams lt WHERE lt.team_leader_id = e.id ORDER BY lt.id LIMIT 1))
               LEFT JOIN teams gp ON gp.id = gt.parent_id
               LEFT JOIN companies gc ON gc.id = gt.company_id
               LEFT JOIN employees gl ON gl.id = COALESCE(gt.team_leader_id, gp.team_leader_id)
               LEFT JOIN employees gh ON gh.id = COALESCE(gt.head_id, gp.head_id)' : '';
        $order = match ($group) {
            'core' => 'd.name IS NULL, d.name, ',
            'collectors' => 'gc.name IS NULL, gc.name, top_team, gp.id IS NOT NULL, gt.name, gl.id = e.id DESC, ',
            default => '',
        };
        $employees = DB::all(
            'SELECT e.*, d.name AS department, c.name AS company, tm.name AS team, b.name AS branch, s.name AS shift_name, u.username, u.role' . $teamCols . '
               FROM employees e
               LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN companies c ON c.id = e.company_id
               LEFT JOIN teams tm ON tm.id = e.team_id
               LEFT JOIN branches b ON b.id = e.branch_id
               LEFT JOIN shifts s ON s.id = e.shift_id
               LEFT JOIN users u ON u.employee_id = e.id' . $teamJoins . '
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY ' . $order . ($status === 'inactive' ? 'e.left_on IS NULL, e.left_on DESC, ' : '') . 'e.first_name, e.last_name',
            $params
        );

        // one count per department (core staff) or per team (collectors), then only the chosen one is listed
        $groups = [];
        $chosen = null;
        if ($group) {
            $key = $group === 'core' ? 'department_id' : 'top_team_id';
            foreach ($employees as $e) {
                $k = (string) ($e[$key] ?? '');
                $groups[$k] ??= ['id' => $k, 'count' => 0, 'label' => $group === 'core'
                    ? ($e['department'] ?? __('No department'))
                    : ($e['top_team'] !== null ? ($e['group_company'] ? $e['group_company'] . ' · ' : '') . $e['top_team'] : __('No team'))];
                $groups[$k]['count']++;
            }
            $chosen = $group === 'core'
                ? ($dept ? (string) $dept : (input('department_id') === 'none' ? '' : null)) // '' = no department
                : (is_int($org['team_id']) ? (string) $org['team_id'] : null);
            if ($chosen !== null) {
                $employees = array_values(array_filter($employees, static fn ($e) => $group === 'core'
                    ? (string) $e['department_id'] === $chosen
                    : in_array($chosen, [(string) $e['group_team_id'], (string) $e['top_team_id']], true)));
            }
        }
        if (input('export')) {
            $title = match ($group) { 'core' => __('Core staff'), 'collectors' => __('Collectors'), default => __('Employees') };
            $name = static fn (string $table, mixed $id): string => is_int($id) ? (string) DB::val("SELECT name FROM $table WHERE id = ?", [$id]) : '';
            report_download($group ?? 'employees', $title, ['headers' => ['Code', 'First name', 'Last name', 'Email', 'Phone', 'National ID', 'Birth date', 'Reference number', 'Address', 'Job title', 'Department', 'Client', 'Team', 'Branch', 'Shift', 'Hire date', 'Base salary', 'Allowances', 'Device PIN', 'Status', 'Last working day', 'Reason for leaving', 'Note'],
                'rows' => array_map(static fn ($e) => [$e['code'], $e['first_name'], $e['last_name'], $e['email'], $e['phone'], $e['national_id'], birth_date($e), $e['reference_number'], $e['address'], $e['job_title'],
                    $e['department'], $e['company'], $e['team'] ?? ($e['group_team'] ?? null), $e['branch'], $e['shift_name'], $e['hire_date'], $e['base_salary'], $e['allowances'], $e['device_pin'],
                    __($e['status'] === 'active' ? 'Active' : 'Left'), $e['left_on'], $e['left_reason'] ? __(self::LEFT_REASONS[$e['left_reason']] ?? $e['left_reason']) : '', $e['left_note']], $employees),
                'excel_only' => ['Email', 'National ID', 'Birth date', 'Reference number', 'Address', 'Client', 'Shift', 'Base salary', 'Allowances', 'Device PIN', 'Note', ...($status === 'active' ? ['Status'] : [])]],
                ['Status' => $status === 'inactive' ? __('Left') : '', 'Department' => $name('departments', $dept), 'Client' => $name('companies', $org['company_id']), 'Team' => $name('teams', $org['team_id']),
                    'Branch' => $name('branches', $org['branch_id']), 'Search' => $q]);
        }
        $total = count($employees);
        [$employees, $pager] = paginate($employees);
        view('employees/index', [
            'title' => match ($group) { 'core' => __('Core staff'), 'collectors' => __('Collectors'), default => __('Employees') },
            'group' => $group,
            'path' => $path,
            'groups' => array_values($groups),
            'teamless' => $group === 'collectors' ? Collection::withoutTeam() : [],
            'chosen' => $chosen,
            'total' => $total,
            'employees' => $employees,
            'pager' => $pager,
            'departments' => DB::all('SELECT * FROM departments ORDER BY name'),
            'companies' => $group === 'core' ? [] : company_list(),
            'branches' => branch_list(),
            'teams' => $group === 'core' ? [] : team_list(),
            'filters' => ['q' => $q, 'department_id' => $chosen === '' ? 'none' : $dept, 'status' => $status] + $org,
        ]);
    }

    public function create(): void
    {
        Auth::requirePermission('employees');
        $this->form(['status' => 'active', 'hire_date' => today(), 'base_salary' => 0, 'allowances' => 0]);
    }

    public function store(): void
    {
        Auth::requirePermission('employees');
        [$data, $errors] = $this->validate(null);
        $login = $this->loginInput($errors, null, false, $fromDept, ['device_pin' => $data['device_pin'] ?? null, 'code' => $data['code'] ?? null]);
        if ($errors) {
            $this->form($_POST, $errors);
        }
        $id = DB::tx(function () use ($data, $login): int {
            $id = DB::insert('employees', $data);
            if (empty($data['device_pin'])) {   // their code, when it is a number
                DB::update('employees', ['device_pin' => DeviceService::pinFor($id, $data['code'])], 'id = ?', [$id]);
            } else {
                PinLink::chose($data['device_pin'], $id);
            }
            if ($login) {
                if ($login['username'] === '') {   // their employee code
                    $login['username'] = Username::forEmployee(DB::one('SELECT id, code, device_pin FROM employees WHERE id = ?', [$id]));
                }
                DB::insert('users', $login + ['employee_id' => $id]);
                LoginRole::ceoReplaced(LoginRole::ceoSaved($id, $login['role'], null));
            }
            return $id;
        });
        PinLink::autoQuietly();
        $emp = $this->find($id);
        $this->linkLogs($emp);
        DeviceService::syncEmployee($emp);
        flash('success', __('Employee :name added.', [':name' => full_name($emp)]));
        if (empty($data['device_pin']) && ctype_digit((string) $emp['code']) && $emp['device_pin'] !== $emp['code']) {
            flash('warn', __('Number :code is not linked to them on the terminals: someone else has it there. Their number is :pin for now. Check it on "Link terminal numbers".',
                [':code' => $emp['code'], ':pin' => $emp['device_pin']]));
        }
        if ($login && $fromDept) {
            $this->loginFollows($id, null); // a login takes the role and pages of their department
        }
        $this->warnWithoutTeam($emp);
        redirect('/employees/' . $id);
    }

    public function show(string $id): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        $eid = (int) $emp['id'];
        $tab = in_array(input('tab'), self::TABS, true) ? (string) input('tab') : 'overview';
        $month = valid_month(input('month')) ? (string) input('month') : date('Y-m');
        [$from, $to] = month_bounds($month);
        if ($tab === 'attendance') {
            Reports::sendIfAsked('attendance-days', ['month' => $month, 'from' => $from, 'to' => $to, 'employee_id' => $eid]);
        }
        $att = AttendanceEngine::compute($from, $to, ['employee_id' => $eid])[$eid] ?? null;
        $data = [
            'title'    => full_name($emp),
            'emp'      => $emp,
            'tab'      => $tab,
            'seesPay'  => self::seesPay(),
            'month'    => $month,
            'days'     => $att['days'] ?? [],
            'summary'  => $att ? AttendanceEngine::totals($att) : null,
            'shift'    => $att['employee']['shift'] ?? null,
            'balances' => LeaveService::balances($eid, today()),
            'absent'   => LeaveService::absences([$eid], (int) date('Y'))[$eid],
            'counts'   => [
                'leaves' => (int) DB::val("SELECT COUNT(*) FROM leave_requests WHERE employee_id = ? AND status = 'pending'", [$eid]),
                'permissions' => (int) DB::val("SELECT COUNT(*) FROM permission_requests WHERE employee_id = ? AND status = 'pending'", [$eid]),
                'missions' => (int) DB::val("SELECT COUNT(*) FROM missions WHERE employee_id = ? AND status = 'pending'", [$eid]),
                'documents' => (int) DB::val('SELECT COUNT(*) FROM employee_documents WHERE employee_id = ?', [$eid]),
            ],
        ];
        switch ($tab) {
            case 'attendance':
                $data['punches'] = AttendanceController::punchesByDay($eid, $from, $to);
                $data['adjust'] = MonthAdjustment::page($eid, $month);
                break;
            case 'leaves':
                $data['leaves'] = $this->leaves($eid);
                $data['steps'] = Workflow::steps('leave', array_map('intval', array_column($data['leaves'], 'id')));
                $data['types'] = DB::all('SELECT * FROM leave_types ORDER BY name');
                break;
            case 'permissions':
                $data['permissions'] = DB::all('SELECT * FROM permission_requests WHERE employee_id = ? ORDER BY permission_date DESC, from_time DESC', [$eid]);
                $data['steps'] = Workflow::steps('permission', array_map('intval', array_column($data['permissions'], 'id')));
                $data['usage'] = RequestService::monthUsage($eid, date('Y-m'));
                break;
            case 'missions':
                $data['missions'] = DB::all('SELECT * FROM missions WHERE employee_id = ? ORDER BY start_date DESC', [$eid]);
                $data['steps'] = Workflow::steps('mission', array_map('intval', array_column($data['missions'], 'id')));
                break;
            case 'payroll':
                $data['slips'] = $this->payslips($eid);
                break;
            case 'documents':
                $data['documents'] = DB::all('SELECT d.*, u.username FROM employee_documents d LEFT JOIN users u ON u.id = d.uploaded_by WHERE d.employee_id = ? ORDER BY d.created_at DESC', [$eid]);
                break;
            case 'access':
                $data['user'] = DB::one('SELECT * FROM users WHERE employee_id = ?', [$eid]);
                $data['deptLogin'] = LoginRole::ofDepartment($emp['department_id']);
                $data['passkeys'] = DB::all('SELECT * FROM webauthn_credentials WHERE employee_id = ? ORDER BY created_at', [$eid]);
                $data['templates'] = DB::all('SELECT t.*, d.name AS device_name FROM fingerprint_templates t LEFT JOIN devices d ON d.id = t.source_device_id WHERE t.employee_id = ? ORDER BY finger_index', [$eid]);
                $data['devices'] = DB::all('SELECT * FROM devices WHERE approved = 1 ORDER BY name');
                break;
        }
        // The name this employee's number has on each terminal (to spot a number that is someone else's there)
        $data['onTerminals'] = $data['emp']['device_pin']
            ? DB::all('SELECT u.name, d.name AS device FROM device_users u JOIN devices d ON d.id = u.device_id WHERE u.pin = ? ORDER BY d.name', [$data['emp']['device_pin']])
            : [];
        view('employees/show', $data);
    }

    /** The whole employee file as one Excel workbook or PDF (profile, attendance, leaves, permissions, missions, payroll, documents). */
    public function export(string $id): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        $eid = (int) $emp['id'];
        $year = (int) (input_int('year') ?? date('Y'));
        $yearBalances = LeaveService::balances($eid, LeaveService::yearDate($year));
        $from = max("$year-01-01", (string) ($emp['hire_date'] ?: "$year-01-01"));
        $to = min("$year-12-31", today());
        $days = $from <= $to ? (AttendanceEngine::compute($from, $to, ['employee_id' => $eid])[$eid]['days'] ?? []) : [];
        $statusText = static fn (string $s) => __(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'weekend' => 'Weekend', 'company_off' => 'Company day off',
            'holiday' => 'Holiday', 'mission' => 'Mission', 'pending' => 'Not yet'][$s] ?? $s);
        $stepText = static function (array $request, array $steps): string {
            foreach ($steps as $st) {
                if ($st['status'] === 'pending') {
                    return __('Waiting for') . ': ' . Workflow::stepLabel($st);
                }
            }
            return '';
        };

        $leaves = $this->leaves($eid);
        $leaveSteps = Workflow::steps('leave', array_map('intval', array_column($leaves, 'id')));
        $perms = DB::all('SELECT * FROM permission_requests WHERE employee_id = ? ORDER BY permission_date DESC', [$eid]);
        $permSteps = Workflow::steps('permission', array_map('intval', array_column($perms, 'id')));
        $missions = DB::all('SELECT * FROM missions WHERE employee_id = ? ORDER BY start_date DESC', [$eid]);
        $missionSteps = Workflow::steps('mission', array_map('intval', array_column($missions, 'id')));

        report_download('employee-' . preg_replace('/[^A-Za-z0-9_-]/', '', $emp['code']) . "-$year", __('Full employee record'), [
            ['name' => 'Profile', 'headers' => ['Field', 'Value'], 'rows' => [
                [__('Employee code'), $emp['code']], [__('Name'), full_name($emp)], [__('Job title'), $emp['job_title']],
                [__('Department'), $emp['department']], [__('Client'), $emp['company']], [__('Branch'), $emp['branch']], [__('Team leader'), $emp['team_leader_name']], [__('Shift'), $emp['shift_name']],
                [__('Hire date'), $emp['hire_date']], [__('Base salary'), $emp['base_salary']], [__('Allowances'), $emp['allowances']],
                [__('Phone'), $emp['phone']], [__('Email'), $emp['email']], [__('National ID'), $emp['national_id']], [__('Birth date'), birth_date($emp)],
                [__('Reference number'), $emp['reference_number']], [__('Address'), $emp['address']],
                [__('Device PIN'), $emp['device_pin']], [__('Status'), __(ucfirst($emp['status']))],
            ]],
            ['name' => 'Attendance', 'headers' => ['Date', 'Day', 'Status', 'Check in', 'Check out', 'Worked (min)', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Note'],
                'rows' => array_map(static fn ($d) => [$d['date'], day_name($d['dow'], false), $statusText($d['status']), excel_time($d['in']),
                    excel_time($d['out']), $d['worked'], $d['late'], $d['early'], $d['overtime'], overtime_hours($d),
                    $d['holiday'] ?? ($d['leave']['name'] ?? ($d['mission'] ?? special_note($d)))], array_values(array_filter($days, static fn ($d) => !in_array($d['status'], ['upcoming', 'not_hired'], true))))],
            ReportData::balance($yearBalances),
            ['name' => 'Leaves', 'headers' => ['Type', 'From', 'To', 'Days', 'Reason', 'Status', 'Approval'],
                'rows' => array_map(static fn ($l) => [$l['type_name'], $l['start_date'], $l['end_date'], (float) $l['days'], $l['reason'], __(ucfirst($l['status'])), $stepText($l, $leaveSteps[(int) $l['id']] ?? [])], $leaves)],
            ['name' => 'Permissions', 'headers' => ['Date', 'From', 'To', 'Minutes', 'Type', 'Reason', 'Status', 'Approval'],
                'rows' => array_map(static fn ($p) => [$p['permission_date'], excel_time($p['from_time']), excel_time($p['to_time']), (int) $p['minutes'],
                    __(RequestService::PERMISSION_KINDS[$p['kind']]), $p['reason'], __(ucfirst($p['status'])), $stepText($p, $permSteps[(int) $p['id']] ?? [])], $perms)],
            ['name' => 'Missions', 'headers' => ['From date', 'To date', 'From', 'To', 'Destination', 'Purpose', 'Status', 'Approval'],
                'rows' => array_map(static fn ($m) => [$m['start_date'], $m['end_date'], excel_time($m['from_time']), excel_time($m['to_time']),
                    $m['destination'], $m['purpose'], __(ucfirst($m['status'])), $stepText($m, $missionSteps[(int) $m['id']] ?? [])], $missions)],
            self::seesPay()
                ? ['name' => 'Payroll', 'headers' => ['Month', 'Status', 'Base', 'Allowances', 'Overtime', 'Bonus', 'Day rate', 'Absence (days deducted)', 'Absence deduction', 'Lateness and violations', 'Unpaid leave', 'Other deductions', 'Net pay'],
                    'rows' => array_map(static fn ($p) => [$p['period'], __(ucfirst($p['run_status'])), $p['earned_base'], $p['allowances'], $p['overtime_pay'], $p['bonus'], round((float) $p['daily_rate'], 2),
                        deduction_days($p, 'absence_deduction') ?? 0, $p['absence_deduction'], $p['late_deduction'], $p['unpaid_leave_deduction'], $p['other_deductions'], $p['net_pay']], $this->payslips($eid))]
                : ['name' => 'Payroll', 'headers' => ['Month', 'Status', 'Absence (days)', 'Lateness and violations (days)', 'Unpaid leave (days)', 'Other deductions (days)'],
                    'rows' => array_map(static fn ($p) => [$p['period'], __(ucfirst($p['run_status'])), ...array_map(
                        static fn ($f) => ($d = deduction_days($p, $f)) ? -$d : 0,
                        ['absence_deduction', 'late_deduction', 'unpaid_leave_deduction', 'other_deductions']
                    )], $this->payslips($eid))],
            ['name' => 'Documents', 'headers' => ['Title', 'Category', 'File', 'Uploaded', 'Expires'],
                'rows' => array_map(static fn ($d) => [$d['title'], $d['category'] ? __($d['category']) : '', $d['original_name'], substr($d['created_at'], 0, 10), $d['expires_on']],
                    DB::all('SELECT * FROM employee_documents WHERE employee_id = ? ORDER BY created_at DESC', [$eid]))],
        ], ['Employee' => full_name($emp) . ' · ' . $emp['code'], 'Year' => (string) $year]);
    }

    /** Net pay and payslips are for HR and Finance: users with the Payroll or Approve payroll page (and the admin). */
    private static function seesPay(): bool
    {
        return Auth::can(Auth::SEE_PAYROLL);
    }

    private function leaves(int $eid): array
    {
        return DB::all(
            'SELECT lr.*, lt.name AS type_name, lt.color, lt.paid FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id
              WHERE lr.employee_id = ? ORDER BY lr.start_date DESC',
            [$eid]
        );
    }

    private function payslips(int $eid): array
    {
        return DB::all(
            'SELECT p.*, r.period, r.status AS run_status FROM payslips p JOIN payroll_runs r ON r.id = p.run_id
              WHERE p.employee_id = ? ORDER BY r.period DESC',
            [$eid]
        );
    }

    public function edit(string $id): void
    {
        Auth::requirePermission('employees');
        $this->form($this->find((int) $id));
    }

    public function update(string $id): void
    {
        Auth::requirePermission('employees');
        $old = $this->find((int) $id);
        [$data, $errors] = $this->validate((int) $id);
        if ($errors) {
            $this->form(['id' => $old['id']] + $_POST, $errors);
        }
        if (empty($data['device_pin'])) {
            $data['device_pin'] = $old['device_pin'];
        }
        DB::update('employees', $data, 'id = ?', [$old['id']]);
        if ($data['device_pin'] && (string) $data['device_pin'] !== (string) $old['device_pin']) {
            PinLink::chose((string) $data['device_pin'], (int) $old['id']);   // typed by HR
        }
        $renamed = Username::follow((int) $old['id'], (string) $old['code'], (string) $data['code']);
        PinLink::autoQuietly();
        $emp = $this->find((int) $id);
        $this->linkLogs($emp);
        DeviceService::syncEmployee($emp, $old['device_pin']);
        flash('success', __('Employee updated.') . ($renamed !== null
            ? ' ' . __('Their username is now :username, the new code. The password stays the same.', [':username' => $renamed]) : ''));
        if ((int) $old['department_id'] !== (int) $emp['department_id']) {
            $this->loginFollows((int) $emp['id'], $old['department_id']); // their login moves with them
        }
        $this->statusChanged($old, $emp);
        $this->warnWithoutTeam($emp);
        redirect('/employees/' . $id);
    }

    /** A collector saved without a team: say so now, because their requests would go straight to HR. */
    private function warnWithoutTeam(array $emp): void
    {
        if (Collection::needsTeam((int) $emp['id'])) {
            flash('warn', __(':name is in the Collection department without a team, so their requests go straight to HR. Choose their team on the Edit page.', [':name' => full_name($emp)]));
        }
    }

    /** From the employee's page: they left the company (last working day, reason, note). */
    public function markLeft(string $id): void
    {
        Auth::requirePermission('employees');
        $old = $this->find((int) $id);
        $errors = [];
        $left = self::leftInput($old['hire_date'], $old['status'] === 'inactive', $errors);
        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect('/employees/' . $id);
        }
        DB::update('employees', ['status' => 'inactive'] + $left, 'id = ?', [$old['id']]);
        $emp = $this->find((int) $id);
        DeviceService::syncEmployee($emp);
        flash('success', __(':name left the company on :date.', [':name' => full_name($emp), ':date' => fmt_date($emp['left_on'])]));
        $this->statusChanged($old, $emp);
        redirect('/employees/' . $id);
    }

    /** From the employee's page: someone who left is back at work. */
    public function rejoin(string $id): void
    {
        Auth::requirePermission('employees');
        $old = $this->find((int) $id);
        DB::update('employees', ['status' => 'active', 'left_on' => null, 'left_reason' => null, 'left_note' => null], 'id = ?', [$old['id']]);
        PinLink::autoQuietly();
        $emp = $this->find((int) $id);
        DeviceService::syncEmployee($emp);
        flash('success', __(':name is back at work.', [':name' => full_name($emp)]));
        $this->statusChanged($old, $emp);
        redirect('/employees/' . $id);
    }

    /**
     * Last working day, reason and note from the form. Empty date: today for someone leaving now
     * (an employee marked inactive before these fields existed keeps no date, so old months stay as they were).
     * @return array{left_on:?string,left_reason:?string,left_note:?string}
     */
    private static function leftInput(?string $hireDate, bool $alreadyLeft, array &$errors): array
    {
        $on = trim((string) input('left_on', ''));
        if ($on === '') {
            $on = $alreadyLeft ? null : today();
        } elseif (!valid_date($on)) {
            $errors['left_on'] = __('Enter a valid date.');
        } elseif ($hireDate && $on < $hireDate) {
            $errors['left_on'] = __('The last working day can\'t be before the hire date.');
        }
        $reason = (string) input('left_reason', '');
        $note = mb_substr(trim((string) input('left_note', '')), 0, 255);
        return [
            'left_on' => $on,
            'left_reason' => isset(self::LEFT_REASONS[$reason]) ? $reason : null,
            'left_note' => $note !== '' ? $note : null,
        ];
    }

    /**
     * After someone leaves: their login stops working (not the admin's), their requests for days after
     * they left are cancelled, and HR is told what they were in charge of (approvals skip them from now on).
     * Back at work: the login works again.
     */
    private function statusChanged(array $old, array $emp): void
    {
        if ($old['status'] === $emp['status']) {
            return;
        }
        $eid = (int) $emp['id'];
        if ($emp['status'] === 'active') {
            if (DB::update('users', ['active' => 1], 'employee_id = ? AND active = 0', [$eid])) {
                flash('info', __('Their login works again.'));
            }
            return;
        }
        $notes = [];
        if (DB::update('users', ['active' => 0], "employee_id = ? AND active = 1 AND role <> 'admin'", [$eid])) {
            $notes[] = __('Their login is turned off.');
        }
        $after = $emp['left_on'] ?? today();
        $cancelled = 0;
        foreach (['leave' => ['leave_requests', 'end_date'], 'permission' => ['permission_requests', 'permission_date'], 'mission' => ['missions', 'end_date']] as $type => [$table, $date]) {
            foreach (DB::all("SELECT id FROM `$table` WHERE employee_id = ? AND status = 'pending' AND `$date` > ?", [$eid, $after]) as $r) {
                $cancelled += (int) Workflow::cancel($type, (int) $r['id'], $eid);
            }
        }
        if ($cancelled) {
            $notes[] = __(':n waiting request(s) for days after they left were cancelled.', [':n' => $cancelled]);
        }
        if ($notes) {
            flash('info', implode(' ', $notes));
        }
        if ($roles = self::rolesHeld($eid)) {
            flash('warn', __(':name was :roles. The approval chain skips them from now on; choose someone else.', [':name' => full_name($emp), ':roles' => implode(\App\Core\Lang::current() === 'ar' ? '، ' : ', ', $roles)]));
        }
        $waiting = (int) DB::val("SELECT COUNT(*) FROM approval_steps WHERE approver_id = ? AND status = 'pending'", [$eid]);
        if ($waiting) {
            flash('warn', __(':n request(s) are waiting for their approval. HR can decide them on the Approvals page.', [':n' => $waiting]));
        }
    }

    /** @return list<string> what someone is in charge of: team leader, head of collection, manager, CEO... */
    private static function rolesHeld(int $eid): array
    {
        $out = [];
        foreach (DB::all('SELECT name FROM teams WHERE team_leader_id = ? ORDER BY name', [$eid]) as $t) {
            $out[] = __('team leader of :name', [':name' => $t['name']]);
        }
        foreach (DB::all('SELECT name FROM teams WHERE head_id = ? ORDER BY name', [$eid]) as $t) {
            $out[] = __('head of collection of :name', [':name' => $t['name']]);
        }
        foreach (DB::all('SELECT name, team_leader_id, manager_id FROM departments WHERE team_leader_id = ? OR manager_id = ? ORDER BY name', [$eid, $eid]) as $d) {
            if ((int) $d['team_leader_id'] === $eid) {
                $out[] = __('team leader of the :name department', [':name' => $d['name']]);
            }
            if ((int) $d['manager_id'] === $eid) {
                $out[] = __('administrative manager of the :name department', [':name' => $d['name']]);
            }
        }
        $n = (int) DB::val("SELECT COUNT(*) FROM employees WHERE team_leader_id = ? AND status = 'active'", [$eid]);
        if ($n) {
            $out[] = __('the own team leader of :n employee(s)', [':n' => $n]);
        }
        if ((int) Settings::get('admin_manager_id') === $eid) {
            $out[] = __('the administrative manager in Settings');
        }
        if ((int) Settings::get('ceo_id') === $eid) {
            $out[] = __('the CEO');
        }
        return $out;
    }

    public function destroy(string $id): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        $login = DB::one('SELECT role, permissions FROM users WHERE employee_id = ?', [$emp['id']]); // deleting the employee deletes the login
        if ($login && Auth::isStaff($login) && !Auth::isAdmin()) {
            flash('error', __('Only the admin can delete an employee whose login opens office pages.'));
            redirect('/employees/' . $id);
        }
        if (DB::val('SELECT COUNT(*) FROM payslips WHERE employee_id = ?', [$emp['id']])) {
            flash('error', __('This employee has payroll history. Mark them as left the company instead of deleting.'));
            redirect('/employees/' . $id);
        }
        DB::run('DELETE FROM employees WHERE id = ?', [$emp['id']]);
        DocumentService::deleteAllFor((int) $emp['id']);
        \App\Services\LeaveService::deleteAttachmentsFor((int) $emp['id']);
        if ($emp['device_pin']) {
            DeviceService::syncEmployee(['status' => 'inactive'] + $emp);
        }
        flash('success', __('Employee deleted.'));
        redirect('/employees');
    }

    public function account(string $id): void
    {
        $me = Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        $user = DB::one('SELECT * FROM users WHERE employee_id = ?', [$emp['id']]);
        $errors = [];
        $login = $this->loginInput($errors, $user, true, $fromDept, $emp);
        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect('/employees/' . $id, ['tab' => 'access']);
        }
        if ($login['username'] === '') {
            $login['username'] = Username::forEmployee($emp);   // their employee code
        }
        if ($user) {
            $login['active'] = input('active') ? 1 : 0;
            if ((int) $user['id'] === (int) $me['id']) {
                $login['active'] = 1;
                $login['role'] = $user['role'];
                unset($login['permissions']);
            }
            DB::update('users', $login, 'id = ?', [$user['id']]);
        } else {
            DB::insert('users', $login + ['employee_id' => $emp['id']]);
        }
        flash('success', __('Login account saved.'));
        LoginRole::ceoReplaced(LoginRole::ceoSaved((int) $emp['id'], $login['role'], $user['role'] ?? null));
        if ($fromDept) {
            $this->loginFollows((int) $emp['id'], null);
        }
        redirect('/employees/' . $id, ['tab' => 'access']);
    }

    /** Access tab: give the login the role and pages of the employee's department. */
    public function loginFromDepartment(string $id): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        if (!LoginRole::ofDepartment($emp['department_id'])) {
            flash('error', __('Their department gives no role or pages; the admin sets them on the Departments page.'));
        } elseif (!$this->loginFollows((int) $emp['id'], null)) {
            flash('info', __('This login already has the pages of their department.'));
        }
        redirect('/employees/' . $id, ['tab' => 'access']);
    }

    /**
     * Gives the employee's login the role and pages of their department and says so. @return bool whether it changed
     * @see LoginRole::follow()
     */
    private function loginFollows(int $employeeId, int|string|null $oldDepartment): bool
    {
        $result = LoginRole::follow($employeeId, $oldDepartment, Auth::user());
        if ($result === 'changed') {
            $user = DB::one('SELECT role, permissions FROM users WHERE employee_id = ?', [$employeeId]);
            flash('info', __('Their login now opens: :pages', [':pages' => LoginRole::label($user)]));
        } elseif ($result === 'refused') {
            flash('warn', __('Your own login keeps its pages: only the admin changes them.'));
        }
        return $result === 'changed';
    }

    public function enrollOnDevice(string $id): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        $device = DB::one('SELECT * FROM devices WHERE id = ? AND approved = 1', [input_int('device_id')]);
        $finger = input_int('finger') ?? 6;
        if (!$device || !$emp['device_pin'] || $finger < 0 || $finger > 9) {
            flash('error', __('Choose an approved terminal and a finger.'));
            redirect('/employees/' . $id, ['tab' => 'access']);
        }
        DeviceService::queue((int) $device['id'], DeviceService::userCommand($emp));
        DeviceService::queue((int) $device['id'], DeviceService::enrollCommand($emp['device_pin'], $finger));
        flash('success', __('Enrollment sent to :device. Ask :name to place their finger on the terminal 3 times.', [
            ':device' => $device['name'], ':name' => $emp['first_name'],
        ]));
        redirect('/employees/' . $id, ['tab' => 'access']);
    }

    public function syncToDevices(string $id): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        if (!$emp['device_pin'] || $emp['status'] !== 'active') {
            flash('error', __('Only active employees with a device PIN can be sent to terminals.'));
            redirect('/employees/' . $id, ['tab' => 'access']);
        }
        $n = DeviceService::queueAll(DeviceService::userCommand($emp));
        foreach (DB::all('SELECT * FROM fingerprint_templates WHERE employee_id = ? AND valid = 1', [$emp['id']]) as $t) {
            DeviceService::queueAll(DeviceService::templateCommand($emp['device_pin'], $t));
        }
        flash('success', __('Queued for :n terminal(s).', [':n' => $n]));
        redirect('/employees/' . $id, ['tab' => 'access']);
    }

    public function deleteTemplate(string $id, string $tid): void
    {
        Auth::requirePermission('employees');
        $emp = $this->find((int) $id);
        $t = DB::one('SELECT * FROM fingerprint_templates WHERE id = ? AND employee_id = ?', [(int) $tid, $emp['id']]);
        if ($t) {
            DB::run('DELETE FROM fingerprint_templates WHERE id = ?', [$t['id']]);
            if ($emp['device_pin']) {
                DeviceService::queueAll(sprintf("DATA DELETE FINGERTMP PIN=%s\tFID=%d", DeviceService::clean($emp['device_pin']), $t['finger_index']));
            }
            flash('success', __('Fingerprint removed from all terminals.'));
        }
        redirect('/employees/' . $id, ['tab' => 'access']);
    }

    // ------------------------------------------------------------------ helpers

    private function find(int $id): array
    {
        $emp = DB::one(
            "SELECT e.*, d.name AS department, co.name AS company, t.name AS team, pt.name AS parent_team, br.name AS branch, s.name AS shift_name, d.manager_id,
                    " . Team::LEADER . " AS effective_team_leader_id,
                    CONCAT(tl.first_name, ' ', tl.last_name) AS team_leader_name,
                    CONCAT(m.first_name, ' ', m.last_name) AS manager_name
               FROM employees e " . Team::JOINS . "
               LEFT JOIN shifts s ON s.id = e.shift_id
               LEFT JOIN companies co ON co.id = e.company_id
               LEFT JOIN branches br ON br.id = e.branch_id
               LEFT JOIN employees tl ON tl.id = " . Team::LEADER . " AND tl.id <> e.id
               LEFT JOIN employees m ON m.id = d.manager_id
              WHERE e.id = ?",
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
            'companies' => company_list(),
            'branches' => branch_list(),
            'teams' => team_list(),
            'shifts' => DB::all('SELECT * FROM shifts ORDER BY name'),
            'leaders' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' AND id <> ? ORDER BY first_name", [(int) ($employee['id'] ?? 0)]),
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
        $d['reference_number'] = mb_substr(trim($d['reference_number']), 0, 60);
        $d['address'] = mb_substr(trim($d['address']), 0, 255);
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
        if ($d['birth_date'] !== '' && (!valid_date($d['birth_date']) || $d['birth_date'] >= today())) {
            $e['birth_date'] = __('Enter a valid date.');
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
        if ($d['team_leader_id'] !== '' && ((int) $d['team_leader_id'] === $id || !DB::val('SELECT id FROM employees WHERE id = ?', [(int) $d['team_leader_id']]))) {
            $e['team_leader_id'] = __('Invalid selection.');
        }
        foreach (['department_id' => 'departments', 'company_id' => 'companies', 'team_id' => 'teams', 'branch_id' => 'branches', 'shift_id' => 'shifts'] as $f => $table) {
            if ($d[$f] !== '' && !DB::val("SELECT id FROM `$table` WHERE id = ?", [(int) $d[$f]])) {
                $e[$f] = __('Invalid selection.');
            }
        }
        if ($d['team_id'] !== '' && !isset($e['team_id'])) { // a team belongs to one company: it sets the company, and must match it
            $teamCompany = (string) DB::val('SELECT company_id FROM teams WHERE id = ?', [(int) $d['team_id']]);
            if ($teamCompany !== '' && $d['company_id'] === '') {
                $d['company_id'] = $teamCompany;
            } elseif ($teamCompany !== $d['company_id']) {
                $e['team_id'] = __('This team belongs to another client.');
            }
        }
        if ($d['branch_id'] !== '' && !isset($e['branch_id'])) { // our own offices fit anyone; a bank's own branch only its staff
            $branchCompany = (string) DB::val('SELECT company_id FROM branches WHERE id = ?', [(int) $d['branch_id']]);
            if ($branchCompany !== '' && $d['company_id'] === '') {
                $d['company_id'] = $branchCompany;
            } elseif ($branchCompany !== '' && $branchCompany !== $d['company_id']) {
                $e['branch_id'] = __('This branch belongs to another client.');
            }
        }
        $d['status'] = $d['status'] === 'inactive' ? 'inactive' : 'active';
        $wasLeft = $id && DB::val('SELECT status FROM employees WHERE id = ?', [$id]) === 'inactive';
        $d += $d['status'] === 'inactive'
            ? self::leftInput(valid_date($d['hire_date']) ? $d['hire_date'] : null, $wasLeft, $e)
            : ['left_on' => null, 'left_reason' => null, 'left_note' => null];
        foreach (['email', 'phone', 'national_id', 'birth_date', 'reference_number', 'address', 'job_title', 'hire_date', 'device_pin', 'card_number', 'department_id', 'company_id', 'team_id', 'branch_id', 'shift_id', 'team_leader_id'] as $f) {
            if ($d[$f] === '') {
                $d[$f] = null;
            }
        }
        return [$d, $e];
    }

    /**
     * Username, password and role from a login form. $fromDept comes back true when the login should take the role and
     * pages of the employee's department: when "From their department" is picked, and always for a new login made by
     * someone who does not choose roles (LoginRole::choices: the admin and HR do). Returns user row data, or null when
     * no login was asked for. A new login left without a username comes back with username '' and is named after the
     * employee's code (Username::forEmployee).
     */
    private function loginInput(array &$errors, ?array $existing, bool $required = false, ?bool &$fromDept = null, ?array $employee = null): ?array
    {
        $fromDept = false;
        $username = trim((string) input('username', ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($username === '' && $password === '' && !$required) {
            return null;
        }
        if ($username === '' && $existing) {
            $username = (string) $existing['username'];
        }
        if ($username !== '' && !Username::valid($username, $employee)) {
            $errors['username'] = __('Username must be 3–60 characters (letters, numbers, . _ - @).');
        } elseif ($username !== '' && Username::taken($username, (int) ($existing['id'] ?? 0))) {
            $errors['username'] = __('This username is taken.');
        }
        if (($existing === null || $password !== '') && strlen($password) < 8) {
            $errors['password'] = __('Password must be at least 8 characters.');
        }
        // Only the admin changes a login that opens office pages
        // (otherwise someone with the employees page could reset an admin's password and sign in as them).
        if ($existing && Auth::isStaff($existing) && !Auth::isAdmin()) {
            $errors['username'] = __('Only the admin can change a login that opens office pages.');
        }
        $choices = LoginRole::choices($existing['role'] ?? null);
        $role = (string) input('role', $existing && !Auth::isAdmin() ? $existing['role'] : 'dept');
        if (!in_array($role, $choices, true)) { // from the department, or not theirs to give: a login they have keeps its role
            $fromDept = $existing === null || ($role === 'dept' && $choices);
            $role = $existing['role'] ?? 'employee';
        }
        $data = ['username' => $username, 'role' => $role];
        if (!$existing || $role !== $existing['role']) {
            $data['permissions'] = $role === 'hr' && !Auth::isAdmin() ? LoginRole::hrPages() : null; // a new role opens its usual pages
        }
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
