<?php
declare(strict_types=1);

/**
 * Test suite (no Composer needed).
 *
 *   DB_NAME=sama_hr_test php tests/run.php
 *
 * Uses — and wipes — the database named in DB_NAME (default "sama_hr_test").
 * The terminal protocol tests start PHP's built-in web server on a free port.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}
putenv('DB_NAME=' . (getenv('DB_NAME') ?: 'sama_hr_test'));
if (!str_contains((string) getenv('DB_NAME'), 'test')) {
    exit("Refusing to run: DB_NAME must contain 'test' because the database is wiped.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/support.php';

use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\Cbor;
use App\Services\Installer;
use App\Services\LeaveService;
use App\Services\PayrollService;
use App\Services\WebAuthn;
use App\Services\WebAuthnException;

// ---------------------------------------------------------------- fresh database
Installer::createSchema();
DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (DB::all('SHOW TABLES') as $row) {
    DB::pdo()->exec('DROP TABLE `' . array_values($row)[0] . '`');
}
DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
Installer::createSchema();
Installer::seedDefaults('Test Co', '5,6');
Settings::flush();
Settings::applyTimezone();

// ================================================================= CBOR
test('CBOR decodes maps, negative ints, byte strings and nesting', function () {
    $bin = cbor_encode(new CborMap([[1, 2], [3, -7], [-1, 1], ['fmt', 'none'], ['b', new Bytes("\x00\xff")], ['arr', [1, true, null]]]));
    $v = Cbor::decode($bin);
    assert_eq(2, $v[1]);
    assert_eq(-7, $v[3]);
    assert_eq(1, $v[-1]);
    assert_eq('none', $v['fmt']);
    assert_eq("\x00\xff", $v['b']);
    assert_eq([1, true, null], $v['arr']);
});

test('CBOR rejects truncated data', function () {
    assert_throws(fn () => Cbor::decode("\xa1\x01"), RuntimeException::class);
});

// ================================================================= WebAuthn
$origin = 'https://hr.example.com';
$wa = new WebAuthn('hr.example.com', 'Test', [$origin]);

foreach (['ec' => 'ES256 (P-256)', 'rsa' => 'RS256'] as $type => $label) {
    test("WebAuthn registration + authentication with $label", function () use ($wa, $origin, $type) {
        $auth = new SoftAuthenticator('hr.example.com', $type);
        $ch = WebAuthn::newChallenge();
        $reg = $wa->verifyRegistration($auth->create($ch, $origin), $ch);
        assert_eq(base64url_encode($auth->credentialId), $reg['credential_id']);
        assert_true(str_contains($reg['public_key'], 'BEGIN PUBLIC KEY'));

        $ch2 = WebAuthn::newChallenge();
        $res = $wa->verifyAuthentication($auth->get($ch2, $origin), $ch2, $reg['public_key'], $reg['sign_count']);
        assert_eq(1, $res['sign_count']);
        assert_eq($auth->userHandle, $res['user_handle']);
    });
}

test('WebAuthn rejects wrong challenge, origin, RP ID, missing UV, bad signature and counter replay', function () use ($wa, $origin) {
    $auth = new SoftAuthenticator('hr.example.com');
    $ch = WebAuthn::newChallenge();
    $reg = $wa->verifyRegistration($auth->create($ch, $origin), $ch);
    $pem = $reg['public_key'];

    assert_throws(fn () => $wa->verifyRegistration($auth->create($ch, $origin), WebAuthn::newChallenge()), WebAuthnException::class, 'Challenge');
    assert_throws(fn () => $wa->verifyRegistration($auth->create($ch, 'https://evil.example'), $ch), WebAuthnException::class, 'Origin');
    $other = new SoftAuthenticator('evil.example');
    assert_throws(fn () => $wa->verifyRegistration($other->create($ch, $origin), $ch), WebAuthnException::class, 'Relying party');
    assert_throws(fn () => $wa->verifyRegistration($auth->create($ch, $origin, 0x41), $ch), WebAuthnException::class, 'fingerprint'); // UP+AT, no UV

    $c = WebAuthn::newChallenge();
    $assertion = $auth->get($c, $origin);
    $assertion['response']['signature'] = base64url_encode(str_repeat("\x30", 70));
    assert_throws(fn () => $wa->verifyAuthentication($assertion, $c, $pem, 0), WebAuthnException::class, 'signature');

    $c = WebAuthn::newChallenge();
    $ok = $wa->verifyAuthentication($auth->get($c, $origin), $c, $pem, 0);
    $c = WebAuthn::newChallenge();
    $auth->counter = 0; // cloned authenticator replays an old counter
    assert_throws(fn () => $wa->verifyAuthentication($auth->get($c, $origin), $c, $pem, $ok['sign_count']), WebAuthnException::class, 'counter');

    $c = WebAuthn::newChallenge();
    assert_throws(fn () => $wa->verifyAuthentication($auth->get($c, $origin, 0x01), $c, $pem, 99), WebAuthnException::class, 'fingerprint');
});

// ================================================================= helpers
test('ip_allowed matches exact IPs and CIDR ranges', function () {
    assert_true(ip_allowed('10.0.0.5', ''));
    assert_true(ip_allowed('192.168.1.77', '192.168.1.0/24'));
    assert_true(ip_allowed('10.0.0.5', '192.168.1.0/24, 10.0.0.5'));
    assert_true(!ip_allowed('192.168.2.1', '192.168.1.0/24'));
    assert_true(!ip_allowed('::1', '192.168.1.0/24'));
});

// ================================================================= attendance engine
// Week of Mon 2025-03-03 … Tue 2025-03-11. Default shift 09:00–17:00, grace 15, weekend Fri+Sat, OT min 30.
$deptId = DB::insert('departments', ['name' => 'QA']);
$emp = DB::insert('employees', ['code' => 'T1', 'first_name' => 'Test', 'last_name' => 'One', 'hire_date' => '2025-01-01', 'base_salary' => 30000, 'department_id' => $deptId, 'device_pin' => '1']);
$night = DB::insert('shifts', ['name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'grace_minutes' => 15, 'weekend_days' => '5,6']);
$nightEmp = DB::insert('employees', ['code' => 'T2', 'first_name' => 'Night', 'last_name' => 'Guard', 'hire_date' => '2025-01-01', 'shift_id' => $night, 'device_pin' => '2']);
DB::insert('holidays', ['holiday_date' => '2025-03-09', 'name' => 'Test holiday']);
$annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
$unpaid = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Unpaid leave'");
DB::insert('leave_requests', ['employee_id' => $emp, 'leave_type_id' => $annual, 'start_date' => '2025-03-10', 'end_date' => '2025-03-10', 'days' => 1, 'status' => 'approved']);
$punch = static fn (int $e, string $t) => DB::insert('attendance_logs', ['employee_id' => $e, 'punch_time' => $t, 'source' => 'manual']);
foreach (['2025-03-03 08:55:00', '2025-03-03 17:05:00', '2025-03-04 09:10:00', '2025-03-04 18:00:00', '2025-03-05 09:20:00',
          '2025-03-05 12:00:00', '2025-03-05 16:30:00', '2025-03-07 10:00:00', '2025-03-07 14:00:00', '2025-03-11 09:00:00'] as $t) {
    $punch($emp, $t);
}
$punch($nightEmp, '2025-03-03 21:55:00');
$punch($nightEmp, '2025-03-04 06:10:00');

$days = AttendanceEngine::compute('2025-03-03', '2025-03-11')[$emp]['days'];

test('on time with small overtime below the threshold', function () use ($days) {
    $d = $days['2025-03-03'];
    assert_eq(['present', 0, 0, 0, 490], [$d['status'], $d['late'], $d['early'], $d['overtime'], $d['worked']]);
});
test('arrival inside the grace period is not late; one hour overtime counted', function () use ($days) {
    $d = $days['2025-03-04'];
    assert_eq(['present', 0, 60], [$d['status'], $d['late'], $d['overtime']]);
});
test('late beyond grace counts full minutes; first in / last out ignores middle punch', function () use ($days) {
    $d = $days['2025-03-05'];
    assert_eq(['late', 20, 30, 3, '2025-03-05 16:30:00'], [$d['status'], $d['late'], $d['early'], $d['punches'], $d['out']]);
});
test('no punches on a working day is absent', fn () => assert_eq('absent', $days['2025-03-06']['status']));
test('work on the weekend is all overtime', function () use ($days) {
    $d = $days['2025-03-07'];
    assert_eq(['present', true, 240], [$d['status'], $d['offday'], $d['overtime']]);
});
test('weekend, holiday and approved leave', function () use ($days) {
    assert_eq(['weekend', 'holiday', 'leave'], [$days['2025-03-08']['status'], $days['2025-03-09']['status'], $days['2025-03-10']['status']]);
});
test('a single punch on a past day is flagged as missing check-out', function () use ($days) {
    assert_eq([true, false, 0], [$days['2025-03-11']['incomplete'], $days['2025-03-11']['open'], $days['2025-03-11']['worked']]);
});
test('overnight shift punches belong to the day the shift started', function () use ($nightEmp) {
    $d = AttendanceEngine::compute('2025-03-03', '2025-03-04')[$nightEmp]['days'];
    assert_eq(['present', 0, 495, 0], [$d['2025-03-03']['status'], $d['2025-03-03']['late'], $d['2025-03-03']['worked'], $d['2025-03-03']['overtime']]);
    assert_eq('absent', $d['2025-03-04']['status']);
});
test('monthly summary totals', function () use ($days) {
    $t = AttendanceEngine::summarize($days);
    assert_eq(
        ['scheduled' => 6, 'present' => 4, 'late_days' => 1, 'absent' => 1, 'paid_leave' => 1, 'offday_worked' => 1, 'overtime' => 300, 'incomplete' => 1],
        array_intersect_key($t, array_flip(['scheduled', 'present', 'late_days', 'absent', 'paid_leave', 'offday_worked', 'overtime', 'incomplete']))
    );
});

// ================================================================= leaves
test('leave days skip weekends and holidays', function () use ($emp) {
    // Thu 6 → Mon 10 March: Thu, (Fri, Sat weekend), (Sun holiday), Mon = 2
    assert_eq(2.0, (float) LeaveService::workingDays($emp, '2025-03-06', '2025-03-10'));
});
test('leave requests check overlap and balance', function () use ($emp, $annual) {
    assert_throws(fn () => LeaveService::create($emp, $annual, '2025-03-10', '2025-03-12', ''), DomainException::class, 'overlaps');
    assert_throws(fn () => LeaveService::create($emp, $annual, '2025-04-01', '2025-05-15', ''), DomainException::class, 'balance');
    $id = LeaveService::create($emp, $annual, '2025-04-01', '2025-04-03', 'trip');
    assert_eq('3.0', DB::val('SELECT days FROM leave_requests WHERE id = ?', [$id]));
    $b = array_values(array_filter(LeaveService::balances($emp, 2025), fn ($b) => (int) $b['type']['id'] === $annual))[0];
    assert_eq([21.0, 1.0, 3.0, 17.0], [$b['entitled'], $b['used'], $b['pending'], $b['remaining']]);
});

// ================================================================= payroll
test('payroll: absence, lateness, overtime and unpaid leave', function () use ($deptId, $unpaid) {
    // Hired 1 March 2025, base 30,000 → daily 1,000 (÷30), minute 1000/480.
    $id = DB::insert('employees', ['code' => 'P1', 'first_name' => 'Pay', 'last_name' => 'Roll', 'hire_date' => '2025-03-01', 'base_salary' => 30000, 'allowances' => 600, 'department_id' => $deptId]);
    DB::insert('leave_requests', ['employee_id' => $id, 'leave_type_id' => $unpaid, 'start_date' => '2025-03-20', 'end_date' => '2025-03-20', 'days' => 1, 'status' => 'approved']);
    foreach (date_range('2025-03-01', '2025-03-31') as $d) {
        $dow = (int) gmdate('w', wall_ts("$d 00:00:00"));
        if (in_array($dow, [5, 6], true) || $d === '2025-03-09' || $d === '2025-03-20' || $d === '2025-03-12') {
            continue; // weekend, holiday, unpaid leave, absent (12th)
        }
        DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => $d === '2025-03-17' ? "$d 09:30:00" : "$d 08:58:00", 'source' => 'manual']);
        DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => $d === '2025-03-18' ? "$d 18:00:00" : "$d 17:01:00", 'source' => 'manual']);
    }
    $runId = PayrollService::generate('2025-03', null);
    $s = DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$runId, $id]);
    assert_eq(
        ['30000.00', '600.00', 1, 30, 60, '187.50', '1000.00', '62.50', '1000.00', '28725.00'],
        [$s['earned_base'], $s['allowances'], (int) $s['absent_days'], (int) $s['late_minutes'], (int) $s['overtime_minutes'],
         $s['overtime_pay'], $s['absence_deduction'], $s['late_deduction'], $s['unpaid_leave_deduction'], $s['net_pay']]
    );

    // Manual adjustments survive recalculation.
    DB::update('payslips', ['bonus' => 500, 'other_deductions' => 225], 'id = ?', [$s['id']]);
    PayrollService::retotal((int) $s['id']);
    PayrollService::calculate($runId, '2025-03');
    assert_eq('29000.00', DB::val('SELECT net_pay FROM payslips WHERE id = ?', [$s['id']])); // 28,725 + 500 − 225

    // Finalized payroll cannot be regenerated.
    DB::update('payroll_runs', ['status' => 'finalized'], 'id = ?', [$runId]);
    assert_throws(fn () => PayrollService::generate('2025-03', null), DomainException::class, 'finalized');
});

test('payroll pro-rates base salary for mid-month hires', function () use ($deptId) {
    $id = DB::insert('employees', ['code' => 'P2', 'first_name' => 'New', 'last_name' => 'Hire', 'hire_date' => '2025-04-21', 'base_salary' => 15000, 'department_id' => $deptId]);
    $runId = PayrollService::generate('2025-04', null);
    assert_eq('5000.00', DB::val('SELECT earned_base FROM payslips WHERE run_id = ? AND employee_id = ?', [$runId, $id])); // 10 of 30 days
});

// ================================================================= self-service punch
test('browser punches alternate in / out and respect the minimum interval', function () use ($deptId) {
    $id = DB::insert('employees', ['code' => 'W1', 'first_name' => 'Web', 'last_name' => 'Punch', 'hire_date' => '2025-01-01', 'department_id' => $deptId]);
    Settings::set('min_punch_interval', '0');
    assert_eq('in', AttendanceEngine::recordPunch($id, 'webauthn', 'fingerprint')['type']);
    assert_eq('out', AttendanceEngine::recordPunch($id, 'webauthn', 'fingerprint')['type']);
    Settings::set('min_punch_interval', '1');
    assert_throws(fn () => AttendanceEngine::recordPunch($id, 'webauthn', 'fingerprint'), DomainException::class, 'already');
});

// ================================================================= ZKTeco push protocol (HTTP)
$server = start_server();
$base = $server['url'];

test('terminal: unknown terminal is registered as pending and its punches are refused', function () use ($base) {
    [$code, $body] = http('GET', "$base/iclock/cdata?SN=TEST001&options=all&pushver=2.4.1");
    assert_eq(200, $code);
    assert_true(str_contains($body, 'GET OPTION FROM: TEST001'));
    assert_eq(0, (int) DB::val("SELECT approved FROM devices WHERE serial_number = 'TEST001'"));
    [$code] = http('POST', "$base/iclock/cdata?SN=TEST001&table=ATTLOG", "1\t2025-03-12 08:59:00\t0\t1\t0\t0\t0\n");
    assert_eq(403, $code);
});

test('terminal: approved terminal uploads punches, duplicates are ignored, unknown PINs kept', function () use ($base, $emp) {
    DB::run("UPDATE devices SET approved = 1 WHERE serial_number = 'TEST001'");
    $body = "1\t2025-03-12 08:59:00\t0\t1\t0\t0\t0\n1\t2025-03-12 17:02:00\t1\t1\t0\t0\t0\n777\t2025-03-12 09:00:00\t0\t15\t0\t0\t0\n";
    [$code, $res] = http('POST', "$base/iclock/cdata?SN=TEST001&table=ATTLOG&Stamp=100", $body);
    assert_eq([200, 'OK: 3'], [$code, $res]);
    http('POST', "$base/iclock/cdata?SN=TEST001&table=ATTLOG&Stamp=100", $body);
    assert_eq(2, (int) DB::val("SELECT COUNT(*) FROM attendance_logs WHERE employee_id = ? AND punch_time LIKE '2025-03-12%'", [$emp]));
    assert_eq('face', DB::val("SELECT verify_mode FROM attendance_logs WHERE device_pin = '777' AND employee_id IS NULL"));
    $d = AttendanceEngine::compute('2025-03-12', '2025-03-12')[$emp]['days']['2025-03-12'];
    assert_eq(['present', '2025-03-12 08:59:00', '2025-03-12 17:02:00'], [$d['status'], $d['in'], $d['out']]);
    [, $hs] = http('GET', "$base/iclock/cdata?SN=TEST001&options=all");
    assert_true(str_contains($hs, 'ATTLOGStamp=100'));
});

test('terminal: queued commands are delivered once and acknowledged', function () use ($base) {
    $dev = (int) DB::val("SELECT id FROM devices WHERE serial_number = 'TEST001'");
    App\Services\DeviceService::queue($dev, "DATA UPDATE USERINFO PIN=1\tName=Test One");
    App\Services\DeviceService::queue($dev, "ENROLL_FP PIN=1\tFID=6\tRETRY=3\tOVERWRITE=1");
    [, $res] = http('GET', "$base/iclock/getrequest?SN=TEST001&INFO=" . rawurlencode('Ver 6.60,5,4,120,10.0.0.9'));
    assert_eq(2, preg_match_all('/^C:(\d+):/m', $res, $m));
    [, $again] = http('GET', "$base/iclock/getrequest?SN=TEST001");
    assert_eq('OK', $again);
    [$code, $ack] = http('POST', "$base/iclock/devicecmd?SN=TEST001", "ID={$m[1][0]}&Return=0&CMD=DATA\nID={$m[1][1]}&Return=-1&CMD=ENROLL_FP\n");
    assert_eq([200, 'OK'], [$code, $ack]);
    assert_eq(['done', 'failed'], array_column(DB::all('SELECT status FROM device_commands WHERE id IN (?, ?) ORDER BY id', [$m[1][0], $m[1][1]]), 'status'));
    assert_eq('5', (string) DB::val('SELECT user_count FROM devices WHERE id = ?', [$dev]));
});

test('terminal: enrolled fingerprint is stored and copied to the other terminals', function () use ($base, $emp) {
    $other = DB::insert('devices', ['serial_number' => 'TEST002', 'name' => 'Back door', 'approved' => 1]);
    [, $res] = http('POST', "$base/iclock/cdata?SN=TEST001&table=OPERLOG&Stamp=5", "USER PIN=1\tName=Test One\nFP PIN=1\tFID=6\tSize=8\tValid=1\tTMP=QUJDREVGR0g=\n");
    assert_eq('OK: 2', $res);
    assert_eq('QUJDREVGR0g=', DB::val('SELECT template FROM fingerprint_templates WHERE employee_id = ? AND finger_index = 6', [$emp]));
    assert_true(str_starts_with((string) DB::val('SELECT command FROM device_commands WHERE device_id = ? ORDER BY id DESC LIMIT 1', [$other]), "DATA UPDATE FINGERTMP PIN=1\tFID=6"));
});

test('web: pages require login and POST requires a CSRF token', function () use ($base) {
    [$code, , $headers] = http('GET', "$base/employees");
    assert_eq(302, $code);
    assert_true(str_contains(implode("\n", $headers), 'Location: /login'));
    [$code] = http('POST', "$base/login", 'username=x&password=y', 'application/x-www-form-urlencoded');
    assert_eq(419, $code);
});

stop_server($server);
finish();
