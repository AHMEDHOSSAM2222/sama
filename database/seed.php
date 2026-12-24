<?php
declare(strict_types=1);

/**
 * Fills the database with demo data: departments, shifts, employees, a terminal,
 * six weeks of fingerprint punches, leaves and a payroll run.
 *
 *   php database/seed.php           (only when there are no employees yet)
 *   php database/seed.php --force   (wipes employees / attendance / payroll first)
 *
 * Demo logins: admin / admin123 (if no admin existed), hr / hr123456, ahmed / ahmed123,
 *              omar / omar1234 (Engineering team leader, head of collection for CIB), laila / laila123 (Sales team leader),
 *              youssef / youssef123 (Operations team leader), mahmoud / mahmoud123 (administrative manager, and the CEO)
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\DB;
use App\Core\Settings;
use App\Services\Installer;
use App\Services\PayrollService;
use App\Services\RequestService;
use App\Services\Workflow;

$force = in_array('--force', $argv, true);

Installer::createSchema();
Installer::migrate();
Installer::seedDefaults('Sama Alwasl', '5,6');
Settings::flush();
Settings::applyTimezone();

if ((int) DB::val('SELECT COUNT(*) FROM employees') > 0) {
    if (!$force) {
        exit("Employees already exist. Use --force to wipe them and reseed.\n");
    }
    DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['complaint_messages', 'complaints', 'approval_steps', 'permission_requests', 'missions', 'employee_documents', 'holiday_departments', 'holiday_teams', 'payslips', 'payroll_runs', 'leave_requests', 'attendance_logs', 'fingerprint_templates', 'webauthn_credentials', 'device_commands', 'device_users', 'pin_choices', 'devices', 'holidays', 'employees', 'departments', 'branches', 'teams', 'companies'] as $t) {
        DB::pdo()->exec("TRUNCATE TABLE `$t`");
    }
    DB::run("DELETE FROM users WHERE role <> 'admin' OR employee_id IS NOT NULL");
    DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
}

mt_srand(2026);
$now = now();

if ((int) DB::val('SELECT COUNT(*) FROM users') === 0) {
    Installer::createAdmin('admin', 'admin123');
    echo "Admin: admin / admin123\n";
}

// Departments: all of them are at the head office in Cairo; staff in Assiut and Alexandria belong to them too
$dept = [];
foreach (['Engineering', 'Human Resources', 'Sales', 'Operations', 'Finance'] as $name) {
    $dept[$name] = DB::insert('departments', ['name' => $name]);
}

// Client banks and companies we place staff with. Our own staff have no company.
$company = [];
foreach (['CIB' => 'bank', 'Banque Misr' => 'bank', 'Delta Insurance' => 'company'] as $name => $kind) {
    $company[$name] = DB::insert('companies', ['name' => $name, 'kind' => $kind]);
}
// Our three offices; bank staff work in them too
$branch = [];
foreach (['Cairo', 'Assiut', 'Alexandria'] as $name) {
    $branch[$name] = DB::insert('branches', ['company_id' => null, 'name' => $name]);
}
// Teams inside the banks; their leaders are set below, once the employees exist
$team = [
    'CIB Active' => DB::insert('teams', ['company_id' => $company['CIB'], 'name' => 'Active']),
    'CIB Inactive' => DB::insert('teams', ['company_id' => $company['CIB'], 'name' => 'Inactive']),
    'Banque Misr Cards' => DB::insert('teams', ['company_id' => $company['Banque Misr'], 'name' => 'Cards']),
];
$team['CIB PIL Active'] = DB::insert('teams', ['company_id' => $company['CIB'], 'parent_id' => $team['CIB Active'], 'name' => 'PIL Active']); // a team inside "Active"
// Employee code => [company, team, office]; everyone else is our own staff at the Cairo head office
$placement = [
    'E004' => ['CIB', 'CIB PIL Active', 'Alexandria'], 'E008' => ['CIB', 'CIB Active', 'Alexandria'],
    'E005' => ['CIB', 'CIB Inactive', 'Assiut'], 'E007' => ['CIB', 'CIB Inactive', 'Assiut'],
    'E009' => ['Banque Misr', 'Banque Misr Cards', 'Cairo'],
];

// Shifts
$general = (int) Settings::get('default_shift_id');
$early = DB::insert('shifts', ['name' => 'Early', 'start_time' => '07:00:00', 'end_time' => '15:00:00', 'grace_minutes' => 10, 'weekend_days' => '5,6']);
$night = DB::insert('shifts', ['name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'grace_minutes' => 15, 'weekend_days' => '5,6']);

// Employees
$people = [
    ['E001', 'Ahmed', 'Hassan', 'Engineering', 'Software Engineer', 24000, 2000, $general],
    ['E002', 'Mona', 'Adel', 'Human Resources', 'HR Manager', 26000, 2500, $general],
    ['E003', 'Omar', 'Khaled', 'Engineering', 'Team Lead', 32000, 3000, $general],
    ['E004', 'Sara', 'Mahmoud', 'Sales', 'Sales Executive', 15000, 1500, $general],
    ['E005', 'Youssef', 'Ali', 'Operations', 'Warehouse Supervisor', 13000, 1000, $early],
    ['E006', 'Nour', 'Ibrahim', 'Finance', 'Accountant', 18000, 1200, $general],
    ['E007', 'Karim', 'Mostafa', 'Operations', 'Security Officer', 9000, 800, $night],
    ['E008', 'Laila', 'Samir', 'Sales', 'Account Manager', 20000, 1500, $general],
    ['E009', 'Hany', 'Fathy', 'Operations', 'Driver', 8500, 700, $early],
    ['E010', 'Dina', 'Tarek', 'Engineering', 'QA Engineer', 19000, 1500, $general],
    ['E011', 'Mahmoud', 'Saeed', 'Finance', 'Finance Manager', 30000, 3000, $general],
    ['E012', 'Rana', 'Ashraf', 'Human Resources', 'Recruiter', 14000, 1000, $general],
];
$emps = [];
foreach ($people as $i => [$code, $first, $last, $d, $title, $salary, $allow, $shift]) {
    $id = DB::insert('employees', [
        'code' => $code, 'first_name' => $first, 'last_name' => $last,
        'email' => strtolower($first) . '.' . strtolower($last) . '@example.com',
        'phone' => '010' . str_pad((string) mt_rand(10000000, 99999999), 8, '0'),
        'national_id' => '2' . (90 - $i) . '0315' . '01' . sprintf('%04d', 1001 + $i * 7) . '5', // demo IDs; E010 Dina: 28103150110645
        'reference_number' => 'INS-' . (40211 + $i * 13), 'address' => ['12 Tahrir St, Dokki, Giza', '5 Abbas El Akkad St, Nasr City, Cairo', '33 Corniche El Nil, Maadi, Cairo', '8 Gomhoreya St, Assiut', '21 Fouad St, Alexandria'][$i % 5],
        'job_title' => $title, 'department_id' => $dept[$d], 'shift_id' => $shift,
        'company_id' => isset($placement[$code]) ? $company[$placement[$code][0]] : null,
        'team_id' => isset($placement[$code]) ? $team[$placement[$code][1]] : null,
        'branch_id' => $branch[$placement[$code][2] ?? 'Cairo'],
        'hire_date' => $i === 11 ? add_days(today(), -20) : add_days(today(), -mt_rand(200, 1500)),
        'base_salary' => $salary, 'allowances' => $allow, 'device_pin' => (string) ($i + 1),
    ]);
    $emps[] = ['id' => $id, 'pin' => (string) ($i + 1), 'shift' => $shift] + compact('first');
}

DB::insert('users', ['username' => 'hr', 'password_hash' => password_hash('hr123456', PASSWORD_DEFAULT), 'role' => 'hr', 'employee_id' => $emps[1]['id']]);
DB::insert('users', ['username' => 'ahmed', 'password_hash' => password_hash('ahmed123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emps[0]['id']]);
DB::insert('users', ['username' => 'omar', 'password_hash' => password_hash('omar1234', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emps[2]['id']]);
DB::insert('users', ['username' => 'nour', 'password_hash' => password_hash('nour1234', PASSWORD_DEFAULT), 'role' => 'finance', 'employee_id' => $emps[5]['id']]);
DB::insert('users', ['username' => 'mahmoud', 'password_hash' => password_hash('mahmoud123', PASSWORD_DEFAULT), 'role' => 'ceo', 'employee_id' => $emps[10]['id']]);

DB::insert('users', ['username' => 'laila', 'password_hash' => password_hash('laila123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emps[7]['id']]);
DB::insert('users', ['username' => 'youssef', 'password_hash' => password_hash('youssef123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emps[4]['id']]);
// A user the admin gave only some pages: Rana (recruiter) opens Employees and Attendance, nothing else
DB::insert('users', ['username' => 'rana', 'password_hash' => password_hash('rana1234', PASSWORD_DEFAULT), 'role' => 'hr', 'permissions' => 'employees,attendance', 'employee_id' => $emps[11]['id']]);

// Approval chain: a team leader per department, department manager, company-wide administrative manager
foreach (['Engineering' => 2, 'Sales' => 7, 'Operations' => 4, 'Human Resources' => 1] as $deptName => $leader) { // Omar, Laila, Youssef, Mona
    DB::update('departments', ['team_leader_id' => $emps[$leader]['id']], 'id = ?', [$dept[$deptName]]);
}
DB::update('departments', ['manager_id' => $emps[10]['id']], 'id = ?', [$dept['Finance']]);
// A login made for someone in Finance or HR gets that department's role and pages at once (Departments page)
DB::update('departments', ['login_role' => 'finance', 'login_permissions' => 'payroll_approve'], 'id = ?', [$dept['Finance']]);
DB::update('departments', ['login_role' => 'hr', 'login_permissions' => implode(',', \App\Core\Auth::ROLE_DEFAULTS['hr'])], 'id = ?', [$dept['Human Resources']]);
DB::update('teams', ['team_leader_id' => $emps[7]['id']], 'id = ?', [$team['CIB Active']]);   // Laila leads CIB "Active" (and so "PIL Active" inside it, which has no leader of its own)
DB::update('teams', ['team_leader_id' => $emps[4]['id']], 'id = ?', [$team['CIB Inactive']]); // Youssef leads CIB "Inactive"
// Banque Misr "Cards" has no team leader yet, so its requests go to the department's team leader
DB::update('teams', ['head_id' => $emps[2]['id']], 'id IN (?, ?)', [$team['CIB Active'], $team['CIB Inactive']]); // Omar is head of collection for CIB: team leader → Omar → HR
Settings::set('admin_manager_id', (string) $emps[10]['id']); // Mahmoud Saeed
// Core staff (no team: Engineering, HR, Finance…) and heads of collection: HR, then the CEO
Settings::set('ceo_id', (string) $emps[10]['id']); // Mahmoud Saeed is also the CEO in the demo

// Holidays (sample — adjust to the official calendar)
$year = (int) date('Y');
foreach ([
    "$year-01-07" => 'Coptic Christmas', "$year-01-25" => 'Revolution Day', "$year-04-25" => 'Sinai Liberation Day',
    "$year-05-01" => 'Labour Day', "$year-06-30" => 'June 30 Revolution', "$year-07-23" => 'Revolution Day (July 23)',
    "$year-10-06" => 'Armed Forces Day',
] as $date => $name) {
    $hid = DB::insert('holidays', ['holiday_date' => $date, 'name' => $name]);
    if (str_ends_with($date, '-10-06')) {
        DB::insert('holiday_departments', ['holiday_id' => $hid, 'department_id' => $dept['Operations']]); // operations works normally
        DB::insert('holiday_teams', ['holiday_id' => $hid, 'team_id' => $team['CIB Active']]); // and so does CIB "Active" (with "PIL Active" inside it)
    }
}

// Terminal
$device = DB::insert('devices', [
    'serial_number' => 'DEMO0001', 'name' => 'Main entrance', 'location' => 'Ground floor', 'branch_id' => $branch['Cairo'], 'approved' => 1,
    'firmware' => 'Ver 6.60 (demo)', 'push_version' => '2.4.1', 'last_seen_at' => $now, 'last_ip' => '192.168.1.201',
    'user_count' => count($emps), 'fp_count' => count($emps), 'log_count' => 0,
]);

// Leaves
$types = array_column(DB::all('SELECT id, name FROM leave_types'), 'id', 'name');
$leaves = [
    [$emps[3]['id'], $types['Annual leave'], -18, -16, 'approved', 'Family trip'],
    [$emps[5]['id'], $types['Sick leave'], -9, -9, 'approved', 'Flu'],
    [$emps[8]['id'], $types['Unpaid leave'], -25, -24, 'approved', 'Personal'],
    [$emps[0]['id'], $types['Annual leave'], 10, 12, 'pending', 'Vacation'],
    [$emps[7]['id'], $types['Casual leave'], 3, 3, 'pending', 'Errand'],
];
$leaveDays = [];
foreach ($leaves as [$emp, $type, $from, $to, $status, $reason]) {
    $s = add_days(today(), $from);
    $e = add_days(today(), $to);
    $days = App\Services\LeaveService::workingDays($emp, $s, $e) ?: 1;
    $lid = DB::insert('leave_requests', ['employee_id' => $emp, 'leave_type_id' => $type, 'start_date' => $s, 'end_date' => $e, 'days' => $days, 'reason' => $reason, 'status' => $status, 'reviewed_at' => $status === 'approved' ? $now : null]);
    $status === 'approved' ? Workflow::approveDirectly('leave', $lid, $emp, null) : Workflow::start('leave', $lid, $emp);
    if ($status === 'approved') {
        foreach (date_range($s, $e) as $d) {
            $leaveDays[$emp][$d] = true;
        }
    }
}

// Punches for the last 45 days
$shifts = [];
foreach (DB::all('SELECT * FROM shifts') as $s) {
    $shifts[(int) $s['id']] = App\Services\AttendanceEngine::shiftInfo($s);
}
$holidays = array_flip(array_column(DB::all('SELECT holiday_date FROM holidays'), 'holiday_date'));
$stmt = DB::pdo()->prepare("INSERT IGNORE INTO attendance_logs (employee_id, device_pin, punch_time, punch_type, source, verify_mode, device_id) VALUES (?, ?, ?, 'auto', ?, ?, ?)");
$nowTs = wall_ts($now);
$count = 0;
foreach ($emps as $k => $e) {
    $hire = DB::val('SELECT hire_date FROM employees WHERE id = ?', [$e['id']]);
    $sh = $shifts[$e['shift']];
    for ($back = 45; $back >= 0; $back--) {
        $date = add_days(today(), -$back);
        $dow = (int) gmdate('w', wall_ts("$date 00:00:00"));
        $offday = in_array($dow, $sh['weekend'], true) || isset($holidays[$date]);
        if ($date < $hire || isset($leaveDays[$e['id']][$date]) || ($offday && !(in_array($k, [4, 8], true) && mt_rand(1, 100) <= 30))) {
            continue; // Youssef and Hany sometimes come in on a day off: an overtime day
        }
        if (!$offday && mt_rand(1, 100) <= 6) {
            continue; // absent
        }
        $start = wall_ts("$date 00:00:00") + $sh['start'] * 60;
        $end = wall_ts("$date 00:00:00") + $sh['end'] * 60;
        $in = $start + (mt_rand(1, 100) <= 18 ? mt_rand(16, 70) : mt_rand(-25, 12)) * 60 + mt_rand(0, 59);
        $out = $end + (mt_rand(1, 100) <= 25 ? mt_rand(30, 150) : mt_rand(-20, 20)) * 60 + mt_rand(0, 59);
        $source = $k === 0 && mt_rand(0, 1) ? 'webauthn' : 'device';
        foreach ([$in, $out] as $ts) {
            if ($ts > $nowTs) {
                continue;
            }
            $stmt->execute([$e['id'], $source === 'device' ? $e['pin'] : null, wall_date($ts), $source, 'fingerprint', $source === 'device' ? $device : null]);
            $count++;
        }
    }
}
DB::update('devices', ['log_count' => $count], 'id = ?', [$device]);

// Permissions and missions
RequestService::createPermission($emps[0]['id'], add_days(today(), -2), '08:30', '09:30', 'late_arrival', 'Doctor appointment', true);
RequestService::createPermission($emps[0]['id'], add_days(today(), 1), '16:00', '17:00', 'early_leave', 'Family matter');
RequestService::createPermission($emps[3]['id'], add_days(today(), 2), '11:00', '12:30', 'during_day', 'Bank errand');
RequestService::createMission($emps[4]['id'], add_days(today(), -3), add_days(today(), -3), null, null, 'Alexandria port', 'Receive shipment', true);
RequestService::createMission($emps[0]['id'], add_days(today(), 5), add_days(today(), 5), '10:00', '14:00', 'Client office — Nasr City', 'System installation');
RequestService::createMission($emps[7]['id'], add_days(today(), 7), add_days(today(), 8), null, null, 'Cairo ICT exhibition', 'Sales booth');
// Ahmed's annual leave (core staff): HR approves it, and that is the last step (the CEO only sees it)
$ahmedLeave = (int) DB::val("SELECT id FROM leave_requests WHERE employee_id = ? AND status = 'pending'", [$emps[0]['id']]);
Workflow::act('leave', $ahmedLeave, DB::one("SELECT * FROM users WHERE username = 'hr'"), true, 'OK from HR');

// Someone who left the company two weeks ago: off the terminals and payroll after their last working day
DB::insert('employees', [
    'code' => 'E013', 'first_name' => 'Hesham', 'last_name' => 'Nabil', 'job_title' => 'Storekeeper', 'department_id' => $dept['Operations'],
    'branch_id' => $branch['Cairo'], 'hire_date' => add_days(today(), -700), 'base_salary' => 9500, 'allowances' => 500, 'device_pin' => '13',
    'status' => 'inactive', 'left_on' => add_days(today(), -14), 'left_reason' => 'resigned', 'left_note' => 'Moved to another city',
]);

// Payroll for last month (finalized) so employees can see a payslip
$lastMonth = gmdate('Y-m', strtotime('first day of last month'));
$runId = PayrollService::generate($lastMonth, null);
DB::update('payroll_runs', ['status' => 'finalized', 'finalized_at' => $now, 'approved_by' => DB::val("SELECT id FROM users WHERE username = 'nour'")], 'id = ?', [$runId]); // approved by Finance

echo "Seeded " . count($emps) . " employees, $count punches, payroll $lastMonth.\n";
echo "Logins: hr / hr123456 (HR pages), nour / nour1234 (Finance), rana / rana1234 (only Employees and Attendance), ahmed / ahmed123 (employee),\n"
    . "        omar / omar1234 (Engineering team leader, head of collection for CIB), laila / laila123 (CIB Active team leader), youssef / youssef123 (CIB Inactive team leader),\n"
    . "        mahmoud / mahmoud123 (administrative manager and CEO)\n";
