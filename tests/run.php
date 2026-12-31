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
// Uploaded files go to a throw-away folder, never next to real documents (the test web server inherits this).
$testStorage = sys_get_temp_dir() . '/sama-test-storage-' . getmypid();
putenv('STORAGE_PATH=' . $testStorage);
register_shutdown_function(static function () use ($testStorage): void {
    if (is_dir($testStorage)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testStorage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($testStorage);
    }
});
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/support.php';

use App\Core\Auth;
use App\Core\DB;
use App\Controllers\DashboardController;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\Cbor;
use App\Services\Installer;
use App\Services\LeaveService;
use App\Services\MonthAdjustment;
use App\Services\PayrollService;
use App\Services\Registration;
use App\Services\WebAuthn;
use App\Services\WebAuthnException;
use App\Services\DocumentService;
use App\Services\Importer;
use App\Services\PinLink;
use App\Services\RequestService;
use App\Services\Workflow;
use App\Services\Xlsx;
use App\Services\Mailer;
use App\Services\Notifier;
use App\Services\Team;
use App\Services\SmtpClient;
use App\Services\AttendanceMail;
use App\Services\EmailTypes;
use App\Services\DeviceLive;
use App\Services\DevicePull;
use App\Services\HrMessage;
use App\Services\DeviceService;
use App\Services\ZkClient;
use App\Services\Username;
use App\Services\Collection;
use App\Services\Nav;
use App\Services\Complaint;
use App\Services\Backup;
use App\Services\BackupException;

// ---------------------------------------------------------------- fresh database
Installer::createSchema();
DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (DB::all('SHOW TABLES') as $row) {
    DB::pdo()->exec('DROP TABLE `' . array_values($row)[0] . '`');
}
DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
Installer::createSchema();
Installer::migrate();
Installer::seedDefaults('Test Co', '5,6');
$policy = array_intersect_key(Settings::DEFAULTS, array_flip(Installer::POLICY_SETTINGS));
/** The table of a downloaded Excel report: its column names and rows, without the lines about the company above them. */
function report_rows(string $xlsx): array
{
    $file = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
    file_put_contents($file, $xlsx);
    $rows = Xlsx::read($file, 'report.xlsx');
    unlink($file);
    return array_values(array_slice($rows, Xlsx::HEAD_ROWS));
}

/** The words of a PDF made by the app, in the order they are drawn (each letter is looked up in the font's own table). */
function pdf_text(string $pdf): string
{
    assert_true(str_starts_with($pdf, '%PDF-') && str_ends_with(rtrim($pdf), '%%EOF'), 'a PDF');
    $streams = [];
    preg_match_all('/^(\d+) 0 obj\s*(<<.*?>>)\s*stream\r?\n(.*?)\r?\nendstream/ms', $pdf, $m, PREG_SET_ORDER);
    foreach ($m as [, $id, $dict, $data]) {
        $streams[(int) $id] = str_contains($dict, 'FlateDecode') && !str_contains($dict, '/Image') && !str_contains($dict, '/Length1') ? (string) @gzuncompress($data) : '';
    }
    $maps = [];
    foreach ($streams as $id => $text) {
        if (str_contains($text, 'beginbfchar') || str_contains($text, 'beginbfrange')) {
            preg_match_all('/<([0-9A-Fa-f]{4})>\s*<([0-9A-Fa-f]+)>\s*$/m', $text, $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $glyph, $char]) {
                $maps[strtoupper($glyph)] ??= mb_convert_encoding((string) hex2bin($char), 'UTF-8', 'UTF-16BE');
            }
        }
    }
    $out = '';
    foreach ($streams as $text) {
        if (str_contains($text, ' Tf') && preg_match_all('/<([0-9A-Fa-f]+)>\s*Tj/', $text, $shown)) {
            foreach ($shown[1] as $hex) {
                $out .= implode('', array_map(static fn ($g) => $maps[strtoupper($g)] ?? '?', str_split($hex, 4))) . "\n";
            }
        }
    }
    return $out;
}

/** Most tests count lateness by the minute, a plain day for an absence and overtime in days; the attendance policy has tests of its own, which turn it on. */
function minute_rules(): void
{
    foreach (['late_mode' => 'minutes', 'late_show_free' => '0', 'late_after_grace' => '0', 'missing_punch_days' => '0', 'absence_deduction_rate' => '1', 'absence_repeat_from' => '0', 'day_rate_allowances' => '0',
        'pay_day_hours' => '0', 'overtime_mode' => 'days', 'overtime_rate' => '1.5', 'overtime_hour_rate' => '1.35', 'overtime_round_minutes' => '1', 'overtime_round_way' => 'down',
        'permission_max_per_month' => '0', 'permission_max_hours_each' => '0', 'permission_max_hours_month' => '2'] as $key => $value) {
        Settings::set($key, $value);
    }
}
minute_rules();
Settings::flush();
Settings::applyTimezone();
Settings::set('backup_auto', '0');        // no backup in the background of the web tests
Settings::set('device_auto_pull', '0');   // no downloads in the background of the web tests (one test turns it on)
DevicePull::$dataTimeout = 3;              // the fake terminal answers at once: stalls are found in seconds, not a minute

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
DB::run('UPDATE leave_types SET waiting_months = 0'); // the waiting period has its own test below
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
test('arrival inside the grace period is not late; staying an hour after the shift is not overtime', function () use ($days) {
    $d = $days['2025-03-04'];
    assert_eq(['present', 0, 0, 530], [$d['status'], $d['late'], $d['overtime'], $d['worked']]);
});
test('late beyond grace counts full minutes; first in / last out ignores middle punch', function () use ($days) {
    $d = $days['2025-03-05'];
    assert_eq(['late', 20, 30, 3, '2025-03-05 16:30:00'], [$d['status'], $d['late'], $d['early'], $d['punches'], $d['out']]);
});
test('no punches on a working day is absent', fn () => assert_eq('absent', $days['2025-03-06']['status']));
test('a day worked on the weekend is one overtime day', function () use ($days) {
    $d = $days['2025-03-07'];
    assert_eq(['present', true, 1, 240], [$d['status'], $d['offday'], $d['overtime'], $d['worked']]);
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
        ['scheduled' => 6, 'present' => 4, 'late_days' => 1, 'absent' => 1, 'paid_leave' => 1, 'offday_worked' => 1, 'overtime' => 1, 'incomplete' => 1],
        array_intersect_key($t, array_flip(['scheduled', 'present', 'late_days', 'absent', 'paid_leave', 'offday_worked', 'overtime', 'incomplete']))
    );
});

// ================================================================= team hours
// Crew F works Sun–Thu 09–17 and Friday 10–16 (grace 5); "Crew F inner" sits inside it with no hours of its own;
// Sunday crew works Sundays 08–14 only. 2025-03-02 is a Sunday; Sunday 2025-03-09 is the test holiday.
$crewF = DB::insert('teams', ['name' => 'Crew F', 'schedule' => AttendanceEngine::encodeSchedule(
    array_fill_keys([0, 1, 2, 3, 4], [540, 1020]) + [5 => [600, 960]]), 'schedule_grace' => 5]);
$crewInner = DB::insert('teams', ['name' => 'Crew F inner', 'parent_id' => $crewF]);
$sunCrew = DB::insert('teams', ['name' => 'Sunday crew', 'schedule' => json_encode(['0' => ['08:00', '14:00']])]);
$fA = DB::insert('employees', ['code' => 'TH-A', 'first_name' => 'Fri', 'last_name' => 'Worker', 'hire_date' => '2025-01-01', 'team_id' => $crewF, 'shift_id' => $night]);
$fB = DB::insert('employees', ['code' => 'TH-B', 'first_name' => 'Inner', 'last_name' => 'Worker', 'hire_date' => '2025-01-01', 'team_id' => $crewInner]);
$fD = DB::insert('employees', ['code' => 'TH-D', 'first_name' => 'Late', 'last_name' => 'Night', 'hire_date' => '2025-01-01', 'team_id' => $crewF]);
$sC = DB::insert('employees', ['code' => 'TH-C', 'first_name' => 'Sunday', 'last_name' => 'Worker', 'hire_date' => '2025-01-01', 'team_id' => $sunCrew]);
foreach (['2025-03-06 09:03:00', '2025-03-06 17:00:00', '2025-03-07 10:20:00', '2025-03-07 16:00:00'] as $t) {
    $punch($fA, $t);
}
$punch($fD, '2025-03-06 09:00:00');
$punch($fD, '2025-03-07 05:30:00'); // worked through the night: after Thursday's 4-hour margin, before Friday's (from 06:00)
foreach (['2025-03-02 08:00:00', '2025-03-02 14:00:00', '2025-03-08 11:30:00', '2025-03-08 15:00:00'] as $t) {
    $punch($sC, $t);
}
DB::insert('team_days', ['team_id' => $sunCrew, 'work_date' => '2025-03-08', 'start_time' => '11:00:00', 'end_time' => '15:00:00', 'extra' => 0]); // comes in on a Saturday
DB::insert('team_days', ['team_id' => $sunCrew, 'work_date' => '2025-03-09', 'start_time' => '08:00:00', 'end_time' => '12:00:00', 'extra' => 0]); // and works the holiday
DB::insert('team_days', ['team_id' => $crewF, 'work_date' => '2025-03-12', 'start_time' => null, 'end_time' => null]); // Crew F is off one Wednesday

test('team hours replace the members\' shifts: Friday is a working day, with its own hours and the team\'s grace', function () use ($fA) {
    $emp = AttendanceEngine::employees(['employee_id' => $fA])[$fA];
    assert_eq([6], $emp['shift']['weekend'], 'only Saturday is off, whatever the night shift says');
    assert_eq([460, 5, 'Crew F'], [$emp['shift']['minutes'], $emp['shift']['grace'], $emp['shift']['team']], 'average day for the minute rate');
    assert_eq('Sun–Thu 9:00 AM – 5:00 PM · Fri 10:00 AM – 4:00 PM', App\Core\Lang::using('en', fn () => $emp['shift']['label']));
    $d = AttendanceEngine::compute('2025-03-06', '2025-03-12')[$fA]['days'];
    assert_eq(['present', 0], [$d['2025-03-06']['status'], $d['2025-03-06']['late']], 'inside the 5-minute grace');
    assert_eq(['late', 20, 0, '2025-03-07 10:00:00'], [$d['2025-03-07']['status'], $d['2025-03-07']['late'], $d['2025-03-07']['early'], $d['2025-03-07']['shift_start']]);
    assert_eq(['weekend', 'holiday', 'absent', 'company_off'], [$d['2025-03-08']['status'], $d['2025-03-09']['status'], $d['2025-03-10']['status'], $d['2025-03-12']['status']]);
    assert_eq([false, true], [$d['2025-03-11']['special'], $d['2025-03-12']['special']], 'the day off is a special day');
});
test('a team inside a team without hours of its own follows the outer team', function () use ($fB) {
    $d = AttendanceEngine::compute('2025-03-07', '2025-03-08')[$fB]['days'];
    assert_eq(['absent', '2025-03-07 10:00:00', 'weekend'], [$d['2025-03-07']['status'], $d['2025-03-07']['shift_start'], $d['2025-03-08']['status']]);
});
test('a day\'s window ends where the next one starts, so a late check-out lands on the right day', function () use ($fD) {
    $d = AttendanceEngine::compute('2025-03-06', '2025-03-07')[$fD]['days'];
    assert_eq(['2025-03-07 05:30:00', 'absent'], [$d['2025-03-06']['out'], $d['2025-03-07']['status']]);
    $emp = AttendanceEngine::employees(['employee_id' => $fD])[$fD];
    assert_eq(['2025-03-06', '2025-03-07'], [AttendanceEngine::attendanceDate($emp, '2025-03-07 05:30:00'), AttendanceEngine::attendanceDate($emp, '2025-03-07 06:30:00')]);
});
test('special days: a Sunday-only team works a Saturday and a holiday, other days are off', function () use ($sC) {
    $d = AttendanceEngine::compute('2025-03-02', '2025-03-09')[$sC]['days'];
    assert_eq(['present', 'weekend', 'weekend'], [$d['2025-03-02']['status'], $d['2025-03-03']['status'], $d['2025-03-07']['status']]);
    assert_eq(['late', 30, true], [$d['2025-03-08']['status'], $d['2025-03-08']['late'], $d['2025-03-08']['special']], 'the special day\'s hours, with the shift\'s 15-minute grace');
    assert_eq(['absent', null], [$d['2025-03-09']['status'], $d['2025-03-09']['holiday']], 'working the holiday');
    assert_eq(3, AttendanceEngine::summarize($d)['scheduled']);
});
test('leave days follow the team\'s week and its special days', function () use ($fA, $sC) {
    assert_eq(4.0, (float) LeaveService::workingDays($fA, '2025-03-06', '2025-03-12'), 'Thu, Fri, Mon, Tue');
    assert_eq(3.0, (float) LeaveService::workingDays($sC, '2025-03-02', '2025-03-09'), 'Sunday, the special Saturday and the holiday it works');
});
test('special days with overtime: staying until 7, coming in on the day off or a holiday, and nothing taken off for not doing it', function () use ($punch) {
    $keep = [Settings::get('overtime_mode'), Settings::get('overtime_after_minutes'), Settings::get('overtime_min_minutes')];
    foreach (['overtime_mode' => 'hours', 'overtime_after_minutes' => '30', 'overtime_min_minutes' => '30', 'missing_punch_days' => '0.5'] as $k => $v) {
        Settings::set($k, $v);
    }
    Settings::flush();
    $n = 0;
    $try = static function (string $date, ?array $told, array $times, int $extra = 1) use (&$n, $punch): array {
        $team = DB::insert('teams', ['name' => 'Extra ' . ++$n, 'schedule' => AttendanceEngine::encodeSchedule(array_fill_keys([0, 1, 2, 3, 4], [540, 1020]))]);
        $id = DB::insert('employees', ['code' => "XT-$n", 'first_name' => 'Extra', 'last_name' => "$n", 'hire_date' => '2025-01-01', 'team_id' => $team]);
        DB::insert('team_days', ['team_id' => $team, 'work_date' => $date, 'start_time' => $told[0] ?? null, 'end_time' => $told[1] ?? null, 'extra' => $extra]);
        foreach ($times as $t) {
            $punch($id, "$date $t:00");
        }
        return AttendanceEngine::compute($date, $date, ['employee_id' => $id])[$id]['days'][$date] + ['id' => $id];
    };
    $sum = static fn (array $d): array => [$d['status'], $d['overtime_after'], $d['overtime_off'], $d['late'] + $d['early'], (float) array_sum($d['cut']), $d['extra_done']];
    $note = static fn (array $d): string => App\Core\Lang::using('en', static fn () => special_note($d));

    // Tuesday 2025-03-04, usually 9–5
    $d = $try('2025-03-04', ['09:00', '19:00'], ['09:00', '19:00']);
    assert_eq(['present', 120, 0, 0, 0.0, true], $sum($d), 'until 7: the two hours are overtime');
    assert_eq(['2025-03-04 17:00:00', '2025-03-04 19:00:00', 'Overtime until 7:00 PM'], [$d['shift_end'], $d['plan_end'], $note($d)]);
    $d = $try('2025-03-04', ['09:00', '19:00'], ['09:00', '17:00']);
    assert_eq(['present', 0, 0, 0, 0.0, false], $sum($d), 'left at 5: no overtime and no deduction');
    assert_eq('Overtime until 7:00 PM · did not stay', $note($d));
    $d = $try('2025-03-04', ['09:00', '19:00'], ['09:00', '16:00']);
    assert_eq(60, $d['early'], 'leaving before 5 is still leaving early');
    $d = $try('2025-03-04', ['09:00', '19:00'], []);
    assert_eq('absent', $d['status'], 'the usual day still has to be worked');
    $d = $try('2025-03-04', ['07:00', '17:00'], ['07:00', '17:00']);
    assert_eq(['present', 120, 0, 0, 0.0, true], $sum($d), 'two hours before the usual start');
    $d = $try('2025-03-04', ['07:00', '17:00'], ['09:00', '17:00']);
    assert_eq(['present', 0, 0, 0, 0.0, false], $sum($d), 'came at the usual time: not late');
    $d = $try('2025-03-04', ['11:00', '19:00'], ['11:00', '19:00']);
    assert_eq(['present', 0, 0, 0, 0.0, null], $sum($d), 'the same eight hours at another time are not overtime');
    assert_eq('Special day', $note($d));
    $d = $try('2025-03-04', ['11:00', '21:00'], ['11:00', '21:00']);
    assert_eq(['present', 120, 0, 0, 0.0, true], $sum($d), 'moved and longer: overtime after eight hours');
    $d = $try('2025-03-04', ['09:00', '19:00'], ['09:00', '17:00'], 0);
    assert_eq([120, null], [$d['early'], $d['extra_done']], 'unticked: an ordinary day until 7');

    // Friday 2025-03-07, their day off
    $d = $try('2025-03-07', ['09:00', '17:00'], ['09:00', '17:00']);
    assert_eq(['present', 0, 480, 0, 0.0, true], $sum($d), 'the whole Friday is overtime');
    assert_eq('Overtime day', $note($d));
    $d = $try('2025-03-07', ['10:00', '14:00'], ['10:00', '14:00']);
    assert_eq(240, $d['overtime_off'], 'four hours of it');
    $d = $try('2025-03-07', ['09:00', '17:00'], []);
    assert_eq(['weekend', 0, 0, 0, 0.0, false], $sum($d), 'did not come: not absent');
    assert_eq('Overtime day · did not come', $note($d));
    assert_eq(0.0, (float) LeaveService::workingDays($d['id'], '2025-03-07', '2025-03-07'), 'and a leave does not count it');
    $d = $try('2025-03-07', ['09:00', '17:00'], [], 0);
    assert_eq('absent', $d['status'], 'unticked: the Friday replaces a working day');

    // Sunday 2025-03-09 is a public holiday
    $d = $try('2025-03-09', ['09:00', '17:00'], ['09:00', '17:00']);
    assert_eq([480, true], [$d['overtime_off'], $d['holiday'] !== null], 'a holiday worked');
    assert_eq('holiday', $try('2025-03-09', ['09:00', '17:00'], [])['status']);

    // a day off from the company
    $d = $try('2025-03-04', null, []);
    assert_eq(['company_off', 0, 0, 0, 0.0, null], $sum($d));
    assert_eq(['Company day off', ''], [App\Core\Lang::using('en', static fn () => day_hours($d)), $note($d)]);
    assert_eq(0.0, (float) LeaveService::workingDays($d['id'], '2025-03-04', '2025-03-04'), 'not from the leave balance');
    $d = $try('2025-03-04', null, ['09:00', '17:00']);
    assert_eq(['present', 0, 480, 0, 0.0, null], $sum($d), 'whoever comes gets overtime');
    assert_eq('weekend', $try('2025-03-07', null, [])['status'], 'their usual day off stays a day off');

    foreach (['overtime_mode', 'overtime_after_minutes', 'overtime_min_minutes'] as $i => $k) {
        Settings::set($k, (string) $keep[$i]);
    }
    Settings::set('missing_punch_days', '0');
    Settings::flush();
});
test('upgrade: special days already worked keep their count; the coming ones count extra time as overtime', function () use ($sunCrew) {
    DB::pdo()->exec('ALTER TABLE team_days DROP COLUMN extra');
    DB::insert('team_days', ['team_id' => $sunCrew, 'work_date' => add_days(today(), 3), 'start_time' => '09:00:00', 'end_time' => '17:00:00']);
    Settings::set('schema_version', '43');
    Settings::flush();
    Installer::migrate();
    Settings::flush();
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
    assert_eq([0, 1], array_map('intval', [DB::val("SELECT extra FROM team_days WHERE team_id = ? AND work_date = '2025-03-08'", [$sunCrew]), DB::val('SELECT extra FROM team_days WHERE team_id = ? AND work_date > ?', [$sunCrew, today()])]));
    DB::run('DELETE FROM team_days WHERE team_id = ? AND work_date > ?', [$sunCrew, today()]);
});
test('weekly hours are stored as day => [from, to] and read back', function () {
    $days = AttendanceEngine::parseSchedule('{"5":["22:00","06:00"],"0":["09:00","17:00"],"9":["09:00","17:00"],"1":["10:00","10:00"],"2":"x"}');
    assert_eq([0 => [540, 1020], 5 => [1320, 1800]], $days, 'night work ends the next morning; bad days dropped');
    assert_eq('{"0":["09:00","17:00"],"5":["22:00","06:00"]}', AttendanceEngine::encodeSchedule($days));
    assert_eq(null, AttendanceEngine::encodeSchedule([]));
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
    $b = array_values(array_filter(LeaveService::balances($emp, '2025-12-31'), fn ($b) => (int) $b['type']['id'] === $annual))[0];
    assert_eq([8.0, 1.0, 3.0, 4.0], [$b['entitled'], $b['used'], $b['pending'], $b['remaining']]);
});

// ================================================================= payroll
test('payroll: absence, lateness, overtime days and unpaid leave', function () use ($deptId, $unpaid) {
    // Hired 1 March 2025, base 30,000 → daily 1,000 (÷30), minute 1000/480. Overtime: whole days worked on a day off
    // or a holiday × daily rate × 1.5 (Friday 7th, 4 hours; Saturday 8th, 20 minutes, is under the 30-minute minimum).
    // Staying until 18:00 on the 18th is not overtime.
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
    foreach (['2025-03-07 10:00:00', '2025-03-07 14:00:00', '2025-03-08 10:00:00', '2025-03-08 10:20:00'] as $t) {
        DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => $t, 'source' => 'manual']);
    }
    $runId = PayrollService::generate('2025-03', null);
    $s = DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$runId, $id]);
    assert_eq(
        ['30000.00', '600.00', 1, 30, '1.0', '1500.00', '1000.00', '62.50', '1000.00', '30037.50'],
        [$s['earned_base'], $s['allowances'], (int) $s['absent_days'], (int) $s['late_minutes'], $s['overtime_days'],
         $s['overtime_pay'], $s['absence_deduction'], $s['late_deduction'], $s['unpaid_leave_deduction'], $s['net_pay']]
    );
    assert_eq(['1', '—', '1.5'], [fmt_overtime($s['overtime_days']), fmt_overtime(0), fmt_overtime(1.5)]);

    // Manual adjustments survive recalculation.
    DB::update('payslips', ['bonus' => 500, 'other_deductions' => 225], 'id = ?', [$s['id']]);
    PayrollService::retotal((int) $s['id']);
    PayrollService::calculate($runId, '2025-03');
    assert_eq('30312.50', DB::val('SELECT net_pay FROM payslips WHERE id = ?', [$s['id']])); // 30,037.50 + 500 − 225

    // The same deductions in days of pay (daily rate 1,000): absence 1, lateness 62.50 → 0.06, unpaid 1, other 225 → 0.23
    $s = DB::one('SELECT * FROM payslips WHERE id = ?', [$s['id']]);
    assert_eq('1000.0000', $s['daily_rate']);
    $days = array_map(static fn ($f) => deduction_days($s, $f), ['absence_deduction', 'late_deduction', 'unpaid_leave_deduction', 'other_deductions', 'total_deductions']);
    assert_eq([1.0, 0.06, 1.0, 0.23, 2.29], $days);
    assert_eq(['−1', '−0.06', '−0.5', '0', '—'], [fmt_days(1.0), fmt_days(0.06), fmt_days(0.5), fmt_days(0.0), fmt_days(null)]);
    assert_eq(null, deduction_days(['daily_rate' => 0, 'other_deductions' => 50], 'other_deductions')); // no salary to divide by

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


// ================================================================= approval chain
// Collectors work in a team (here one with no head of collection, so the administrative manager approves second);
// staff with no team go straight to HR (then the CEO, when one is set).
$wfDept = DB::insert('departments', ['name' => 'Workflow']);
$wfTeam = DB::insert('teams', ['name' => 'Workflow team']);
$tl = DB::insert('employees', ['code' => 'WF-TL', 'first_name' => 'Team', 'last_name' => 'Lead', 'hire_date' => '2024-01-01', 'department_id' => $wfDept, 'team_id' => $wfTeam]);
$mgr = DB::insert('employees', ['code' => 'WF-M', 'first_name' => 'Admin', 'last_name' => 'Manager', 'hire_date' => '2024-01-01', 'department_id' => $wfDept]);
$member = DB::insert('employees', ['code' => 'WF-E', 'first_name' => 'Team', 'last_name' => 'Member', 'hire_date' => '2024-01-01', 'department_id' => $wfDept, 'team_id' => $wfTeam, 'team_leader_id' => $tl]);
DB::update('departments', ['manager_id' => $mgr], 'id = ?', [$wfDept]);
$userFor = static function (int $empId, string $role = 'employee'): array {
    $id = DB::insert('users', ['username' => 'u' . $empId . $role, 'password_hash' => 'x', 'role' => $role, 'employee_id' => $role === 'employee' ? $empId : null]);
    return ['id' => $id, 'role' => $role, 'employee_id' => $role === 'employee' ? $empId : null];
};
$tlUser = $userFor($tl);
$mgrUser = $userFor($mgr);
$memberUser = $userFor($member);
$hrUser = $userFor(0, 'hr');

test('approval chain: team leader → administrative manager → HR, each in turn', function () use ($member, $annual, $tlUser, $mgrUser, $memberUser, $hrUser) {
    $id = LeaveService::create($member, $annual, '2025-06-02', '2025-06-03', 'trip');
    $roles = array_map(fn ($s) => $s['role'] . ':' . $s['status'], Workflow::steps('leave', [$id])[$id]);
    assert_eq(['team_leader:pending', 'manager:waiting', 'hr:waiting'], $roles);
    assert_throws(fn () => Workflow::act('leave', $id, $mgrUser, true), DomainException::class, 'cannot approve');   // not their turn
    assert_throws(fn () => Workflow::act('leave', $id, $memberUser, true), DomainException::class, 'cannot approve'); // own request
    assert_eq('pending', Workflow::act('leave', $id, $tlUser, true, 'ok'));
    assert_eq('manager', Workflow::current('leave', $id)['role']);
    assert_eq(1, Workflow::inboxCount($mgrUser));
    assert_eq('pending', Workflow::act('leave', $id, $mgrUser, true));
    assert_throws(fn () => Workflow::act('leave', $id, $tlUser, true), DomainException::class, 'cannot approve');     // team leader can't do HR's step
    assert_eq('approved', Workflow::act('leave', $id, $hrUser, true));
    assert_eq('approved', DB::val('SELECT status FROM leave_requests WHERE id = ?', [$id]));
    assert_throws(fn () => Workflow::act('leave', $id, $hrUser, true), DomainException::class, 'already');
});

test('approval chain: rejection stops the chain; HR can decide on behalf; cancel', function () use ($member, $tlUser, $hrUser, $memberUser) {
    $id = RequestService::createPermission($member, '2025-06-04', '09:00', '10:00', 'late_arrival', 'doctor');
    assert_eq('rejected', Workflow::act('permission', $id, $tlUser, false, 'busy day'));
    assert_eq(['rejected', 'skipped', 'skipped'], array_column(Workflow::steps('permission', [$id])[$id], 'status'));
    $id2 = RequestService::createMission($member, '2025-06-05', '2025-06-05', null, null, 'Client', null);
    assert_eq('pending', Workflow::act('mission', $id2, $hrUser, true)); // HR approves the team leader step on their behalf
    assert_true(Workflow::cancel('mission', $id2, $member));
    assert_eq('cancelled', DB::val('SELECT status FROM missions WHERE id = ?', [$id2]));
    assert_true(!Workflow::cancel('mission', $id2, $member));
});

test('approval chain skips missing or duplicate approvers and respects Settings', function () use ($tl, $mgr, $annual) {
    // The team leader's own request: no team leader, manager, HR
    $id = RequestService::createPermission($tl, '2025-06-04', '15:00', '16:00', 'early_leave', null);
    assert_eq(['manager', 'hr'], array_column(Workflow::steps('permission', [$id])[$id], 'role'));
    // The manager's own request: only HR
    $id = RequestService::createPermission($mgr, '2025-06-04', '15:00', '16:00', 'early_leave', null);
    assert_eq(['hr'], array_column(Workflow::steps('permission', [$id])[$id], 'role'));
    Settings::set('approval_manager', '0');
    $id = RequestService::createPermission($tl, '2025-06-05', '15:00', '16:00', 'early_leave', null);
    assert_eq(['hr'], array_column(Workflow::steps('permission', [$id])[$id], 'role'));
    Settings::set('approval_manager', '1');
});

// ================================================================= permissions & missions in attendance
test('approved permission excuses lateness inside its window; limits are enforced', function () use ($emp, $hrUser) {
    // Wed 2025-03-05: in 09:20 (20 min late). Permission 09:00–09:30 covers it.
    $id = RequestService::createPermission($emp, '2025-03-05', '09:00', '09:30', 'late_arrival', null, true, $hrUser['id']);
    $d = AttendanceEngine::compute('2025-03-05', '2025-03-05')[$emp]['days']['2025-03-05'];
    assert_eq(['present', 0, 30, 30], [$d['status'], $d['late'], $d['early'], $d['permission']]);
    // Another approved one covers the early leave (out 16:30, shift ends 17:00)
    RequestService::createPermission($emp, '2025-03-05', '16:30', '17:00', 'early_leave', null, true, $hrUser['id']);
    $d = AttendanceEngine::compute('2025-03-05', '2025-03-05')[$emp]['days']['2025-03-05'];
    assert_eq([0, 0], [$d['late'], $d['early']]);
    assert_throws(fn () => RequestService::createPermission($emp, '2025-03-05', '09:15', '09:45', 'late_arrival', null), DomainException::class, 'overlaps');
    assert_throws(fn () => RequestService::createPermission($emp, '2025-03-06', '10:00', '09:00', 'during_day', null), DomainException::class, 'end');
    Settings::set('permission_max_per_month', '2');
    assert_throws(fn () => RequestService::createPermission($emp, '2025-03-20', '10:00', '11:00', 'during_day', null), DomainException::class, 'limit');
    Settings::set('permission_max_per_month', '0');
    Settings::set('permission_max_hours_month', '1.5');
    assert_throws(fn () => RequestService::createPermission($emp, '2025-03-20', '10:00', '11:30', 'during_day', null), DomainException::class, 'limit');
    Settings::set('permission_max_hours_month', '0');
});

test('whole-day mission is not an absence and payroll does not deduct it', function () use ($emp, $hrUser) {
    // Thu 2025-03-06 was absent
    RequestService::createMission($emp, '2025-03-06', '2025-03-06', null, null, 'Alexandria', 'Delivery', true, $hrUser['id']);
    $days = AttendanceEngine::compute('2025-03-03', '2025-03-11')[$emp]['days'];
    assert_eq(['mission', 'Alexandria'], [$days['2025-03-06']['status'], $days['2025-03-06']['mission']]);
    $t = AttendanceEngine::summarize($days);
    assert_eq([0, 1], [$t['absent'], $t['mission']]);
    assert_throws(fn () => RequestService::createMission($emp, '2025-03-06', '2025-03-07', null, null, 'Again', null), DomainException::class, 'overlaps');
    assert_throws(fn () => RequestService::createMission($emp, '2025-03-12', '2025-03-13', '10:00', '12:00', 'X', null), DomainException::class, 'single day');
});

test('HR adjusts a month: absent and overtime days each on their own, one day\'s lateness or absence; payroll and the employee follow', function () use ($deptId, $userFor) {
    // February 2025 (weekend Friday and Saturday): absent Sunday 2nd to Thursday 6th, worked on 3 days off (7th, 8th, 14th),
    // 45 minutes late on the 10th, left 30 minutes early on the 11th. Base 30,000: a day is 1,000.
    $id = DB::insert('employees', ['code' => 'ADJ-1', 'first_name' => 'Mona', 'last_name' => 'Adjust', 'hire_date' => '2025-02-01', 'base_salary' => 30000, 'department_id' => $deptId]);
    $user = $userFor($id);
    $hr = ['id' => DB::insert('users', ['username' => 'adj.hr', 'password_hash' => 'x', 'role' => 'hr']), 'role' => 'hr', 'employee_id' => null];
    foreach (date_range('2025-02-07', '2025-02-28') as $d) {
        if (in_array((int) gmdate('w', wall_ts("$d 00:00:00")), [5, 6], true) && !in_array($d, ['2025-02-07', '2025-02-08', '2025-02-14'], true)) {
            continue;
        }
        DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => $d === '2025-02-10' ? "$d 09:45:00" : "$d 08:58:00", 'source' => 'manual']);
        DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => $d === '2025-02-11' ? "$d 16:30:00" : "$d 17:01:00", 'source' => 'manual']);
    }
    $totals = static fn () => AttendanceEngine::totals(AttendanceEngine::compute('2025-02-01', '2025-02-28', ['employee_id' => $id])[$id]);
    $year = static fn () => LeaveService::absences([$id], 2025)[$id];
    $slip = static fn (int $run) => DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]);
    $punches = static fn () => DB::all('SELECT * FROM attendance_logs WHERE employee_id = ? ORDER BY id', [$id]);
    $inUse = DB::insert('attendance_logs', ['device_pin' => '99999', 'punch_time' => '2025-01-15 09:00:00', 'source' => 'manual']); // the year's absences count from the first punch
    $before = $punches();
    $t = $totals();
    assert_eq([5, 3, 45, 30, 1, 0], [$t['absent'], $t['overtime'], $t['late'], $t['early'], $t['late_days'], $t['removed']['absent']]);
    $yearBefore = $year();
    $run = PayrollService::generate('2025-02', null);
    $s = $slip($run);
    assert_eq(['5.0', '5000.00', '4500.00'], [$s['absent_days'], $s['absence_deduction'], $s['overtime_pay']]);

    // 2 absent days and 2 overtime days off: the draft payslip follows by itself
    $first = MonthAdjustment::add($id, '2025-02', ['absent_days' => '2', 'overtime_days' => '2'], ' worked on days off ', $hr);
    $t = $totals();
    assert_eq([3, 1, 2, 2], [$t['absent'], $t['overtime'], $t['removed']['absent'], $t['removed']['overtime']]);
    $s = $slip($run);
    assert_eq(['3.0', '3000.00', '1.0', '1500.00'], [$s['absent_days'], $s['absence_deduction'], $s['overtime_days'], $s['overtime_pay']]);
    assert_eq($yearBefore - 2, $year(), 'the absent days next to the leave balances agree');
    // no fixed rate between the two: absence alone, and half days
    $half = MonthAdjustment::add($id, '2025-02', ['absent_days' => '1.5', 'overtime_days' => ''], 'agreed with the manager', $hr);
    assert_eq([1.5, 1], [$totals()['absent'], $totals()['overtime']]);
    assert_eq('1500.00', $slip($run)['absence_deduction']);

    // one day: part of its lateness, then the rest; early leave; an absence
    MonthAdjustment::add($id, '2025-02', ['date' => '2025-02-10', 'late_minutes' => '15'], 'road closed', $hr);
    assert_eq([30, 1], [$totals()['late'], $totals()['late_days']]);
    MonthAdjustment::add($id, '2025-02', ['date' => '2025-02-10', 'late_minutes' => '30'], 'road closed', $hr);
    MonthAdjustment::add($id, '2025-02', ['date' => '2025-02-11', 'early_minutes' => '30'], 'sick', $hr);
    $t = $totals();
    assert_eq([0, 0, 0, '0.00'], [$t['late'], $t['late_days'], $t['early'], $slip($run)['late_deduction']]);
    $day = MonthAdjustment::add($id, '2025-02', ['date' => '2025-02-03', 'absent_days' => '1'], 'was in court', $hr);
    assert_eq([0.5, 1], [$totals()['absent'], $totals()['day_removed']['2025-02-03']['absent']]);
    assert_eq($before, $punches(), 'the punches stay as they are');

    // refused: more than there is, nothing, no reason, a third of a day, another month's day, a normal day
    $refused = static function (array $change, string $why, string $reason = 'x') use ($id, $hr): void {
        assert_throws(static fn () => MonthAdjustment::add($id, '2025-02', $change, $reason, $hr), DomainException::class, $why);
    };
    $refused(['absent_days' => '1'], 'Only 0.5 absent days');
    $refused(['overtime_days' => '2'], 'Only 1 overtime days');
    $refused(['date' => '2025-02-10', 'late_minutes' => '5'], 'Only 0:00 of lateness');
    $refused(['date' => '2025-02-12', 'absent_days' => '1'], 'absent days are left');
    $refused(['date' => '2025-03-02', 'late_minutes' => '5'], 'day of this month');
    $refused(['absent_days' => '0'], 'how much');
    $refused(['absent_days' => '0.3'], 'whole or half');
    $refused(['absent_days' => '-1'], 'whole or half');
    $refused(['absent_days' => '0.5'], 'reason', '  ');
    assert_throws(static fn () => MonthAdjustment::add($id, '2025-02', ['absent_days' => '0.5'], 'mine', ['employee_id' => $id] + $hr), DomainException::class, 'your own');

    // the employee is told what was taken off and why
    $bell = DB::all("SELECT * FROM notifications WHERE user_id = ? AND kind = 'attendance_adjusted' ORDER BY id", [$user['id']]);
    assert_eq(6, count($bell));
    assert_eq(['HR changed your attendance for 2025-02', 'Taken off: Absence: 2 days · Overtime: 2 days. “worked on days off”', '/me/attendance?month=2025-02'],
        [Notifier::text($bell[0])['title'], Notifier::text($bell[0])['body'], $bell[0]['url']]);

    // cancelled: it counts again, stays in the list, and the employee is told once
    MonthAdjustment::cancel($first, $hr);
    MonthAdjustment::cancel($first, $hr);
    assert_eq([2.5, 3, '2500.00', '4500.00'], [$totals()['absent'], $totals()['overtime'], $slip($run)['absence_deduction'], $slip($run)['overtime_pay']]);
    assert_eq([6, 5, 'adj.hr'], [count(MonthAdjustment::ofMonth($id, '2025-02')), count(MonthAdjustment::ofMonth($id, '2025-02', false)), MonthAdjustment::ofMonth($id, '2025-02')[5]['cancelled_by_name']]);
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'attendance_unadjusted'", [$user['id']]));

    // HR adds the forgotten punches of the 3rd: the day is no absence any more, so its change takes nothing else off
    foreach (['09:00', '17:00'] as $time) {
        DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "2025-02-03 $time:00", 'source' => 'manual']);
    }
    assert_eq([2.5, 1.5], [$totals()['absent'], $totals()['removed']['absent']]);
    PayrollService::calculate($run, '2025-02');
    assert_eq('2500.00', $slip($run)['absence_deduction'], 'everyone worked out again gives the same');

    // locked once the payroll left HR
    foreach (['submitted' => 'waiting for Finance', 'finalized' => 'closed'] as $status => $why) {
        DB::update('payroll_runs', ['status' => $status], 'id = ?', [$run]);
        $refused(['absent_days' => '1'], $why);
        assert_throws(static fn () => MonthAdjustment::cancel($half, $hr), DomainException::class, $why);
    }
    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    DB::run('DELETE FROM attendance_logs WHERE id = ?', [$inUse]);
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM attendance_adjustments WHERE id = ?', [$day]));
    DB::run('DELETE FROM users WHERE id = ?', [$hr['id']]);
});

test('Settings choose how overtime is counted (days, hours, both, off), what lateness costs and the hours of a day\'s pay', function () use ($deptId, $hrUser) {
    // February 2025, 09:00–17:00, 15 minutes grace. Base 28,800: a day is 960, a minute is 2.
    $id = DB::insert('employees', ['code' => 'OTM-1', 'first_name' => 'Omar', 'last_name' => 'Hours', 'hire_date' => '2025-02-01', 'base_salary' => 28800, 'department_id' => $deptId]);
    foreach ([
        '2025-02-03' => ['09:00', '18:40'], // 100 minutes after the shift
        '2025-02-04' => ['09:00', '17:20'], // 20: under the least time
        '2025-02-05' => ['09:25', '16:30'], // 25 late, 30 early
        '2025-02-07' => ['10:00', '13:00'], // Friday, 3 hours
        '2025-02-08' => ['09:00', '17:10'], // Saturday, 8:10
    ] as $d => $times) {
        foreach ($times as $t) {
            DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$d $t:00", 'source' => 'manual']);
        }
    }
    $keys = ['overtime_mode', 'overtime_rate', 'overtime_hour_rate', 'overtime_half_day_hours', 'overtime_round_minutes', 'late_after_grace', 'late_deduction_rate', 'early_deduction_rate', 'pay_day_hours'];
    $old = array_intersect_key(Settings::all(), array_flip($keys));
    $run = PayrollService::generate('2025-02', null);
    $with = static function (array $set) use ($id, $run): array {
        foreach ($set as $k => $v) {
            Settings::set($k, $v);
        }
        assert_true(in_array('2025-02', PayrollService::recalculateDrafts(), true), 'the draft follows');
        $s = DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]);
        return [(float) $s['overtime_days'], (int) $s['overtime_minutes'], (float) $s['overtime_pay'], (int) $s['late_minutes'], (float) $s['late_deduction']];
    };
    assert_eq([2.0, 0, 2880.0, 25, 110.0], $with([]), 'as before: days off worked, in days');
    assert_eq([1.5, 0, 2160.0], array_slice($with(['overtime_half_day_hours' => '4']), 0, 3), 'a short day off is half a day');
    assert_eq([2.0, 100, 3150.0], array_slice($with(['overtime_mode' => 'both', 'overtime_half_day_hours' => '0']), 0, 3));
    assert_eq([0.0, 770, 2280.0], array_slice($with(['overtime_mode' => 'hours']), 0, 3), '670 minutes on days off × 1.5 and 100 after the shift × 1.35');
    assert_eq([0.0, 750, 2223.0], array_slice($with(['overtime_round_minutes' => '30']), 0, 3), 'each day down to the half hour');
    assert_eq([0.0, 750, 1778.4], array_slice($with(['pay_day_hours' => '10']), 0, 3), 'a day\'s pay is 10 hours');
    assert_eq([0.0, 0, 0.0], array_slice($with(['overtime_mode' => 'off', 'pay_day_hours' => '0']), 0, 3));
    assert_eq([10, 80.0], array_slice($with(['late_after_grace' => '1']), 3), 'from the end of the grace period: 10 late and 30 early');
    assert_eq([25, 100.0], array_slice($with(['late_after_grace' => '0', 'late_deduction_rate' => '2', 'early_deduction_rate' => '0']), 3), 'lateness and early leave each have a rate');

    // HR takes hours off when overtime is counted in hours
    $with(['overtime_mode' => 'hours', 'overtime_round_minutes' => '1']);
    $hr = ['id' => $hrUser['id'], 'role' => 'hr', 'employee_id' => null];
    $adj = MonthAdjustment::add($id, '2025-02', ['overtime_after' => '1:00', 'overtime_off' => '2.5'], 'not asked to stay', $hr);
    $t = AttendanceEngine::totals(AttendanceEngine::compute('2025-02-01', '2025-02-28', ['employee_id' => $id])[$id]);
    assert_eq([40, 520, 60, 150], [$t['overtime_after'], $t['overtime_off'], $t['removed']['overtime_after'], $t['removed']['overtime_off']]);
    assert_eq(560, (int) DB::val('SELECT overtime_minutes FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]));
    $row = MonthAdjustment::ofMonth($id, '2025-02')[0];
    assert_eq('Overtime on days off: 2:30 hours · Overtime after the shift: 1:00 hours', MonthAdjustment::text($row));
    assert_throws(static fn () => MonthAdjustment::add($id, '2025-02', ['overtime_after' => '0:41'], 'x', $hr), DomainException::class, 'Only 0:40 overtime hours');
    assert_throws(static fn () => MonthAdjustment::add($id, '2025-02', ['overtime_off' => '1:75'], 'x', $hr), DomainException::class, 'like 1:30');
    assert_eq([2.0, 0, 2880.0], array_slice($with(['overtime_mode' => 'days']), 0, 3), 'hours taken off do not touch days');

    // a payroll that left HR keeps its numbers
    DB::update('payroll_runs', ['status' => 'finalized'], 'id = ?', [$run]);
    Settings::set('overtime_mode', 'off');
    assert_true(!in_array('2025-02', PayrollService::recalculateDrafts(), true), 'an approved month is left alone');
    assert_eq('2880.00', DB::val('SELECT overtime_pay FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]));
    foreach ($old as $k => $v) {
        Settings::set($k, (string) $v);
    }
    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    DB::update('employees', ['status' => 'inactive', 'left_on' => '2025-02-28'], 'id = ?', [$id]);
    PayrollService::recalculateDrafts(); // the other drafts of the tests, by the usual rules and without this employee
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM attendance_adjustments WHERE id = ?', [$adj]));
});

test('attendance policy: the lateness table, missing punches, leaving early, repeated absence and overtime to the nearest hour, down to the payslip', function () use ($policy, $hrUser) {
    // February 2025, 9:00 – 5:00, 1000 + 200 a month: a day is 40
    foreach ($policy as $k => $v) {
        Settings::set($k, $v);
    }
    $id = DB::insert('employees', ['code' => 'POL-1', 'first_name' => 'Pola', 'last_name' => 'Policy', 'hire_date' => '2025-02-01', 'base_salary' => 1000, 'allowances' => 200]);
    $punch = static function (string $date, string ...$times) use ($id): void {
        foreach ($times as $t) {
            DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date $t", 'source' => 'manual']);
        }
    };
    $month = static fn () => AttendanceEngine::compute('2025-02-01', '2025-02-28', ['employee_id' => $id])[$id];
    $arrive = ['02' => '09:15:40', '03' => '09:16:00', '04' => '09:30:59', '05' => '09:31:00', '06' => '10:00:30', '09' => '10:01:00'];
    foreach ($arrive as $d => $t) {
        $punch("2025-02-$d", $t, '17:00:00');
    }
    $punch('2025-02-07', '10:00:00', '15:29:00'); // Friday, 5:29
    $punch('2025-02-10', '09:00:00', '16:45:00'); // 15 minutes early
    $punch('2025-02-11', '09:00:00', '16:44:00');
    $punch('2025-02-12', '09:00:00');             // no check-out
    $punch('2025-02-13', '16:55:00');             // no check-in: not eight hours late
    $punch('2025-02-16', '09:00:00', '19:30:00'); // 2:30 after the shift
    $punch('2025-02-17', '09:00:00', '17:29:00'); // under the least time
    foreach (['18', '19', '20', '23', '24'] as $d) {
        $punch("2025-02-$d", '09:00:00', '17:00:00');
    }
    // 25, 26 and 27: absent
    $row = $month();
    assert_eq([15, 16, 30, 31, 60, 61], array_map(static fn ($d) => $row['days']["2025-02-$d"]['late'], array_map('strval', ['02', '03', '04', '05', '06', '09'])), 'whole minutes, as the clock shows them');
    assert_eq(['late', true, 0.0], [$row['days']['2025-02-02']['status'], $row['days']['2025-02-02']['late_free'], $row['days']['2025-02-02']['cut']['late']], 'until 9:15: late without a deduction');
    assert_eq([false, 'present'], [$row['days']['2025-02-03']['late_free'], $row['days']['2025-02-10']['status']], 'on time at 9:00');
    $t = AttendanceEngine::totals($row);
    assert_eq(['2025-02-03' => 0.25, '2025-02-04' => 0.25, '2025-02-05' => 0.5, '2025-02-06' => 0.5, '2025-02-09' => 1.0, '2025-02-11' => 0.5, '2025-02-12' => 0.5, '2025-02-13' => 0.5,
        '2025-02-25' => 1.0, '2025-02-26' => 3.0, '2025-02-27' => 3.0], $t['day_cuts']);
    assert_eq(['absent' => 7.0, 'late' => 2.5, 'early' => 0.5, 'missing' => 1.0, 'penalty' => 0.0], $t['cut']);
    assert_eq([300, 180, 0.0], [$t['overtime_off'], $t['overtime_after'], $t['cut_minutes']], '5:29 is 5 hours, 2:30 is 3');

    $run = PayrollService::generate('2025-02', null);
    $slip = static fn () => DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]);
    $s = $slip();
    assert_eq(['40.0000', '40.00', '280.00', '160.00', '800.00'], [$s['daily_rate'], $s['overtime_pay'], $s['absence_deduction'], $s['late_deduction'], $s['net_pay']], '8 hours of overtime are a day');
    assert_eq(['absent' => 7, 'late' => 2.5, 'early' => 0.5, 'missing' => 1], json_decode($s['cuts'], true));
    assert_eq(['3 absent · 7 days × 40.00', '3 absent · 7 days'], [absence_text($s), absence_text($s, false)], 'why the absence costs 280');

    // nothing taken off until 9:30: 9:16 and 9:30 are late all the same, and cost nothing
    $shiftId = DB::insert('shifts', ['name' => 'Free until 9:30', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 30, 'weekend_days' => '5,6', 'late_rules' => '[[60,0.5],[null,1]]']);
    DB::update('employees', ['shift_id' => $shiftId], 'id = ?', [$id]);
    $t = AttendanceEngine::totals($month());
    assert_eq([6, 15 + 16 + 30 + 31 + 60 + 61, 2.0], [$t['late_days'], $t['late'], $t['cut']['late']]);
    assert_eq([], array_intersect_key($t['day_cuts'], array_flip(['2025-02-02', '2025-02-03', '2025-02-04'])));
    Settings::set('late_show_free', '0');
    $t = AttendanceEngine::totals($month());
    assert_eq([3, 31 + 60 + 61, 2.0], [$t['late_days'], $t['late'], $t['cut']['late']], 'turned off: only what costs something is late');
    Settings::set('late_show_free', '1');
    Settings::set('late_mode', 'minutes');
    $t = AttendanceEngine::totals($month());
    assert_eq([6, 31 + 60 + 61 + 15 + 16.0], [$t['late_days'], $t['cut_minutes']], 'by the minute: the free ones cost nothing either');
    Settings::set('late_mode', 'table');
    DB::update('employees', ['shift_id' => null], 'id = ?', [$id]);
    DB::run('DELETE FROM shifts WHERE id = ?', [$shiftId]);

    // HR: an absence they agreed to, a day without a deduction, a violation
    $hr = ['id' => $hrUser['id'], 'role' => 'hr', 'employee_id' => null];
    $change = static fn (array $c) => MonthAdjustment::add($id, '2025-02', $c, 'they called', $hr);
    $change(['date' => '2025-02-26', 'cut_days' => '1']);
    $t = AttendanceEngine::totals($month());
    assert_eq([1.0, 1.0, 3.0, 3], [$t['day_cuts']['2025-02-25'], $t['day_cuts']['2025-02-26'], $t['day_cuts']['2025-02-27'], $t['absent']], 'an agreed absence is a day and does not count as repeated');
    $change(['date' => '2025-02-27', 'cut_days' => '0']);
    $none = $change(['date' => '2025-02-05', 'cut_days' => '0']);
    $tamper = $change(['date' => '2025-02-18', 'penalty_days' => '1', 'penalty_kind' => 'tampering']);
    $t = AttendanceEngine::totals($month());
    assert_eq([2, 2.0, 2.0, 1.0], [$t['absent'], $t['cut']['absent'], $t['cut']['late'], $t['cut']['penalty']], 'an absence with no deduction is no absence');
    assert_eq(['80.00', '180.00'], [$slip()['absence_deduction'], $slip()['late_deduction']], 'the draft follows');
    assert_eq('Tampering with the attendance on 18 Feb 2025: One day deducted', MonthAdjustment::text(DB::one('SELECT * FROM attendance_adjustments WHERE id = ?', [$tamper])));
    assert_throws(static fn () => $change(['date' => '2025-02-05', 'cut_days' => '0']), DomainException::class, 'already the deduction');
    assert_throws(static fn () => $change(['date' => '2025-02-19', 'cut_days' => '1']), DomainException::class, 'Nothing is deducted');
    assert_throws(static fn () => $change(['date' => '2025-03-02', 'cut_days' => '1']), DomainException::class, 'day of this month');
    assert_throws(static fn () => $change(['date' => '2025-02-19', 'penalty_days' => '1', 'penalty_kind' => 'nosuch']), DomainException::class, 'Choose the violation');
    assert_throws(static fn () => $change(['date' => '2025-02-19', 'penalty_days' => '40', 'penalty_kind' => 'other']), DomainException::class, 'how many days');
    MonthAdjustment::cancel($none, $hr);
    MonthAdjustment::cancel($tamper, $hr);
    $t = AttendanceEngine::totals($month());
    assert_eq([0.5, 0.0], [$t['day_cuts']['2025-02-05'], $t['cut']['penalty']]);

    // days off the month's absences: the dearest go first
    DB::run('DELETE FROM attendance_adjustments WHERE employee_id = ?', [$id]);
    MonthAdjustment::add($id, '2025-02', ['absent_days' => '1.5'], 'half of it was leave', $hr);
    $t = AttendanceEngine::totals($month());
    assert_eq([1.5, 2.5], [$t['absent'], $t['cut']['absent']], 'one day and half of a repeated one');
    DB::run('DELETE FROM attendance_adjustments WHERE employee_id = ?', [$id]);

    // approved requests excuse: a permission until 11:00, a mission to the end of the day, a whole-day mission, leave
    DB::insert('permission_requests', ['employee_id' => $id, 'permission_date' => '2025-02-09', 'from_time' => '09:00:00', 'to_time' => '11:00:00', 'minutes' => 120, 'kind' => 'late_arrival', 'status' => 'approved']);
    DB::insert('missions', ['employee_id' => $id, 'start_date' => '2025-02-12', 'end_date' => '2025-02-12', 'from_time' => '13:00:00', 'to_time' => '17:00:00', 'destination' => 'Bank', 'status' => 'approved']);
    DB::insert('missions', ['employee_id' => $id, 'start_date' => '2025-02-06', 'end_date' => '2025-02-06', 'destination' => 'Court', 'status' => 'approved']);
    $t = AttendanceEngine::totals($month());
    assert_eq([], array_intersect_key($t['day_cuts'], array_flip(['2025-02-09', '2025-02-12', '2025-02-06'])));

    // today, before the end of the shift: a second punch is a break, not leaving early
    $long = DB::insert('shifts', ['name' => 'All day', 'start_time' => '00:01:00', 'end_time' => '23:59:00', 'grace_minutes' => 15, 'weekend_days' => '']);
    $now = DB::insert('employees', ['code' => 'POL-5', 'first_name' => 'Still', 'last_name' => 'Here', 'hire_date' => '2025-02-01', 'shift_id' => $long]);
    foreach (['00:01:00', '00:10:00'] as $time) {
        DB::insert('attendance_logs', ['employee_id' => $now, 'punch_time' => today() . " $time", 'source' => 'manual']);
    }
    $day = AttendanceEngine::compute(today(), today(), ['employee_id' => $now])[$now]['days'][today()];
    assert_eq([0, 0.0], [$day['early'], $day['cut']['early']]);
    DB::run('DELETE FROM employees WHERE id = ?', [$now]);
    DB::run('DELETE FROM shifts WHERE id = ?', [$long]);

    // by the minute again: only the missing punch stays in days
    Settings::set('late_mode', 'minutes');
    $t = AttendanceEngine::totals($month());
    assert_eq([0.0, 0.0, 0.5, 16 + 30 + 31 + 15 + 16.0], [$t['cut']['late'], $t['cut']['early'], $t['cut']['missing'], $t['cut_minutes']]);

    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    minute_rules();
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
});

test('attendance policy: the salary example of the company, 1000 + 200 with absences and overtime days; the net pay is never below zero', function () use ($policy) {
    foreach (['absence_deduction_rate' => '1', 'absence_repeat_from' => '0'] + $policy as $k => $v) { // every absence a day, as on their paper
        Settings::set($k, $v);
    }
    $net = static function (array $absent, array $fridays) use (&$slip): string {
        $id = DB::insert('employees', ['code' => 'POL-2', 'first_name' => 'Salma', 'last_name' => 'Sum', 'hire_date' => '2025-02-01', 'base_salary' => 1000, 'allowances' => 200]);
        for ($d = 1; $d <= 28; $d++) {
            $date = sprintf('2025-02-%02d', $d);
            $off = in_array((int) gmdate('w', wall_ts("$date 00:00:00")), [5, 6], true);
            if ($off ? in_array($d, $fridays, true) : !in_array($d, $absent, true)) {
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date 09:00:00", 'source' => 'manual']);
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date 17:00:00", 'source' => 'manual']);
            }
        }
        $run = PayrollService::generate('2025-02', null);
        $slip = DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]);
        PayrollService::retotal((int) $slip['id']);
        assert_eq($slip['net_pay'], DB::val('SELECT net_pay FROM payslips WHERE id = ?', [$slip['id']]), 'the same after an edit');
        DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
        DB::run('DELETE FROM employees WHERE id = ?', [$id]);
        return $slip['net_pay'];
    };
    assert_eq('1120.00', $net([2, 3, 4, 5, 6], [1, 7, 8]), '5 days absent (200) and 3 overtime days (120)');
    assert_eq('1280.00', $net([2, 3, 4], [1, 7, 8, 14, 15]), '3 days absent (120) and 5 overtime days (200)');
    Settings::set('absence_repeat_from', '2');
    assert_eq('0.00', $net(range(1, 28), []), 'absent all month');
    assert_true((float) $slip['total_deductions'] > 1200, 'the deductions stay as they are');
    minute_rules();
});

test('attendance policy: permissions are 2 a month of 2 hours at most each', function () use ($policy, $deptId) {
    foreach ($policy as $k => $v) {
        Settings::set($k, $v);
    }
    $id = DB::insert('employees', ['code' => 'POL-3', 'first_name' => 'Per', 'last_name' => 'Mission', 'hire_date' => '2025-01-01', 'department_id' => $deptId]);
    $ask = static fn (string $date, string $from, string $to) => RequestService::createPermission($id, $date, $from, $to, 'during_day', null);
    assert_throws(static fn () => $ask('2025-05-05', '10:00', '12:30'), DomainException::class, '2 hours at most');
    $ask('2025-05-05', '10:00', '12:00');
    $ask('2025-05-06', '10:00', '11:00');
    assert_throws(static fn () => $ask('2025-05-07', '10:00', '11:00'), DomainException::class, '2 permissions per month');
    $ask('2025-06-03', '10:00', '12:00'); // the hour left in May is not carried over
    $ask('2025-06-04', '10:00', '12:00');
    assert_throws(static fn () => $ask('2025-06-05', '10:00', '11:00'), DomainException::class, '2 permissions per month');
    minute_rules();
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
});

test('upgrade: version 37 brings the attendance policy, the 8:00 shift and the drafts up to date; an approved month keeps its numbers', function () use ($policy) {
    $intl = DB::all("SELECT id FROM shifts WHERE start_time = '08:00:00' AND end_time = '16:00:00'");
    assert_eq(1, count($intl), 'made with the first shift');
    DB::run('DELETE FROM shifts WHERE id = ?', [$intl[0]['id']]);
    $id = DB::insert('employees', ['code' => 'POL-4', 'first_name' => 'Up', 'last_name' => 'Grade', 'hire_date' => '2023-02-01', 'base_salary' => 3000, 'allowances' => 600]);
    $runs = ['draft' => PayrollService::generate('2023-02', null), 'finalized' => PayrollService::generate('2023-03', null)];
    DB::update('payroll_runs', ['status' => 'finalized'], 'id = ?', [$runs['finalized']]);
    foreach (['ALTER TABLE shifts DROP COLUMN late_rules', 'ALTER TABLE payslips DROP COLUMN cuts', 'ALTER TABLE attendance_adjustments DROP COLUMN cut_days, DROP COLUMN penalty_days, DROP COLUMN penalty_kind'] as $sql) {
        DB::run($sql);
    }
    foreach ([1, 2] as $time) { // the second time finds everything there
        Settings::set('schema_version', '36');
        Installer::migrate();
        Settings::flush();
        assert_eq($policy, array_intersect_key(Settings::all(), $policy) + [], "the policy's values, time $time");
        assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM shifts WHERE start_time = '08:00:00' AND end_time = '16:00:00'"));
    }
    $rate = static fn (string $run) => DB::val('SELECT daily_rate FROM payslips WHERE run_id = ? AND employee_id = ?', [$runs[$run], $id]);
    assert_eq(['120.0000', '100.0000'], [$rate('draft'), $rate('finalized')], 'the allowances count in the draft only');
    minute_rules();
    DB::run('DELETE FROM payroll_runs WHERE id IN (?, ?)', array_values($runs));
    DB::run('DELETE FROM payslips WHERE employee_id = ?', [$id]); // the drafts of other tests were worked out with them
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
});

test('upgrade: version 41 makes the first absence a day instead of a day and a quarter, unless HR set another number', function () {
    $id = DB::insert('employees', ['code' => 'ABS-0', 'first_name' => 'Ab', 'last_name' => 'Sent', 'hire_date' => '2023-02-01', 'base_salary' => 1200]);
    Settings::set('absence_deduction_rate', '1.25');
    $run = PayrollService::generate('2023-02', null);
    $cost = static fn () => (float) DB::val('SELECT absence_deduction FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]);
    $days = (float) DB::val('SELECT absent_days FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]);
    assert_eq($days * 50, $cost(), 'a day and a quarter each');
    $upgrade = static function (): string {
        Settings::set('schema_version', '40');
        Installer::migrate();
        return (string) Settings::get('absence_deduction_rate');
    };
    assert_eq(['1', $days * 40], [$upgrade(), $cost()], 'the draft is worked out again');
    Settings::set('absence_deduction_rate', '2');
    assert_eq('2', $upgrade());
    minute_rules();
    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    DB::run('DELETE FROM payslips WHERE employee_id = ?', [$id]); // the drafts of other tests were worked out with them
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
});

test('permissions stop at a number of hours a month and missions have no limit, until Settings say otherwise', function () use ($deptId) {
    assert_eq(['4', '0'], [Settings::DEFAULTS['permission_max_hours_month'], Settings::DEFAULTS['mission_max_hours_month']]);
    $id = DB::insert('employees', ['code' => 'LIM-1', 'first_name' => 'Lina', 'last_name' => 'Limit', 'hire_date' => '2025-01-01', 'department_id' => $deptId]);
    $old = [Settings::get('permission_max_hours_month'), Settings::get('mission_max_hours_month')];
    Settings::set('permission_max_hours_month', '2');
    RequestService::createPermission($id, '2025-05-05', '10:00', '11:30', 'during_day', null);
    assert_throws(static fn () => RequestService::createPermission($id, '2025-05-06', '10:00', '11:00', 'during_day', null), DomainException::class, '0:30 left');
    RequestService::createPermission($id, '2025-05-06', '10:00', '10:30', 'during_day', null);
    RequestService::createPermission($id, '2025-06-03', '10:00', '12:00', 'during_day', null); // a new month
    // missions: a whole week and more, no limit
    $mission = static fn (string $from, string $to, ?string $a = null, ?string $b = null) => RequestService::createMission($id, $from, $to, $a, $b, 'Client', null);
    $mission('2025-05-11', '2025-05-29');
    assert_eq(15 * 480, RequestService::missionMinutes($id, '2025-05'), '15 working days');
    // with a limit of 20 hours: two whole days and four hours
    Settings::set('mission_max_hours_month', '20');
    $first = $mission('2025-07-31', '2025-08-04'); // Thursday; then Sunday and Monday of August
    assert_eq([480, 960], [RequestService::missionMinutes($id, '2025-07'), RequestService::missionMinutes($id, '2025-08')]);
    assert_throws(static fn () => $mission('2025-08-05', '2025-08-05'), DomainException::class, '20 hours of missions per month (4:00 left)');
    $mission('2025-08-05', '2025-08-05', '10:00', '14:00');
    assert_throws(static fn () => $mission('2025-08-06', '2025-08-06', '10:00', '10:30'), DomainException::class, '0:00 left');
    DB::update('missions', ['status' => 'rejected'], 'id = ?', [$first]);
    $mission('2025-08-06', '2025-08-06');
    Settings::set('permission_max_hours_month', (string) $old[0]);
    Settings::set('mission_max_hours_month', (string) $old[1]);
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
});

// ================================================================= the 12-hour clock
test('times are shown on the 12-hour clock; what is stored, typed and exported stays readable', function () {
    App\Core\Lang::using('en', function (): void {
        assert_eq(['12:00 AM', '12:05 AM', '9:00 AM', '12:00 PM', '1:30 PM', '11:59 PM'], array_map('time12', ['00:00', '00:05', '09:00:00', '12:00', '13:30:59', '23:59']));
        assert_eq(['1:30:59 PM', '9:00 AM – 5:00 PM', '10:00 PM – 6:00 AM', ''], [time12('13:30:59', true), time_range('09:00:00', '17:00:00'), time_range('22:00', '06:00'), time12(null)]);
        assert_eq(['5:05 PM', '—', '2026-12-22 5:05 PM', '22 Dec 2026 5:05 PM'], [fmt_time('2026-12-22 17:05:09'), fmt_time(null), fmt_stamp('2026-12-22 17:05:09'), fmt_moment('2026-12-22 17:05:09')]);
        // hours kept with notifications before and after this change
        assert_eq(['11:00 AM – 3:00 PM', 'whole day'], [times12('11:00–15:00'), times12('whole day')]);
        assert_eq('Late arrival · 22 Dec 2026 · 9:00 AM – 1:30 PM', App\Services\Notifier::text(['kind' => 'request_waiting', 'request_type' => 'permission', 'request_id' => 1,
            'data' => json_encode(['detail' => 'late_arrival', 'start' => '2026-12-22', 'from' => '09:00', 'to' => '13:30'])])['body']);
    });
    App\Core\Lang::using('ar', function (): void {
        assert_eq(["\u{200F}9:00 ص – \u{200F}5:00 م", '7:30'], [time_range('09:00', '17:00'), fmt_minutes(450)], 'a length of time is not a time of day');
        assert_eq('17:05:00', Importer::parseTime(time12('17:05')), 'copied from a page');
        // Excel gets AM / PM in every language, and the import reads it back
        assert_eq(['9:05 AM', '9:05 AM', '', '2026-12-22 5:05:09 PM'], [excel_time('09:05:00'), excel_time('2026-12-22 09:05:30'), excel_time(null), excel_time('2026-12-22 17:05:09', true)]);
        assert_eq(['17:05:00', '2026-12-22 17:05:09'], [Importer::parseTime(excel_time('17:05')), Importer::parseDateTime(excel_time('2026-12-22 17:05:09', true))]);
    });
});

// ================================================================= holidays per department & leave waiting period
test('a holiday can exclude departments that work normally', function () use ($deptId, $emp) {
    $ops = DB::insert('departments', ['name' => 'Operations']);
    $guard = DB::insert('employees', ['code' => 'OPS1', 'first_name' => 'Ops', 'last_name' => 'Guard', 'hire_date' => '2025-01-01', 'department_id' => $ops]);
    $hid = DB::insert('holidays', ['holiday_date' => '2025-03-13', 'name' => 'Partial holiday']);
    DB::insert('holiday_departments', ['holiday_id' => $hid, 'department_id' => $ops]);
    $data = AttendanceEngine::compute('2025-03-13', '2025-03-13');
    assert_eq('holiday', $data[$emp]['days']['2025-03-13']['status']);   // QA department is off
    assert_eq('absent', $data[$guard]['days']['2025-03-13']['status']);  // Operations works normally
    assert_eq(1.0, (float) LeaveService::workingDays($guard, '2025-03-13', '2025-03-13'));
    assert_eq(0.0, (float) LeaveService::workingDays($emp, '2025-03-13', '2025-03-13'));

    // a team can work normally too, whatever its department; the teams inside it come in with it
    $bank = DB::insert('companies', ['name' => 'Holiday Bank', 'kind' => 'bank']);
    $active = DB::insert('teams', ['company_id' => $bank, 'name' => 'Holiday Active']);
    $pil = DB::insert('teams', ['company_id' => $bank, 'parent_id' => $active, 'name' => 'Holiday PIL']);
    $other = DB::insert('teams', ['company_id' => $bank, 'name' => 'Holiday Off']);
    $mk = static fn (string $code, int $team) => DB::insert('employees', ['code' => $code, 'first_name' => 'Hol', 'last_name' => $code, 'hire_date' => '2025-01-01', 'department_id' => $deptId, 'company_id' => $bank, 'team_id' => $team]);
    [$inActive, $inPil, $inOther] = [$mk('HOL-A', $active), $mk('HOL-P', $pil), $mk('HOL-O', $other)];
    DB::insert('holiday_teams', ['holiday_id' => $hid, 'team_id' => $active]);
    $data = AttendanceEngine::compute('2025-03-13', '2025-03-13');
    $status = static fn (int $e) => $data[$e]['days']['2025-03-13']['status'];
    assert_eq(['absent', 'absent', 'holiday', 'holiday'], [$status($inActive), $status($inPil), $status($inOther), $status($emp)], 'the team and the team inside it work; others are off');
    assert_eq([1.0, 0.0], [(float) LeaveService::workingDays($inPil, '2025-03-13', '2025-03-13'), (float) LeaveService::workingDays($inOther, '2025-03-13', '2025-03-13')]);
    DB::run('DELETE FROM teams WHERE id = ?', [$active]); // deleting the team drops it from the holiday
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM holiday_teams WHERE holiday_id = ?', [$hid]));
});

test('leave types with a waiting period open after N months of service', function () use ($deptId, $annual) {
    DB::update('leave_types', ['waiting_months' => 3], 'id = ?', [$annual]);
    $new = DB::insert('employees', ['code' => 'NEW1', 'first_name' => 'New', 'last_name' => 'Joiner', 'hire_date' => '2025-02-10', 'department_id' => $deptId]);
    assert_throws(fn () => LeaveService::create($new, $annual, '2025-04-14', '2025-04-15', ''), DomainException::class, 'after 3 months');
    $id = LeaveService::create($new, $annual, '2025-05-12', '2025-05-12', '');
    assert_true($id > 0);
    $b = array_values(array_filter(LeaveService::balances($new, '2025-12-31'), fn ($b) => (int) $b['type']['id'] === $annual))[0];
    assert_eq('2025-05-10', $b['available_from']);
    DB::update('leave_types', ['waiting_months' => 0], 'id = ?', [$annual]);
});

// ================================================================= Excel
test('xlsx written by the app reads back (Arabic text, numbers, leading zeros)', function () {
    $file = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
    file_put_contents($file, Xlsx::write([
        ['name' => 'الموظفين', 'headers' => ['الكود', 'الاسم', 'الراتب', 'الهاتف'], 'rows' => [['E1', 'أحمد حسن', '24000.50', '01012345678'], ['E2', 'Mona & <Co>', 9000, '']]],
        ['name' => 'Second', 'headers' => ['A'], 'rows' => [['x']]],
    ], true));
    $rows = Xlsx::read($file, 'test.xlsx');
    unlink($file);
    assert_eq(['الكود', 'الاسم', 'الراتب', 'الهاتف'], $rows[0]);
    assert_eq(['E1', 'أحمد حسن', '24000.5', '01012345678'], $rows[1]);
    assert_eq(['E2', 'Mona & <Co>', '9000'], $rows[2]);
});

test('xlsx without PHP\'s zip extension: the built-in zip reads and writes the same files', function () {
    $sheets = [
        ['name' => 'الموظفين', 'headers' => ['الكود', 'الاسم', 'الراتب'], 'rows' => [['E1', 'أحمد حسن', '24000.50'], ['007', 'Mona & <Co>', 9000]]],
        ['name' => 'Second', 'headers' => ['A'], 'rows' => [['x']]],
    ];
    $expected = [['الكود', 'الاسم', 'الراتب'], ['E1', 'أحمد حسن', '24000.5'], ['007', 'Mona & <Co>', '9000']];
    $file = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
    try {
        Xlsx::$nativeZip = false;
        assert_true(Xlsx::available());
        file_put_contents($file, Xlsx::write($sheets, true));
        assert_eq($expected, Xlsx::read($file, 'test.xlsx'));
        if (class_exists(ZipArchive::class)) {
            Xlsx::$nativeZip = true;                       // the built-in file opens with PHP's zip extension too
            assert_eq($expected, Xlsx::read($file, 'test.xlsx'));
            file_put_contents($file, Xlsx::write($sheets, true));
            Xlsx::$nativeZip = false;                      // and a file from the extension opens with the built-in reader
            assert_eq($expected, Xlsx::read($file, 'test.xlsx'));
        }
        file_put_contents($file, substr((string) file_get_contents($file), 0, 300)); // cut short: refused, not half read
        assert_throws(fn () => Xlsx::read($file, 'test.xlsx'), RuntimeException::class, 'not a valid Excel');
    } finally {
        Xlsx::$nativeZip = true;
        unlink($file);
    }
});

test('import: invisible marks, harakat, over-long values and refused rows never break the whole sheet', function () {
    $dept = (int) DB::val("SELECT id FROM departments WHERE name = 'التحصيل'") ?: DB::insert('departments', ['name' => 'التحصيل']);
    $rows = [
        ['الكود', 'الاسم', 'القسم', 'الموبايل', 'الوظيفة'],
        ["MK1\u{200F}", "Rami\u{00A0}Fawzy", "التحصيل\u{200F}", '0100', 'Collector'],  // right-to-left mark, no-break space
        ['MK2', 'Hala Adel', 'التَّحصيل', '0101', 'Collector'],                          // harakat
        ['MK3', str_repeat('عبد الرحمن ', 9), 'التحصيل', str_repeat('0100 / ', 9), 'Collector'], // 90-letter name, 60-letter phone
        ['MK4', 'Long Title', 'التحصيل', '0102', str_repeat('x', 20)],
    ];
    // the database refuses one row (job title column made tiny for this test): only that row is skipped
    DB::run('ALTER TABLE employees MODIFY job_title VARCHAR(12) NULL');
    try {
        $r = Importer::employees($rows);
    } finally {
        DB::run('ALTER TABLE employees MODIFY job_title VARCHAR(120) NULL');
    }
    assert_eq(3, $r['created']);
    assert_eq(1, $r['skipped']);
    assert_eq(5, $r['errors'][0]['row']);
    assert_true(str_contains($r['errors'][0]['message'], 'job_title'), $r['errors'][0]['message']);
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM departments WHERE name LIKE '%حصيل%'")); // no second "التحصيل"
    $e = DB::one("SELECT code, first_name, last_name, department_id FROM employees WHERE code = 'MK1'");
    assert_eq(['MK1', 'Rami', 'Fawzy', $dept], [$e['code'], $e['first_name'], $e['last_name'], (int) $e['department_id']]);
    assert_eq($dept, (int) DB::val("SELECT department_id FROM employees WHERE code = 'MK2'"));
    $long = DB::one("SELECT first_name, last_name, phone FROM employees WHERE code = 'MK3'");
    assert_eq(80, mb_strlen($long['last_name']));
    assert_eq(40, mb_strlen($long['phone']));
    // attendance: a code typed in small letters finds the employee
    $a = Importer::attendance([['Code', 'Date', 'Time'], ['mk1', '2025-03-03', '08:55']], null);
    assert_eq([1, []], [$a['created'], $a['errors']]);
    DB::run("DELETE FROM attendance_logs WHERE employee_id IN (SELECT id FROM employees WHERE code LIKE 'MK_')");
    DB::run("DELETE FROM employees WHERE code LIKE 'MK_'");
});

test('date and time parsing for imports', function () {
    assert_eq('2025-03-15', Importer::parseDate('15/03/2025'));
    assert_eq('2025-03-15', Importer::parseDate('2025-03-15'));
    assert_eq('2025-12-02', Importer::parseDate('٠٢/١٢/٢٠٢٥'));
    assert_eq('2025-03-15', Importer::parseDate('03/15/2025'));   // month/day when the day can't be a month
    assert_eq('2025-01-01', Importer::parseDate('45658'));         // Excel serial
    assert_eq(null, Importer::parseDate('31/02/2025'));
    assert_eq('17:05:00', Importer::parseTime('5:05 PM'));
    assert_eq('08:30:00', Importer::parseTime('8:30 ص'));
    assert_eq('12:00:00', Importer::parseTime('0.5'));
    assert_eq('2025-03-15 08:59:00', Importer::parseDateTime('15/03/2025 8:59'));
});

test('employee import: Arabic titles, update by code, new departments, team leaders', function () {
    $rows = [
        ['Employees list'],
        ['الكود', 'الاسم', 'القسم', 'تاريخ التعيين', 'المرتب', 'رقم البصمة', 'كود التيم ليدر'],
        ['IMP1', 'Karim Adel', 'Imports', '01/02/2025', '12,500', '901', 'IMP2'],
        ['IMP2', 'Hoda Samy', 'Imports', '2024-05-01', '20000', '902', ''],
        ['', 'No code', '', '', '', '', ''],
        ['T1', 'Test Renamed', '', '', '', '', ''],
    ];
    $r = Importer::employees($rows);
    assert_eq([2, 1, 1], [$r['created'], $r['updated'], $r['skipped']]);
    $k = DB::one('SELECT e.*, d.name AS dept FROM employees e JOIN departments d ON d.id = e.department_id WHERE code = ?', ['IMP1']);
    assert_eq(['Karim', 'Adel', 'Imports', '2025-02-01', '12500.00', '901'], [$k['first_name'], $k['last_name'], $k['dept'], $k['hire_date'], $k['base_salary'], $k['device_pin']]);
    assert_eq(DB::val("SELECT id FROM employees WHERE code = 'IMP2'"), $k['team_leader_id']);
    assert_eq(['Test', 'Renamed'], array_values(DB::one("SELECT first_name, last_name FROM employees WHERE code = 'T1'")));
});

test('attendance import: check-in / check-out columns, duplicates skipped, unknown codes reported', function () {
    $rows = [['Code', 'Date', 'Check in', 'Check out'], ['IMP1', '03/03/2025', '08:55', '17:10'], ['IMP1', '03/03/2025', '08:55', ''], ['NOPE', '03/03/2025', '09:00', '']];
    $r = Importer::attendance($rows, null);
    assert_eq([2, 2], [$r['created'], $r['skipped']]);
    assert_true(str_contains($r['errors'][0]['message'], 'NOPE'));
    $id = (int) DB::val("SELECT id FROM employees WHERE code = 'IMP1'");
    $d = AttendanceEngine::compute('2025-03-03', '2025-03-03', ['employee_id' => $id])[$id]['days']['2025-03-03'];
    assert_eq(['present', '2025-03-03 08:55:00', '2025-03-03 17:10:00'], [$d['status'], $d['in'], $d['out']]);
});

// ================================================================= documents
test('documents: PDFs are stored outside the web root, fake PDFs are refused', function () use ($emp) {
    $pdf = tempnam(sys_get_temp_dir(), 'p');
    file_put_contents($pdf, "%PDF-1.4\n%test\n");
    $id = DocumentService::store($emp, $pdf, 'id card.pdf', '', 'National ID copy', '2030-01-01', null, false);
    $doc = DB::one('SELECT * FROM employee_documents WHERE id = ?', [$id]);
    assert_eq(['id card', 'application/pdf'], [$doc['title'], $doc['mime']]);
    assert_true(is_file(DocumentService::path($doc)) && !str_contains(DocumentService::path($doc), '/public/'));
    file_put_contents($pdf, '<html><script>alert(1)</script>');
    assert_throws(fn () => DocumentService::store($emp, $pdf, 'evil.pdf', '', null, null, null, false), DomainException::class, 'Only PDF');
    DocumentService::delete($doc);
    assert_true(!is_file(DocumentService::path($doc)));
    unlink($pdf);
});

// ================================================================= sick-leave attachments
$sick = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Sick leave'");
$jpgFile = tempnam(sys_get_temp_dir(), 'j');
file_put_contents($jpgFile, "\xFF\xD8\xFF\xE0" . str_repeat('x', 64));

test('sick leave needs a photo of the medical report; HR may record it without one', function () use ($member, $sick, $hrUser) {
    assert_eq('1', (string) DB::val('SELECT requires_attachment FROM leave_types WHERE id = ?', [$sick]));
    assert_throws(fn () => LeaveService::create($member, $sick, '2025-11-03', '2025-11-03', 'flu'), DomainException::class, 'attachment');
    $id = LeaveService::create($member, $sick, '2025-11-04', '2025-11-04', 'flu', 'approved', $hrUser['id'], null, false);
    assert_eq(null, DB::val('SELECT attachment FROM leave_requests WHERE id = ?', [$id]));
});

test('sick leave: the photo is stored outside the web root; fake files are refused', function () use ($member, $sick, $jpgFile) {
    $fake = tempnam(sys_get_temp_dir(), 'f');
    file_put_contents($fake, '<?php echo 1;');
    assert_throws(fn () => LeaveService::create($member, $sick, '2025-11-05', '2025-11-05', null, attachment: ['tmp' => $fake, 'name' => 'x.jpg', 'upload' => false]), DomainException::class, 'Only PDF');
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM leave_requests WHERE employee_id = ? AND start_date = '2025-11-05'", [$member]));
    unlink($fake);

    $id = LeaveService::create($member, $sick, '2025-11-05', '2025-11-05', null, attachment: ['tmp' => $jpgFile, 'name' => 'C:\\phone\\report.jpg', 'upload' => false]);
    $leave = DB::one('SELECT * FROM leave_requests WHERE id = ?', [$id]);
    assert_eq(['report.jpg', 'image/jpeg'], [$leave['attachment_name'], $leave['attachment_mime']]);
    $path = LeaveService::attachmentPath($leave);
    assert_true(is_file($path) && !str_contains($path, '/public/') && str_ends_with($path, '.jpg'));
});

test('sick leave: the photo is visible to the employee, their approvers and HR only', function () use ($member, $tl, $memberUser, $tlUser, $mgrUser, $hrUser, $userFor) {
    $leave = DB::one("SELECT * FROM leave_requests WHERE employee_id = ? AND start_date = '2025-11-05'", [$member]);
    foreach ([$memberUser, $tlUser, $mgrUser, $hrUser] as $u) {
        assert_true(LeaveService::canViewAttachment($u, $leave), 'Expected access for ' . $u['role'] . ' #' . $u['employee_id']);
    }
    $stranger = DB::insert('employees', ['code' => 'SICK-X', 'first_name' => 'Not', 'last_name' => 'Related', 'hire_date' => '2024-01-01']);
    assert_true(!LeaveService::canViewAttachment($userFor($stranger), $leave));
    assert_true(!LeaveService::canViewAttachment(['role' => 'employee', 'employee_id' => null], $leave));
});

// ================================================================= branches
test('branches: attendance filter, import creates branches, working in a branch makes nobody a team leader', function () {
    $cairo = DB::insert('branches', ['name' => 'Cairo HQ']);
    $alex = DB::insert('branches', ['name' => 'Alex']);
    $boss = DB::insert('employees', ['code' => 'BR-M', 'first_name' => 'Branch', 'last_name' => 'Boss', 'hire_date' => '2024-01-01', 'branch_id' => $alex]);
    $a = DB::insert('employees', ['code' => 'BR-A', 'first_name' => 'Alex', 'last_name' => 'Worker', 'hire_date' => '2024-01-01', 'branch_id' => $alex]);
    $c = DB::insert('employees', ['code' => 'BR-C', 'first_name' => 'Cairo', 'last_name' => 'Worker', 'hire_date' => '2024-01-01', 'branch_id' => $cairo]);

    $rows = AttendanceEngine::compute('2025-03-03', '2025-03-03', ['branch_id' => $alex]);
    assert_eq([$a, $boss], array_keys($rows)); // by name
    assert_eq('Alex', $rows[$a]['employee']['branch']);
    assert_eq([], Team::memberIds($boss)); // a branch has no manager: only team leaders and department managers have a team

    $r = Importer::employees([['Code', 'Name', 'Branch'], ['BR-I', 'Imported Person', 'Mansoura'], ['BR-J', 'Second Person', 'Mansoura'], ['BR-C', 'Cairo Worker', 'Alex']]);
    assert_eq([2, 1], [$r['created'], $r['updated']]);
    $mansoura = (int) DB::val("SELECT id FROM branches WHERE name = 'Mansoura'");
    assert_eq(2, (int) DB::val('SELECT COUNT(*) FROM employees WHERE branch_id = ?', [$mansoura]));
    assert_eq($alex, (int) DB::val("SELECT branch_id FROM employees WHERE code = 'BR-C'"));

    DB::run('DELETE FROM branches WHERE id = ?', [$alex]); // employees stay, without a branch
    assert_eq(null, DB::val('SELECT branch_id FROM employees WHERE id = ?', [$a]));
});

test('import: names match whatever the capitals and spaces, so "Zeta Bank" finds the bank saved as "zeta bank"', function () {
    $bank = DB::insert('companies', ['name' => 'zeta bank', 'kind' => 'bank']);
    $team = DB::insert('teams', ['company_id' => $bank, 'name' => 'zeta pil active']);
    $branch = DB::insert('branches', ['name' => 'Zeta Office']);
    $dept = DB::insert('departments', ['name' => 'Zeta Collection']);
    $r = Importer::employees([
        ['الكود', 'الاسم', 'الشركة / البنك', 'التيم', 'الفرع', 'القسم'],
        ['ZT-1', 'حالة اختبار', 'Zeta Bank ', 'ZETA  PIL Active', 'zeta office', 'ZETA COLLECTION'],
    ]);
    assert_eq([1, []], [$r['created'], $r['errors']]);
    $e = DB::one("SELECT company_id, team_id, branch_id, department_id FROM employees WHERE code = 'ZT-1'");
    assert_eq([$bank, $team, $branch, $dept], array_map('intval', array_values($e)));
    foreach (['companies' => 'zeta bank', 'teams' => 'zeta pil active', 'branches' => 'zeta office', 'departments' => 'zeta collection'] as $table => $name) {
        assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM $table WHERE name = ?", [$name]), "No second row in $table");
    }
});

// ================================================================= companies and banks
test('companies: two banks may have a branch with the same name; attendance and the filter follow the company', function () {
    $bankA = DB::insert('companies', ['name' => 'Test Bank', 'kind' => 'bank']);
    $bankB = DB::insert('companies', ['name' => 'Other Bank', 'kind' => 'bank']);
    $a = DB::insert('branches', ['company_id' => $bankA, 'name' => 'Maadi']);
    $b = DB::insert('branches', ['company_id' => $bankB, 'name' => 'Maadi']);
    assert_throws(fn () => DB::insert('branches', ['company_id' => $bankA, 'name' => 'Maadi']), PDOException::class);
    $x = DB::insert('employees', ['code' => 'CO-X', 'first_name' => 'Bank', 'last_name' => 'A', 'hire_date' => '2024-01-01', 'company_id' => $bankA, 'branch_id' => $a]);
    $y = DB::insert('employees', ['code' => 'CO-Y', 'first_name' => 'Bank', 'last_name' => 'B', 'hire_date' => '2024-01-01', 'company_id' => $bankB, 'branch_id' => $b]);
    $rows = AttendanceEngine::compute('2025-03-03', '2025-03-03', ['company_id' => $bankA]);
    assert_eq([$x], array_keys($rows));
    assert_eq(['Test Bank', 'Maadi'], [$rows[$x]['employee']['company'], $rows[$x]['employee']['branch']]);
    assert_true(!isset(AttendanceEngine::compute('2025-03-03', '2025-03-03', ['company_id' => $bankB, 'branch_id' => $a])[$y]));

    $_GET = ['company_id' => (string) $bankA, 'branch_id' => (string) $b]; // another bank's branch is ignored
    assert_eq(['company_id' => $bankA, 'team_id' => null, 'branch_id' => null], org_filter());
    $_GET = ['company_id' => 'none', 'branch_id' => 'none'];
    assert_eq(['company_id' => 'none', 'team_id' => null, 'branch_id' => 'none'], org_filter(true));
    assert_eq(['company_id' => null, 'team_id' => null, 'branch_id' => null], org_filter());
    assert_eq([['e.company_id IS NULL', 'e.branch_id IS NULL'], []], org_where(org_filter(true)));
    $_GET = [];

    $html = branch_options(branch_list($bankA), $a);
    assert_true(str_contains($html, '<optgroup label="Test Bank">') && str_contains($html, 'data-company="' . $bankA . '" selected'));
    assert_true(!str_contains(branch_options(branch_list($bankA), ''), 'Other Bank'));
});

test('clients: the import reads a "Client" (or bank) column and puts new branches under it', function () {
    $r = Importer::employees([
        ['Code', 'Name', 'البنك', 'Branch'],
        ['CO-1', 'Import One', 'Import Bank', 'Maadi'],
        ['CO-2', 'Import Two', 'Import Bank', 'Maadi'],
        ['CO-3', 'Import Three', '', 'Maadi'],          // three banks have a "Maadi" now: ambiguous
        ['CO-4', 'Import Four', 'Import Services', 'Zamalek'],
    ]);
    assert_eq(4, $r['created']);
    assert_true(str_contains($r['errors'][0]['message'] ?? '', 'more than one client'));
    $bank = DB::one("SELECT * FROM companies WHERE name = 'Import Bank'");
    assert_eq('bank', $bank['kind']);
    assert_eq('company', DB::val("SELECT kind FROM companies WHERE name = 'Import Services'"));
    $one = DB::one("SELECT e.company_id, b.company_id AS branch_company, b.name FROM employees e JOIN branches b ON b.id = e.branch_id WHERE e.code = 'CO-1'");
    assert_eq([(string) $bank['id'], (string) $bank['id'], 'Maadi'], [(string) $one['company_id'], (string) $one['branch_company'], $one['name']]);
    assert_eq(DB::val("SELECT branch_id FROM employees WHERE code = 'CO-1'"), DB::val("SELECT branch_id FROM employees WHERE code = 'CO-2'"));
    assert_eq(null, DB::val("SELECT branch_id FROM employees WHERE code = 'CO-3'"));
    // a branch name that exists once decides the company
    $r = Importer::employees([['Code', 'Name', 'Branch'], ['CO-5', 'Import Five', 'Zamalek']]);
    assert_eq(DB::val("SELECT id FROM companies WHERE name = 'Import Services'"), DB::val("SELECT company_id FROM employees WHERE code = 'CO-5'"));
});

test('import: compound Arabic first names stay whole; a bank\'s name (CIB, QNB, "… Bank") makes a bank', function () {
    assert_eq(['منة الله', 'خالد حسن'], Importer::splitName('منة الله خالد حسن'));
    assert_eq(['عبد الله', 'مدحت راغب'], Importer::splitName('عبد الله  مدحت راغب'));
    assert_eq(['أبو بكر', 'سامي'], Importer::splitName('أبو بكر سامي'));
    assert_eq(['نور الدين', 'علي'], Importer::splitName('نور الدين علي'));
    assert_eq(['محمد', 'عبد الرحمن سليم'], Importer::splitName('محمد عبد الرحمن سليم'));
    assert_eq(['Ahmed', 'Samir Fouad'], Importer::splitName('Ahmed Samir Fouad'));
    assert_eq(['عبد الله', ''], Importer::splitName('عبد الله'));
    assert_eq(['Mona', ''], Importer::splitName('Mona'));
    assert_true(Importer::looksLikeBank('CIB') && Importer::looksLikeBank('QNB Alahli') && Importer::looksLikeBank('بنك مصر') && !Importer::looksLikeBank('Vodafone'));

    $r = Importer::employees([['كود الموظف', 'الاسم', 'البنك'], ['CN-1', 'عبد الله مدحت راغب', ''], ['CN-2', 'منة الله خالد', '']]);
    assert_eq(2, $r['created']);
    assert_eq(['عبد الله', 'مدحت راغب'], array_values(DB::one("SELECT first_name, last_name FROM employees WHERE code = 'CN-1'")));
    Importer::employees([['Code', 'Name', 'Company'], ['CN-3', 'Kind Test', 'Kind Services'], ['CN-4', 'Kind Test', 'QNB Kind']]);
    assert_eq(['company', 'bank'], [DB::val("SELECT kind FROM companies WHERE name = 'Kind Services'"), DB::val("SELECT kind FROM companies WHERE name = 'QNB Kind'")]);
});

test('migration is safe to run again', function () {
    Installer::migrate();
    minute_rules();
    Installer::migrate();
    minute_rules();
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
});




// ================================================================= my team
test('team: a team leader sees their direct reports, a department manager the whole department', function () use ($tl, $mgr, $member, $emp, $tlUser, $mgrUser, $hrUser, $wfDept) {
    $quit = DB::insert('employees', ['code' => 'WF-OLD', 'first_name' => 'Left', 'last_name' => 'Company', 'team_leader_id' => $tl, 'department_id' => $wfDept, 'status' => 'inactive']);
    assert_eq([$member], Team::memberIds($tl));
    $mgrTeam = Team::memberIds($mgr);
    sort($mgrTeam);
    $expected = [$tl, $member];
    sort($expected);
    assert_eq($expected, $mgrTeam);                 // everyone active in the managed department, not the manager
    assert_eq([], Team::memberIds($member));
    assert_true(Team::canView($tlUser, $member));
    assert_true(!Team::canView($tlUser, $mgr));     // not a direct report
    assert_true(!Team::canView($tlUser, $quit));    // inactive
    assert_true(!Team::canView($tlUser, $emp));     // another department
    assert_true(Team::canView($mgrUser, $tl));
    assert_true(Team::canView($hrUser, $emp));      // HR sees everyone
    $days = AttendanceEngine::compute('2025-03-03', '2025-03-03', ['employee_ids' => Team::memberIds($tl)]);
    assert_eq([$member], array_keys($days));
    assert_eq([], AttendanceEngine::compute('2025-03-03', '2025-03-03', ['employee_ids' => []]));
});

// ================================================================= in-app notifications (the bell)
test('in-app notifications: each approver gets a message when the request reaches them, then the employee', function () use ($member, $annual, $tlUser, $mgrUser, $hrUser, $memberUser) {
    DB::run('DELETE FROM notifications');
    $id = LeaveService::create($member, $annual, '2025-08-04', '2025-08-04', 'wedding');
    assert_eq([1, 0, 0], [Notifier::unreadCount($tlUser['id']), Notifier::unreadCount($mgrUser['id']), Notifier::unreadCount($hrUser['id'])]);
    $n = Notifier::latest($tlUser['id'])[0];
    assert_eq('New leave request from Team Member', $n['title']);
    assert_true(str_contains($n['body'], 'Annual leave') && str_contains($n['body'], 'Team leader'));
    assert_eq('/approvals', $n['url']);
    Workflow::act('leave', $id, $tlUser, true);
    assert_eq(1, Notifier::unreadCount($mgrUser['id']));
    Workflow::act('leave', $id, $mgrUser, true);
    assert_eq(1, Notifier::unreadCount($hrUser['id']));
    Workflow::act('leave', $id, $hrUser, false, 'busy month');
    $mine = Notifier::latest($memberUser['id'])[0];
    assert_eq(['Your leave request was rejected', '/me/leaves'], [$mine['title'], $mine['url']]);
    assert_true(str_contains($mine['body'], 'busy month'));
    assert_eq(1, Notifier::unreadCount($memberUser['id']));
    // The text follows the reader's language
    $ar = App\Core\Lang::using('ar', fn () => Notifier::text($n));
    assert_true(str_contains($ar['title'], 'طلب إجازة جديد') && str_contains($ar['body'], 'التيم ليدر'));
    // No email is sent while email is hidden
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM email_queue'));
});

test('in-app notifications are not sent to the requester themselves', function () use ($tl, $tlUser, $mgrUser) {
    DB::run('DELETE FROM notifications');
    RequestService::createPermission($tl, '2025-08-05', '15:00', '16:00', 'early_leave', null); // team leader → manager → HR
    assert_eq([0, 1], [Notifier::unreadCount($tlUser['id']), Notifier::unreadCount($mgrUser['id'])]);
});

// ================================================================= email notifications
$smtpOut = tempnam(sys_get_temp_dir(), 'smtp');
$smtp = start_fake_smtp($smtpOut, 'PLAIN LOGIN');
foreach ([
    'mail_enabled' => '1', 'mail_driver' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $smtp['port'],
    'smtp_encryption' => 'none', 'smtp_username' => 'hr@test.co', 'smtp_password' => 'secret', 'mail_from_address' => 'hr@test.co',
    'mail_from_name' => 'Test HR', 'mail_language' => 'en', 'hr_notify_emails' => 'hr1@test.co, hr2@test.co', 'mail_decision_mode' => 'auto',
] as $k => $v) {
    Settings::set($k, $v);
}
DB::update('employees', ['email' => 'tl@test.co'], 'id = ?', [$tl]);
DB::update('employees', ['email' => 'mgr@test.co'], 'id = ?', [$mgr]);
DB::update('employees', ['email' => 'member@test.co'], 'id = ?', [$member]);

test('notifications: each approver is emailed when the request reaches them, then the employee', function () use ($member, $annual, $tlUser, $mgrUser, $hrUser) {
    DB::run('DELETE FROM email_queue');
    $to = fn () => array_column(DB::all('SELECT to_email FROM email_queue ORDER BY id'), 'to_email');
    $id = LeaveService::create($member, $annual, '2025-07-07', '2025-07-08', 'summer');
    assert_eq(['tl@test.co'], $to());
    assert_true(str_contains(DB::val('SELECT subject FROM email_queue ORDER BY id DESC LIMIT 1'), 'New leave request from Team Member'));
    Workflow::act('leave', $id, $tlUser, true);
    assert_eq(['tl@test.co', 'mgr@test.co'], $to());
    Workflow::act('leave', $id, $mgrUser, true);
    assert_eq(['tl@test.co', 'mgr@test.co', 'hr1@test.co', 'hr2@test.co'], $to());
    Workflow::act('leave', $id, $hrUser, true, 'enjoy');
    $last = DB::one('SELECT * FROM email_queue ORDER BY id DESC LIMIT 1');
    assert_eq('member@test.co', $last['to_email']);
    assert_true(str_contains($last['subject'], 'was approved'));
    assert_true(str_contains($last['body_html'], '✓ HR (enjoy)'));
    assert_true(str_contains($last['body_text'], 'summer'));
});

test('notifications: nothing is queued when email is off or the approver has no email', function () use ($member, $tl) {
    DB::run('DELETE FROM email_queue');
    Settings::set('mail_enabled', '0');
    RequestService::createPermission($member, '2025-07-09', '09:00', '10:00', 'late_arrival', null);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM email_queue'));
    Settings::set('mail_enabled', '1');
    DB::update('employees', ['email' => null], 'id = ?', [$tl]);
    RequestService::createPermission($member, '2025-07-10', '09:00', '10:00', 'late_arrival', null);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM email_queue'));
    DB::update('employees', ['email' => 'tl@test.co'], 'id = ?', [$tl]);
});

test('emails in Arabic are right-to-left with an encoded subject', function () use ($member) {
    DB::run('DELETE FROM email_queue');
    Settings::set('mail_language', 'ar');
    RequestService::createMission($member, '2025-07-14', '2025-07-14', null, null, 'الإسكندرية', 'تسليم');
    $m = DB::one('SELECT * FROM email_queue ORDER BY id DESC LIMIT 1');
    assert_true(str_contains($m['subject'], 'طلب مأمورية جديد'));
    assert_true(str_contains($m['body_html'], 'dir="rtl"') && str_contains($m['body_html'], 'الإسكندرية'));
    Settings::set('mail_language', 'en');
    $mime = Mailer::message($m, 'hr@test.co', 'شركة', true);
    assert_true(str_contains($mime, 'Subject: =?UTF-8?B?' . base64_encode($m['subject']) . '?='));
});

test('queued emails are delivered over SMTP (AUTH PLAIN) and marked sent', function () use ($smtpOut) {
    $r = Mailer::processQueue();
    assert_eq(['sent' => 1, 'failed' => 0], $r);
    assert_eq('sent', DB::val('SELECT status FROM email_queue ORDER BY id DESC LIMIT 1'));
    $log = (string) file_get_contents($smtpOut);
    assert_true(str_contains($log, 'C: AUTH PLAIN ' . base64_encode("\0hr@test.co\0secret")));
    assert_true(str_contains($log, 'C: MAIL FROM:<hr@test.co>') && str_contains($log, 'C: RCPT TO:<tl@test.co>'));
    assert_true(str_contains($log, 'Content-Type: multipart/alternative') && str_contains($log, 'C: QUIT'));
});

test('SMTP: AUTH LOGIN fallback, dot-stuffing, and a refused recipient fails without blocking others', function () use ($smtp) {
    $out = tempnam(sys_get_temp_dir(), 'smtp');
    $login = start_fake_smtp($out, 'LOGIN');
    $client = new SmtpClient('127.0.0.1', $login['port'], 'none');
    $client->open('user@test.co', 'pa:ss', 'test.co');
    $client->send('user@test.co', ['a@test.co'], "Subject: x\r\n\r\nline one\r\n.starts with a dot\r\n");
    $client->close();
    $log = (string) file_get_contents($out);
    assert_true(str_contains($log, 'C: AUTH LOGIN') && str_contains($log, 'C: ' . base64_encode('pa:ss')));
    assert_true(str_contains($log, "\n..starts with a dot"));

    Settings::set('smtp_port', (string) $login['port']);
    DB::run('DELETE FROM email_queue');
    Mailer::queue('reject@test.co', null, 'One', '<p>1</p>');
    Mailer::queue('ok@test.co', 'Ok', 'Two', '<p>2</p>');
    assert_eq(['sent' => 1, 'failed' => 1], Mailer::processQueue());
    $failed = DB::one("SELECT * FROM email_queue WHERE to_email = 'reject@test.co'");
    assert_eq(['failed', 1], [$failed['status'], (int) $failed['attempts']]);
    assert_true(str_contains($failed['last_error'], '550'));
    Settings::set('smtp_port', (string) $smtp['port']);
    stop_server($login);
    unlink($out);
});

test('an unreachable mail server marks emails failed for a later retry', function () {
    DB::run('DELETE FROM email_queue');
    Settings::set('smtp_port', '1'); // nothing listens here
    Mailer::queue('x@test.co', null, 'Retry me', '<p>x</p>');
    assert_eq(['sent' => 0, 'failed' => 1], Mailer::processQueue());
    assert_true(str_contains((string) DB::val('SELECT last_error FROM email_queue'), 'Cannot connect'));
    Settings::set('mail_enabled', '0');
});
test('messages from HR: a department gets the message in the system and by email, personalised, with the attachment', function () use ($smtp, $smtpOut, $hrUser, $userFor) {
    Settings::set('smtp_port', (string) $smtp['port']);
    Settings::set('mail_enabled', '1');
    DB::run('DELETE FROM email_queue');
    $d = DB::insert('departments', ['name' => 'Msg Dept']);
    $mk = static fn (string $code, ?string $email, string $status = 'active') => DB::insert('employees', ['code' => $code, 'first_name' => 'Msg', 'last_name' => $code, 'hire_date' => '2024-01-01', 'department_id' => $d, 'email' => $email, 'status' => $status]);
    $a = $mk('MSG-A', 'msg.a@test.co');
    $b = $mk('MSG-B', 'msg.b@test.co');
    $c = $mk('MSG-C', null);                        // no email: in the system only
    $mk('MSG-OLD', 'old@test.co', 'inactive');      // left the company: not sent
    $aUser = $userFor($a);
    $pdf = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($pdf, "%PDF-1.4\n% circular\n");
    $upload = ['name' => 'circular.pdf', 'tmp_name' => $pdf, 'size' => filesize($pdf), 'error' => UPLOAD_ERR_OK];
    $r = HrMessage::send($hrUser['id'], 'Ramadan hours', "Dear {name},\nWork ends at 15:00.", 'department', [$d], $upload);
    assert_eq([3, 2], [$r['recipients'], $r['emailed']]);
    $m = DB::one('SELECT * FROM hr_messages WHERE id = ?', [$r['id']]);
    assert_true(str_contains($m['audience'], 'Msg Dept') && $m['attachment_name'] === 'circular.pdf' && is_file(Mailer::storagePath($m['attachment_path'])));
    $mails = DB::all('SELECT * FROM email_queue ORDER BY id');
    assert_eq(['msg.a@test.co', 'msg.b@test.co'], array_column($mails, 'to_email'));
    assert_true(str_contains($mails[0]['body_html'], 'Dear Msg MSG-A,') && str_contains($mails[1]['body_html'], 'Dear Msg MSG-B,'), 'each email has the employee\'s name');
    assert_true(str_contains($mails[0]['subject'], 'Ramadan hours') && str_contains((string) $mails[0]['attachments'], 'circular.pdf'));
    assert_eq(['sent' => 2, 'failed' => 0], Mailer::processQueue());
    $log = (string) file_get_contents($smtpOut);
    assert_true(str_contains($log, 'Content-Type: multipart/mixed') && str_contains($log, 'filename="circular.pdf"'), 'sent as an attachment');
    assert_true(str_contains($log, rtrim(chunk_split(base64_encode("%PDF-1.4\n% circular\n"), 76, "\r\n"))));
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'hr_message' AND url = ?", [$aUser['id'], '/me/messages/' . $r['id']]));
    assert_eq(1, HrMessage::unread($a));
    assert_eq(['Ramadan hours'], array_column(HrMessage::forEmployee($c), 'subject'), 'without an email: still in My messages');

    // a team includes the teams inside it; chosen employees; mistakes are explained
    $outer = DB::insert('teams', ['name' => 'Msg Outer']);
    $inner = DB::insert('teams', ['name' => 'Msg Inner', 'parent_id' => $outer]);
    DB::update('employees', ['team_id' => $inner], 'id = ?', [$b]);
    assert_eq([$b], array_map('intval', array_column(HrMessage::recipients('team', [$outer])[0], 'id')));
    assert_eq([$a, $c], array_map('intval', array_column(HrMessage::recipients('employees', [$a, $c])[0], 'id')));
    assert_throws(fn () => HrMessage::send($hrUser['id'], '', 'x', 'all', [], null), DomainException::class, 'subject');
    assert_throws(fn () => HrMessage::send($hrUser['id'], 'x', 'x', 'team', [], null), DomainException::class, 'Choose who');
    $exe = tempnam(sys_get_temp_dir(), 'exe');
    file_put_contents($exe, "MZ\x90\x00binary");
    assert_throws(fn () => HrMessage::send($hrUser['id'], 'x', 'x', 'employees', [$a], ['name' => 'tool.exe', 'tmp_name' => $exe, 'size' => 8, 'error' => 0]), DomainException::class, 'Attach a PDF');
    file_put_contents($exe, "PK\x03\x04word");
    $docx = HrMessage::send($hrUser['id'], 'Form', 'Fill it in.', 'employees', [$a], ['name' => 'form.docx', 'tmp_name' => $exe, 'size' => 8, 'error' => 0]);
    assert_eq('form.docx', DB::val('SELECT attachment_name FROM hr_messages WHERE id = ?', [$docx['id']]));

    // email off: the message is still delivered in the system
    Settings::set('mail_enabled', '0');
    DB::run('DELETE FROM email_queue');
    $off = HrMessage::send($hrUser['id'], 'No email', 'x', 'employees', [$a, $b], null);
    assert_eq([2, 0, 0], [$off['recipients'], $off['emailed'], (int) DB::val('SELECT COUNT(*) FROM email_queue')]);
    @unlink($pdf);
    @unlink($exe);
});

test('payslips: once payroll is final each employee is told once, by email with days (no amounts) and in the bell', function () use ($userFor) {
    Settings::set('mail_enabled', '1');
    DB::run('DELETE FROM email_queue');
    $e = DB::insert('employees', ['code' => 'SLIP-1', 'first_name' => 'Slip', 'last_name' => 'Mail', 'hire_date' => '2024-01-01', 'email' => 'slip@test.co', 'base_salary' => 12345]);
    $u = $userFor($e);
    $run = DB::insert('payroll_runs', ['period' => '2031-01', 'status' => 'draft', 'created_at' => now()]);
    $slip = DB::insert('payslips', ['run_id' => $run, 'employee_id' => $e, 'base_salary' => 12345, 'daily_rate' => 411.5, 'working_days' => 22, 'present_days' => 20, 'absent_days' => 2,
        'absence_deduction' => 823, 'total_deductions' => 823, 'net_pay' => 11522, 'gross_pay' => 12345]);
    Notifier::payslips($run);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM email_queue'), 'not before it is final');
    DB::update('payroll_runs', ['status' => 'finalized', 'finalized_at' => now()], 'id = ?', [$run]);
    Notifier::payslips($run);
    $m = DB::one('SELECT * FROM email_queue');
    assert_eq('slip@test.co', $m['to_email']);
    assert_true(str_contains($m['subject'], 'Your payslip for 2031-01 is ready') && str_contains($m['body_html'], '/payslips/' . $slip));
    assert_true(str_contains($m['body_text'], 'Absent') && str_contains($m['body_text'], '−2'), 'deductions in days');
    assert_true(!str_contains($m['body_text'], '12,345') && !str_contains($m['body_text'], '11,522') && !str_contains($m['body_text'], '823'), 'no amounts');
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'payslip_ready'", [$u['id']]));
    Notifier::payslips($run);
    assert_eq(1, (int) DB::val('SELECT COUNT(*) FROM email_queue'), 'only once');
    Settings::set('mail_payslip_mode', 'off');
    DB::update('payslips', ['emailed_at' => null], 'id = ?', [$slip]);
    Notifier::payslips($run);
    assert_eq(1, (int) DB::val('SELECT COUNT(*) FROM email_queue'), 'switched off: the bell only');
    assert_eq(2, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'payslip_ready'", [$u['id']]));
    Settings::set('mail_payslip_mode', 'auto');
    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    Settings::set('mail_enabled', '0');
});

test('attendance emails: yesterday\'s lateness and absence every morning from 08:00, last month\'s summary on the 1st, each once', function () use ($userFor) {
    Settings::set('mail_enabled', '1');
    foreach (['mail_day_late' => '', 'mail_day_absent' => '', 'attendance_mail_month' => '', 'mail_late_mode' => 'auto', 'mail_absent_mode' => 'auto', 'mail_monthly_mode' => 'auto'] as $k => $v) {
        Settings::set($k, $v);
    }
    DB::run('DELETE FROM email_queue');
    $shiftId = DB::insert('shifts', ['name' => 'Att Shift', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 10, 'weekend_days' => '5,6']);
    $mk = static fn (string $code, string $email) => DB::insert('employees', ['code' => $code, 'first_name' => 'Att', 'last_name' => $code, 'hire_date' => '2026-01-01', 'email' => $email, 'shift_id' => $shiftId]);
    $late = $mk('ATT-L', 'att.late@test.co');
    $absent = $mk('ATT-A', 'att.absent@test.co');
    $ok = $mk('ATT-OK', 'att.ok@test.co');
    $u = $userFor($late);
    $day = '2026-02-10'; // a Tuesday in the past (attendance is computed up to today)
    foreach ([[$late, "$day 09:40:00"], [$late, "$day 17:05:00"], [$ok, "$day 08:50:00"], [$ok, "$day 17:05:00"]] as [$who, $time]) {
        DB::insert('attendance_logs', ['employee_id' => $who, 'punch_time' => $time, 'source' => 'manual']);
    }
    $mine = static fn () => array_column(DB::all("SELECT to_email, subject FROM email_queue WHERE to_email LIKE 'att.%' ORDER BY to_email"), 'subject', 'to_email');

    assert_eq(null, AttendanceMail::runDue(strtotime('2026-02-11 07:30'))['day'], 'not before 08:00');
    assert_eq([], $mine());
    $r = AttendanceMail::runDue(strtotime('2026-02-11 09:15'));
    assert_eq($day, $r['day']);
    $sent = $mine();
    assert_true(str_contains($sent['att.late@test.co'] ?? '', 'You were late on'), 'late');
    assert_true(str_contains($sent['att.absent@test.co'] ?? '', 'You were absent on'), 'absent');
    assert_true(!isset($sent['att.ok@test.co']), 'on time: nothing');
    assert_true(str_contains((string) DB::val("SELECT body_text FROM email_queue WHERE to_email = 'att.late@test.co'"), '0:40'));
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'attendance_late'", [$u['id']]));
    assert_eq(null, AttendanceMail::runDue(strtotime('2026-02-11 15:00'))['day'], 'once a day');
    assert_eq(2, count($mine()));

    // absence emails switched off: the next day only lateness
    Settings::set('mail_absent_mode', 'off');
    DB::run('DELETE FROM email_queue');
    AttendanceMail::runDue(strtotime('2026-02-12 08:05'));
    assert_true(!isset($mine()['att.absent@test.co']));
    Settings::set('mail_absent_mode', 'auto');

    // the month's summary on the 1st (with the last day's daily emails), not later in the month
    DB::run('DELETE FROM email_queue');
    $r = AttendanceMail::runDue(strtotime('2026-03-01 10:00'));
    assert_eq(['2026-02-28', '2026-02'], [$r['day'], $r['month']]);
    $summary = DB::one("SELECT * FROM email_queue WHERE to_email = 'att.late@test.co' AND subject LIKE '%attendance in 2026-02%'");
    assert_true($summary !== null && str_contains($summary['body_text'], 'Late days'), 'monthly summary');
    assert_eq(null, AttendanceMail::runDue(strtotime('2026-03-02 10:00'))['month'], 'once a month');
    Settings::set('attendance_mail_month', '');
    assert_eq(null, AttendanceMail::runDue(strtotime('2026-04-10 10:00'))['month'], 'an old month is not sent mid-month');

    Settings::set('mail_enabled', '0');
    assert_eq(false, AttendanceMail::isDue(strtotime('2031-06-10 10:00')), 'email off: nothing is due');
    DB::run("DELETE FROM attendance_logs WHERE employee_id IN (?, ?, ?)", [$late, $absent, $ok]);
    DB::run("UPDATE employees SET status = 'inactive' WHERE id IN (?, ?, ?)", [$late, $absent, $ok]);
    Settings::set('mail_day_late', '2099-01-01'); // web pages in the next tests must not send attendance emails
    Settings::set('mail_day_absent', '2099-01-01');
    Settings::set('attendance_mail_month', '2099-01');
});

test('email types: automatically, after HR approves them, or not at all; at their time of day; nobody ticked = off', function () {
    Settings::set('mail_enabled', '1');
    DB::run('DELETE FROM email_queue');
    assert_eq(['auto', '', ['employee']], [EmailTypes::mode('payslip'), EmailTypes::time('payslip'), EmailTypes::to('payslip')], 'payslip defaults');
    assert_eq(['auto', '08:00', ['employee']], [EmailTypes::mode('absent'), EmailTypes::time('absent'), EmailTypes::to('absent')], 'absence defaults');
    assert_eq(['approver'], EmailTypes::to('approval'));
    Settings::set('mail_approval_mode', 'approve');
    assert_eq('auto', EmailTypes::mode('approval'), 'approval emails cannot wait for HR');
    Settings::set('mail_approval_mode', 'auto');
    Settings::set('mail_team_day_to', '');
    assert_eq('off', EmailTypes::mode('team_day'), 'nobody ticked');
    Settings::set('mail_team_day_to', 'employee,hacker');
    assert_eq(['employee'], EmailTypes::to('team_day'));
    Settings::set('mail_absent_time', '');
    assert_eq('08:00', EmailTypes::time('absent'), 'attendance always has a time');
    Settings::set('mail_absent_time', '08:00');

    // a time of day: today if it is still ahead, else tomorrow; attendance is worked out at its time and leaves at once
    Settings::set('mail_decision_time', '16:00');
    assert_eq('2026-03-02 16:00:00', EmailTypes::sendAfter('decision', strtotime('2026-03-02 09:00')));
    assert_eq('2026-03-03 16:00:00', EmailTypes::sendAfter('decision', strtotime('2026-03-02 17:00')));
    assert_eq(null, EmailTypes::sendAfter('absent', strtotime('2026-03-02 09:00')));

    // off: nothing is queued
    Settings::set('mail_decision_mode', 'off');
    assert_eq(false, Mailer::queue('off@test.co', 'Off', 'Off', '<p>x</p>', type: 'decision'));
    Settings::set('mail_decision_mode', 'auto');

    // a time: it waits for it, then the first page (or the script) sends it
    Settings::set('mail_decision_time', '06:30');
    Settings::set('mail_next_due', '');
    assert_true(Mailer::queue('timed@test.co', 'Timed', 'Timed', '<p>x</p>', type: 'decision'));
    $row = DB::one("SELECT * FROM email_queue WHERE to_email = 'timed@test.co'");
    assert_eq(['pending', 'decision', '06:30'], [$row['status'], $row['kind'], substr((string) $row['send_after'], 11, 5)]);
    assert_true($row['send_after'] > now(), 'later');
    assert_eq($row['send_after'], Settings::get('mail_next_due'), 'pages know when the next one is due');
    assert_eq(false, Mailer::isDue());
    Mailer::processQueue();
    assert_eq('pending', DB::val("SELECT status FROM email_queue WHERE to_email = 'timed@test.co'"), 'not before its time');
    $past = date('Y-m-d H:i:s', time() - 60);
    DB::update('email_queue', ['send_after' => $past], 'id = ?', [$row['id']]);
    Settings::set('mail_next_due', $past);
    assert_true(Mailer::isDue());
    Mailer::processQueue();
    assert_eq('sent', DB::val("SELECT status FROM email_queue WHERE to_email = 'timed@test.co'"));
    assert_eq('', Settings::get('mail_next_due'), 'nothing else waits');
    Settings::set('mail_decision_time', '');

    // after HR approves them: held, HR is told once in the bell, nothing leaves until someone sends them
    Settings::set('mail_payslip_mode', 'approve');
    $hr = DB::insert('users', ['username' => 'held.hr', 'password_hash' => 'x', 'role' => 'hr']);
    $plain = DB::insert('users', ['username' => 'held.plain', 'password_hash' => 'x', 'role' => 'employee']);
    Mailer::queue('held1@test.co', 'Held One', 'Payslip 1', '<p>1</p>', type: 'payslip');
    Mailer::queue('held2@test.co', 'Held Two', 'Payslip 2', '<p>2</p>', type: 'payslip');
    $ids = array_map('intval', array_column(DB::all("SELECT id FROM email_queue WHERE to_email LIKE 'held%' ORDER BY id"), 'id'));
    assert_eq(['held', 'held'], array_column(DB::all("SELECT status FROM email_queue WHERE to_email LIKE 'held%' ORDER BY id"), 'status'));
    $n = DB::all("SELECT * FROM notifications WHERE user_id = ? AND kind = 'emails_held'", [$hr]);
    assert_eq(1, count($n), 'once, not per email');
    assert_eq('Emails wait for your approval: Payslip ready', Notifier::text($n[0])['title']);
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'emails_held'", [$plain]), 'only people with the Settings page');
    Mailer::processQueue();
    assert_eq('held', DB::val('SELECT status FROM email_queue WHERE id = ?', [$ids[0]]));
    $groups = EmailTypes::held();
    assert_eq(1, count($groups));
    assert_eq(['payslip', 2], [$groups[0]['type'], count($groups[0]['emails'])]);
    assert_eq(1, EmailTypes::decide([$ids[0]], true, $hr));
    assert_eq(1, EmailTypes::decide([$ids[1]], false, $hr));
    assert_eq(0, EmailTypes::decide([$ids[1]], true, $hr), 'already decided');
    Mailer::processQueue();
    assert_eq(['sent', 'discarded'], [DB::val('SELECT status FROM email_queue WHERE id = ?', [$ids[0]]), DB::val('SELECT status FROM email_queue WHERE id = ?', [$ids[1]])]);
    assert_eq($hr, (int) DB::val('SELECT decided_by FROM email_queue WHERE id = ?', [$ids[0]]));
    // sent later in the day when the type has a time
    Settings::set('mail_payslip_time', '06:30');
    Mailer::queue('held3@test.co', 'Held Three', 'Payslip 3', '<p>3</p>', type: 'payslip');
    $three = (int) DB::val("SELECT id FROM email_queue WHERE to_email = 'held3@test.co'");
    EmailTypes::decide([$three], true, $hr);
    assert_eq('06:30', substr((string) DB::val('SELECT send_after FROM email_queue WHERE id = ?', [$three]), 11, 5));
    DB::run('DELETE FROM email_queue WHERE id = ?', [$three]);
    Settings::set('mail_next_due', '');
    foreach (['mail_payslip_mode' => 'auto', 'mail_payslip_time' => '', 'mail_team_day_to' => 'employee'] as $k => $v) {
        Settings::set($k, $v);
    }
    DB::run('DELETE FROM users WHERE id IN (?, ?)', [$hr, $plain]);
});

test('attendance emails at their own time: the employee, one list for each team leader and one for HR, as ticked', function () {
    Settings::set('mail_enabled', '1');
    foreach (['mail_day_late' => '', 'mail_day_absent' => '', 'attendance_mail_month' => '2099-01', 'mail_late_mode' => 'auto', 'mail_absent_mode' => 'auto',
        'mail_late_time' => '10:30', 'mail_absent_time' => '08:00', 'mail_late_to' => 'team_leader,hr', 'mail_absent_to' => 'employee,hr', 'late_show_free' => '1'] as $k => $v) {
        Settings::set($k, $v);
    }
    DB::run('DELETE FROM email_queue');
    $shiftId = DB::insert('shifts', ['name' => 'List Shift', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 10, 'weekend_days' => '5,6']);
    $mk = static fn (string $code, ?int $team, ?string $email) => DB::insert('employees', ['code' => $code, 'first_name' => 'List', 'last_name' => $code, 'hire_date' => '2026-01-01', 'email' => $email, 'shift_id' => $shiftId, 'team_id' => $team]);
    $leader = $mk('LST-TL', null, 'list.leader@test.co');
    $team = DB::insert('teams', ['name' => 'List crew', 'team_leader_id' => $leader]);
    $a = $mk('LST-A', $team, 'list.a@test.co');
    $b = $mk('LST-B', $team, 'list.b@test.co');
    $outsider = $mk('LST-OUT', null, 'list.out@test.co');
    $gone = $mk('LST-ABS', $team, 'list.abs@test.co');
    $userA = DB::insert('users', ['username' => 'list.a', 'password_hash' => 'x', 'role' => 'employee', 'employee_id' => $a]);
    $day = '2026-02-17'; // a Tuesday
    foreach ([[$a, '09:40'], [$a, '17:05'], [$b, '09:25'], [$b, '17:05'], [$outsider, '09:50'], [$outsider, '17:05'], [$leader, '09:05'], [$leader, '17:05']] as [$who, $t]) {
        DB::insert('attendance_logs', ['employee_id' => $who, 'punch_time' => "$day $t:00", 'source' => 'manual']);
    }
    $to = static fn (string $email) => DB::all('SELECT subject, body_text FROM email_queue WHERE to_email = ?', [$email]);

    // 09:00: absence is due (08:00), lateness is not yet (10:30)
    $r = AttendanceMail::runDue(strtotime('2026-02-18 09:00'));
    assert_eq($day, $r['day']);
    assert_true($r['absent'] >= 1 && $r['late'] === 0);
    assert_true(str_contains($to('list.abs@test.co')[0]['subject'] ?? '', 'You were absent on'), 'the employee is ticked for absence');
    $hrAbsent = $to('hr1@test.co');
    assert_eq(1, count($hrAbsent), 'one list for HR');
    assert_true(str_contains($hrAbsent[0]['subject'], 'Absent on') && str_contains($hrAbsent[0]['body_text'], 'LST-ABS') && !str_contains($hrAbsent[0]['body_text'], 'LST-A)'));
    assert_eq([], $to('list.leader@test.co'), 'the team leader is not ticked for absence');
    assert_eq([], $to('list.a@test.co'), 'lateness waits for 10:30');

    // 10:45: lateness — the team leader gets their team only, HR everyone, the employees nothing (not ticked)
    $r = AttendanceMail::runDue(strtotime('2026-02-18 10:45'));
    assert_true($r['late'] >= 3);
    $lead = $to('list.leader@test.co');
    assert_eq(1, count($lead), 'one list for the team');
    assert_true(str_contains($lead[0]['subject'], 'Late on') && str_contains($lead[0]['body_text'], 'LST-A') && str_contains($lead[0]['body_text'], 'LST-B'));
    assert_true(!str_contains($lead[0]['body_text'], 'LST-OUT'), 'not someone else\'s team');
    assert_true(str_contains($lead[0]['body_text'], '0:40') && (str_contains($lead[0]['body_text'], '9:40 AM') || str_contains($lead[0]['body_text'], '9:40 ص')));
    $hrLate = array_values(array_filter($to('hr2@test.co'), static fn ($m) => str_contains($m['subject'], 'Late on')));
    assert_eq(1, count($hrLate));
    assert_true(str_contains($hrLate[0]['body_text'], 'LST-OUT') && str_contains($hrLate[0]['body_text'], 'LST-A'));
    assert_true(!str_contains($hrLate[0]['body_text'], 'LST-TL'), 'inside the grace period: late, but nobody is written to');
    assert_eq([], $to('list.a@test.co'), 'the employee is not ticked for lateness');
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'attendance_late'", [$userA]), 'nor in the bell');
    assert_eq(null, AttendanceMail::runDue(strtotime('2026-02-18 15:00'))['day'], 'once a day');

    DB::run('DELETE FROM attendance_logs WHERE employee_id IN (?, ?, ?, ?, ?)', [$leader, $a, $b, $outsider, $gone]);
    DB::run("UPDATE employees SET status = 'inactive' WHERE id IN (?, ?, ?, ?, ?)", [$leader, $a, $b, $outsider, $gone]);
    foreach (['mail_day_late' => '2099-01-01', 'mail_day_absent' => '2099-01-01', 'mail_late_time' => '08:00', 'mail_late_to' => 'employee', 'mail_absent_to' => 'employee', 'late_show_free' => '0'] as $k => $v) {
        Settings::set($k, $v);
    }
    Settings::set('mail_enabled', '0');
});

test('upgrading: the old on / off email switches become the types\' modes', function () {
    Settings::set('schema_version', '18');
    DB::run("INSERT INTO settings (`key`, `value`) VALUES ('email_late', '0'), ('email_payslips', '1'), ('attendance_mail_day', '2031-05-05')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    Installer::migrate();
    minute_rules();
    Settings::flush();
    assert_eq(['off', 'auto', '2031-05-05', '2031-05-05'], [EmailTypes::mode('late'), EmailTypes::mode('payslip'), Settings::get('mail_day_late'), Settings::get('mail_day_absent')]);
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
    DB::run("DELETE FROM settings WHERE `key` IN ('email_late', 'email_payslips', 'attendance_mail_day', 'mail_late_mode')");
    Settings::set('mail_day_late', '2099-01-01');
    Settings::set('mail_day_absent', '2099-01-01');
    Settings::flush();
});

stop_server($smtp);
@unlink($smtpOut);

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

// ================================================================= ZKTeco terminals by IP address (port 4370, "pull")
test('ZK protocol: checksum, Comm Key scrambling and clock encoding match the reference implementation', function () {
    $sum = ZkClient::checksum(pack('v4', ZkClient::CMD_CONNECT, 0, 0, 65534));
    assert_eq('e80317fc00000000', bin2hex(pack('v4', ZkClient::CMD_CONNECT, $sum, 0, 0)));
    // over TCP: byte for byte as in recorded traffic of real terminals (0x7d, not 0x72: they hang up on that)
    assert_eq('5050827d08000000e80317fc00000000', bin2hex(ZkClient::frame(pack('v4', ZkClient::CMD_CONNECT, $sum, 0, 0))));
    assert_eq('5050827d0c0000000b0058efc5c005007e4f5300', bin2hex(ZkClient::frame((string) hex2bin('0b0058efc5c005007e4f5300'))));
    assert_eq(0xef58, ZkClient::checksum((string) hex2bin('0b000000c5c004007e4f5300')), 'its checksum');
    assert_eq('297f3265', bin2hex(ZkClient::commKey(123456, 40000)));
    assert_eq('617d327d', bin2hex(ZkClient::commKey(0, 1234)));
    assert_eq(865155310, ZkClient::encodeTime('2026-12-01 08:55:10'));
    assert_eq('2026-12-01 08:55:10', ZkClient::decodeTime(865155310));
    assert_eq(null, ZkClient::decodeTime(ZkClient::encodeTime('2026-02-30 08:00:00')));
});

$zkDir = sys_get_temp_dir() . '/sama-zk-' . getmypid();
@mkdir($zkDir);
$zkTz = date_default_timezone_get();
$fake = start_fake_zk("$zkDir/k14.json", ['serial' => 'K14ALEX01', 'name' => 'K14', 'timezone' => $zkTz,
    'users' => [
        ['uid' => 1, 'user_id' => '1', 'name' => 'T One', 'privilege' => 0, 'password' => '', 'card' => 0, 'group' => '1'],
        ['uid' => 2, 'user_id' => '9001', 'name' => 'Boss', 'privilege' => 14, 'password' => '123', 'card' => 0, 'group' => '1'],
    ],
    'attendance' => [
        ['pin' => '1', 'time' => '2025-04-01 08:57:00', 'state' => 0, 'verify' => 1],
        ['pin' => '1', 'time' => '2025-04-01 17:05:00', 'state' => 1, 'verify' => 1],
        ['pin' => '555', 'time' => '2025-04-01 09:10:00', 'state' => 0, 'verify' => 15],
    ]]);

test('ZK client: reads users and punches over TCP and UDP in every record format', function () use ($fake) {
    $expected = [['1', '2025-04-01 08:57:00', 0, 1], ['1', '2025-04-01 17:05:00', 1, 1], ['555', '2025-04-01 09:10:00', 0, 15]];
    foreach (['tcp', 'udp'] as $t) {
        foreach ([40, 16, 8] as $size) {
            fake_zk_state($fake, static fn ($s) => ['att_size' => $size] + $s);
            $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, $t, 3))->connect();
            assert_eq($t, $zk->transport());
            assert_eq(['1', '9001'], array_column($zk->users(), 'user_id'));
            $rows = array_map(static fn ($a) => [$a['pin'], $a['time'], $a['state'], $a['verify']], $zk->attendance());
            assert_eq($expected, $rows, "$t, $size-byte records");
            $zk->disconnect();
        }
    }
    // A big table comes in several blocks (and many UDP packets).
    $big = fake_zk_state($fake);
    fake_zk_state($fake, static function ($s) {
        for ($i = 0; $i < 700; $i++) {
            $s['attendance'][] = ['pin' => (string) (2000 + $i), 'time' => '2025-03-01 08:00:00', 'state' => 0, 'verify' => 1];
        }
        return ['att_size' => 40] + $s;
    });
    foreach (['udp', 'tcp'] as $t) {
        $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, $t, 3))->connect();
        assert_eq(703, count($zk->attendance()), $t);
        $zk->disconnect();
    }
    fake_zk_state($fake, static fn ($s) => ['attendance' => $big['attendance'], 'att_size' => 40] + $s);
    assert_eq(0, fake_zk_state($fake)['bad_checksums']);
});

test('ZK client: a terminal without a Comm Key that says "unauthorised" and works anyway is read; one with a key stays closed', function () use ($zkDir) {
    $t = start_fake_zk("$zkDir/says-no.json", ['says_unauthorised' => true, 'users' => [],
        'attendance' => [['pin' => '30', 'time' => '2026-12-27 09:01:00', 'state' => 0, 'verify' => 1]]]);
    try {
        foreach (['tcp', 'udp'] as $transport) {
            $zk = (new ZkClient('127.0.0.1', $t['port'], 0, $transport, 2))->connect();
            assert_eq(['30'], array_column($zk->attendance(), 'pin'), $transport);
            $zk->disconnect();
        }
        fake_zk_state($t, static fn ($s) => ['comm_key' => 4321, 'says_unauthorised' => false] + $s);
        $log = [];
        $client = (new ZkClient('127.0.0.1', $t['port'], 0, 'tcp', 2))->onLog(static function (string $l) use (&$log) {
            $log[] = $l;
        });
        assert_throws(fn () => $client->connect(), RuntimeException::class, 'wrong Comm Key');
        $sent = array_values(array_filter(array_map(static fn ($l) => preg_match('/> cmd (\d+)/', $l, $m) ? (int) $m[1] : null, $log)));
        assert_eq([ZkClient::CMD_CONNECT, ZkClient::CMD_AUTH, ZkClient::CMD_GET_VERSION, ZkClient::CMD_EXIT], $sent, 'one question, then goodbye');
        $zk = (new ZkClient('127.0.0.1', $t['port'], 4321, 'tcp', 2))->connect();
        $zk->disconnect();

        // it asks for the key and says nothing more: not "did not answer"
        fake_zk_state($t, static fn ($s) => ['mute' => [ZkClient::CMD_AUTH]] + $s);
        $dev = ['ip_address' => '10.10.10.29', 'port' => 4370, 'comm_key' => 1234];
        try {
            (new ZkClient('127.0.0.1', $t['port'], 1234, 'auto', 1))->connect();
            throw new LogicException('connected');
        } catch (RuntimeException $e) {
            $text = DevicePull::explain($e->getMessage(), $dev);
            assert_true(str_contains($text, 'answered and asked for its Comm Key, then went silent when the system sent 1234'), $text);
        }
        fake_zk_state($t, static fn ($s) => ['mute' => []] + $s);

        // the background task does not knock with a refused key every half minute, but tries a changed one at once
        $id = DB::insert('devices', ['serial_number' => 'IP-refused', 'name' => 'Refused', 'mode' => 'pull', 'ip_address' => '127.0.0.1',
            'port' => $t['port'], 'comm_key' => 0, 'transport' => 'tcp', 'approved' => 1, 'attendance_only' => 1]);
        $row = static fn () => DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
        $live = new DeviceLive($id);
        $again = static fn () => (new ReflectionProperty($live, 'retryAt'))->setValue($live, 0.0);   // the half minute is over
        try {
            $live->tick($row());
            assert_true(str_contains((string) $live->error, 'wrong Comm Key'), (string) $live->error);
            $asked = fake_zk_state($t)['commands'];
            assert_true($asked > 0);
            $again();
            $live->tick($row());
            assert_eq($asked, fake_zk_state($t)['commands'], 'left alone');
            DB::update('devices', ['comm_key' => 4321], 'id = ?', [$id]);
            $live->tick($row());
            assert_eq(null, $live->error, 'the changed key at once');
        } finally {
            $live->close();
            DB::run('DELETE FROM devices WHERE id = ?', [$id]);
        }
    } finally {
        stop_server($t);
    }
});

test('ZK client: Comm Key is checked; old UDP-only firmware without buffered reads still works', function () use ($zkDir) {
    $old = start_fake_zk("$zkDir/tx628.json", ['serial' => 'TX628CAI1', 'comm_key' => 4321, 'tcp' => false, 'legacy' => true,
        'att_size' => 8, 'user_size' => 28,
        'users' => [['uid' => 5, 'user_id' => '1', 'name' => 'Test', 'privilege' => 0, 'password' => '', 'card' => 0, 'group' => 1]],
        'attendance' => [['pin' => '1', 'time' => '2025-04-02 08:30:00', 'state' => 0, 'verify' => 1]]]);
    try {
        assert_throws(fn () => (new ZkClient('127.0.0.1', $old['port'], 1111, 'udp', 2))->connect(), RuntimeException::class, 'Comm Key');
        $zk = (new ZkClient('127.0.0.1', $old['port'], 4321, 'auto', 2))->connect();
        assert_eq('udp', $zk->transport());   // no TCP on this terminal → UDP
        assert_eq([['1', '2025-04-02 08:30:00']], array_map(static fn ($a) => [$a['pin'], $a['time']], $zk->attendance()));
        // 28-byte user records: 8-byte names, numeric PINs only
        $zk->setUser('1', 'Test One Long', '777');
        $zk->setUser('42', 'New Guy');
        assert_throws(fn () => $zk->setUser('A7', 'Letters'), RuntimeException::class, 'numeric');
        $zk->disconnect();
        $users = array_map(static fn ($u) => [$u['uid'], (string) $u['user_id'], $u['name'], $u['card']], fake_zk_state($old)['users']);
        assert_eq([[5, '1', 'Test One', 777], [6, '42', 'New Guy', 0]], $users);
        assert_eq(0, fake_zk_state($old)['bad_checksums']);
    } finally {
        stop_server($old);
    }
});

test('ZK client: a terminal busy with another program is retried once and explained', function () use ($fake) {
    fake_zk_state($fake, static fn ($s) => ['busy' => true] + $s);
    try {
        $start = microtime(true);
        assert_throws(fn () => (new ZkClient('127.0.0.1', $fake['port'], 0, 'tcp', 1))->connect(), RuntimeException::class, 'closed it without answering');
        assert_true(microtime(true) - $start >= 1.9, 'retried after a pause');
        $dev = ['ip_address' => '10.10.10.29', 'port' => 4370, 'comm_key' => 0];
        $explain = static fn (string $e) => DevicePull::explain($e, $dev);
        assert_true(str_contains($explain('TCP: the terminal accepted the connection but closed it without answering / UDP: no answer (timeout)'), 'another program is connected'));
        assert_true(str_contains($explain('connected, but the terminal did not answer within 5 s'), 'another program is connected'));
        assert_true(str_contains($explain('TCP: port closed (connection refused) / UDP: no answer (timeout)'), 'port 4370 is closed'));
        assert_true(str_contains($explain('TCP: cannot reach the address (Connection timed out) / UDP: no answer (timeout)'), 'did not answer at 10.10.10.29'));
        assert_true(str_contains($explain('wrong Comm Key: the terminal refused Comm Key 0'), 'has a Comm Key'));
        assert_eq('Cannot connect to the terminal: cannot read data block 0:100', $explain('cannot read data block 0:100'));
    } finally {
        fake_zk_state($fake, static fn ($s) => ['busy' => false] + $s);
    }
    $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, 'tcp', 2))->connect();   // free again
    $zk->disconnect();
});

test('ZK client: table sent as a stream at once, and a lost UDP packet is asked for again', function () use ($fake) {
    fake_zk_state($fake, static fn ($s) => ['rwb_stream' => true] + $s);
    foreach (['tcp', 'udp'] as $t) {
        $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, $t, 2))->connect();
        assert_eq(3, count($zk->attendance()), $t);
        $zk->disconnect();
    }
    fake_zk_state($fake, static fn ($s) => ['rwb_stream' => false, 'drop_ack' => 1] + $s);
    $lines = [];
    $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, 'udp', 1))->onLog(static function ($l) use (&$lines) { $lines[] = $l; })->connect();
    assert_eq(3, count($zk->attendance()));
    $zk->disconnect();
    assert_true((bool) preg_grep('/incomplete, asking again/', $lines), 'the block was asked for again');
    assert_eq(0, fake_zk_state($fake)['drop_ack']);
});

test('ZK client: waits longer while a terminal prepares a big table than for other answers', function () use ($fake) {
    fake_zk_state($fake, static fn ($s) => ['slow' => ['1503' => 1.6]] + $s);
    try {
        foreach (['tcp', 'udp'] as $t) {
            $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, $t, 1, 4))->connect();
            assert_eq(3, count($zk->attendance()), "$t: waited for the table");
            $zk->disconnect();
            $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, $t, 1, 1))->connect();
            assert_throws(fn () => $zk->attendance(), RuntimeException::class, 'timeout');
            $zk->reconnect();   // a clean session after the stalled one
            usleep(1_000_000);  // the fake answers the old request late; the new session must not mind
            assert_eq(3, $zk->sizes(true)['records'], "$t: new session works");
            $zk->disconnect();
        }
    } finally {
        fake_zk_state($fake, static fn ($s) => ['slow' => []] + $s);
    }
});

test('pull terminal: queued employees uploaded, punches downloaded once, clock fixed, real serial read', function () use ($fake, $emp) {
    fake_zk_state($fake, static fn ($s) => ['clock_offset' => -3600] + $s);
    DB::update('employees', ['card_number' => '12345'], 'id = ?', [$emp]);
    $id = DB::insert('devices', ['serial_number' => 'IP-127-0-0-1', 'name' => 'Alexandria K14', 'mode' => 'pull',
        'ip_address' => '127.0.0.1', 'port' => $fake['port'], 'comm_key' => 0, 'approved' => 1]);
    DB::insert('fingerprint_templates', ['employee_id' => $emp, 'finger_index' => 3, 'template' => 'QUJD', 'size' => 4, 'updated_at' => now()]);
    $n = DeviceService::syncAll($id);
    assert_true($n >= 2);
    assert_eq($n, (int) DB::val('SELECT COUNT(*) FROM device_commands WHERE device_id = ?', [$id]));   // users only: templates are for push terminals
    $r = DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$id]));
    assert_eq([3, 3, $n, 0], [$r['read'], $r['new'], $r['done'], $r['failed']]);
    assert_true($r['clock'] !== null, 'clock should be fixed');
    $s = fake_zk_state($fake);
    assert_true(abs($s['clock_offset']) < 5, 'clock offset ' . $s['clock_offset']);
    $users = array_column($s['users'], null, 'user_id');
    assert_eq([full_name(DB::one('SELECT * FROM employees WHERE id = ?', [$emp])), 12345], [$users['1']['name'], $users['1']['card']]);
    assert_eq([14, '123'], [$users['9001']['privilege'], $users['9001']['password']]);   // a terminal-only admin is left alone
    $d = DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
    assert_eq(['K14ALEX01', null, '3'], [$d['serial_number'], $d['last_error'], (string) $d['log_count']]);
    assert_true(DeviceService::isOnline($d['last_seen_at'], 'pull'));
    assert_eq(2, (int) DB::val('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ? AND employee_id = ?', [$id, $emp]));
    assert_eq('face', DB::val("SELECT verify_mode FROM attendance_logs WHERE device_id = ? AND device_pin = '555' AND employee_id IS NULL", [$id]));
    assert_eq(3, (int) $d['att_next'], 'where the download got to');
    fake_zk_state($fake, static fn ($s) => ['chunk_log' => []] + $s);
    $again = DevicePull::run($d);
    assert_eq([0, 0, 0, 3], [$again['read'], $again['new'], $again['done'], $again['records']], 'nothing new: nothing read');
    assert_eq([], fake_zk_state($fake)['chunk_log'], 'not even asked for');
});

test('pull terminal: an employee who leaves is removed at the next download; punches read before only on re-download', function () use ($fake, $emp) {
    $d = DB::one("SELECT * FROM devices WHERE serial_number = 'K14ALEX01'");
    $e = DB::one('SELECT * FROM employees WHERE id = ?', [$emp]);
    DeviceService::syncEmployee(['status' => 'inactive'] + $e);
    DeviceService::queue((int) $d['id'], "DATA UPDATE FINGERTMP PIN=1\tFID=6\tSize=4\tValid=1\tTMP=QUJD");
    $r = DevicePull::run($d);
    assert_eq([1, 1], [$r['done'], $r['failed']]);
    assert_eq('-1002', DB::val("SELECT return_code FROM device_commands WHERE device_id = ? AND command LIKE 'DATA UPDATE FINGERTMP%'", [$d['id']]));
    $pins = static fn () => array_map('strval', array_column(fake_zk_state($fake)['users'], 'user_id'));
    assert_true(!in_array('1', $pins(), true) && in_array('9001', $pins(), true));
    DeviceService::syncEmployee($e);
    DevicePull::run($d);
    assert_true(in_array('1', $pins(), true));

    fake_zk_state($fake, static function ($s) {
        $s['attendance'][] = ['pin' => '1', 'time' => '2025-03-20 08:00:00', 'state' => 0, 'verify' => 1];
        return $s;
    });
    $d = DB::one('SELECT * FROM devices WHERE id = ?', [$d['id']]);
    assert_eq(1, DevicePull::run($d)['new'], 'a new punch on the terminal is saved even with an old time (its clock was wrong)');
    DB::run("DELETE FROM attendance_logs WHERE device_id = ? AND punch_time = '2025-03-20 08:00:00'", [$d['id']]);
    $d = DB::one('SELECT * FROM devices WHERE id = ?', [$d['id']]);
    assert_eq(0, DevicePull::run($d)['new'], 'read before: not asked for again');
    DeviceService::queue((int) $d['id'], "DATA QUERY ATTLOG StartTime=2025-03-01 00:00:00\tEndTime=2025-04-30 23:59:59");
    assert_eq(1, DevicePull::run($d)['new']);
});

test('IP terminal: silent UDP handshake falls back to TCP without changing the saved preference', function () use ($fake) {
    $d = DB::one("SELECT * FROM devices WHERE serial_number = 'K14ALEX01'");
    fake_zk_state($fake, static fn ($s) => ['mute_once' => [ZkClient::CMD_CONNECT]] + $s);
    $info = DevicePull::test(['transport' => 'udp'] + $d);
    assert_eq('tcp', $info['transport']);
    assert_eq('K14ALEX01', $info['serial']);
    assert_eq($d['transport'], DB::val('SELECT transport FROM devices WHERE id = ?', [$d['id']]));
    $error = 'UDP: no answer (timeout) / TCP: cannot reach the address';
    assert_true(!str_contains(DevicePull::explain($error, ['transport' => 'udp'] + $d), 'UDP only'));
});

test('background worker suppresses web polling until its heartbeat expires', function () {
    Settings::set('device_auto_pull', '1');
    Settings::set('device_pull_next', '0');
    try {
        DevicePull::workerBeat();
        assert_true(DevicePull::workerActive() && !DevicePull::isDue());
        DevicePull::workerBeat('0000000/33');
        assert_true(!DevicePull::workerActive(), 'one from before an update does not count');
        Settings::set('terminal_worker', (time() - 40) . ' ' . DevicePull::workerVersion());
        assert_true(!DevicePull::workerActive() && DevicePull::isDue());
    } finally {
        Settings::set('device_auto_pull', '0');
        Settings::set('terminal_worker', '');
    }
});

test('pull terminal: optional model timeout recovers, a failed details test saves its error', function () use ($fake) {
    $d = DB::one("SELECT * FROM devices WHERE serial_number = 'K14ALEX01'");
    $d['transport'] = 'tcp';
    try {
        fake_zk_state($fake, static fn ($s) => ['mute' => [ZkClient::CMD_GET_VERSION]] + $s);
        assert_true(DevicePull::test($d)['partial']);
        DevicePull::run($d);
        fake_zk_state($fake, static fn ($s) => ['mute' => [ZkClient::CMD_GET_FREE_SIZES]] + $s);
        assert_throws(fn () => DevicePull::test($d), RuntimeException::class, 'reading its details');
        $row = DB::one('SELECT * FROM devices WHERE id = ?', [$d['id']]);
        assert_eq('failing', DeviceService::status($row));
        assert_true(str_contains($row['last_error'], 'reading its details'));
    } finally {
        fake_zk_state($fake, static fn ($s) => ['mute' => []] + $s);
    }
    DevicePull::test($d);
    assert_eq('online', DeviceService::status(DB::one('SELECT * FROM devices WHERE id = ?', [$d['id']])));
});

test('pull terminal: a terminal that stalls while sending punches says which step stopped; nothing else is lost', function () use ($fake) {
    $d = DB::one("SELECT * FROM devices WHERE serial_number = 'K14ALEX01'");
    DB::update('devices', ['transport' => 'tcp', 'att_next' => null, 'att_mark' => null], 'id = ?', [$d['id']]);   // read everything again
    $d = ['transport' => 'tcp', 'att_next' => null, 'att_mark' => null] + $d;
    DeviceService::queue((int) $d['id'], "DATA UPDATE USERINFO PIN=1\tName=Stall Test");
    fake_zk_state($fake, static fn ($s) => ['mute' => [ZkClient::CMD_READ_CHUNK]] + $s);
    try {
        assert_throws(fn () => DevicePull::run($d), RuntimeException::class, 'stopped answering while reading punches');
        $err = (string) DB::val('SELECT last_error FROM devices WHERE id = ?', [$d['id']]);
        assert_true(str_contains(DevicePull::explain($err, $d), 'Connected to the terminal (the Comm Key is right), but it stopped answering while reading punches'), $err);
        assert_eq('pending', DB::val("SELECT status FROM device_commands WHERE device_id = ? AND command LIKE '%Stall Test%'", [$d['id']]));
    } finally {
        fake_zk_state($fake, static fn ($s) => ['mute' => []] + $s);
        DB::update('devices', ['transport' => 'auto'], 'id = ?', [$d['id']]);
    }
    $d['transport'] = 'auto';
    $r = DevicePull::run($d);
    assert_eq(1, $r['done']);
    $udp = ['ip_address' => '10.10.10.29', 'port' => 4370, 'transport' => 'udp'];
    assert_true(str_contains(DevicePull::explain('no answer (timeout)', $udp), 'set to UDP only'));
});

test('pull terminal: a terminal that stalls once while sending punches is asked again on a new session', function () use ($fake) {
    $d = DB::one("SELECT * FROM devices WHERE serial_number = 'K14ALEX01'");
    $stored = count(fake_zk_state($fake)['attendance']);
    foreach (['tcp', 'udp'] as $t) {
        $d = ['transport' => $t] + $d;
        DB::update('devices', ['att_next' => null, 'att_mark' => null], 'id = ?', [$d['id']]);   // read everything again
        fake_zk_state($fake, static fn ($s) => ['mute_once' => [ZkClient::CMD_READ_CHUNK]] + $s);
        $r = DevicePull::run($d);
        assert_eq($stored, $r['read'], "$t: all punches read the second time");
        assert_eq([], fake_zk_state($fake)['mute_once']);
        assert_eq(null, DB::val('SELECT last_error FROM devices WHERE id = ?', [$d['id']]));
    }
});

test('database: with every connection taken a page waits for a free one; other errors are not tried again', function () {
    $error = static function (int $code): \PDOException {
        $e = new \PDOException("[$code]");
        $e->errorInfo = ['HY000', $code, 'x'];
        return $e;
    };
    $tries = 0;
    assert_eq('open', App\Core\DB::whenFree(static function () use (&$tries, $error) {
        return ++$tries < 3 ? throw $error(1040) : 'open';
    }));
    assert_eq(3, $tries, 'too many connections: tried until one was free');
    foreach ([[1040, 0.0], [1045, 15.0]] as [$code, $seconds]) { // the time is over; a wrong password
        $tries = 0;
        $thrown = null;
        try {
            App\Core\DB::whenFree(static function () use (&$tries, $error, $code) {
                $tries++;
                throw $error($code);
            }, $seconds);
        } catch (\PDOException $e) {
            $thrown = $e->errorInfo[1];
        }
        assert_eq([$code, 1], [$thrown, $tries]);
    }
});
test('database: a connection MySQL closed meanwhile (a terminal that took long) is opened again, with its named locks', function () {
    $idle = DB::$idle;
    try {
        foreach ([60, 0] as $wait) {   // 60: the statement finds the connection gone and is sent again; 0: the check before it finds it
            DB::$idle = $wait;
            assert_true(DB::lock('sama_test_reconnect'));
            $first = (int) DB::val('SELECT CONNECTION_ID()');
            DB::run('SET SESSION wait_timeout = 1');
            sleep(2);   // MySQL closes the idle connection
            assert_eq(1, (int) DB::val('SELECT 1'), "check after $wait s");
            $second = (int) DB::val('SELECT CONNECTION_ID()');
            assert_true($second !== $first, 'a new connection');
            assert_eq($second, (int) DB::val('SELECT IS_USED_LOCK(?)', ['sama_test_reconnect']), 'it holds the lock again');
            DB::unlock('sama_test_reconnect');
            assert_eq(null, DB::val('SELECT IS_USED_LOCK(?)', ['sama_test_reconnect']));
        }
        // a transaction that was cut off is not quietly finished on a new connection
        DB::$idle = 60;
        DB::run('SET SESSION wait_timeout = 1');
        assert_throws(static function (): void {
            DB::tx(static function (): void {
                DB::run('SELECT 1');
                sleep(2);
                DB::run('SELECT 2');
            });
        }, PDOException::class, '');
        assert_eq(1, (int) DB::val('SELECT 1'), 'the next statement works');
        // the device download says it is the database, not the terminal
        $msg = DevicePull::explain('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', ['ip_address' => '10.0.0.9', 'port' => 4370]);
        assert_true(str_starts_with($msg, 'This is not the terminal: the database (MySQL) closed its connection'), $msg);
    } finally {
        DB::$idle = $idle;
    }
});

test('pull terminal: a big punch log that stops half way is saved as far as it got; the next download carries on, later ones read only new punches', function () use ($zkDir) {
    $punch = static fn (int $i, string $day = '2026-11-01') => ['pin' => (string) (7000 + $i % 40), 'time' => date('Y-m-d H:i:s', strtotime("$day 07:00:00") + $i * 60), 'state' => 0, 'verify' => 1];
    $big = start_fake_zk("$zkDir/big.json", ['serial' => 'BIGLOG01', 'tcp' => false, 'users' => [], 'attendance' => array_map($punch, range(0, 1999))]);
    $id = DB::insert('devices', ['serial_number' => 'BIGLOG01', 'name' => 'Big log', 'mode' => 'pull', 'ip_address' => '127.0.0.1',
        'port' => $big['port'], 'transport' => 'udp', 'approved' => 1, 'users_read_at' => now()]);
    $device = static fn () => DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
    $stored = static fn () => (int) DB::val('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ?', [$id]);
    $timeout = DevicePull::$dataTimeout;
    DevicePull::$dataTimeout = 1;
    try {
        // 2000 punches of 40 bytes come in 16 KB blocks over UDP; the terminal stops answering after two of them
        fake_zk_state($big, static fn ($s) => ['chunk_limit' => 2] + $s);
        $e = null;
        try {
            DevicePull::run($device());
        } catch (RuntimeException $e) {
        }
        assert_true($e !== null && str_contains($e->getMessage(), 'stopped answering while reading punches') && str_contains($e->getMessage(), 'punches read so far: 819 of 2000'), (string) $e?->getMessage());
        $d = $device();
        assert_eq([819, 819], [(int) $d['att_next'], $stored()], 'the punches of the two blocks are saved');
        assert_eq(bin2hex(pack('va24CVCa8', 0, '7018', 1, ZkClient::encodeTime($punch(818)['time']), 0, '')), $d['att_mark'], 'the last one read');
        assert_eq(['failing', 2000], [DeviceService::status($d), (int) $d['log_count']], 'it answers, the download stopped: not "offline"');
        assert_true(str_contains(DeviceService::badge($d), 'Answers, download failing'));
        assert_eq('offline', DeviceService::status(['last_contact_at' => date('Y-m-d H:i:s', time() - 3600)] + $d), 'no answer for an hour');
        $msg = DevicePull::explain((string) $d['last_error'], $d);
        assert_true(str_contains($msg, 'The punches read so far are saved (819 of 2000)') && str_contains($msg, 'carries on from where this one stopped'), $msg);

        // the next download carries on from there (5 more punches meanwhile)
        fake_zk_state($big, static function ($s) use ($punch) {
            unset($s['chunk_limit']);
            array_push($s['attendance'], ...array_map(static fn ($i) => $punch($i, '2026-12-01'), range(0, 4)));
            return ['chunk_log' => []] + $s;
        });
        $r = DevicePull::run($device());
        assert_eq([1186, 1186, 2005], [$r['read'], $r['new'], $r['records']]);
        assert_eq([2005, 2005, null], [(int) $device()['att_next'], $stored(), $device()['last_error']]);
        assert_eq('online', DeviceService::status($device()));
        $asked = fake_zk_state($big)['chunk_log'];
        assert_eq([4 + 818 * 40, 40], $asked[0], 'first the last punch read before, to see it is still there');
        assert_eq(4 + 819 * 40, $asked[1][0], 'then from the next one on');

        // later downloads: nothing new is not even asked for; new punches only
        fake_zk_state($big, static fn ($s) => ['chunk_log' => []] + $s);
        assert_eq([0, 0, 2005], array_values(array_intersect_key(DevicePull::run($device()), array_flip(['read', 'new', 'records']))));
        assert_eq([], fake_zk_state($big)['chunk_log']);
        fake_zk_state($big, static function ($s) use ($punch) {
            array_push($s['attendance'], ...array_map(static fn ($i) => $punch($i, '2026-12-02'), range(0, 2)));
            return ['chunk_log' => []] + $s;
        });
        $r = DevicePull::run($device());
        assert_eq([3, 3], [$r['read'], $r['new']]);
        assert_eq([[4 + 2004 * 40, 40], [4 + 2005 * 40, 120]], fake_zk_state($big)['chunk_log'], 'two small blocks');

        // the log was cleared and has new punches: all of them are read
        fake_zk_state($big, static fn ($s) => ['attendance' => array_map(static fn ($i) => $punch($i, '2026-12-10'), range(0, 9))] + $s);
        $r = DevicePull::run($device());
        assert_eq([10, 10, 10], [$r['read'], $r['new'], (int) $device()['att_next']]);
        // the oldest punches were deleted on the terminal and there are more than before: the last one read is not in its place
        fake_zk_state($big, static fn ($s) => ['attendance' => array_map(static fn ($i) => $punch($i, '2026-12-10'), range(5, 16))] + $s);
        $r = DevicePull::run($device());
        assert_eq([7, 7, 12], [$r['read'], $r['new'], (int) $device()['att_next']], 'found further down: only the ones after it are read');
        // "Re-download punches since" reads everything from the start
        DeviceService::queue($id, "DATA QUERY ATTLOG StartTime=2026-12-01 00:00:00\tEndTime=2026-12-31 23:59:59");
        assert_eq(12, DevicePull::run($device())['read']);
        assert_eq(0, fake_zk_state($big)['bad_checksums']);
    } finally {
        DevicePull::$dataTimeout = $timeout;
        stop_server($big);
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);   // its fake terminal is gone: later downloads must not try it
    }
});

test('pull terminal: with many punches the latest come first, then the older ones; names before the punches; a terminal that says nobody is on it is not written to', function () use ($zkDir, $base) {
    $punch = static fn (int $i) => ['pin' => (string) (100 + $i % 60), 'time' => date('Y-m-d H:i:s', strtotime('2026-09-01 07:00:00') + $i * 600), 'state' => 0, 'verify' => 1];
    $big = start_fake_zk("$zkDir/latest.json", ['serial' => 'LATEST01', 'tcp' => false, 'att_size' => 16, 'say_users' => 0, 'hide_users' => true, 'late' => true,
        'users' => [['uid' => 1, 'user_id' => '100', 'name' => 'Mona Ali', 'privilege' => 0, 'password' => '77', 'card' => 0, 'group' => '1']],
        'attendance' => array_map($punch, range(0, 4999))]);
    $id = DB::insert('devices', ['serial_number' => 'LATEST01', 'name' => 'Latest first', 'mode' => 'pull', 'ip_address' => '127.0.0.1',
        'port' => $big['port'], 'transport' => 'udp', 'approved' => 1]);
    $device = static fn () => DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
    $saved = static fn () => DB::one('SELECT COUNT(*) AS n, MIN(punch_time) AS first, MAX(punch_time) AS last, COUNT(DISTINCT device_pin) AS pins FROM attendance_logs WHERE device_id = ?', [$id]);
    [$timeout, $older] = [DevicePull::$dataTimeout, DevicePull::$olderSeconds];
    [DevicePull::$dataTimeout, DevicePull::$olderSeconds] = [1, 0];
    try {
        // Nobody is on it, it says, and yet it has punches: nothing is uploaded, and what is queued waits
        DeviceService::queue($id, "DATA UPDATE USERINFO PIN=1\tName=Would Replace Mona");
        $r = DevicePull::run($device());
        assert_eq([3000, 3000, 2000, null, 0, 1], [$r['read'], $r['new'], $r['older'], $r['uploaded'], $r['done'], $r['held']]);
        assert_eq(['Mona Ali'], array_column(fake_zk_state($big)['users'], 'name'), 'nobody is replaced');
        assert_eq('pending', DB::val('SELECT status FROM device_commands WHERE device_id = ?', [$id]));
        $s = $saved();
        assert_eq([$punch(2000)['time'], $punch(4999)['time'], 60], [$s['first'], $s['last'], (int) $s['pins']], 'the latest 3,000, with the right numbers');
        assert_eq([5000, 0, 2000, 3000], [(int) $device()['att_next'], (int) $device()['att_gap_from'], (int) $device()['att_gap_to'], DevicePull::downloaded($device())]);
        assert_eq('online', DeviceService::status($device()));
        // and the client itself refuses too
        $zk = (new ZkClient('127.0.0.1', $big['port'], 0, 'udp', 1, 2))->connect();
        assert_throws(fn () => $zk->setUser('1', 'X'), RuntimeException::class, 'nobody is written to it');
        $zk->disconnect();
        $e = null;
        try {
            DevicePull::readUsers($device());
        } catch (RuntimeException $e) {
        }
        assert_true(str_contains(DevicePull::explain((string) $e?->getMessage(), $device()), 'user.dat'), 'the names can come with a USB drive');

        // New punches first again, then the older ones, but one place in the terminal's memory cannot be read
        DevicePull::$olderSeconds = 60;
        fake_zk_state($big, static function ($s) use ($punch) {
            array_push($s['attendance'], $punch(5000), $punch(5001));
            return ['hide_users' => false, 'bad_area' => [4 + 700 * 16, 4 + 701 * 16]] + $s;
        });
        DB::update('devices', ['users_try_at' => null], 'id = ?', [$id]);
        $r = DevicePull::run($device());
        $d = $device();
        assert_eq([5002, null], [(int) $d['att_next'], $d['last_error']], 'the download itself worked');
        assert_true($r['older'] > 0 && $r['older'] <= 1024 && $d['att_gap_from'] <= 700 && $d['att_gap_to'] > 700, json_encode($r) . json_encode([$d['att_gap_from'], $d['att_gap_to']]));
        assert_eq(5002 - $r['older'], (int) $saved()['n']);
        assert_eq('Mona Ali', DB::val("SELECT name FROM device_users WHERE device_id = ? AND pin = '100'", [$id]), 'the list came although the terminal counts 0 people');
        assert_eq([1, 0], [$r['done'], $r['held']], 'the people are known now: the change is sent');
        assert_eq(['100' => 'Mona Ali', '1' => 'Would Replace Mona'], array_column(fake_zk_state($big)['users'], 'name', 'user_id'));

        // It can be read after all: complete
        fake_zk_state($big, static function ($s) {
            unset($s['bad_area']);
            return $s;
        });
        $r = DevicePull::run($device());
        assert_eq([0, null, 5002], [$r['older'], $device()['att_gap_to'], (int) $saved()['n']]);
        assert_eq($punch(0)['time'], $saved()['first']);

        // Re-download since a date: only from about there on
        $r = DevicePull::run($device(), substr($punch(4500)['time'], 0, 10));
        assert_true($r['read'] >= 502 && $r['read'] < 1000 && $r['new'] === 0, json_encode($r));
        assert_eq([5002, null], [(int) $device()['att_next'], $device()['att_gap_to']]);

        // The page: how far it is, the details to copy, and starting over
        DB::insert('users', ['username' => 'latest.hr', 'password_hash' => password_hash('latest1234', PASSWORD_DEFAULT), 'role' => 'hr']);
        $hr = web_login($base, 'latest.hr', 'latest1234');
        [, $page] = http('GET', "$base/devices/$id", '', 'text/plain', [$hr]);
        assert_true(str_contains($page, 'data-diagnosis') && str_contains($page, '80036 bytes, 16 each') && !str_contains($page, 'Mona Ali'), 'technical details');
        preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
        http('POST', "$base/devices/$id/command", http_build_query(['_csrf' => $m[1], 'action' => 'start_over']), 'application/x-www-form-urlencoded', [$hr]);
        assert_eq([0, null, 5002, today()], [(int) $saved()['n'], $device()['last_error'], (int) $device()['att_next'], $device()['att_since']], 'from today on, and nobody punched today');
    } finally {
        [DevicePull::$dataTimeout, DevicePull::$olderSeconds] = [$timeout, $older];
        stop_server($big);
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
        DB::run("DELETE FROM users WHERE username = 'latest.hr'");
    }
});

test('pull terminal: when the latest punches cannot be read at all, the ones before them are, and the error says so', function () use ($zkDir) {
    $att = array_map(static fn ($i) => ['pin' => (string) (100 + $i % 60), 'time' => date('Y-m-d H:i:s', strtotime('2026-09-01 07:00:00') + $i * 600), 'state' => 0, 'verify' => 1], range(0, 4999));
    $big = start_fake_zk("$zkDir/cut.json", ['serial' => 'CUT01', 'tcp' => false, 'att_size' => 16, 'users' => [], 'attendance' => $att, 'bad_area' => [4 + 1900 * 16, 4 + 5000 * 16]]);
    $id = DB::insert('devices', ['serial_number' => 'CUT01', 'name' => 'Cut', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $big['port'], 'transport' => 'udp', 'approved' => 1]);
    $timeout = DevicePull::$dataTimeout;
    DevicePull::$dataTimeout = 0.5;
    try {
        assert_throws(fn () => DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$id])), RuntimeException::class, 'punches read so far: 1856 of 5000');
        assert_eq(1856, (int) DB::val('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ?', [$id]), 'in smaller parts, close to the place that cannot be read');
    } finally {
        DevicePull::$dataTimeout = $timeout;
        stop_server($big);
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
    }
});

test('live event: the punch in the packet a terminal sends, for every size of number', function () {
    // the example in the public protocol notes: 999111333, fingerprint, 2018-06-25 17:41:05
    assert_eq(['pin' => '999111333', 'time' => '2018-06-25 17:41:05', 'state' => 0, 'verify' => 1],
        ZkClient::eventPunch(hex2bin('393939313131333333' . str_repeat('00', 15) . '0100120619112905')));
    $time = pack('C6', 26, 12, 22, 9, 5, 7);
    foreach ([pack('VCC', 23, 1, 0) . $time, pack('vCC', 23, 1, 0) . $time, pack('vCC', 23, 1, 0) . $time . "\0\0\0\0", pack('a24CC', '23', 1, 0) . $time . str_repeat("\0", 20)] as $data) {
        assert_eq(['pin' => '23', 'time' => '2026-12-22 09:05:07', 'state' => 0, 'verify' => 1], ZkClient::eventPunch($data), bin2hex($data));
    }
    foreach (['', "\x01\0\0\0\1", str_repeat("\xff", 12), str_repeat("\0", 32)] as $data) {
        assert_eq(null, ZkClient::eventPunch($data), 'not a punch: ' . bin2hex($data));
    }
});

test('live punches: arrive at once and count for the linked employee; old punches stay on the terminal; a button gets the terminal; what was missed is read', function () use ($zkDir, $base) {
    $old = array_map(static fn ($i) => ['pin' => (string) (100 + $i % 60), 'time' => date('Y-m-d H:i:s', strtotime('-60 days') + $i * 600), 'state' => 0, 'verify' => 1], range(0, 4999));
    $person = DB::insert('employees', ['code' => 'LIVE-23', 'first_name' => 'Twenty', 'last_name' => 'Three', 'hire_date' => '2025-01-01', 'device_pin' => '2323']);
    foreach ([['udp', 16, []], ['tcp', 40, []], ['udp', 16, ['bad_area' => [4, 90000]]]] as $k => [$transport, $size, $more]) {
        $what = "$transport, $size bytes" . ($more ? ', stored punches cannot be read' : '');
        $sn = "EVENT0$k";
        $zk = start_fake_zk("$zkDir/event$k.json", ['serial' => $sn, 'tcp' => $transport === 'tcp', 'att_size' => $size, 'say_users' => 0, 'hide_users' => true, 'users' => [], 'attendance' => $old] + $more);
        $id = DB::insert('devices', ['serial_number' => $sn, 'name' => 'Events', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $zk['port'], 'transport' => $transport,
            'approved' => 1, 'att_next' => 2000, 'att_mark' => '00', 'att_since' => today()]);
        $punch = static function (string $pin, string $time) use ($zk): void {
            fake_zk_state($zk, static fn ($s) => ['attendance' => [...$s['attendance'], ['pin' => $pin, 'time' => $time, 'state' => 0, 'verify' => 1]]] + $s);
        };
        $rows = static fn () => array_column(DB::all('SELECT CONCAT(device_pin, " ", punch_time) AS p FROM attendance_logs WHERE device_id = ? ORDER BY id', [$id]), 'p');
        $row = static fn () => DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
        $timeout = DevicePull::$dataTimeout;
        DevicePull::$dataTimeout = 0.5;
        $live = new DeviceLive($id);
        try {
            $live->tick($row());
            assert_eq([null, []], [$live->error, $rows()], "$what: nothing old is downloaded");
            assert_true(DeviceLive::active($row()) && !DevicePull::inProgress($row()) && str_contains(DeviceService::badge($row()), 'badge-online'), $what);
            $now = date('Y-m-d H:i:s');
            $punch('2323', $now);
            $t = microtime(true);
            while (!$rows() && microtime(true) - $t < 5) {
                $live->rest(1.0);
            }
            assert_true(microtime(true) - $t < 2, "$what: took " . round(microtime(true) - $t, 1) . ' s');
            assert_eq(["2323 $now"], $rows(), $what);
            assert_eq($person, (int) DB::val('SELECT employee_id FROM attendance_logs WHERE device_id = ?', [$id]));
            assert_true(str_contains((string) $row()['live_info'], "2323 $now"));
            for ($i = 0; $i < 20 && empty(fake_zk_state($zk)['event_acks']); $i++) {
                usleep(100_000);
            }
            assert_eq(1, fake_zk_state($zk)['event_acks'] ?? 0, 'the terminal knows that it arrived');
            if ($more) {
                assert_true(str_contains((string) $row()['last_error'], 'while reading punches'), 'the problem with the stored ones is kept');
                continue;
            }
            // Let go when a button needs the terminal; a punch made meanwhile is found afterwards
            $live->close();
            $later = date('Y-m-d H:i:s', time() + 60);
            $punch('4545', $later);
            DB::update('devices', ['last_pull_at' => null], 'id = ?', [$id]);
            $live->tick($row());
            assert_eq(["2323 $now", "4545 $later"], $rows(), $what);
            assert_eq([5002, null], [(int) $row()['att_next'], $row()['att_gap_to']]);

            // Older ones only when asked for
            $live->close();
            $from = substr($old[4500]['time'], 0, 10);
            $r = DevicePull::run($row(), $from);
            $first = DB::val('SELECT MIN(punch_time) FROM attendance_logs WHERE device_id = ?', [$id]);
            assert_true($r['new'] >= 500 && $r['new'] < 1000 && substr((string) $first, 0, 10) === $from, "$what: " . json_encode([$r, $first, $from]));
            $n = DevicePull::startOver($id);
            assert_eq([$r['new'] + 1, 1], [$n, count($rows())], 'only the ones of no employee are deleted');
            assert_eq(1, DevicePull::run($row())['new'], 'and it goes on with today');
        } finally {
            $live->close();
            DevicePull::$dataTimeout = $timeout;
            stop_server($zk);
            DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
            DB::run('DELETE FROM devices WHERE id = ?', [$id]);
        }
    }
    DB::run('DELETE FROM employees WHERE id = ?', [$person]);
});

test('pull terminal: only today: read back from the end of a full memory to the first punch of the day, nothing before it is looked at', function () use ($zkDir) {
    // 20,000 old punches of 16 bytes, then 2,500 of today (three blocks) which the terminal has while nobody is connected
    $n = 20000;
    $midnight = strtotime(today() . ' 00:00:00');
    $old = array_map(static fn ($i) => ['pin' => (string) (100 + $i % 60), 'time' => date('Y-m-d H:i:s', $midnight - ($n - $i) * 60), 'state' => 0, 'verify' => 1], range(0, $n - 1));
    $new = array_map(static fn ($i) => ['pin' => (string) (100 + $i % 60), 'time' => date('Y-m-d H:i:s', $midnight + $i), 'state' => 0, 'verify' => 1], range(0, 2499));
    $zk = start_fake_zk("$zkDir/today.json", ['serial' => 'TODAY1', 'tcp' => false, 'att_size' => 16, 'users' => [], 'attendance' => [...$old, ...$new]]);
    $id = DB::insert('devices', ['serial_number' => 'TODAY1', 'name' => 'Today', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $zk['port'], 'transport' => 'udp', 'approved' => 1, 'att_since' => today()]);
    $row = static fn () => DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
    $saved = static fn () => array_values(DB::one('SELECT COUNT(*), MIN(punch_time), MAX(punch_time) FROM attendance_logs WHERE device_id = ?', [$id]));
    $live = new DeviceLive($id);
    try {
        for ($i = 0; $i < 10 && ($row()['att_next'] === null || $row()['att_gap_to'] !== null); $i++) {
            $live->tick($row());
        }
        assert_eq([null, 2500, $new[0]['time'], $new[2499]['time']], [$live->error, ...$saved()], 'all of today, nothing else');
        $asked = fake_zk_state($zk)['chunk_log'];
        assert_true(count($asked) <= 5 && min(array_column($asked, 0)) >= 4 + ($n - 1100) * 16, 'only the end of its memory: ' . json_encode($asked));
        assert_eq([$n + 2500, null], [(int) $row()['att_next'], $row()['last_error']]);

        // The oldest punches are deleted on it, more than were added: only the new ones are read, still from the end
        fake_zk_state($zk, static fn ($s) => ['chunk_log' => [], 'attendance' => [...array_slice($s['attendance'], 3000), ['pin' => '150', 'time' => date('Y-m-d H:i:s', $midnight + 3000), 'state' => 0, 'verify' => 1]]] + $s);
        $live->close();
        $live->tick($row());
        assert_eq([2501, $n - 499, null], [$saved()[0], (int) $row()['att_next'], $row()['att_gap_to']]);
        $asked = fake_zk_state($zk)['chunk_log'];
        assert_true(count($asked) < 20 && min(array_column($asked, 0)) > ($n - 5000) * 16, json_encode($asked));
    } finally {
        $live->close();
        stop_server($zk);
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
    }
});

test('IP terminals: a page on Windows starts the background task; an address on the internet is pointed out; the list says why a terminal never connected', function () use ($base) {
    $id = DB::insert('devices', ['serial_number' => 'IP-130-30-30-14', 'name' => 'alex', 'mode' => 'pull', 'ip_address' => '130.30.30.14', 'port' => 4370, 'transport' => 'auto', 'approved' => 1]);
    try {
        $command = '';
        assert_true(DevicePull::startWorker(static function (string $c) use (&$command): bool {
            $command = $c;
            return true;
        }));
        assert_true(preg_match('~^start "" /B "[^"]+\\\\php\.exe" "[^"]+\\\\scripts\\\\pull-devices\.php" --loop=10 --respawn > NUL 2>&1$~', $command) === 1, $command);
        assert_true(!DevicePull::mayStart(), 'not again within a minute, and only on Windows');
        $d = DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
        assert_true(str_contains(DevicePull::explain('UDP: no answer (timeout) / TCP: cannot reach the address', $d), '130.30.30.14 is normally an address on the internet'));
        assert_eq([null, null], [DevicePull::strangeAddress(['ip_address' => '10.30.30.14'] + $d), DevicePull::strangeAddress(['last_contact_at' => now()] + $d)]);

        // the list shows what happened, and does not blame the address when something answered there
        DB::insert('users', ['username' => 'net.admin', 'password_hash' => password_hash('netadmin1', PASSWORD_DEFAULT), 'role' => 'admin']);
        $jar = web_login($base, 'net.admin', 'netadmin1');
        $list = static function (string $error) use ($id, $base, $jar): string {
            DB::update('devices', ['last_error' => $error, 'last_pull_at' => now()], 'id = ?', [$id]);
            return html_entity_decode(http('GET', "$base/devices", '', 'text/plain', [$jar])[1], ENT_QUOTES);
        };
        $page = $list('TCP: cannot reach the address (timed out) / UDP: no answer (timeout)');
        assert_true(str_contains($page, 'normally an address on the internet') && str_contains($page, 'If "ping 130.30.30.14" on this computer gets a reply') && str_contains($page, 'blocks port 4370 (TCP and UDP)'), 'no answer');
        $page = $list('TCP: the terminal accepted the connection but closed it without answering / UDP: no answer (timeout)');
        assert_true(str_contains($page, 'accepted the connection but did not answer') && !str_contains($page, 'address on the internet'), 'another program is connected');
        $page = $list('TCP: port closed (connection refused) / UDP: no answer (timeout)');
        assert_true(str_contains($page, 'port 4370 is closed') && !str_contains($page, 'address on the internet'), 'port closed');
    } finally {
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
        DB::run("DELETE FROM users WHERE username = 'net.admin'");
        Settings::set('terminal_worker_try', '0');
    }
});

test('pull terminal: old punches somebody asked for all come, also when the download stops half way', function () use ($zkDir) {
    $old = array_map(static fn ($i) => ['pin' => (string) (100 + $i % 60), 'time' => date('Y-m-d H:i:s', strtotime('-60 days') + $i * 600), 'state' => 0, 'verify' => 1], range(0, 4999));
    $zk = start_fake_zk("$zkDir/asked.json", ['serial' => 'ASKED1', 'tcp' => false, 'att_size' => 16, 'users' => [], 'attendance' => $old]);
    $id = DB::insert('devices', ['serial_number' => 'ASKED1', 'name' => 'Asked', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $zk['port'], 'transport' => 'udp',
        'approved' => 1, 'attendance_only' => 1, 'att_since' => today()]);
    $row = static fn () => DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
    $count = static fn () => (int) DB::val('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ?', [$id]);
    [$timeout, $older] = [DevicePull::$dataTimeout, DevicePull::$olderSeconds];
    [DevicePull::$dataTimeout, DevicePull::$olderSeconds] = [0.5, 60];
    try {
        assert_eq([0, 0], [DevicePull::run($row())['new'], $count()], 'nothing old by itself');
        $from = substr($old[1000]['time'], 0, 10);
        $all = count(array_filter($old, static fn ($p) => $p['time'] >= "$from 00:00:00"));
        fake_zk_state($zk, static fn ($s) => ['chunk_limit' => 3] + $s);   // the last one read before, the latest two blocks, then the punches stop
        assert_true(DevicePull::run($row(), $from)['older'] > 0);
        assert_eq(2048, $count());
        fake_zk_state($zk, static function ($s) {
            unset($s['chunk_limit']);
            return $s;
        });
        DevicePull::run($row());   // the automatic one
        assert_eq($all, $count());
        assert_eq([$from, 5000, null], [$row()['att_since'], (int) $row()['att_next'], $row()['att_gap_to']]);
    } finally {
        [DevicePull::$dataTimeout, DevicePull::$olderSeconds] = [$timeout, $older];
        stop_server($zk);
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
    }
});

test('scripts/pull-devices.php --loop: stays connected to every terminal, saves punches as they happen, lets a button use the terminal; one that is off or slow holds up nobody', function () use ($zkDir) {
    $zk = $id = [];
    // Nobody answers here (UDP is silent, TCP refused): like a wrong address
    $silent = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
    $off = DB::insert('devices', ['serial_number' => 'LOOPOFF', 'name' => 'Off', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => (int) substr(strrchr(stream_socket_get_name($silent, false), ':'), 1),
        'transport' => 'auto', 'approved' => 1, 'att_since' => today()]);
    foreach ([0, 1] as $k) {
        // The first one needs 6 seconds to prepare its memory, with a punch in it that nobody received
        $zk[$k] = start_fake_zk("$zkDir/loop$k.json", ['serial' => "LOOP0$k", 'tcp' => false, 'att_size' => 16, 'users' => [],
            'attendance' => $k ? [] : [['pin' => '7000', 'time' => date('Y-m-d H:i:s', time() - 1), 'state' => 0, 'verify' => 1]]] + ($k ? [] : ['slow' => ['1503' => 6]]));
        $id[$k] = DB::insert('devices', ['serial_number' => "LOOP0$k", 'name' => "Loop $k", 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $zk[$k]['port'],
            'transport' => 'udp', 'approved' => 1, 'attendance_only' => 1, 'att_since' => today()]);
    }
    $others = array_column(DB::all("SELECT id FROM devices WHERE mode = 'pull' AND approved = 1 AND id NOT IN (?, ?, ?)", [...$id, $off]), 'id');
    DB::run("UPDATE devices SET approved = 0 WHERE mode = 'pull' AND id NOT IN (?, ?, ?)", [...$id, $off]);
    $log = "$zkDir/loop.log";
    $worker = proc_open([PHP_BINARY, dirname(__DIR__) . '/scripts/pull-devices.php', '--loop=10'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    $until = static function (callable $ok, float $seconds): bool {
        for ($t = microtime(true); microtime(true) - $t < $seconds; usleep(100_000)) {
            if ($ok()) {
                return true;
            }
        }
        return false;
    };
    $punch = static fn (int $k, string $pin, int $plus) => fake_zk_state($zk[$k], static fn ($s) => ['attendance' => [...$s['attendance'], ['pin' => $pin, 'time' => date('Y-m-d H:i:s', time() + $plus), 'state' => 0, 'verify' => 1]]] + $s);
    $saved = static fn (string $pin) => (bool) DB::val('SELECT 1 FROM attendance_logs WHERE device_pin = ? AND device_id IN (?, ?)', [$pin, ...$id]);
    try {
        Settings::flush();
        assert_true($until(static fn () => 2 === (int) DB::val('SELECT COUNT(*) FROM devices WHERE id IN (?, ?) AND live_at IS NOT NULL', $id), 15), (string) file_get_contents($log));
        Settings::flush();
        assert_true(DevicePull::workerActive());
        assert_true(!$saved('7000'), 'the first one still prepares its memory');
        $t = microtime(true);
        $punch(1, '7002', 0);
        assert_true($until(static fn () => $saved('7002'), 4) && microtime(true) - $t < 1.5 && !$saved('7000'), 'the second one meanwhile: ' . file_get_contents($log));
        assert_true($until(static fn () => $saved('7000'), 12), 'what was missed: ' . file_get_contents($log));
        assert_true(DevicePull::lock() === false, 'no other download meanwhile, also not from an older version of this program');
        assert_eq("Already running.\n", shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/pull-devices.php') . ' --loop=10 --respawn'));
        $window = proc_open([PHP_BINARY, dirname(__DIR__) . '/scripts/pull-devices.php', '--loop=10', '--show'], [1 => ['file', "$zkDir/window.log", 'w']], $pipes);
        assert_true($until(static fn () => str_contains((string) file_get_contents("$zkDir/window.log"), 'Loop 1 (127.0.0.1): connected'), 5));
        $punch(0, '7001', 0);
        assert_true($until(static fn () => $saved('7001'), 4), 'the first one too: ' . file_get_contents($log));
        assert_true($until(static fn () => preg_match('/Loop 0: PUNCH  7001 .* saved/', (string) file_get_contents("$zkDir/window.log")), 4), (string) file_get_contents("$zkDir/window.log"));
        assert_true($until(static fn () => str_contains((string) DB::val('SELECT last_error FROM devices WHERE id = ?', [$off]), 'no answer'), 15), 'the one that is off says so');
        assert_true(str_contains((string) file_get_contents($log), 'PUNCH  7001  (number not linked to an employee)'));
        $info = DevicePull::test(DB::one('SELECT * FROM devices WHERE id = ?', [$id[0]]));
        assert_eq('LOOP00', $info['serial'], 'the worker let go of it');
        $punch(0, '7003', 1);
        assert_true($until(static fn () => $saved('7003'), 14), 'connected again: ' . file_get_contents($log));
    } finally {
        foreach (array_filter([$window ?? null, $worker]) as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        fclose($silent);
        DB::run('DELETE FROM devices WHERE id = ?', [$off]);
        array_map(stop_server(...), $zk);
        DB::run('DELETE FROM attendance_logs WHERE device_id IN (?, ?)', $id);
        DB::run('DELETE FROM devices WHERE id IN (?, ?)', $id);
        foreach ($others as $o) {
            DB::update('devices', ['approved' => 1], 'id = ?', [$o]);
        }
        Settings::set('terminal_worker', '');
    }
});

test('terminal files from a USB drive: attlog.dat brings the punches, user.dat the names; other files are refused', function () use ($zkDir) {
    $id = DB::insert('devices', ['serial_number' => 'USB01', 'name' => 'USB', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => 1, 'approved' => 0]);
    try {
        $log = "        1\t2026-12-01 08:01:02\t1\t0\t1\t0\r\n     1234\t2026-12-01 08:03:00\t1\t1\t15\t0\r\n";
        assert_eq(['kind' => 'punches', 'read' => 2, 'new' => 2], DevicePull::importUsb($id, $log));
        assert_eq(['kind' => 'punches', 'read' => 2, 'new' => 0], DevicePull::importUsb($id, $log), 'twice: nothing repeated');
        assert_eq('face', DB::val("SELECT verify_mode FROM attendance_logs WHERE device_id = ? AND device_pin = '1234' AND punch_time = '2026-12-01 08:03:00'", [$id]));
        foreach ([28 => pack('vCa5a8VxCvV', 7, 0, '', 'Sara', 0, 1, 0, 45) . pack('vCa5a8VxCvV', 8, 14, '', 'Omar', 0, 1, 0, 46),
            72 => pack('vCa8a24Vxa7xa24', 7, 0, '', 'Sara', 0, '1', '45') . pack('vCa8a24Vxa7xa24', 8, 14, '', 'Omar', 0, '1', '46')] as $size => $data) {
            DB::run('DELETE FROM device_users WHERE device_id = ?', [$id]);
            assert_eq(['kind' => 'people', 'read' => 2, 'new' => 2], DevicePull::importUsb($id, $data), "$size bytes each");
            assert_eq(['45' => 'Sara', '46' => 'Omar'], array_column(DB::all('SELECT pin, name FROM device_users WHERE device_id = ? ORDER BY pin', [$id]), 'name', 'pin'));
        }
        assert_throws(fn () => DevicePull::importUsb($id, str_repeat("%PDF-1.7 not a terminal file\n", 40)), RuntimeException::class);
        assert_throws(fn () => DevicePull::importUsb($id, ''), RuntimeException::class);
    } finally {
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
    }
});

test('ZK client: a terminal that announces a bigger punch table than it sends: what it has is read, without an error', function () use ($zkDir) {
    $att = array_map(static fn ($i) => ['pin' => (string) (300 + $i), 'time' => date('Y-m-d H:i:s', strtotime('2026-09-01 08:00:00') + $i * 60), 'state' => 0, 'verify' => 1], range(0, 699));
    $fake = start_fake_zk("$zkDir/claims.json", ['serial' => 'CLAIMS01', 'users' => [], 'attendance' => $att, 'claim_extra' => 40000]);
    try {
        foreach (['udp', 'tcp'] as $t) {
            $zk = (new ZkClient('127.0.0.1', $fake['port'], 0, $t, 1, 2))->connect();
            $rows = $zk->attendance();
            $zk->disconnect();
            assert_eq([700, '999'], [count($rows), end($rows)['pin']], $t);
        }
    } finally {
        stop_server($fake);
    }
});

test('ZK client: when big UDP blocks keep losing a packet, smaller blocks are asked for and every punch arrives', function () use ($zkDir) {
    $att = array_map(static fn ($i) => ['pin' => (string) (100 + $i), 'time' => date('Y-m-d H:i:s', strtotime('2026-10-01 08:00:00') + $i * 60), 'state' => 0, 'verify' => 1], range(0, 1199));
    $lossy = start_fake_zk("$zkDir/lossy.json", ['serial' => 'LOSSY01', 'tcp' => false, 'users' => [], 'attendance' => $att, 'lossy_over' => 4096]);
    try {
        $lines = [];
        $zk = (new ZkClient('127.0.0.1', $lossy['port'], 0, 'udp', 1, 2))->onLog(static function ($l) use (&$lines) { $lines[] = $l; })->connect();
        $rows = $zk->attendance();
        $zk->disconnect();
        assert_eq(1200, count($rows));
        assert_eq(['100', '2026-10-01 08:00:00'], [$rows[0]['pin'], $rows[0]['time']]);
        assert_eq(['1299', date('Y-m-d H:i:s', strtotime('2026-10-01 08:00:00') + 1199 * 60)], [$rows[1199]['pin'], $rows[1199]['time']]);
        assert_true((bool) preg_grep('/asking for smaller blocks \(4096 bytes\)/', $lines), 'smaller blocks');
        $sizes = array_column(fake_zk_state($lossy)['chunk_log'], 1);
        assert_true(max(array_slice($sizes, -5)) <= 4096, 'the later blocks are small: ' . implode(',', $sizes));
    } finally {
        stop_server($lossy);
    }
});

test('pull terminal: one connection per terminal: a second download waits for the first and then says so', function () use ($fake) {
    $d = DB::one("SELECT * FROM devices WHERE serial_number = 'K14ALEX01'");
    $c = App\Core\App::config('db');
    $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']), $c['user'], $c['pass']);
    $name = 'sama_pull_' . substr(md5((string) $c['name']), 0, 12) . '_' . $d['id'];
    assert_eq(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());   // another process is downloading from it
    $previousWait = DevicePull::$busyWait;
    DevicePull::$busyWait = 1;
    $before = DB::val('SELECT last_error FROM devices WHERE id = ?', [$d['id']]);
    try {
        $t = microtime(true);
        assert_throws(fn () => DevicePull::run($d), RuntimeException::class, 'still running');
        assert_true(microtime(true) - $t >= 0.9, 'waited for the other download');
        assert_eq($before, DB::val('SELECT last_error FROM devices WHERE id = ?', [$d['id']]), 'not the terminal\'s fault');
        assert_true(str_contains(DevicePull::explain('another download from this terminal is still running', $d), 'one program at a time'));
        $other->query("SELECT RELEASE_LOCK('$name')");
        assert_eq(0, DevicePull::run($d)['new'], 'free again');
        assert_eq(1, (int) $other->query("SELECT GET_LOCK('$name', 0)")->fetchColumn(), 'released after the download');
        $other->query("SELECT RELEASE_LOCK('$name')");
    } finally {
        DevicePull::$busyWait = $previousWait;
    }
});

test('pull terminal: an unreachable terminal records the error and keeps its commands queued', function () {
    $id = DB::insert('devices', ['serial_number' => 'IP-DEAD', 'name' => 'Assiut', 'mode' => 'pull', 'ip_address' => '127.0.0.1',
        'port' => free_port(), 'transport' => 'tcp', 'approved' => 1]);
    DeviceService::queue($id, "DATA UPDATE USERINFO PIN=1\tName=X");
    assert_throws(fn () => DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$id])), RuntimeException::class);
    $d = DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
    assert_true($d['last_error'] !== null && $d['last_pull_at'] !== null && $d['last_seen_at'] === null);
    assert_true(!DeviceService::isOnline($d['last_seen_at'], 'pull'));
    assert_eq('pending', DB::val('SELECT status FROM device_commands WHERE device_id = ?', [$id]));
    DB::run('DELETE FROM devices WHERE id = ?', [$id]);
});

test('scripts/pull-devices.php downloads from every IP terminal', function () use ($fake) {
    fake_zk_state($fake, static function ($s) {
        $s['attendance'][] = ['pin' => '1', 'time' => '2025-04-02 08:45:00', 'state' => 0, 'verify' => 1];
        return $s;
    });
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/pull-devices.php') . ' 2>&1', $out, $rc);
    $text = implode("\n", $out);
    assert_eq(0, $rc, $text);
    assert_true(str_contains($text, 'Alexandria K14 (127.0.0.1): 1 new punches'), $text);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/zk-test.php') . " --ip=127.0.0.1 --port={$fake['port']} --timeout=2 2>&1", $out, $rc);
    $text = implode("\n", $out);
    assert_true($rc === 0 && str_contains($text, 'TCP WORKS') && str_contains($text, 'punches   5 of 5 read') && str_contains($text, 'K14ALEX01'), $text);
    assert_true(!str_contains($text, '> cmd 1000'), 'packets only with --verbose');
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/zk-test.php') . " --ip=127.0.0.1 --port={$fake['port']} --timeout=2 --transport=tcp --verbose 2>&1", $out, $rc);
    $text = implode("\n", $out);
    assert_true($rc === 0 && str_contains($text, 'TCP WORKS') && str_contains($text, '> cmd 1000') && !str_contains($text, 'UDP WORKS'), $text);
    // --save (what zk-test.bat uses on Windows): the same lines go to the file
    $file = tempnam(sys_get_temp_dir(), 'zk');
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/zk-test.php') . " --ip=127.0.0.1 --port={$fake['port']} --timeout=2 --transport=udp --save=" . escapeshellarg($file) . ' 2>&1', $out, $rc);
    $saved = (string) file_get_contents($file);
    unlink($file);
    assert_true($rc === 0 && str_contains($saved, 'UDP WORKS') && trim($saved) === trim(implode("\n", $out)), $saved);

    // It says what the system knows, and does not fight with the system's own connection to the terminal
    $check = static function (string $more = '') use ($fake): string {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/zk-test.php') . " --ip=127.0.0.1 --port={$fake['port']} --timeout=1 --transport=tcp $more 2>&1", $out);
        return implode("\n", $out);
    };
    $text = $check();
    assert_true(str_contains($text, 'In the system: Alexandria K14') && str_contains($text, 'not connected') && str_contains($text, 'the same as here'), $text);
    assert_true(str_contains($check('--key=55'), 'ANOTHER ONE than here'));
    $d = DB::one("SELECT * FROM devices WHERE mode = 'pull' AND port = ?", [$fake['port']]);
    assert_true(DevicePull::borrow($d));   // the system is connected
    try {
        $text = $check();
        assert_true(str_contains($text, 'The system is talking to the terminal right now'), $text);
    } finally {
        DevicePull::giveBack($d);
    }
    assert_true(!str_contains($check(), 'right now, so this check may fail'), 'free again');
    fake_zk_state($fake, static fn ($s) => ['mute' => [ZkClient::CMD_CONNECT]] + $s);
    $text = $check();
    fake_zk_state($fake, static fn ($s) => ['mute' => []] + $s);
    assert_true(str_contains($text, 'FAILED') && str_contains($text, 'but the terminal is busy: another program'), $text);
});

test('web: add a terminal by IP address, test the connection and download from the page', function () use ($base, $fake) {
    DB::insert('users', ['username' => 'zk.hr', 'password_hash' => password_hash('zkhr1234', PASSWORD_DEFAULT), 'role' => 'hr']);
    $hr = web_login($base, 'zk.hr', 'zkhr1234');
    [, $page] = http('GET', "$base/devices", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'By IP address (pull)') && str_contains($page, 'IP 127.0.0.1:' . $fake['port']));
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    fake_zk_state($fake, static fn ($s) => ['serial' => 'TX628ASY1'] + $s);
    $form = ['_csrf' => $m[1], 'mode' => 'pull', 'name' => 'Assiut TX628', 'ip_address' => '127.0.0.1', 'port' => $fake['port'], 'comm_key' => '0', 'transport' => 'udp'];
    [$code] = http('POST', "$base/devices", http_build_query($form), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $d = DB::one("SELECT * FROM devices WHERE name = 'Assiut TX628'");
    assert_eq(['pull', 'TX628ASY1', 'udp'], [$d['mode'], $d['serial_number'], $d['transport']]);
    [, $show] = http('GET', "$base/devices/{$d['id']}", '', 'text/plain', [$hr]);
    assert_true(str_contains($show, 'Terminal added.') && str_contains($show, 'new punches downloaded'), 'flash after adding');
    [$code] = http('POST', "$base/devices/{$d['id']}/command", http_build_query(['_csrf' => $m[1], 'action' => 'test']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    [, $show] = http('GET', "$base/devices/{$d['id']}", '', 'text/plain', [$hr]);
    assert_true(str_contains($show, 'Connected over UDP') && str_contains($show, 'serial TX628ASY1'), 'test connection flash');
    // Another worker owns the terminal. No duplicate download, false offline or fictitious queue.
    $lock = 'sama_pull_' . substr(md5((string) App\Core\App::config('db')['name']), 0, 12) . '_' . $d['id'];
    assert_true(DB::lock($lock));
    try {
        foreach (['test' => 'Test deferred', 'download' => 'No second download started'] as $action => $message) {
            http('POST', "$base/devices/{$d['id']}/command", http_build_query(['_csrf' => $m[1], 'action' => $action]), 'application/x-www-form-urlencoded', [$hr]);
            [, $page] = http('GET', "$base/devices/{$d['id']}", '', 'text/plain', [$hr]);
            assert_true(str_contains($page, $message) && str_contains($page, 'Terminal in use'), $message);
            assert_true(!str_contains($page, 'Queued changes will be sent'));
        }
    } finally {
        DB::unlock($lock);
    }
    // The terminal has a Comm Key: the page says so and what to do; typing it on the page fixes it.
    fake_zk_state($fake, static fn ($s) => ['comm_key' => 777] + $s);
    http('POST', "$base/devices/{$d['id']}/command", http_build_query(['_csrf' => $m[1], 'action' => 'test']), 'application/x-www-form-urlencoded', [$hr]);
    [, $show] = http('GET', "$base/devices/{$d['id']}", '', 'text/plain', [$hr]);
    assert_true(str_contains($show, 'Responding, Comm Key rejected'));
    assert_true(str_contains($show, 'has a Comm Key (communication password) and 0 is not it'), 'Comm Key advice');
    assert_true(str_contains($show, 'If the terminal itself shows 0: switch it off and on'), 'advice when the terminal shows 0');
    $form = ['_csrf' => $m[1], 'mode' => 'pull', 'name' => 'Assiut TX628', 'ip_address' => '127.0.0.1', 'port' => $fake['port'], 'comm_key' => '777', 'transport' => 'udp'];
    http('POST', "$base/devices/{$d['id']}", http_build_query($form), 'application/x-www-form-urlencoded', [$hr]);
    http('POST', "$base/devices/{$d['id']}/command", http_build_query(['_csrf' => $m[1], 'action' => 'test']), 'application/x-www-form-urlencoded', [$hr]);
    [, $show] = http('GET', "$base/devices/{$d['id']}", '', 'text/plain', [$hr]);
    assert_true(str_contains($show, 'Connected over UDP') && !str_contains($show, 'Last try'), 'connected after typing the Comm Key');
    fake_zk_state($fake, static fn ($s) => ['comm_key' => 0] + $s);
    DB::update('devices', ['comm_key' => 0], 'id = ?', [$d['id']]);
    $form = ['_csrf' => $m[1], 'mode' => 'pull', 'name' => 'Assiut TX628', 'ip_address' => 'bad ip!', 'port' => '4370'];
    http('POST', "$base/devices/{$d['id']}", http_build_query($form), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq('127.0.0.1', DB::val('SELECT ip_address FROM devices WHERE id = ?', [$d['id']]));
});

test('zk-bridge.php forwards a LAN terminal to an online server like a push terminal', function () use ($base, $zkDir, $nightEmp) {
    $br = start_fake_zk("$zkDir/bridge.json", ['serial' => 'TX628CAI2', 'tcp' => false,
        'users' => [['uid' => 4, 'user_id' => '700', 'name' => 'Already There', 'privilege' => 0, 'password' => '', 'card' => 0, 'group' => '1']],
        'attendance' => [['pin' => '2', 'time' => '2025-04-03 07:58:00', 'state' => 0, 'verify' => 1]]]);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/zk-bridge.php')
        . " --server=$base --device=127.0.0.1 --port={$br['port']} --state=" . escapeshellarg("$zkDir/bridge-state.json") . ' 2>&1';
    try {
        exec($cmd, $out);
        assert_true(str_contains(implode("\n", $out), 'TX628CAI2 is waiting for approval'), implode("\n", $out));
        $dev = DB::one("SELECT * FROM devices WHERE serial_number = 'TX628CAI2'");
        assert_eq(0, (int) $dev['approved']);
        DB::update('devices', ['approved' => 1], 'id = ?', [$dev['id']]);
        DeviceService::queue((int) $dev['id'], DeviceService::userCommand(DB::one('SELECT * FROM employees WHERE id = ?', [$nightEmp])));
        $out = [];
        exec($cmd, $out);
        assert_true(str_contains(implode("\n", $out), 'TX628CAI2: 1 punches sent, 1 commands run'), implode("\n", $out));
        assert_eq($nightEmp, (int) DB::val("SELECT employee_id FROM attendance_logs WHERE device_id = ? AND punch_time = '2025-04-03 07:58:00'", [$dev['id']]));
        assert_eq(['700', '2'], array_map('strval', array_column(fake_zk_state($br)['users'], 'user_id')));
        assert_eq('done', DB::val('SELECT status FROM device_commands WHERE device_id = ?', [$dev['id']]));
    } finally {
        stop_server($br);
    }
});
// ---------------------------------------------------------------- the people on the terminals, linking their numbers
test('terminal people: read after a download from an IP terminal, and from what push terminals upload and confirm', function () use ($base, $fake) {
    $k14 = (int) DB::val("SELECT id FROM devices WHERE serial_number = 'K14ALEX01'");
    $people = static fn (int $id) => array_column(DB::all('SELECT pin, name, privilege FROM device_users WHERE device_id = ? ORDER BY pin', [$id]), null, 'pin');
    assert_eq(['Boss', 14], [$people($k14)['9001']['name'], (int) $people($k14)['9001']['privilege']]);
    fake_zk_state($fake, static function ($s) {
        $s['users'][] = ['uid' => 50, 'user_id' => '4242', 'name' => 'New Face', 'privilege' => 0, 'password' => '', 'card' => 0, 'group' => '1'];
        return $s;
    });
    DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$k14]));   // the count changed: the list is read again
    assert_eq('New Face', $people($k14)['4242']['name'] ?? null);
    assert_true(DB::val('SELECT users_read_at FROM devices WHERE id = ?', [$k14]) !== null);
    // Terminals set to Arabic keep names in the Windows code page
    assert_eq('محمد علي', DeviceService::text(iconv('UTF-8', 'CP1256', 'محمد علي')));
    assert_eq('Ali', DeviceService::text("Ali\0\0\0"));

    $push = (int) DB::val("SELECT id FROM devices WHERE serial_number = 'TEST001'");
    http('POST', "$base/iclock/cdata?SN=TEST001&table=OPERLOG&Stamp=9", "USER PIN=77\tName=Push Person\tPri=14\tPasswd=\tCard=\tGrp=1\n");
    assert_eq(['Push Person', 14], [$people($push)['77']['name'] ?? null, (int) ($people($push)['77']['privilege'] ?? 0)]);
    DeviceService::queue($push, "DATA UPDATE USERINFO PIN=78\tName=Sent Person\tPri=0");
    [, $res] = http('GET', "$base/iclock/getrequest?SN=TEST001");
    assert_true((bool) preg_match('/^C:(\d+):DATA UPDATE USERINFO PIN=78/m', $res, $m), $res);
    http('POST', "$base/iclock/devicecmd?SN=TEST001", "ID={$m[1]}&Return=0&CMD=DATA\n");
    assert_eq('Sent Person', $people($push)['78']['name'] ?? null);
    DeviceService::queue($push, 'DATA DELETE USERINFO PIN=78');
    [, $res] = http('GET', "$base/iclock/getrequest?SN=TEST001");
    assert_true((bool) preg_match('/^C:(\d+):DATA DELETE USERINFO PIN=78/m', $res, $m), $res);
    http('POST', "$base/iclock/devicecmd?SN=TEST001", "ID={$m[1]}&Return=0&CMD=DATA\n");
    assert_true(!isset($people($push)['78']));
});

test('IP terminal: employees are uploaded at the first download only if nobody is on it; nobody else on the terminal is renamed', function () use ($fake, $zkDir) {
    // A terminal with its own people: left as it is, so its numbers can be linked first
    $full = DB::insert('devices', ['serial_number' => 'IP-FULL', 'name' => 'Full', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $fake['port'], 'approved' => 1]);
    $before = count(fake_zk_state($fake)['users']);
    $r = DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$full]));
    assert_true($r['people'] > 0 && $r['uploaded'] === null, json_encode($r));
    assert_eq([0, $before], [(int) DB::val('SELECT COUNT(*) FROM device_commands WHERE device_id = ?', [$full]), count(fake_zk_state($fake)['users'])]);
    assert_eq(null, DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$full]))['people'], 'only at the first contact');
    DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$full]);
    DB::run('DELETE FROM devices WHERE id = ?', [$full]);
    // An empty terminal gets every active employee
    $empty = start_fake_zk("$zkDir/empty.json", ['serial' => 'EMPTY01', 'users' => [
        ['uid' => 1, 'user_id' => '1', 'name' => 'Admin', 'privilege' => 14, 'password' => '1', 'card' => 0, 'group' => '1'],
    ], 'attendance' => []]);
    try {
        $id = DB::insert('devices', ['serial_number' => 'IP-EMPTY', 'name' => 'Empty', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => $empty['port'], 'approved' => 1]);
        $r = DevicePull::run(DB::one('SELECT * FROM devices WHERE id = ?', [$id]));
        assert_true($r['uploaded'] > 0 && $r['done'] > 0 && $r['people'] === null, json_encode($r));
        $users = array_column(fake_zk_state($empty)['users'], 'name', 'user_id');
        assert_eq('Admin', $users['1'] ?? null, 'a terminal admin is not renamed');   // employee T1 has number 1 as well
        assert_eq((string) DevicePull::SOMEONE_ELSE, DB::val("SELECT return_code FROM device_commands WHERE device_id = ? AND command LIKE 'DATA UPDATE USERINFO PIN=1\t%'", [$id]));
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
    } finally {
        stop_server($empty);
    }
    assert_true(PinLink::clash('Admin', 'Test One') && !PinLink::clash('Mohamed Ali', 'Mohammed Ali') && !PinLink::clash('Ahmed Ha', 'Ahmed Hassan')
        && !PinLink::clash('Ahmed Hassan', 'أحمد حسن') && !PinLink::clash('M. Saeed', 'Mahmoud Saeed') && !PinLink::clash('T One', 'Test Renamed'), 'clash');
});

$linkDev = DB::insert('devices', ['serial_number' => 'LINK01', 'name' => 'Link test', 'mode' => 'pull', 'ip_address' => '127.0.0.1', 'port' => 1, 'approved' => 0]);
test('linking numbers: suggestions by name (cut short, any Arabic spelling) and by code; a number that is someone else\'s on the terminal', function () use ($linkDev) {
    assert_eq(['احمد', 'عبدالرحمن'], PinLink::tokens('أحمد  عبد الرحمن'));
    assert_eq(['abdelrahman', 'said'], PinLink::tokens('Abd El-Rahman Said'));
    $mk = static fn (string $code, string $first, string $last, ?string $pin = null) => DB::insert('employees',
        ['code' => $code, 'first_name' => $first, 'last_name' => $last, 'device_pin' => $pin, 'hire_date' => '2025-01-01']);
    $ahmed = $mk('LK-1', 'Ahmed', 'Hassan Lotfy', '70001');   // given number 70001, which is the terminal admin's
    $mona = $mk('LK-2', 'Mona', 'Adel');
    $abd = $mk('LK-3', 'عبدالله', 'السيد');
    $zed = $mk('E70005', 'Zed', 'Unique');
    $twin = $mk('LK-6', 'Twin', 'Name');
    DevicePull::storeUsers($linkDev, array_map(static fn ($u) => ['user_id' => $u[0], 'name' => $u[1], 'privilege' => $u[2] ?? 0], [
        ['70001', 'Admin Office', 14], ['70002', 'Ahmed Hassan'], ['70003', 'mona adel'], ['70004', 'عبد الله السي'],
        ['70005', ''], ['70009', 'Somebody Else'], ['70010', 'Twin Name'], ['70011', 'Twin Name'],
    ]));
    $punch = static fn (string $pin, string $time, ?int $emp) => DB::insert('attendance_logs',
        ['employee_id' => $emp, 'device_pin' => $pin, 'punch_time' => $time, 'source' => 'device', 'device_id' => $linkDev]);
    $punch('70001', '2025-02-03 08:00:00', $ahmed);   // the admin's punch, counted for Ahmed by mistake
    DB::insert('attendance_logs', ['employee_id' => $ahmed, 'device_pin' => '70001', 'punch_time' => '2025-02-03 17:00:00', 'source' => 'device',
        'device_id' => DB::val("SELECT id FROM devices WHERE serial_number = 'TEST001'")]);   // another terminal, where 70001 is Ahmed
    $punch('70002', '2024-12-31 09:00:00', null);     // before Ahmed was hired
    $punch('70002', '2025-02-04 09:00:00', null);
    $punch('70011', '2025-02-04 09:05:00', null);

    $rows = array_column(PinLink::build()['rows'], null, 'pin');
    $sug = static fn (string $pin) => [(int) ($rows[$pin]['suggest']['id'] ?? 0), $rows[$pin]['reason']];
    assert_eq(['mismatch', true], [$rows['70001']['state'], $rows['70001']['admin']]);
    assert_eq([$ahmed, 'name'], $sug('70002'));   // not held back by the wrong number 70001
    assert_eq([$mona, 'name'], $sug('70003'));
    assert_eq([$abd, 'name'], $sug('70004'));
    assert_eq([$zed, 'code'], $sug('70005'));
    assert_eq(['unlinked', null], [$rows['70009']['state'], $rows['70009']['suggest']]);
    assert_eq([[0, null], [$twin, 'name']], [$sug('70010'), $sug('70011')]);   // two numbers, same name: the one that punches
    assert_eq([1, 2], [$rows['70011']['unknown'], $rows['70002']['unknown']]);
});

test('linking numbers: saving moves the number\'s punches (from the hire date), one number per employee, nothing deleted from the terminals', function () use ($linkDev) {
    $id = static fn (string $code) => (int) DB::val('SELECT id FROM employees WHERE code = ?', [$code]);
    $owner = static fn (string $pin, string $time) => DB::val('SELECT employee_id FROM attendance_logs WHERE device_id = ? AND device_pin = ? AND punch_time = ?', [$linkDev, $pin, $time]);
    $r = PinLink::apply(['70002' => 'LK-1', '70003' => 'Mona Adel', '70009' => 'NOPE', '70010' => 'LK-6', '70011' => 'LK-6', 'bad pin!' => 'LK-2']);
    assert_eq([2, 0, 2, 3], [$r['linked'], $r['unlinked'], $r['moved'], count($r['errors'])], implode(' | ', $r['errors']));
    assert_eq(['70002', '70003', null], [DB::val('SELECT device_pin FROM employees WHERE id = ?', [$id('LK-1')]),
        DB::val('SELECT device_pin FROM employees WHERE id = ?', [$id('LK-2')]), DB::val('SELECT device_pin FROM employees WHERE id = ?', [$id('LK-6')])]);
    assert_eq($id('LK-1'), (int) $owner('70002', '2025-02-04 09:00:00'));
    assert_eq([null, null], [$owner('70002', '2024-12-31 09:00:00'), $owner('70001', '2025-02-03 08:00:00')]);   // before hiring; the admin's
    assert_eq($id('LK-1'), (int) DB::val("SELECT employee_id FROM attendance_logs WHERE device_pin = '70001' AND punch_time = '2025-02-03 17:00:00'"), 'the other terminal\'s punch stays');
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM device_commands WHERE command LIKE 'DATA DELETE USERINFO PIN=7000%'"));
    assert_true((int) DB::val("SELECT COUNT(*) FROM device_commands WHERE command LIKE 'DATA UPDATE USERINFO PIN=70002\tName=Ahmed Hassan Lotfy%'") > 0, 'the terminals get the name');

    $r = PinLink::apply(['70003' => '']);   // unlinked: its punches count for nobody, Mona has no number
    assert_eq([0, 1], [$r['linked'], $r['unlinked']]);
    assert_eq(null, DB::val('SELECT device_pin FROM employees WHERE id = ?', [$id('LK-2')]));
    // Accept all suggestions
    $all = PinLink::suggestions();
    assert_eq(['70003' => 'LK-2', '70004' => 'LK-3', '70005' => 'E70005', '70011' => 'LK-6'], array_intersect_key($all, array_flip(['70003', '70004', '70005', '70010', '70011'])));
    $r = PinLink::apply($all);
    assert_true($r['linked'] >= 4 && !$r['errors'], json_encode($r));
    assert_eq($id('LK-6'), (int) $owner('70011', '2025-02-04 09:05:00'));
});

test('numbers: a new employee gets a number no terminal or punch uses; a changed number that punched stays on the terminals', function () use ($linkDev) {
    $next = (int) DB::one("SHOW TABLE STATUS LIKE 'employees'")['Auto_increment'];
    DB::insert('device_users', ['device_id' => $linkDev, 'pin' => (string) $next, 'name' => 'Old Timer', 'updated_at' => now()]);
    DB::insert('device_users', ['device_id' => $linkDev, 'pin' => (string) ($next + 1), 'name' => 'Old Timer 2', 'updated_at' => now()]);
    DB::insert('attendance_logs', ['device_pin' => (string) ($next + 2), 'punch_time' => '2025-02-05 08:00:00', 'source' => 'device', 'device_id' => $linkDev]);
    $r = Importer::employees([['Code', 'Name'], ['NP-1', 'New Pin One'], ['NP-2', 'New Pin Two']]);
    assert_eq(2, $r['created'], json_encode($r['errors']));
    assert_eq([(string) ($next + 3), (string) ($next + 4)], [DB::val("SELECT device_pin FROM employees WHERE code = 'NP-1'"), DB::val("SELECT device_pin FROM employees WHERE code = 'NP-2'")]);

    $e = DB::one("SELECT * FROM employees WHERE code = 'LK-1'");
    $deletes = static fn (string $pin) => (int) DB::val('SELECT COUNT(*) FROM device_commands WHERE command = ?', ['DATA DELETE USERINFO PIN=' . $pin]);
    DeviceService::syncEmployee(['device_pin' => '79999'] + $e, '70002');   // 70002 punched: maybe someone else's there
    DeviceService::syncEmployee(['device_pin' => '79999'] + $e, '79998');   // never used: removed
    assert_eq([0, true], [$deletes('70002'), $deletes('79998') > 0]);
});

test('automatic link: number 30 is the employee with code 30, by itself; what is doubtful waits for HR', function () use ($linkDev, $base) {
    $second = DB::insert('devices', ['serial_number' => 'LINK02', 'name' => 'Link two', 'mode' => 'push', 'approved' => 1]);
    $mk = static fn (string $code, string $name, ?string $pin = null, array $more = []) => DB::insert('employees',
        ['code' => $code, 'first_name' => $name, 'last_name' => 'Auto', 'device_pin' => $pin, 'hire_date' => '2025-01-01'] + $more);
    $pin = static fn (int $id) => DB::val('SELECT device_pin FROM employees WHERE id = ?', [$id]);
    $owner = static fn (string $n) => array_map('intval', array_column(DB::all('SELECT employee_id FROM attendance_logs WHERE device_pin = ? ORDER BY punch_time', [$n]), 'employee_id'));
    $person = static fn (int $dev, string $n, string $name) => DB::insert('device_users', ['device_id' => $dev, 'pin' => $n, 'name' => $name, 'updated_at' => now()]);
    $punch = static fn (string $n, string $time, int $dev) => DeviceService::storePunches($dev, [[$n, $time, 0, 1]]);
    $before = PinLink::plan();
    try {
        // A punch of a number nobody has: linked at once, on every terminal; an exact match only
        $a = $mk('880030', 'Amal', '990001');
        $lead = $mk('0880031', 'Lead', '990002');
        DB::insert('attendance_logs', ['device_pin' => '880030', 'punch_time' => '2025-02-02 09:00:00', 'source' => 'device', 'device_id' => $linkDev]);
        assert_eq(1, $punch('880030', '2025-02-03 09:00:00', $second));
        assert_eq(['880030', [$a, $a]], [$pin($a), $owner('880030')]);
        $punch('880031', '2025-02-03 09:00:00', $second);
        assert_eq(['0880031', [0]], [$pin($lead), $owner('880031')], 'code 0880031 has number 0880031; 880031 is another one');
        // The list of people from a terminal is enough
        $b = $mk('880032', 'Basma', '990003');
        DB::insert('device_users', ['device_id' => $second, 'pin' => '880032', 'name' => 'basma auto', 'updated_at' => now()]);
        PinLink::auto();
        assert_eq('880032', $pin($b));
        // Someone who only carries the number (never punched, not on a terminal) gets a free one
        $c = $mk('880033', 'Carim', '990004');
        $carrier = $mk('AU-X', 'Carrier', '880033');
        $punch('880034', '2025-02-03 09:00:00', $second);   // nobody's code: nothing happens
        assert_eq('990004', $pin($c));
        PinLink::auto();
        assert_eq('880033', $pin($c));
        assert_true(!in_array($pin($carrier), [null, '', '880033'], true), 'a free number: ' . $pin($carrier));

        // Left for HR: held by someone who punches with it, an employee who punches with another number,
        // someone else's name on the terminal, two people on two terminals
        $held = $mk('880040', 'Hala', '990005');
        $holder = $mk('AU-H', 'Holder', '880040');
        $punch('880040', '2025-02-04 09:00:00', $second);
        $two = $mk('880041', 'Tarek', '990006');
        $punch('990006', '2025-02-04 09:00:00', $second);
        $punch('880041', '2025-02-04 09:00:00', $second);
        $person($second, '880042', 'Somebody Else');
        $named = $mk('880042', 'Nada', '990007');
        $person($second, '880043', 'Sameh Auto');
        $person($linkDev, '880043', 'Wael Person');
        $twin = $mk('880043', 'Sameh', '990008');
        PinLink::auto();
        assert_eq(['990005', '880040', '990006', '990007', '990008'], array_map($pin, [$held, $holder, $two, $named, $twin]));
        assert_eq([[$holder], [$two], [0]], [$owner('880040'), $owner('990006'), $owner('880041')]);
        $check = array_diff_key(PinLink::plan()['check'], $before['check']);
        assert_eq(['880040' => 'held', '880041' => 'other', '880042' => 'name', '880043' => 'name'], array_map(static fn ($c) => $c['why'], $check));
        // ... but not when the name on the terminal says it is the employee's and not the holder's
        $person($second, '880044', 'Yasser Auto');
        $yes = $mk('880044', 'Yasser', '990009');
        $wrong = DB::insert('employees', ['code' => 'AU-W', 'first_name' => 'Wrong', 'last_name' => 'Holder', 'device_pin' => '880044', 'hire_date' => '2025-01-01']);
        $punch('880044', '2025-02-04 09:00:00', $second);
        assert_eq([$wrong], $owner('880044'));
        PinLink::auto();
        assert_eq(['880044', [$yes]], [$pin($yes), $owner('880044')]);

        // HR's page: the four wait there with a reason, and one button links them (not the two people)
        DB::insert('users', ['username' => 'al.hr', 'password_hash' => password_hash('alhr12345', PASSWORD_DEFAULT), 'role' => 'hr']);
        $hr = web_login($base, 'al.hr', 'alhr12345');
        assert_true(str_contains(http('GET', "$base/devices", '', 'text/plain', [$hr])[1], '/devices/link?show=code'), 'the terminals page tells');
        [, $page] = http('GET', "$base/devices/link?show=code", '', 'text/plain', [$hr]);
        foreach (['880040', '880041', '880042', '880043'] as $n) {
            assert_true(str_contains($page, "name=\"pin[$n]\""), $n);
        }
        assert_true(!str_contains($page, 'name="pin[880030]"') && str_contains($page, 'Another employee already punches') && str_contains($page, 'already punches with number 990006'));
        preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
        $post = static fn (array $d) => http('POST', "$base/devices/link", http_build_query(['_csrf' => $m[1]] + $d), 'application/x-www-form-urlencoded', [$hr]);
        assert_eq(302, $post(['accept' => 'codes'])[0]);
        assert_eq(['880040', '880041', '880042', '990008'], array_map($pin, [$held, $two, $named, $twin]));
        assert_eq([[$held], [$two], [$two]], [$owner('880040'), $owner('880041'), $owner('990006')]);

        // Linked by the first terminal, then another branch's list has someone else under the same number
        $sara = $mk('880050', 'Sara', '990010');
        $person($second, '880050', 'Sara Auto');
        PinLink::auto();
        assert_eq(['880050', false], [$pin($sara), isset(PinLink::plan()['check']['880050'])]);
        $person($linkDev, '880050', 'Zeyad Person');
        assert_eq(['id' => $sara, 'why' => 'two'], PinLink::plan()['check']['880050']);
        assert_true(!isset(PinLink::codeChanges()['880050']));
        assert_true(str_contains(http('GET', "$base/devices/link?show=code", '', 'text/plain', [$hr])[1], 'form="same-person" name="same" value="880050"'));
        $post(['same' => '880050']);
        assert_eq(['880050', false], [$pin($sara), isset(PinLink::plan()['check']['880050'])], 'the same person: HR said so');

        // What HR links or unlinks by hand stays
        $post(['was' => ['880030' => '880030'], 'pin' => ['880030' => '']]);
        $punch('880030', '2025-02-05 09:00:00', $second);
        assert_eq([null, [0, 0, 0]], [$pin($a), $owner('880030')]);
        $post(['was' => ['880030' => ''], 'pin' => ['880030' => 'AU-H']]);
        PinLink::auto();
        assert_eq(['880030', null], [$pin($holder), $pin($a)]);
        assert_true(!isset(PinLink::plan()['check']['880030']), 'HR decided');
    } finally {
        DB::run("DELETE FROM users WHERE username = 'al.hr'");
        DB::run("DELETE FROM attendance_logs WHERE device_pin LIKE '8800%' OR device_pin LIKE '9900%'");
        DB::run("DELETE FROM device_users WHERE pin LIKE '8800%'");
        DB::run("DELETE FROM employees WHERE last_name = 'Auto' OR code = 'AU-W'");
        DB::run('DELETE FROM devices WHERE id = ?', [$second]);
    }
});

test('automatic link: a new or imported employee gets their code as number; an update keeps the links made by hand', function () use ($linkDev) {
    $pin = static fn (string $code) => DB::val('SELECT device_pin FROM employees WHERE code = ?', [$code]);
    DB::insert('attendance_logs', ['device_pin' => '880060', 'punch_time' => '2025-02-03 09:00:00', 'source' => 'device', 'device_id' => $linkDev]);
    DB::insert('device_users', ['device_id' => $linkDev, 'pin' => '880062', 'name' => 'Other Person', 'updated_at' => now()]);
    $r = Importer::employees([['Code', 'Name', 'Hire date'], ['880060', 'Imp One', '2025-01-01'], ['880061', 'Imp Two', '2025-01-01'], ['880062', 'Imp Three', '2025-01-01'], ['IMP-L', 'Imp Letters', '2025-01-01']]);
    assert_eq(4, $r['created'], json_encode($r['errors']));
    assert_eq(['880060', '880061'], [$pin('880060'), $pin('880061')]);
    assert_eq((int) DB::val("SELECT id FROM employees WHERE code = '880060'"), (int) DB::val("SELECT employee_id FROM attendance_logs WHERE device_pin = '880060'"), 'the older punch is theirs');
    assert_true(!in_array($pin('880062'), [null, '880062'], true), 'the terminal has someone else under that number');
    assert_true(DeviceService::freePin(880060) !== '880060' && DeviceService::freePin(880061) !== '880061');

    // Update from the version before: employee 880061 was linked by hand to number 880070, where they punch
    $id = (int) DB::val("SELECT id FROM employees WHERE code = '880061'");
    DB::update('employees', ['device_pin' => '880070'], 'id = ?', [$id]);
    DB::insert('attendance_logs', ['device_pin' => '880070', 'employee_id' => $id, 'punch_time' => '2025-02-03 09:00:00', 'source' => 'device', 'device_id' => $linkDev]);
    DB::insert('attendance_logs', ['device_pin' => '880061', 'punch_time' => '2025-02-03 09:00:00', 'source' => 'device', 'device_id' => $linkDev]);
    DB::update('employees', ['device_pin' => 'old60'], 'code = ?', ['880060']);
    DB::run('DELETE FROM pin_choices WHERE employee_id = ?', [$id]);
    Settings::set('schema_version', '35');
    Installer::migrate();
    minute_rules();
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
    assert_eq([$id, '880070', '880060'], [(int) DB::val("SELECT employee_id FROM pin_choices WHERE pin = '880070'"), $pin('880061'), $pin('880060')]);
    DB::run("DELETE FROM attendance_logs WHERE device_pin LIKE '8800%'");
    DB::run("DELETE FROM device_users WHERE pin LIKE '8800%'");
    DB::run("DELETE FROM payslips WHERE employee_id IN (SELECT id FROM employees WHERE code LIKE '8800%' OR code = 'IMP-L')"); // the upgrade works out the drafts again
    DB::run("DELETE FROM employees WHERE code LIKE '8800%' OR code = 'IMP-L'");
});

test('web: HR links numbers on the page and reads the names from the terminals; other users cannot open it', function () use ($base) {
    DB::insert('users', ['username' => 'link.hr', 'password_hash' => password_hash('linkhr12', PASSWORD_DEFAULT), 'role' => 'hr']);
    $nine = DB::insert('employees', ['code' => 'LK-9', 'first_name' => 'Somebody', 'last_name' => 'Elsewhere', 'hire_date' => '2024-01-01']);
    $hr = web_login($base, 'link.hr', 'linkhr12');
    [, $page] = http('GET', "$base/devices", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'are not linked to an employee') && str_contains($page, '/devices/link'), 'unlinked alert');
    [$code, $page] = http('GET', "$base/devices/link?q=70009", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true(str_contains($page, 'Somebody Else') && str_contains($page, 'name="pin[70009]"') && str_contains($page, '<option value="LK-9"'), 'row and employee list');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    [$code] = http('POST', "$base/devices/link", http_build_query(['_csrf' => $m[1], 'pin' => ['70009' => 'LK-9'], 'was' => ['70009' => '']]), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    [, $page] = http('GET', "$base/devices/link?show=linked&q=70009", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '1 numbers linked'), 'flash');
    assert_eq('70009', DB::val('SELECT device_pin FROM employees WHERE id = ?', [$nine]));
    [, $sheet] = http('GET', "$base/devices/link?q=70009&export=1", '', 'text/plain', [$hr]);
    assert_true(str_starts_with($sheet, 'PK') || str_contains($sheet, '70009'), 'export');

    [$code] = http('POST', "$base/devices/link/read", http_build_query(['_csrf' => $m[1]]), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    [, $page] = http('GET', "$base/devices/link", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Read from the terminals.') && str_contains($page, 'K14'), 'read flash');

    $emp = DB::insert('employees', ['code' => 'LK-E', 'first_name' => 'Plain', 'last_name' => 'Employee']);
    DB::insert('users', ['username' => 'link.emp', 'password_hash' => password_hash('linkemp1', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emp]);
    [$code] = http('GET', "$base/devices/link", '', 'text/plain', [web_login($base, 'link.emp', 'linkemp1')]);
    assert_eq(403, $code);
});

test('automatic download: every 5 minutes while the system is in use, one at a time, started by a page load', function () use ($base, $fake) {
    $c = App\Core\App::config('db');
    $other = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']), $c['user'], $c['pass']);
    $lock = 'sama_pull_' . substr(md5((string) $c['name']), 0, 12);
    $k14 = (int) DB::val("SELECT id FROM devices WHERE serial_number = 'K14ALEX01'");
    Settings::set('device_auto_pull', '1');
    try {
        DB::run("UPDATE devices SET last_pull_at = '2000-01-01 00:00:00' WHERE mode = 'pull'");
        Settings::set('device_pull_next', '0');
        assert_true(DevicePull::isDue());
        $other->query("SELECT GET_LOCK('$lock', 0)");   // another download is running
        assert_eq([], DevicePull::runDue());
        assert_true(!DevicePull::isDue() && DevicePull::isDue(time() + 301), 'due again in 5 minutes');
        $other->query("SELECT RELEASE_LOCK('$lock')");
        $r = DevicePull::runDue(time() + 301);
        assert_true(is_array($r[$k14] ?? null), json_encode($r));
        assert_eq([], DevicePull::runDue(), 'just downloaded: nothing due');

        DB::run("UPDATE devices SET last_pull_at = '2000-01-01 00:00:00' WHERE mode = 'pull'");
        Settings::set('device_pull_next', '0');
        fake_zk_state($fake, static function ($s) {
            $s['attendance'][] = ['pin' => '1', 'time' => '2025-04-05 08:30:00', 'state' => 0, 'verify' => 1];
            return $s;
        });
        http('GET', "$base/login");
        $found = 0;
        for ($i = 0; $i < 100 && !$found; $i++) {
            usleep(100000);
            $found = (int) DB::val("SELECT COUNT(*) FROM attendance_logs WHERE device_id = ? AND punch_time = '2025-04-05 08:30:00'", [$k14]);
        }
        assert_eq(1, $found, 'downloaded after the page was sent');
        Settings::set('device_auto_pull', '0');
        Settings::set('device_pull_next', '0');
        assert_true(!DevicePull::isDue(), 'off in Settings');
    } finally {
        Settings::set('device_auto_pull', '0');
    }
});
test('attendance only: live read by exact code, missing punch, checkout, pending commands and duplicates', function () use ($zkDir, $base) {
    $d = add_days(today(), -7);
    $person = DB::insert('employees', ['code' => '846321', 'first_name' => 'Live', 'last_name' => 'Test', 'hire_date' => '2025-01-01']);
    $terminal = start_fake_zk("$zkDir/live.json", ['serial' => 'LIVE628', 'users' => [], 'attendance' => [
        ['pin' => '846321', 'time' => "$d 09:03:00", 'state' => 0, 'verify' => 1],
        ['pin' => '989898', 'time' => "$d 09:04:00", 'state' => 0, 'verify' => 1],
    ]]);
    $id = DB::insert('devices', ['serial_number' => 'LIVE628', 'name' => 'Live TX628', 'mode' => 'pull', 'approved' => 1,
        'ip_address' => '127.0.0.1', 'port' => $terminal['port'], 'transport' => 'tcp', 'attendance_only' => 1]);
    try {
        DB::insert('device_commands', ['device_id' => $id, 'command' => 'CLEAR LOG', 'created_at' => now()]);
        $hr = web_login($base, 'zk.hr', 'zkhr1234');
        [, $page] = http('GET', "$base/attendance", '', 'text/plain', [$hr]);
        assert_true(str_contains($page, 'Live TX628') && str_contains($page, 'data-live-device'));
        preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
        $post = static fn ($path, $args = []) => http('POST', "$base/devices/$id/$path", http_build_query(['_csrf' => $m[1]] + $args), 'application/x-www-form-urlencoded', [$hr]);
        assert_eq(400, $post('command', ['action' => 'clear_log'])[0]);
        [$code, $body] = $post('live');
        assert_eq([200, true], [$code, json_decode($body, true)['live']]);
        $day = static fn () => AttendanceEngine::compute($d, $d, ['employee_id' => $person])[$person]['days'][$d];
        assert_eq(["$d 09:03:00", null, true], [$day()['in'], $day()['out'], $day()['incomplete']]);
        fake_zk_state($terminal, static function ($s) use ($d) {
            $s['attendance'][] = ['pin' => '846321', 'time' => "$d 17:04:00", 'state' => 1, 'verify' => 1];
            return $s;
        });
        DB::update('devices', ['last_pull_at' => null], 'id = ?', [$id]);
        assert_eq(200, $post('live')[0]);
        assert_eq("$d 17:04:00", $day()['out']);
        $newest = json_decode($post('live')[1], true)['newest'];
        assert_eq((int) DB::val('SELECT MAX(id) FROM attendance_logs WHERE device_id = ?', [$id]), $newest);
        // Where the background task runs the page leaves the terminal to it; one from before an update does not count
        DB::update('devices', ['live_at' => null], 'id = ?', [$id]);
        DevicePull::workerBeat();
        $answer = json_decode($post('live', ['after' => $newest, 'wait' => 5])[1], true);
        assert_eq([$newest, false, null], [$answer['newest'], $answer['live'], DB::val('SELECT live_at FROM devices WHERE id = ?', [$id])]);
        DevicePull::workerBeat('0000000/33');
        $answer = json_decode($post('live', ['after' => $newest, 'wait' => 1])[1], true);   // nobody punched
        Settings::set('terminal_worker', '');
        assert_true(DB::val('SELECT live_at FROM devices WHERE id = ?', [$id]) !== null, 'the page listened');
        assert_eq([$newest, true], [$answer['newest'], $answer['live']]);
        assert_true(str_contains($answer['message'], '846321'));
        $links = array_column(PinLink::build()['rows'], null, 'pin');
        assert_eq('linked', $links['846321']['state']);
        assert_true($links['846321']['by_code']);
        $device = DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
        assert_eq(0, DevicePull::run($device, $d)['new']);
        assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM attendance_logs WHERE device_id = ? AND employee_id IS NULL", [$id]));
        assert_eq('pending', DB::val('SELECT status FROM device_commands WHERE device_id = ?', [$id]));
        assert_eq([], fake_zk_state($terminal)['users']);
        assert_eq(3, count(fake_zk_state($terminal)['attendance']));
        [, $page] = http('GET', "$base/devices/$id", '', 'text/plain', [$hr]);
        assert_true(str_contains($page, '846321') && !str_contains($page, 'value="clear_log"'));
    } finally {
        stop_server($terminal);
        DB::run('DELETE FROM attendance_logs WHERE device_id = ?', [$id]);
        DB::run('DELETE FROM devices WHERE id = ?', [$id]);
        DB::run('DELETE FROM employees WHERE id = ?', [$person]);
    }
});

stop_server($fake);
array_map('unlink', glob("$zkDir/*") ?: []);
@rmdir($zkDir);

test('web: pages require login and POST requires a CSRF token', function () use ($base) {
    [$code, , $headers] = http('GET', "$base/employees");
    assert_eq(302, $code);
    assert_true(str_contains(implode("\n", $headers), 'Location: /login'));
    [$code] = http('POST', "$base/login", 'username=x&password=y', 'application/x-www-form-urlencoded');
    assert_eq(419, $code);
});


test('web: a team leader can open their team and members, but not other employees', function () use ($base, $tl, $member, $emp) {
    DB::update('users', ['username' => 'leader.web', 'password_hash' => password_hash('leader123', PASSWORD_DEFAULT)], 'employee_id = ?', [$tl]);
    DB::update('users', ['username' => 'member.web', 'password_hash' => password_hash('member123', PASSWORD_DEFAULT)], 'employee_id = ?', [$member]);
    $leader = web_login($base, 'leader.web', 'leader123');
    [$code, $page] = http('GET', "$base/team?date=2025-03-05", '', 'text/plain', [$leader]);
    assert_eq(200, $code);
    assert_true(str_contains($page, 'Team Member'));
    assert_true(!str_contains($page, 'Test One')); // not in the team
    [$code] = http('GET', "$base/team/$member?month=2025-03", '', 'text/plain', [$leader]);
    assert_eq(200, $code);
    [$code] = http('GET', "$base/team/$emp", '', 'text/plain', [$leader]);
    assert_eq(403, $code);
    [$code] = http('GET', "$base/team/monthly?month=2025-03&export=1", '', 'text/plain', [$leader]);
    assert_eq(200, $code);
    [$code] = http('GET', "$base/employees", '', 'text/plain', [$leader]); // HR pages stay closed
    assert_eq(403, $code);
    $plain = web_login($base, 'member.web', 'member123');
    [$code] = http('GET', "$base/team", '', 'text/plain', [$plain]);
    assert_eq(403, $code);
});


test('collection setup: collector → team leader → that team\'s head of collection → HR; heads, Finance and HR go straight to HR; the employee sees their team', function () use ($base, $annual, $userFor, $hrUser) {
    $oldManager = (string) Settings::get('admin_manager_id');
    Settings::set('admin_manager_id', '');
    $dept = static fn (string $n) => DB::insert('departments', ['name' => $n]);
    [$dHead, $dColl, $dFin, $dHr] = [$dept('Head Collection X'), $dept('Collection X'), $dept('Finance X'), $dept('HR X')];
    $mk = static fn (string $code, string $first, int $d, array $more = []) => DB::insert('employees', ['code' => $code, 'first_name' => $first, 'last_name' => $code, 'hire_date' => '2024-01-01', 'department_id' => $d] + $more);
    $h1 = $mk('HCX-1', 'Hossam', $dHead);
    $h2 = $mk('HCX-2', 'Karim', $dHead);
    $la = $mk('HCX-LA', 'Leader', $dColl);
    $lb = $mk('HCX-LB', 'Leader', $dColl);
    $teamA = DB::insert('teams', ['name' => 'Team Alpha X', 'team_leader_id' => $la, 'head_id' => $h1]);
    $teamB = DB::insert('teams', ['name' => 'Team Beta X', 'team_leader_id' => $lb, 'head_id' => $h2]);
    DB::update('employees', ['team_id' => $teamA], 'id = ?', [$la]);   // leader B is not added to their own team
    $ca = $mk('HCX-CA', 'Collector', $dColl, ['team_id' => $teamA]);
    $cb = $mk('HCX-CB', 'Collector', $dColl, ['team_id' => $teamB]);
    $fin = $mk('HCX-F', 'Finance', $dFin);
    $hr = $mk('HCX-H', 'Hr', $dHr);
    $flat = static fn (int $e) => array_map(static fn ($c) => $c[0] . ($c[1] ? ':' . $c[1] : ''), Workflow::chain($e));
    try {
        assert_eq(["team_leader:$la", "head:$h1", 'hr'], $flat($ca));
        assert_eq(["team_leader:$lb", "head:$h2", 'hr'], $flat($cb), 'each team goes to its own head');
        assert_eq(["head:$h1", 'hr'], $flat($la), 'a team leader: their head, then HR');
        assert_eq(["head:$h2", 'hr'], $flat($lb), 'also when the leader was not added to the team they lead');
        assert_eq(['hr'], $flat($h1), 'a head of collection: HR only');
        assert_eq(['hr'], $flat($fin));
        assert_eq(['hr'], $flat($hr));
        assert_eq(['Team leader — Leader HCX-LA', 'Head of collection — Hossam HCX-1', 'HR'], Workflow::route($ca));
        assert_true(in_array($ca, Team::memberIds($h1), true) && in_array($la, Team::memberIds($h1), true) && !in_array($cb, Team::memberIds($h1), true));
        assert_true(in_array($lb, Team::memberIds($h2), true), 'head B sees leader B');

        $id = LeaveService::create($ca, $annual, '2025-12-01', '2025-12-01', 'family');
        [$laUser, $h1User, $h2User] = [$userFor($la), $userFor($h1), $userFor($h2)];
        assert_throws(fn () => Workflow::act('leave', $id, $h1User, true), DomainException::class, 'cannot approve'); // the team leader first
        assert_eq('pending', Workflow::act('leave', $id, $laUser, true));
        assert_throws(fn () => Workflow::act('leave', $id, $h2User, true), DomainException::class, 'cannot approve'); // the other team's head
        assert_eq('pending', Workflow::act('leave', $id, $h1User, true));
        assert_eq('approved', Workflow::act('leave', $id, $hrUser, true));

        DB::update('users', ['username' => 'collector.web', 'password_hash' => password_hash('collect123', PASSWORD_DEFAULT)], 'employee_id = ?', [$la]);
        $cookie = web_login($base, 'collector.web', 'collect123');
        [$code, $page] = http('GET', "$base/me", '', 'text/plain', [$cookie]);
        assert_eq(200, $code);
        foreach (['Team Alpha X', 'Hossam HCX-1', 'You are team leader of', 'Collection X'] as $text) {
            assert_true(str_contains($page, $text), $text);
        }
        [, $page] = http('GET', "$base/me/leaves", '', 'text/plain', [$cookie]);
        assert_true(str_contains($page, 'Head of collection — Hossam HCX-1') && !str_contains($page, 'administrative manager, then HR'), 'the leave form shows the real route');

        // a team with no head of collection: the administrative manager approves second. When that is one of the
        // heads, the other head's own request still goes straight to HR; core staff (Finance) never ask a manager.
        $lc = $mk('HCX-LC', 'Leader', $dColl);
        $teamC = DB::insert('teams', ['name' => 'Team Gamma X', 'team_leader_id' => $lc]);
        DB::update('employees', ['team_id' => $teamC], 'id = ?', [$lc]);
        $cc = $mk('HCX-CC', 'Collector', $dColl, ['team_id' => $teamC]);
        Settings::set('admin_manager_id', (string) $h1);
        assert_eq(["team_leader:$lc", "manager:$h1", 'hr'], $flat($cc));
        assert_eq(['hr'], $flat($fin), 'core staff: straight to HR');
        assert_eq(['hr'], $flat($h2), 'the other head is not asked');

        // "Heads of collection (any of them approves)": Finance and HR requests wait at both heads, whoever acts first decides
        DB::insert('users', ['username' => 'heads.admin', 'password_hash' => password_hash('headsadmin1', PASSWORD_DEFAULT), 'role' => 'admin']);
        $admin = web_login($base, 'heads.admin', 'headsadmin1');
        [, $form] = http('GET', "$base/settings", '', 'text/plain', [$admin]);
        $fields = form_fields($form, '/settings');
        assert_true(str_contains($form, 'value="' . Workflow::ANY_HEAD . '"'), 'the settings offer "heads of collection"');
        $fields['admin_manager_id'] = Workflow::ANY_HEAD;
        [$code] = http('POST', "$base/settings", http_build_query($fields), 'application/x-www-form-urlencoded', [$admin]);
        assert_eq(302, $code);
        Settings::flush();
        assert_eq(Workflow::ANY_HEAD, Settings::get('admin_manager_id'));
        assert_eq(["team_leader:$lc", 'head', 'hr'], $flat($cc));
        assert_eq(['hr'], $flat($fin));
        assert_eq(['hr'], $flat($h1));
        assert_eq(['hr'], $flat($h2));
        assert_eq(["team_leader:$la", "head:$h1", 'hr'], $flat($ca), 'collection teams keep their own head');
        assert_eq(['Team leader — Leader HCX-LC', 'Head of collection (any of them)', 'HR'], Workflow::route($cc));
        $id = LeaveService::create($cc, $annual, '2025-12-02', '2025-12-02', 'family');
        assert_eq('pending', Workflow::act('leave', $id, $userFor($lc), true)); // the team leader first, then the heads
        foreach ([$h1, $h2] as $h) {
            assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id WHERE u.employee_id = ? AND n.kind = 'approval_needed' AND n.request_id = ?", [$h, $id]), "head $h is notified");
        }
        $waiting = static fn (array $list) => in_array($id, array_map(static fn ($r) => (int) $r['request_id'], array_filter($list, static fn ($r) => $r['request_type'] === 'leave')), true);
        assert_true($waiting(Workflow::inbox($h1User)['mine']) && $waiting(Workflow::inbox($h2User)['mine']) && !$waiting(Workflow::inbox($laUser)['mine']), 'both heads see it, a team leader does not');
        assert_true($waiting(Workflow::inbox($hrUser)['others']) && !$waiting(Workflow::inbox($hrUser)['mine']), 'HR sees where it waits');
        assert_eq(1, Workflow::inboxCount($h2User));
        assert_throws(fn () => Workflow::act('leave', $id, $laUser, true), DomainException::class, 'cannot approve');
        assert_eq('pending', Workflow::act('leave', $id, $h2User, true));
        assert_true(!$waiting(Workflow::inbox($h1User)['mine']), 'gone from the other head once decided');
        assert_eq('approved', Workflow::act('leave', $id, $hrUser, true));
        $h2Name = (string) DB::val('SELECT username FROM users WHERE employee_id = ?', [$h2]);
        assert_eq($h2Name, DB::val("SELECT u.username FROM approval_steps s JOIN users u ON u.id = s.acted_by WHERE s.request_type = 'leave' AND s.request_id = ? AND s.role = 'head'", [$id]), 'who approved is kept');
    } finally {
        Settings::set('admin_manager_id', $oldManager);
    }
});


test('web: HR sets a team\'s weekly hours and a special day on the Team hours page; the team is told; employees cannot open it', function () use ($base) {
    $team = DB::insert('teams', ['name' => 'Web crew']);
    $member = DB::insert('employees', ['code' => 'WC-1', 'first_name' => 'Web', 'last_name' => 'Crew', 'hire_date' => '2025-01-01', 'team_id' => $team]);
    DB::insert('users', ['username' => 'wc.emp', 'password_hash' => password_hash('wcpass123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $member]);
    DB::insert('users', ['username' => 'wc.hr', 'password_hash' => password_hash('wcpass123', PASSWORD_DEFAULT), 'role' => 'hr']);
    $hr = web_login($base, 'wc.hr', 'wcpass123');
    [$code, $page] = http('GET', "$base/schedules?date=2026-01-02", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true(str_contains($page, 'Web crew') && str_contains($page, 'data-action="/schedules/teams/' . $team . '"'), 'the team is listed with an edit button');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $post = static fn (string $path, array $fields) => http('POST', "$base$path", http_build_query(['_csrf' => $m[1], 'back_date' => '2026-01-02'] + $fields), 'application/x-www-form-urlencoded', [$hr]);

    $hours = ['uses' => 'own', 'on' => [0, 1, 2, 3, 4, 5], 'schedule_grace' => 10];
    foreach ([0, 1, 2, 3, 4] as $d) {
        $hours += ["from_$d" => '09:00', "to_$d" => '17:00'];
    }
    [$code, , $headers] = $post("/schedules/teams/$team", $hours + ['from_5' => '10:00', 'to_5' => '16:00', 'from_6' => '09:00', 'to_6' => '17:00']);
    assert_eq(302, $code);
    assert_true(str_contains(implode("\n", $headers), 'Location: /schedules?date=2026-01-02'), 'back to the same day');
    assert_eq(['{"0":["09:00","17:00"],"1":["09:00","17:00"],"2":["09:00","17:00"],"3":["09:00","17:00"],"4":["09:00","17:00"],"5":["10:00","16:00"]}', 10],
        [DB::val('SELECT schedule FROM teams WHERE id = ?', [$team]), (int) DB::val('SELECT schedule_grace FROM teams WHERE id = ?', [$team])], 'Saturday unticked = day off');
    $post("/schedules/teams/$team", ['uses' => 'own', 'on' => [6], 'from_6' => '', 'to_6' => '17:00', 'schedule_grace' => 10]);
    assert_true(str_contains((string) DB::val('SELECT schedule FROM teams WHERE id = ?', [$team]), '"5":["10:00","16:00"]'), 'a day without times is refused and nothing changes');

    [$code] = $post('/schedules/days', ['date' => '2026-01-03', 'team_ids' => [$team], 'kind' => 'work', 'from_time' => '11:00', 'to_time' => '15:00', 'note' => 'Bank visit', 'notify' => 1]);
    assert_eq(302, $code);
    $day = DB::one('SELECT * FROM team_days WHERE team_id = ? AND work_date = ?', [$team, '2026-01-03']);
    assert_eq(['11:00:00', '15:00:00', 'Bank visit'], [$day['start_time'], $day['end_time'], $day['note']]);
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id WHERE u.username = 'wc.emp' AND n.kind = 'team_day'"), 'the team is told');
    [, $page] = http('GET', "$base/schedules?date=2026-01-03", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '11:00 AM – 3:00 PM') && str_contains($page, 'Bank visit'), 'Saturday shows the special hours');
    assert_eq(0, (int) $day['extra'], 'the overtime box was not ticked');
    $warning = 'Your Settings do not count the time after the shift as overtime';
    assert_true(str_contains($page, $warning), 'overtime is counted in days here: the page says so');
    Settings::set('overtime_mode', 'hours');
    Settings::flush();
    assert_true(!str_contains(http('GET', "$base/schedules?date=2026-01-03", '', 'text/plain', [$hr])[1], $warning));
    $post('/schedules/days', ['date' => '2026-01-05', 'team_ids' => [$team], 'kind' => 'work', 'from_time' => '09:00', 'to_time' => '19:00', 'extra' => 1, 'notify' => 1]);
    Settings::set('overtime_mode', 'days');
    Settings::flush();
    $post('/schedules/days', ['date' => '2026-01-06', 'team_ids' => [$team], 'kind' => 'off', 'extra' => 1, 'notify' => 1]);
    assert_eq([['2026-01-05', 1], ['2026-01-06', 0]], array_map(static fn ($r) => [$r['work_date'], (int) $r['extra']],
        DB::all("SELECT work_date, extra FROM team_days WHERE team_id = ? AND work_date BETWEEN '2026-01-05' AND '2026-01-06' ORDER BY work_date", [$team])));
    [, $page] = http('GET', "$base/schedules?date=2026-01-05", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '9:00 AM – 7:00 PM') && str_contains($page, 'Overtime done by 0 of 1'), 'who did the overtime');
    [, $page] = http('GET', "$base/schedules?date=2026-01-06", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '<small class="muted">Company day off'), 'the team is off, by the company');
    $told = web_login($base, 'wc.emp', 'wcpass123');
    [, $page] = http('GET', "$base/notifications", '', 'text/plain', [$told]);
    assert_true(str_contains($page, 'The time beyond your usual hours is overtime.') && str_contains($page, 'It is not taken from your leave balance.'), 'both are explained to the team');
    $post('/schedules/days', ['date' => '2026-01-04', 'team_ids' => [$team], 'kind' => 'work', 'from_time' => '', 'to_time' => '15:00']);
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM team_days WHERE team_id = ? AND work_date = '2026-01-04'", [$team]), 'hours are needed for a working day');

    $emp = web_login($base, 'wc.emp', 'wcpass123');
    assert_eq(403, http('GET', "$base/schedules", '', 'text/plain', [$emp])[0]);
    preg_match('/name="_csrf" value="([^"]+)"/', http('GET', "$base/me", '', 'text/plain', [$emp])[1], $own);
    assert_eq(403, http('POST', "$base/schedules/days/{$day['id']}/delete", http_build_query(['_csrf' => $own[1] ?? '']), 'application/x-www-form-urlencoded', [$emp])[0]);

    $post("/schedules/days/{$day['id']}/delete", []);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM team_days WHERE id = ?', [$day['id']]));
    $post("/schedules/teams/$team", ['uses' => 'shifts']);
    assert_eq(null, DB::val('SELECT schedule FROM teams WHERE id = ?', [$team]), 'back to each member\'s shift');
});


test('web: a branch\'s teams and their days, from the Branches page; counts only the people of that branch', function () use ($base) {
    $cairo = DB::insert('branches', ['name' => 'BrT Cairo']);
    $alex = DB::insert('branches', ['name' => 'BrT Alex']);
    $mixed = DB::insert('teams', ['name' => 'BrT Mixed']);
    $alexOnly = DB::insert('teams', ['name' => 'BrT AlexOnly']);
    $outer = DB::insert('teams', ['name' => 'BrT Outer']);
    $inner = DB::insert('teams', ['name' => 'BrT Inner', 'parent_id' => $outer]);
    $n = 0;
    $mk = static function (int $team, int $branch) use (&$n): int {
        return DB::insert('employees', ['code' => 'BRT-' . ++$n, 'first_name' => 'Br', 'last_name' => 'T' . $n, 'hire_date' => '2024-01-01', 'team_id' => $team, 'branch_id' => $branch]);
    };
    $mk($mixed, $cairo);
    $mk($mixed, $cairo);
    $mk($mixed, $alex);
    $mk($alexOnly, $alex);
    $mk($inner, $cairo);
    $hr = web_login($base, 'wc.hr', 'wcpass123');

    DB::insert('employees', ['code' => 'BRT-GONE', 'first_name' => 'Br', 'last_name' => 'Gone', 'hire_date' => '2024-01-01', 'branch_id' => $cairo, 'status' => 'inactive', 'left_on' => '2025-06-30']);
    [, $page] = http('GET', "$base/branches", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'href="/schedules?branch_id=' . $cairo . '"'), 'each branch links to its teams and days');
    assert_true(str_contains($page, 'Inactive employees') && str_contains($page, 'href="/employees?branch_id=' . $cairo . '&amp;status=inactive">1</a>'), 'and counts the people who left it');
    [$code, $page] = http('GET', "$base/schedules?branch_id=$cairo&date=2026-01-05", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true(str_contains($page, 'Teams of BrT Cairo'), 'the branch is in the title');
    assert_true(str_contains($page, 'BrT Mixed') && str_contains($page, 'BrT Inner') && str_contains($page, 'BrT Outer') && !str_contains($page, 'BrT AlexOnly'), 'only the teams with people in Cairo (and the team they sit in)');
    assert_true(str_contains($page, '2 employees · <span class="text-warn">+1 in other branches'), 'counts the Cairo people, says the team has more elsewhere');
    assert_true(str_contains($page, 'name="back_branch" value="' . $cairo . '"'), 'saving comes back to the branch');

    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $hours = ['_csrf' => $m[1], 'back_date' => '2026-01-05', 'back_branch' => $cairo, 'uses' => 'own', 'on' => [0, 1, 2, 3, 4, 6], 'schedule_grace' => 15];
    foreach ([0, 1, 2, 3, 4, 6] as $d) {
        $hours += ["from_$d" => '10:00', "to_$d" => '18:00'];
    }
    [$code, , $headers] = http('POST', "$base/schedules/teams/$mixed", http_build_query($hours), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    assert_true(str_contains(implode("\n", $headers), 'branch_id=' . $cairo), 'back to the branch');
    assert_true(str_contains((string) DB::val('SELECT schedule FROM teams WHERE id = ?', [$mixed]), '"6":["10:00","18:00"]'), 'Saturday is a working day for the team');
    [, $page] = http('GET', "$base/schedules?branch_id=$alex&date=2026-01-05", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'BrT AlexOnly') && !str_contains($page, 'BrT Inner'), 'another branch, other teams');
});

test('web: Core staff and Collectors pages: core staff (no team) by department, collectors by team with its leader and head', function () use ($base) {
    $legal = DB::insert('departments', ['name' => 'Legal GP']);
    $it = DB::insert('departments', ['name' => 'IT GP']);
    $bank = DB::insert('companies', ['name' => 'GP Bank', 'kind' => 'bank']);
    $mk = static fn (string $code, array $more) => DB::insert('employees', ['code' => $code, 'first_name' => 'Gp', 'last_name' => $code, 'hire_date' => '2024-01-01'] + $more);
    $lawyer = $mk('GP-LAW', ['department_id' => $legal]);
    $dev = $mk('GP-IT', ['department_id' => $it]);
    $head = $mk('GP-HEAD', ['department_id' => $legal]);
    $leader = $mk('GP-TL', []);
    $team = DB::insert('teams', ['company_id' => $bank, 'name' => 'GP Recovery', 'team_leader_id' => $leader, 'head_id' => $head]);
    $inner = DB::insert('teams', ['company_id' => $bank, 'name' => 'GP Cards', 'parent_id' => $team]);
    $collector = $mk('GP-COL', ['team_id' => $team, 'company_id' => $bank]);
    $cardsGuy = $mk('GP-CARD', ['team_id' => $inner, 'company_id' => $bank]);
    $hr = web_login($base, 'wc.hr', 'wcpass123');
    $has = static fn (string $page, string $code) => str_contains($page, '<td class="mono">' . $code . '</td>');

    [$code, $page] = http('GET', "$base/employees/core?q=GP-", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true($has($page, 'GP-LAW') && $has($page, 'GP-IT') && $has($page, 'GP-HEAD'), 'core staff: no team (a head of collection too)');
    assert_true(!$has($page, 'GP-TL') && !$has($page, 'GP-COL') && !$has($page, 'GP-CARD'), 'no collectors, and not a team leader who is not in their team');
    assert_true(str_contains($page, '<b>Legal GP</b> <span class="muted">· 2 employees</span>'), 'grouped by department with a count');
    [, $page] = http('GET', "$base/employees/core?q=GP-&department_id=$it", '', 'text/plain', [$hr]);
    assert_true($has($page, 'GP-IT') && !$has($page, 'GP-LAW') && str_contains($page, 'Legal GP <b>2</b>'), 'one department; the counts stay');

    [$code, $page] = http('GET', "$base/employees/collectors?q=GP-", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true($has($page, 'GP-TL') && $has($page, 'GP-COL') && $has($page, 'GP-CARD') && !$has($page, 'GP-LAW'), 'collectors and team leaders only');
    assert_true(str_contains($page, 'GP Bank ·</span> <b>GP Recovery</b>') && str_contains($page, 'Team leader: Gp GP-TL · Head of collection: Gp GP-HEAD'), 'each team with its leader and head');
    assert_true(str_contains($page, '<b>GP Recovery / GP Cards</b>'), 'a team inside a team');
    assert_true(str_contains($page, 'GP Bank · GP Recovery <b>3</b>'), 'the team counts its leader and the team inside it');
    [, $page] = http('GET', "$base/employees/collectors?q=GP-&team_id=$inner", '', 'text/plain', [$hr]);
    assert_true($has($page, 'GP-CARD') && !$has($page, 'GP-COL'), 'one team');
    [$code, , $headers] = http('GET', "$base/employees/collectors?q=GP-&export=xlsx", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains(implode("\n", $headers), 'collectors.xlsx'), 'Excel of the collectors');
    [, $page] = http('GET', "$base/employees?q=GP-", '', 'text/plain', [$hr]);
    assert_true($has($page, 'GP-LAW') && $has($page, 'GP-COL') && str_contains($page, 'href="/employees/core"'), 'all employees, with the two tabs');
});

test('web: HR writes a message with a file to chosen employees; they read it under My messages; others cannot open it', function () use ($base) {
    $mk = static fn (string $code) => DB::insert('employees', ['code' => $code, 'first_name' => 'Web', 'last_name' => $code, 'hire_date' => '2024-01-01', 'email' => strtolower($code) . '@test.co']);
    [$a, $b, $other] = [$mk('WM-A'), $mk('WM-B'), $mk('WM-X')];
    foreach ([$a => 'wm.a', $other => 'wm.x'] as $id => $name) {
        DB::insert('users', ['username' => $name, 'password_hash' => password_hash('wmpass123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $id]);
    }
    DB::insert('users', ['username' => 'wm.hr', 'password_hash' => password_hash('wmpass123', PASSWORD_DEFAULT), 'role' => 'hr']);
    $hr = web_login($base, 'wm.hr', 'wmpass123');
    [$code, $form] = http('GET', "$base/messages/new?employee=$a", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true(str_contains($form, 'name="employees_ids[]"') && str_contains($form, 'value="' . $a . '" selected'), 'the employee is chosen already');
    [, $json] = http('GET', "$base/messages/count?target=employees&ids[]=$a&ids[]=$b", '', 'text/plain', [$hr, 'Accept: application/json']);
    assert_eq(['count' => 2, 'email' => 2], json_decode($json, true));

    preg_match('/name="_csrf" value="([^"]+)"/', $form, $m);
    $boundary = 'XyZ' . bin2hex(random_bytes(6));
    $fields = ['_csrf' => $m[1], 'target' => 'employees', 'employees_ids[]' => [$a, $b], 'subject' => 'Insurance forms', 'body' => "Hello {name},\nPlease sign the attached form."];
    $body = '';
    foreach ($fields as $k => $v) {
        foreach ((array) $v as $one) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$one\r\n";
        }
    }
    $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"form.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.4 web\r\n--$boundary--\r\n";
    [$code, , $headers] = http('POST', "$base/messages", $body, "multipart/form-data; boundary=$boundary", [$hr]);
    assert_eq(302, $code);
    $id = (int) DB::val("SELECT id FROM hr_messages WHERE subject = 'Insurance forms'");
    assert_true(str_contains(implode("\n", $headers), "Location: /messages/$id"), 'goes to the sent message');
    assert_eq(2, (int) DB::val('SELECT recipients FROM hr_messages WHERE id = ?', [$id]));
    [, $page] = http('GET', "$base/messages", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Insurance forms'), 'listed for HR');

    $emp = web_login($base, 'wm.a', 'wmpass123');
    [, $page] = http('GET', "$base/me/messages", '', 'text/plain', [$emp]);
    assert_true(str_contains($page, 'Insurance forms') && str_contains($page, 'list-item unread'), 'unread in My messages');
    [$code, $page] = http('GET', "$base/me/messages/$id", '', 'text/plain', [$emp]);
    assert_eq(200, $code);
    assert_true(str_contains($page, 'Hello Web WM-A,'), 'personalised');
    assert_true(DB::val('SELECT read_at FROM hr_message_recipients WHERE message_id = ? AND employee_id = ?', [$id, $a]) !== null, 'marked read');
    [$code, $file] = http('GET', "$base/me/messages/$id/attachment", '', 'text/plain', [$emp]);
    assert_eq([200, '%PDF-1.4 web'], [$code, $file]);
    [, $page] = http('GET', "$base/messages/$id", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Read: 1 / 2'), 'HR sees who read it');

    $outsider = web_login($base, 'wm.x', 'wmpass123');
    assert_eq(404, http('GET', "$base/me/messages/$id", '', 'text/plain', [$outsider])[0]);
    assert_eq(404, http('GET', "$base/me/messages/$id/attachment", '', 'text/plain', [$outsider])[0]);
    assert_eq(403, http('GET', "$base/messages", '', 'text/plain', [$outsider])[0], 'employees cannot write messages');
});


test('team leader set on the department: first approver and team for collectors whose team has no leader', function () use ($deptId, $hrUser) {
    $d = DB::insert('departments', ['name' => 'Dept with leader']);
    $crew = DB::insert('teams', ['name' => 'Crew with no leader']);
    $leader = DB::insert('employees', ['code' => 'DTL', 'first_name' => 'Dept', 'last_name' => 'Leader', 'hire_date' => '2024-01-01', 'department_id' => $d, 'team_id' => $crew]);
    $other = DB::insert('employees', ['code' => 'OTL', 'first_name' => 'Other', 'last_name' => 'Leader', 'hire_date' => '2024-01-01', 'department_id' => $deptId]);
    $a = DB::insert('employees', ['code' => 'DA', 'first_name' => 'Dept', 'last_name' => 'Member', 'hire_date' => '2024-01-01', 'department_id' => $d, 'team_id' => $crew]);
    $b = DB::insert('employees', ['code' => 'DB', 'first_name' => 'Own', 'last_name' => 'Leader', 'hire_date' => '2024-01-01', 'department_id' => $d, 'team_id' => $crew, 'team_leader_id' => $other]);
    DB::update('departments', ['team_leader_id' => $leader], 'id = ?', [$d]);
    assert_eq([$a], Team::memberIds($leader));         // not $b (has their own team leader), not the leader themself
    assert_eq([$b], Team::memberIds($other));
    $id = RequestService::createPermission($a, '2025-09-01', '09:00', '10:00', 'late_arrival', null);
    $first = Workflow::steps('permission', [$id])[$id][0];
    assert_eq(['team_leader', $leader], [$first['role'], (int) $first['approver_id']]);
    $id = RequestService::createPermission($leader, '2025-09-01', '09:00', '10:00', 'late_arrival', null);
    assert_true(!in_array('team_leader', array_column(Workflow::steps('permission', [$id])[$id], 'role'), true)); // own request skips that step
});

test('core staff (no team) and heads of collection: HR decides; the CEO (the login with the CEO role) is told and sees them', function () use ($base, $annual, $hrUser) {
    $mk = static fn (string $code, array $more = []) => DB::insert('employees', ['code' => $code, 'first_name' => 'Ceo', 'last_name' => $code, 'hire_date' => '2024-01-01'] + $more);
    $ceo = $mk('CEO-1');
    $ceo2 = $mk('CEO-2');
    $lawyer = $mk('CEO-LAW');
    $head = $mk('CEO-HEAD');
    $lead = $mk('CEO-TL');
    $crew = DB::insert('teams', ['name' => 'CEO test crew', 'team_leader_id' => $lead, 'head_id' => $head]);
    DB::update('employees', ['team_id' => $crew], 'id = ?', [$lead]);
    $collector = $mk('CEO-COL', ['team_id' => $crew]);
    $flat = static fn (int $e) => array_map(static fn ($c) => $c[0] . ($c[1] ? ':' . $c[1] : ''), Workflow::chain($e));
    $old = Settings::get('ceo_id');
    try {
        Settings::set('ceo_id', '');
        DB::insert('users', ['username' => 'ceo.admin', 'password_hash' => password_hash('ceoadmin1', PASSWORD_DEFAULT), 'role' => 'admin']);
        $admin = web_login($base, 'ceo.admin', 'ceoadmin1');
        [, $page] = http('GET', "$base/settings", '', 'text/plain', [$admin]);
        assert_true(!array_key_exists('ceo_id', form_fields($page, '/settings')) && str_contains($page, 'Nobody yet'), 'Settings no longer picks the CEO');

        // the admin makes the CEO from the login: role "CEO" on the employee page
        [, $page] = http('GET', "$base/employees/$ceo?tab=access", '', 'text/plain', [$admin]);
        assert_true(str_contains($page, '<option value="ceo">CEO — '), 'CEO is one of the roles');
        preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
        $csrf = $m[1];
        $post = static fn (string $path, array $data) => http('POST', "$base$path", http_build_query(['_csrf' => $csrf] + $data), 'application/x-www-form-urlencoded', [$admin]);
        assert_eq(302, $post("/employees/$ceo/account", ['username' => 'ceo.boss', 'password' => 'ceoboss12', 'role' => 'ceo'])[0]);
        Settings::flush();
        assert_eq([(string) $ceo, 'ceo'], [Settings::get('ceo_id'), DB::val("SELECT role FROM users WHERE username = 'ceo.boss'")]);
        [, $page] = http('GET', "$base/settings", '', 'text/plain', [$admin]);
        assert_true(str_contains($page, '<b>Ceo CEO-1</b>'), 'Settings shows who the CEO is');

        assert_eq(['hr'], $flat($lawyer), 'core staff: HR only');
        assert_eq(['hr'], $flat($head), 'a head of collection: the same');
        assert_eq(["team_leader:$lead", "head:$head", 'hr'], $flat($collector), 'collectors: unchanged');
        assert_eq(['HR'], Workflow::route($lawyer));
        assert_eq([$ceo, $ceo, 0, 0], [Workflow::informedCeo($lawyer), Workflow::informedCeo($head), Workflow::informedCeo($collector), Workflow::informedCeo($ceo)]);

        $ceoUser = DB::one("SELECT * FROM users WHERE username = 'ceo.boss'");
        $boss = web_login($base, 'ceo.boss', 'ceoboss12');
        [, $page] = http('GET', "$base/me", '', 'text/plain', [$boss]);
        assert_true(str_contains($page, 'href="/approvals"'), 'the CEO has Approvals in the menu');
        $id = LeaveService::create($lawyer, $annual, '2025-11-03', '2025-11-03', 'court');
        $col = LeaveService::create($collector, $annual, '2025-11-03', '2025-11-03', 'trip');
        assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'request_fyi' AND request_id = ?", [$ceoUser['id'], $id]), 'the CEO is told');
        assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND request_id = ? AND request_type = 'leave'", [$ceoUser['id'], $col]), 'not about collectors');
        assert_eq(0, Workflow::inboxCount($ceoUser), 'nothing waits for the CEO');
        assert_throws(fn () => Workflow::act('leave', $id, $ceoUser, true), DomainException::class, 'cannot approve');
        assert_eq('approved', Workflow::act('leave', $id, $hrUser, true), 'HR\'s approval is the last');
        assert_eq(['approved'], array_column(array_filter(Workflow::ceoFeed($ceo), static fn ($i) => (int) $i['request_id'] === $id), 'status'));
        assert_eq([], array_filter(Workflow::ceoFeed($ceo), static fn ($i) => (int) $i['employee_id'] === $collector));
        [, $page] = http('GET', "$base/approvals", '', 'text/plain', [$boss]);
        assert_true(str_contains($page, 'id="fyi"') && str_contains($page, 'CEO-LAW') && !str_contains($page, 'CEO-COL'), 'the CEO sees core staff\'s requests');
        assert_true(!str_contains($page, "/approvals/leave/$id/approve"), 'without deciding them');
        $id = LeaveService::create($head, $annual, '2025-11-04', '2025-11-04', 'family');
        assert_eq('rejected', Workflow::act('leave', $id, $hrUser, false, 'busy'));

        // another login takes the role on the Users page; the CEO before them becomes an employee login
        $u2 = DB::insert('users', ['username' => 'ceo.two', 'password_hash' => password_hash('ceotwo123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $ceo2]);
        assert_eq(302, $post("/users/$u2", ['username' => 'ceo.two', 'password' => '', 'role' => 'ceo', 'active' => '1'])[0]);
        Settings::flush();
        assert_eq([(string) $ceo2, 'ceo', 'employee'], [Settings::get('ceo_id'), DB::val('SELECT role FROM users WHERE id = ?', [$u2]), DB::val('SELECT role FROM users WHERE id = ?', [$ceoUser['id']])]);
        // a CEO login must belong to an employee
        $post('/users', ['username' => 'ceo.nobody', 'password' => 'nobody123', 'role' => 'ceo', 'active' => '1']);
        assert_eq(null, DB::val("SELECT id FROM users WHERE username = 'ceo.nobody'"));
        // taking the role away leaves no CEO
        $post("/employees/$ceo2/account", ['username' => 'ceo.two', 'password' => '', 'role' => 'employee', 'active' => '1']);
        Settings::flush();
        assert_eq(['', 0], [Settings::get('ceo_id'), Workflow::informedCeo($lawyer)]);

        Settings::set('ceo_id', (string) $ceo);
        DB::update('employees', ['status' => 'inactive'], 'id = ?', [$ceo]);
        assert_eq(0, Workflow::informedCeo($lawyer), 'a CEO who left is not told');
    } finally {
        Settings::set('ceo_id', $old);
        DB::update('employees', ['status' => 'active'], 'id = ?', [$ceo]);
    }
});

test('upgrade: requests waiting for the old CEO step go to HR, or are approved when HR already approved', function () use ($annual) {
    $emp = DB::insert('employees', ['code' => 'MIG-CEO', 'first_name' => 'Mig', 'last_name' => 'Ceo', 'hire_date' => '2024-01-01']);
    $leave = static fn (string $day) => DB::insert('leave_requests', ['employee_id' => $emp, 'leave_type_id' => $annual, 'start_date' => $day, 'end_date' => $day, 'days' => 1, 'status' => 'pending']);
    $step = static fn (int $id, int $order, string $role, string $status, ?int $by = null) => DB::insert('approval_steps', ['request_type' => 'leave', 'request_id' => $id, 'employee_id' => $emp,
        'step_order' => $order, 'role' => $role, 'approver_id' => $role === 'ceo' ? $emp : null, 'status' => $status, 'acted_by' => $by, 'acted_at' => $by ? '2025-12-01 10:00:00' : null]);
    $approvedByHr = $leave('2025-12-07');
    $step($approvedByHr, 1, 'hr', 'approved', 7);
    $step($approvedByHr, 2, 'ceo', 'pending');
    $atHr = $leave('2025-12-08');
    $step($atHr, 1, 'hr', 'pending');
    $step($atHr, 2, 'ceo', 'waiting');
    $onlyCeo = $leave('2025-12-09');
    $step($onlyCeo, 1, 'ceo', 'pending');
    (new ReflectionMethod(Installer::class, 'hrDecidesForCeo'))->invoke(null);
    $roles = static fn (int $id) => array_map(static fn ($s) => $s['role'] . ':' . $s['status'], Workflow::steps('leave', [$id])[$id]);
    assert_eq(['hr:approved', 'ceo:skipped'], $roles($approvedByHr));
    assert_eq(['approved', 7], [DB::val('SELECT status FROM leave_requests WHERE id = ?', [$approvedByHr]), (int) DB::val('SELECT reviewed_by FROM leave_requests WHERE id = ?', [$approvedByHr])], 'reviewed by the HR person who approved');
    assert_eq(['hr:pending'], $roles($atHr));
    assert_eq(['hr:pending'], $roles($onlyCeo));
    assert_eq(['pending', 'pending'], [DB::val('SELECT status FROM leave_requests WHERE id = ?', [$atHr]), DB::val('SELECT status FROM leave_requests WHERE id = ?', [$onlyCeo])]);
    Settings::set('permission_max_hours_month', '0'); // the upgrade starts the limit of 2 hours; the tests after this one ask for more
});

test('left the company: last working day, reason; not absent after it, paid only the days worked, login off, off the terminals; back to work undoes it', function () use ($base, $annual) {
    $team = DB::insert('teams', ['name' => 'Leavers crew']);
    $leaver = DB::insert('employees', ['code' => 'LV-1', 'first_name' => 'Laila', 'last_name' => 'Leaver', 'hire_date' => '2024-01-01', 'base_salary' => 31000, 'device_pin' => '7701']);
    DB::update('teams', ['team_leader_id' => $leaver], 'id = ?', [$team]);
    $member = DB::insert('employees', ['code' => 'LV-2', 'first_name' => 'Crew', 'last_name' => 'Member', 'hire_date' => '2024-01-01', 'team_id' => $team]);
    DB::insert('users', ['username' => 'lv.emp', 'password_hash' => password_hash('lvpass123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $leaver]);
    DB::insert('users', ['username' => 'lv.hr', 'password_hash' => password_hash('lvpass123', PASSWORD_DEFAULT), 'role' => 'hr']);
    $front = DB::insert('devices', ['serial_number' => 'LV-FRONT', 'name' => 'Leavers front', 'approved' => 1]);
    $bank = DB::insert('devices', ['serial_number' => 'LV-BANK', 'name' => 'Leavers bank', 'approved' => 1]);
    DB::insert('device_users', ['device_id' => $front, 'pin' => '7701', 'name' => 'Laila Leaver', 'updated_at' => now()]);
    DB::insert('device_users', ['device_id' => $bank, 'pin' => '7701', 'name' => 'Mostafa Gamal', 'updated_at' => now()]); // someone else there
    $before = LeaveService::create($leaver, $annual, '2025-10-06', '2025-10-06', 'before');
    $after = LeaveService::create($leaver, $annual, '2025-10-20', '2025-10-21', 'after');
    DB::run('DELETE FROM device_commands WHERE device_id IN (?, ?)', [$front, $bank]);

    $hr = web_login($base, 'lv.hr', 'lvpass123');
    [, $page] = http('GET', "$base/employees/$leaver", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'id="left-dialog"'), 'the page offers "Left the company"');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    [$code] = http('POST', "$base/employees/$leaver/left", http_build_query(['_csrf' => $m[1], 'left_on' => '2023-12-31']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq('active', DB::val('SELECT status FROM employees WHERE id = ?', [$leaver]), 'not before the hire date');
    [$code] = http('POST', "$base/employees/$leaver/left", http_build_query(['_csrf' => $m[1], 'left_on' => '2025-10-15', 'left_reason' => 'resigned', 'left_note' => 'Moved to Alex']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $e = DB::one('SELECT * FROM employees WHERE id = ?', [$leaver]);
    assert_eq(['inactive', '2025-10-15', 'resigned', 'Moved to Alex'], [$e['status'], $e['left_on'], $e['left_reason'], $e['left_note']]);
    assert_eq(0, (int) DB::val('SELECT active FROM users WHERE employee_id = ?', [$leaver]), 'the login is off');
    assert_eq(['pending', 'cancelled'], [DB::val('SELECT status FROM leave_requests WHERE id = ?', [$before]), DB::val('SELECT status FROM leave_requests WHERE id = ?', [$after])], 'only requests after they left are cancelled');
    assert_eq(['DATA DELETE USERINFO PIN=7701'], array_column(DB::all('SELECT command FROM device_commands WHERE device_id = ?', [$front]), 'command'));
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM device_commands WHERE device_id = ?', [$bank]), 'a terminal where the number is someone else\'s is left alone');
    [, $page] = http('GET', "$base/employees/$leaver", '', 'text/plain', [$hr]);
    foreach (['Left the company on', 'Resigned', 'Moved to Alex', 'team leader of Leavers crew', 'Their login is turned off.', 'Back to work'] as $text) {
        assert_true(str_contains($page, $text), $text);
    }
    assert_true(!array_filter(Workflow::chain($member), static fn ($c) => $c[1] === $leaver), 'the approval chain skips them');

    // attendance and payroll: on staff until the last working day
    $days = AttendanceEngine::compute('2025-10-01', '2025-10-31')[$leaver]['days'] ?? null;
    assert_true($days !== null, 'still in the reports for the month they left');
    assert_eq(['absent', 'not_hired'], [$days['2025-10-15']['status'], $days['2025-10-16']['status']]);
    assert_eq(null, AttendanceEngine::compute('2025-11-01', '2025-11-30')[$leaver] ?? null, 'gone from the next month');
    $runId = PayrollService::generate('2025-10', null);
    assert_eq('15000.00', DB::val('SELECT earned_base FROM payslips WHERE run_id = ? AND employee_id = ?', [$runId, $leaver]), '15 of 31 days');
    $runId = PayrollService::generate('2025-11', null);
    assert_eq(null, DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$runId, $leaver]));

    [, $page] = http('GET', "$base/employees?status=inactive&q=LV-1", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '<td class="mono">LV-1</td>') && str_contains($page, 'Resigned'), 'the "Left the company" list');
    [, $page] = http('GET', "$base/employees?q=LV-1", '', 'text/plain', [$hr]);
    assert_true(!str_contains($page, '<td class="mono">LV-1</td>'), 'not among the active employees');

    preg_match('/name="_csrf" value="([^"]+)"/', http('GET', "$base/employees/$leaver", '', 'text/plain', [$hr])[1], $m);
    http('POST', "$base/employees/$leaver/rejoin", http_build_query(['_csrf' => $m[1]]), 'application/x-www-form-urlencoded', [$hr]);
    $e = DB::one('SELECT * FROM employees WHERE id = ?', [$leaver]);
    assert_eq(['active', null, null], [$e['status'], $e['left_on'], $e['left_reason']]);
    assert_eq(1, (int) DB::val('SELECT active FROM users WHERE employee_id = ?', [$leaver]), 'the login works again');
    assert_true(str_contains((string) DB::val('SELECT command FROM device_commands WHERE device_id = ? ORDER BY id DESC LIMIT 1', [$front]), 'DATA UPDATE USERINFO PIN=7701'), 'back on the terminals');

    // the edit form does the same: "Left the company" with an empty date means today
    $fields = form_fields(http('GET', "$base/employees/$leaver/edit", '', 'text/plain', [$hr])[1], "/employees/$leaver");
    $fields['status'] = 'inactive';
    $fields['left_on'] = '';
    http('POST', "$base/employees/$leaver", http_build_query($fields), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(['inactive', today()], [DB::val('SELECT status FROM employees WHERE id = ?', [$leaver]), DB::val('SELECT left_on FROM employees WHERE id = ?', [$leaver])]);
    DB::run('DELETE FROM payslips WHERE employee_id = ?', [$leaver]);
});

test('HR opens every office page by default; only the admin opens Users and permissions', function () use ($base) {
    DB::insert('users', ['username' => 'hr.full', 'password_hash' => password_hash('hrfull123', PASSWORD_DEFAULT), 'role' => 'hr']);
    $hr = web_login($base, 'hr.full', 'hrfull123');
    foreach (['/', '/settings', '/employees', '/attendance', '/leaves', '/payroll', '/devices', '/import', '/companies', '/teams'] as $path) {
        [$code] = http('GET', $base . $path, '', 'text/plain', [$hr]);
        assert_eq(200, $code, $path);
    }
    [$code] = http('GET', $base . '/users', '', 'text/plain', [$hr]);
    assert_eq(403, $code);
});

test('registration: employee code + national ID create an employee account and tell HR', function () {
    DB::run("DELETE FROM login_attempts WHERE username LIKE 'register:%'");
    $id = DB::insert('employees', ['code' => 'REG1', 'first_name' => 'Reg', 'last_name' => 'One', 'national_id' => '29001010101234', 'hire_date' => '2025-01-01', 'device_pin' => '8801']);
    $admins = array_map('intval', array_column(DB::all("SELECT id FROM users WHERE active = 1 AND role IN ('hr','admin')"), 'id'));
    assert_true(count($admins) > 0);

    $wrong = Registration::register('REG1', '29001010101239', 'secret123', 'secret123');
    assert_true(!$wrong['ok'] && str_contains($wrong['error'], 'national ID is incorrect'));
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM login_attempts WHERE username = 'register:REG1'"));

    // Arabic numerals, spaces and lower-case code are accepted
    $ok = Registration::register('reg1', '٢٩٠٠ ١٠١٠ ١٠١٢ ٣٤', 'secret123', 'secret123');
    assert_true($ok['ok']);
    $user = DB::one('SELECT * FROM users WHERE id = ?', [$ok['user_id']]);
    assert_eq('employee', $user['role']);
    assert_eq('REG1', $user['username'], 'the login is the employee code');
    assert_eq('REG1', $ok['username']);
    assert_eq($id, (int) $user['employee_id']);
    assert_true(password_verify('secret123', $user['password_hash']));
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM login_attempts WHERE username = 'register:REG1'"));

    $n = DB::one("SELECT * FROM notifications WHERE kind = 'account_created' AND user_id = ? ORDER BY id DESC", [$admins[0]]);
    assert_true($n !== null);
    assert_eq('New account: Reg One', Notifier::text($n)['title']);
    assert_true(str_contains(Notifier::text($n)['body'], 'REG1'));

    $again = Registration::register('REG1', '29001010101234', 'secret123', 'secret123');
    assert_true(!$again['ok'] && str_contains($again['error'], 'already have an account'));
});

test('registration: refuses taken usernames, weak passwords, missing IDs and inactive employees; accounts are employee role', function () {
    DB::insert('employees', ['code' => 'REG2', 'first_name' => 'Reg', 'last_name' => 'Two', 'national_id' => '28512120105678', 'hire_date' => '2025-01-01', 'device_pin' => '8802']);
    DB::insert('users', ['username' => 'REG2', 'password_hash' => 'x', 'role' => 'employee']); // someone already has that name
    DB::insert('employees', ['code' => 'REG3', 'first_name' => 'No', 'last_name' => 'Id', 'hire_date' => '2025-01-01']);
    DB::insert('employees', ['code' => 'REG4', 'first_name' => 'Gone', 'last_name' => 'Away', 'national_id' => '28001010101111', 'status' => 'inactive', 'hire_date' => '2025-01-01']);

    $err = static fn (array $r): string => $r['ok'] ? '' : $r['error'];
    assert_true(str_contains($err(Registration::register('REG2', '28512120105678', 'short', 'short')), 'at least 8'));
    assert_true(str_contains($err(Registration::register('REG2', '28512120105678', 'secret123', 'secret124')), 'do not match'));
    assert_true(str_contains($err(Registration::register('REG3', '', 'secret123', 'secret123')), 'Enter your employee code'));
    assert_true(str_contains($err(Registration::register('REG3', '123', 'secret123', 'secret123')), 'incorrect'));
    assert_true(str_contains($err(Registration::register('REG4', '28001010101111', 'secret123', 'secret123')), 'incorrect'));
    assert_true(str_contains($err(Registration::register('NOPE', '28001010101111', 'secret123', 'secret123')), 'incorrect'));

    Settings::set('allow_registration', '0');
    assert_true(str_contains($err(Registration::register('REG2', '28512120105678', 'secret123', 'secret123')), 'closed'));
    Settings::set('allow_registration', '1');

    $ok = Registration::register('REG2', '28512120105678', 'secret123', 'secret123');
    assert_true($ok['ok']);
    assert_eq('employee', DB::val('SELECT role FROM users WHERE id = ?', [$ok['user_id']]));
    assert_eq('8802', $ok['username'], 'the code is taken: the fingerprint number');
    DB::run("DELETE FROM login_attempts WHERE username LIKE 'register:%'");
});

test('registration: too many wrong national IDs lock that employee code', function () {
    DB::insert('employees', ['code' => 'REG5', 'first_name' => 'Brute', 'last_name' => 'Force', 'national_id' => '29505050101010', 'hire_date' => '2025-01-01']);
    for ($i = 0; $i < 5; $i++) {
        assert_true(!Registration::register('REG5', '2950505010100' . $i, 'secret123', 'secret123')['ok']);
    }
    $locked = Registration::register('REG5', '29505050101010', 'secret123', 'secret123');
    assert_true(!$locked['ok'] && str_contains($locked['error'], 'Too many'));
    assert_eq(null, DB::val("SELECT u.id FROM users u JOIN employees e ON e.id = u.employee_id WHERE e.code = 'REG5'"));
    DB::run("DELETE FROM login_attempts WHERE username LIKE 'register:%'");
    assert_true(Registration::register('REG5', '29505050101010', 'secret123', 'secret123')['ok']);
});

test('web: an employee registers from the sign-in page and is signed in', function () use ($base) {
    DB::insert('employees', ['code' => 'REGW', 'first_name' => 'Web', 'last_name' => 'Joiner', 'national_id' => '29707070102020', 'hire_date' => '2025-01-01', 'device_pin' => '8803']);
    [, $login] = http('GET', "$base/login");
    assert_true(str_contains($login, '/register'));

    [$code, $page, $headers] = http('GET', "$base/register");
    assert_eq(200, $code);
    assert_true(str_contains($page, 'name="national_id"'));
    assert_true(!str_contains($page, 'name="username"'), 'the username is the fingerprint number: nothing to type');
    $jar = '';
    foreach ($headers as $h) {
        if (preg_match('/^Set-Cookie:\s*(sama_hr=[^;]+)/i', $h, $m)) {
            $jar = 'Cookie: ' . $m[1];
        }
    }
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $form = ['_csrf' => $m[1], 'employee_code' => 'REGW', 'national_id' => '29707070102020', 'password' => 'joiner123', 'confirm_password' => 'joiner123'];

    [$code] = http('POST', "$base/register", http_build_query(['_csrf' => ''] + $form), 'application/x-www-form-urlencoded', [$jar]);
    assert_true($code >= 400, 'POST without CSRF must fail');

    [$code, , $headers] = http('POST', "$base/register", http_build_query($form), 'application/x-www-form-urlencoded', [$jar]);
    assert_eq(302, $code);
    assert_true((bool) preg_grep('#^Location: .*/me$#i', $headers));
    foreach ($headers as $h) {
        if (preg_match('/^Set-Cookie:\s*(sama_hr=[^;]+)/i', $h, $m2)) {
            $jar = 'Cookie: ' . $m2[1];
        }
    }
    [$code, $me] = http('GET', "$base/me", '', 'text/plain', [$jar]);
    assert_eq(200, $code);
    assert_true(str_contains($me, 'Web'));
    assert_true(str_contains($me, 'REGW'), 'they are told their username');
    // the new account signs in with its fingerprint number and the chosen password, and it is not staff
    $cookie = web_login($base, 'REGW', 'joiner123');
    [$code] = http('GET', "$base/settings", '', 'text/plain', [$cookie]);
    assert_eq(403, $code);

    Settings::set('allow_registration', '0');
    [, $login] = http('GET', "$base/login");
    assert_true(!str_contains($login, '/register'));
    Settings::set('allow_registration', '1');
});

test('web: employees have no documents pages; only HR opens employee documents', function () use ($base, $member) {
    $cookie = web_login($base, 'member.web', 'member123');
    [$code] = http('GET', "$base/me/documents", '', 'text/plain', [$cookie]);
    assert_eq(404, $code);
    [, $page] = http('GET', "$base/me", '', 'text/plain', [$cookie]);
    assert_true(!str_contains($page, '/me/documents'));
    $pdf = tempnam(sys_get_temp_dir(), 'p');
    file_put_contents($pdf, "%PDF-1.4\n%own\n");
    $doc = DocumentService::store($member, $pdf, 'contract.pdf', '', null, null, null, false);
    unlink($pdf);
    [$code] = http('GET', "$base/documents/$doc", '', 'text/plain', [$cookie]);
    assert_eq(403, $code);
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [$code, $body, $headers] = http('GET', "$base/documents/$doc", '', 'text/plain', [$hr]);
    assert_eq([200, true], [$code, str_starts_with($body, '%PDF')]);
    assert_true((bool) preg_grep('/^X-Content-Type-Options: nosniff/i', $headers));
});

test('web: an employee sends sick leave with a photo; the employee, their leader and HR can open it, others cannot', function () use ($base, $member, $sick, $jpgFile) {
    $cookie = web_login($base, 'member.web', 'member123');
    [, $page] = http('GET', "$base/me/leaves", '', 'text/plain', [$cookie]);
    assert_true(str_contains($page, 'enctype="multipart/form-data"') && str_contains($page, 'data-requires-attachment="1"'));
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $send = static function (?string $file) use ($base, $cookie, $sick, $m): void {
        $b = '----sama' . bin2hex(random_bytes(6));
        $body = '';
        foreach (['_csrf' => $m[1], 'leave_type_id' => $sick, 'start_date' => '2025-11-10', 'end_date' => '2025-11-11', 'reason' => 'flu'] as $k => $v) {
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
        }
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"" . ($file === null ? '' : 'report.jpg') . "\"\r\n"
            . "Content-Type: " . ($file === null ? 'application/octet-stream' : 'image/jpeg') . "\r\n\r\n" . ($file === null ? '' : file_get_contents($file)) . "\r\n--$b--\r\n";
        [$code] = http('POST', "$base/me/leaves", $body, "multipart/form-data; boundary=$b", [$cookie]);
        assert_eq(302, $code);
    };
    $send(null);
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM leave_requests WHERE employee_id = ? AND start_date = '2025-11-10'", [$member]));
    [, $page] = http('GET', "$base/me/leaves", '', 'text/plain', [$cookie]);
    assert_true(str_contains($page, 'needs an attachment'));

    $send($jpgFile);
    $id = (int) DB::val("SELECT id FROM leave_requests WHERE employee_id = ? AND start_date = '2025-11-10'", [$member]);
    assert_true($id > 0, 'The sick leave with a photo should be saved');

    [$code, $body, $headers] = http('GET', "$base/leaves/$id/attachment", '', 'text/plain', [$cookie]);
    assert_eq([200, file_get_contents($jpgFile)], [$code, $body]);
    assert_true((bool) preg_grep('#^Content-Type: image/jpeg#i', $headers));
    foreach ([['leader.web', 'leader123', 200], ['hr.full', 'hrfull123', 200], ['REGW', 'joiner123', 404]] as [$user, $pass, $expected]) {
        [$code] = http('GET', "$base/leaves/$id/attachment", '', 'text/plain', [web_login($base, $user, $pass)]);
        assert_eq($expected, $code);
    }
    [, $inbox] = http('GET', "$base/approvals", '', 'text/plain', [web_login($base, 'leader.web', 'leader123')]);
    assert_true(str_contains($inbox, "/leaves/$id/attachment"));
});

test('web: an employee sends a mission with a photo of it; without one it is refused; HR may save one without', function () use ($base, $member, $jpgFile) {
    $multipart = static function (array $fields, ?string $file, string $name = 'mission.jpg'): array {
        $b = '----sama' . bin2hex(random_bytes(6));
        $body = '';
        foreach ($fields as $k => $v) {
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
        }
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"" . ($file === null ? '' : $name) . "\"\r\n"
            . 'Content-Type: ' . ($file === null ? 'application/octet-stream' : 'image/jpeg') . "\r\n\r\n" . ($file === null ? '' : file_get_contents($file)) . "\r\n--$b--\r\n";
        return [$body, "multipart/form-data; boundary=$b"];
    };
    $cookie = web_login($base, 'member.web', 'member123');
    [, $page] = http('GET', "$base/me/missions", '', 'text/plain', [$cookie]);
    assert_true(str_contains($page, 'enctype="multipart/form-data"') && (bool) preg_match('/name="attachment"[^>]*required/', $page), 'the form asks for the photo');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $mine = static fn (string $date) => (int) DB::val('SELECT id FROM missions WHERE employee_id = ? AND start_date = ?', [$member, $date]);
    $fields = static fn (string $date) => ['_csrf' => $m[1], 'destination' => 'Bank HQ — Smart Village', 'start_date' => $date, 'end_date' => $date, 'purpose' => 'Audit'];

    assert_eq(302, http('POST', "$base/me/missions", ...$multipart($fields('2025-11-20'), null), ...[[$cookie]])[0]);
    assert_eq(0, $mine('2025-11-20'), 'no photo: not sent');
    assert_true(str_contains(http('GET', "$base/me/missions", '', 'text/plain', [$cookie])[1], 'A mission needs an attachment'));
    $text = tempnam(sys_get_temp_dir(), 't');
    file_put_contents($text, 'not a picture');
    http('POST', "$base/me/missions", ...$multipart($fields('2025-11-20'), $text), ...[[$cookie]]);
    @unlink($text);
    assert_eq(0, $mine('2025-11-20'), 'a file that is not a picture or PDF: not sent');
    http('POST', "$base/me/missions", ...$multipart($fields('2025-11-20'), $jpgFile), ...[[$cookie]]);
    $id = $mine('2025-11-20');
    assert_true($id > 0, 'sent with the photo');
    assert_eq(['pending', 'mission.jpg', 'image/jpeg'], array_values(DB::one('SELECT status, attachment_name, attachment_mime FROM missions WHERE id = ?', [$id])));

    // the employee, their team leader and HR open it; another employee cannot
    [$code, $body, $headers] = http('GET', "$base/missions/$id/attachment", '', 'text/plain', [$cookie]);
    assert_eq([200, file_get_contents($jpgFile)], [$code, $body]);
    assert_true((bool) preg_grep('#^Content-Type: image/jpeg#i', $headers));
    foreach ([['leader.web', 'leader123', 200], ['hr.full', 'hrfull123', 200], ['REGW', 'joiner123', 404]] as [$user, $pass, $expected]) {
        assert_eq($expected, http('GET', "$base/missions/$id/attachment", '', 'text/plain', [web_login($base, $user, $pass)])[0], $user);
    }
    assert_true(str_contains(http('GET', "$base/approvals", '', 'text/plain', [web_login($base, 'leader.web', 'leader123')])[1], "/missions/$id/attachment"), 'the team leader sees it before approving');
    assert_true(str_contains(http('GET', "$base/me/missions", '', 'text/plain', [$cookie])[1], "/missions/$id/attachment"), 'under My missions');
    $hr = web_login($base, 'hr.full', 'hrfull123');
    assert_true(str_contains(http('GET', "$base/missions", '', 'text/plain', [$hr])[1], "/missions/$id/attachment"), 'on the Missions page');
    assert_true(str_contains(http('GET', "$base/employees/$member?tab=missions", '', 'text/plain', [$hr])[1], "/missions/$id/attachment"), 'on the employee page');

    // HR can save a mission without a photo (they may have the paper already)
    [, $page] = http('GET', "$base/missions", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $h);
    assert_true(!preg_match('/name="attachment"[^>]*required/', $page), 'optional on the HR form');
    http('POST', "$base/missions", ...$multipart(['_csrf' => $h[1], 'employee_id' => $member, 'destination' => 'Branch visit', 'start_date' => '2025-11-24', 'end_date' => '2025-11-24'], null), ...[[$hr]]);
    assert_true($mine('2025-11-24') > 0);

    // Settings → off: employees send missions without a photo
    Settings::set('mission_requires_attachment', '0');
    assert_true(!preg_match('/name="attachment"[^>]*required/', http('GET', "$base/me/missions", '', 'text/plain', [$cookie])[1]));
    http('POST', "$base/me/missions", ...$multipart($fields('2025-11-26'), null), ...[[$cookie]]);
    assert_true($mine('2025-11-26') > 0);
    Settings::set('mission_requires_attachment', '1');
    assert_throws(static fn () => RequestService::createMission($member, '2025-11-27', '2025-11-27', null, null, 'Somewhere', null, requireAttachment: true), \DomainException::class, 'needs an attachment');
});

test('web: light and dark look, remembered in a cookie', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [$code, $page] = http('GET', "$base/branches", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true(preg_match('/<html [^>]*>/', $page, $tag) === 1 && !str_contains($tag[0], 'data-theme'), 'No choice yet: the device setting decides');
    assert_true(str_contains($page, "prefers-color-scheme: dark"), 'The head script follows the device setting');
    assert_true(str_contains($page, 'data-theme-set="dark"') && str_contains($page, 'data-theme-set="light"'), 'The button is in the top bar');
    [$code, , $headers] = http('GET', "$base/theme/dark", '', 'text/plain', [$hr, 'Referer: ' . $base . '/branches']);
    assert_eq(302, $code);
    assert_true((bool) preg_grep('/^Set-Cookie:\s*theme=dark;/i', $headers), 'The choice is remembered');
    assert_true((bool) preg_grep('#^Location: ' . preg_quote($base, '#') . '/branches$#', $headers), 'Back to the same page');
    [, $page] = http('GET', "$base/branches", '', 'text/plain', [$hr . '; theme=dark']);
    assert_true(str_contains($page, 'dir="ltr" data-theme="dark">') || str_contains($page, 'dir="rtl" data-theme="dark">'));
    [, $page] = http('GET', "$base/login", '', 'text/plain', ['Cookie: theme=light']);
    assert_true(str_contains($page, 'data-theme="light"') && str_contains($page, 'data-theme-set="dark"'), 'The sign-in page has the button too');
    [, , $headers] = http('GET', "$base/theme/purple", '', 'text/plain', [$hr]);
    assert_true(!preg_grep('/^Set-Cookie:\s*theme=/i', $headers), 'Only light or dark');
});

test('web: HR manages branches and filters attendance, employees and payroll by branch', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [$code, $page] = http('GET', "$base/branches", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    // the branch form asks for the name only
    preg_match('#<dialog id="branch-dialog">.*?</dialog>#s', $page, $dlg);
    preg_match_all('/<(?:input|select|textarea)[^>]* name="([^"]+)"/', $dlg[0], $fields);
    assert_eq(['_csrf', 'company_id', 'name'], $fields[1]);
    assert_true(str_contains($dlg[0], 'type="hidden" name="company_id"'), 'The company comes from the page filter, not a field');
    [$code] = http('POST', "$base/branches", http_build_query(['_csrf' => $m[1], 'name' => 'Giza', 'address' => 'Dokki', 'manager_id' => '1']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $giza = (int) DB::val("SELECT id FROM branches WHERE name = 'Giza'");
    assert_true($giza > 0);
    assert_eq([null, null], array_values(DB::one('SELECT address, manager_id FROM branches WHERE id = ?', [$giza]))); // extra fields are ignored
    DB::update('employees', ['branch_id' => $giza], "code = 'T1'");
    [$t1, $t2] = [(int) DB::val("SELECT id FROM employees WHERE code = 'T1'"), (int) DB::val("SELECT id FROM employees WHERE code = 'T2'")];
    foreach (["/attendance?date=2025-03-03&branch_id=$giza" => '/attendance/employee/', "/attendance/monthly?month=2025-03&branch_id=$giza" => '/attendance/employee/', "/employees?branch_id=$giza" => '/employees/'] as $path => $link) {
        [$code, $page] = http('GET', $base . $path, '', 'text/plain', [$hr]);
        assert_eq(200, $code);
        assert_true(str_contains($page, "href=\"$link$t1") && !str_contains($page, "href=\"$link$t2"), "Branch filter on $path");
    }
    $run = (int) DB::val("SELECT id FROM payroll_runs WHERE period = '2025-04'");
    $slip = static fn (int $e) => '/payslips/' . DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $e]) . '"';
    [$code, $page] = http('GET', "$base/payroll/$run?branch_id=$giza", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($page, $slip($t1)) && !str_contains($page, $slip($t2)), 'Branch filter on payroll');
    [$code, $page] = http('GET', "$base/employees?branch_id=none", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($page, "href=\"/employees/$t2\"") && !str_contains($page, "href=\"/employees/$t1\""));
    [$code] = http('POST', "$base/branches/$giza/delete", http_build_query(['_csrf' => $m[1]]), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    assert_eq(null, DB::val("SELECT branch_id FROM employees WHERE code = 'T1'"));
});

test('web: HR places an employee in a bank branch; a branch of another bank is refused', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [$code, $page] = http('GET', "$base/companies", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1];
    // the company form asks for the name and the type only
    preg_match('#<dialog id="company-dialog">.*?</dialog>#s', $page, $dlg);
    preg_match_all('/<(?:input|select|textarea)[^>]* name="([^"]+)"/', $dlg[0], $fields);
    assert_eq(['_csrf', 'name', 'kind'], $fields[1]);
    [$code] = http('POST', "$base/companies", http_build_query(['_csrf' => $csrf, 'name' => 'Web Bank', 'kind' => 'bank', 'phone' => '0100', 'address' => 'Somewhere']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $bank = (int) DB::val("SELECT id FROM companies WHERE name = 'Web Bank'");
    assert_eq(['bank', null, null], array_values(DB::one('SELECT kind, phone, address FROM companies WHERE id = ?', [$bank]))); // extra fields are ignored
    http('POST', "$base/branches", http_build_query(['_csrf' => $csrf, 'company_id' => $bank, 'name' => 'Heliopolis']), 'application/x-www-form-urlencoded', [$hr]);
    $branch = (int) DB::val('SELECT id FROM branches WHERE company_id = ? AND name = ?', [$bank, 'Heliopolis']);
    assert_true($branch > 0);
    $other = (int) DB::val("SELECT id FROM companies WHERE name = 'Other Bank'");

    $form = ['_csrf' => $csrf, 'code' => 'WEB-B1', 'first_name' => 'Branch', 'last_name' => 'Placed', 'status' => 'active', 'branch_id' => $branch, 'company_id' => $other];
    [$code, $page] = http('POST', "$base/employees", http_build_query($form), 'application/x-www-form-urlencoded', [$hr]);
    assert_true($code === 200 && str_contains($page, 'This branch belongs to another client.'));
    [$code] = http('POST', "$base/employees", http_build_query(['company_id' => ''] + $form), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    assert_eq([$bank, $branch], array_map('intval', array_values(DB::one("SELECT company_id, branch_id FROM employees WHERE code = 'WEB-B1'"))));

    [$code, $page] = http('GET', "$base/employees?company_id=$bank", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($page, 'WEB-B1') && !str_contains($page, '>T1<'));
    [, $page] = http('GET', "$base/employees/" . DB::val("SELECT id FROM employees WHERE code = 'WEB-B1'"), '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Web Bank · Heliopolis'));

    [$code] = http('POST', "$base/companies/$bank/delete", http_build_query(['_csrf' => $csrf]), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq($bank, (int) DB::val('SELECT id FROM companies WHERE id = ?', [$bank]), 'A company with active employees is not deleted');
});

test('web: HR adjusts a month from the employee\'s attendance page; the employee reads it; others cannot change it', function () use ($base, $member) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $emp = web_login($base, 'member.web', 'member123');
    DB::insert('users', ['username' => 'see.att', 'password_hash' => password_hash('seeatt123', PASSWORD_DEFAULT), 'role' => 'ceo', 'permissions' => 'attendance_view,payroll_view']);
    $viewer = web_login($base, 'see.att', 'seeatt123');
    $get = static fn (string $cookie, string $path) => http('GET', $base . $path, '', 'text/plain', [$cookie]);
    $post = static function (string $cookie, string $path, array $data = []) use ($get, $base): int {
        preg_match('/name="_csrf" value="([^"]+)"/', $get($cookie, '/account')[1] . $get($cookie, '/me')[1] . $get($cookie, '/attendance')[1], $m);
        return http('POST', $base . $path, http_build_query(['_csrf' => $m[1] ?? ''] + $data), 'application/x-www-form-urlencoded', [$cookie])[0];
    };
    $month = '2025-06'; // the member never punched then: absent on every working day
    $path = "/attendance/employee/$member?month=$month";
    foreach ([$path, "/employees/$member?tab=attendance&month=$month"] as $p) {
        [$code, $page] = $get($hr, $p);
        assert_true($code === 200 && str_contains($page, 'data-open="adjust-month"') && str_contains($page, 'data-open="adjust-day"'), "HR can adjust from $p");
    }
    $change = ['month' => $month, 'absent_days' => '2', 'reason' => 'Came in on two Fridays <b>'];
    assert_eq(403, $post($emp, "/attendance/employee/$member/adjust", $change));
    assert_eq(403, $post($viewer, "/attendance/employee/$member/adjust", $change));
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM attendance_adjustments WHERE employee_id = ?', [$member]));
    assert_eq(302, $post($hr, "/attendance/employee/$member/adjust", $change));
    $id = (int) DB::val('SELECT id FROM attendance_adjustments WHERE employee_id = ?', [$member]);
    foreach ([[$hr, $path], [$emp, "/me/attendance?month=$month"], [$viewer, $path]] as $i => [$cookie, $p]) {
        [$code, $page] = $get($cookie, $p);
        assert_true($code === 200 && str_contains($page, 'Absence: 2 days') && str_contains($page, 'Came in on two Fridays &lt;b&gt;'), "$p shows the change and its reason");
        assert_eq($i === 0, str_contains($page, 'adjust-month') || str_contains($page, "/adjustments/$id/cancel"), "only HR can change it ($p)");
    }
    assert_true(str_contains($get($hr, "/attendance/monthly?month=$month")[1], ' − 2)'), 'the monthly report says what was taken off');

    // on the payroll and on the payslip the employee gets
    $run = PayrollService::generate($month, null);
    $slip = (int) DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $member]);
    $where = http_build_query(array_filter(DB::one("SELECT company_id, team_id, COALESCE(branch_id, 'none') AS branch_id FROM employees WHERE id = ?", [$member])));
    $page = '';
    for ($n = 1; $n < 9 && !str_contains($page, "/payslips/$slip\""); $n++) { // the list goes branch by branch, 100 to a page
        $page = $get($viewer, "/payroll/$run?$where&page=$n")[1];
    }
    assert_true(str_contains($page, "/payslips/$slip\"") && str_contains($page, 'HR change: Absence: 2 days'));
    DB::update('payroll_runs', ['status' => 'finalized'], 'id = ?', [$run]);
    [$code, $page] = $get($emp, "/payslips/$slip");
    assert_true($code === 200 && str_contains($page, 'Absence: 2 days') && str_contains($page, 'Came in on two Fridays'));
    $page = $get($hr, $path)[1];
    assert_true(str_contains($page, 'closed, so its attendance cannot be adjusted') && !str_contains($page, 'data-open="adjust') && !str_contains($page, 'data-open="add-violation"'), 'a closed month has no buttons');
    $post($hr, "/attendance/adjustments/$id/cancel");
    assert_eq(null, DB::val('SELECT cancelled_at FROM attendance_adjustments WHERE id = ?', [$id]));
    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    assert_eq(403, $post($viewer, "/attendance/adjustments/$id/cancel"));
    assert_eq(302, $post($hr, "/attendance/adjustments/$id/cancel"));
    [, $page] = $get($emp, "/me/attendance?month=$month");
    assert_true(str_contains($page, '<s>Absence: 2 days</s>') && str_contains($page, 'Cancelled by'), 'a cancelled change stays readable');
    DB::run('DELETE FROM attendance_adjustments WHERE employee_id = ?', [$member]);
    DB::run("DELETE FROM users WHERE username = 'see.att'");
});

test('web: Settings → Attendance and pay rules: HR and the admin change them, nobody else; the general page leaves them alone', function () use ($base, $member) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $emp = web_login($base, 'member.web', 'member123');
    $get = static fn (string $cookie, string $path) => http('GET', $base . $path, '', 'text/plain', [$cookie]);
    $save = static function (string $path, array $change = [], array $drop = []) use ($get, $base, $hr): void {
        $fields = array_diff_key(array_merge(form_fields($get($hr, $path)[1], $path), $change), array_flip($drop));
        assert_eq(302, http('POST', $base . $path, http_build_query($fields), 'application/x-www-form-urlencoded', [$hr])[0]);
        Settings::flush();
    };
    assert_eq(403, $get($emp, '/settings/rules')[0]);
    preg_match('/name="_csrf" value="([^"]+)"/', $get($emp, '/me')[1] . $get($emp, '/account')[1], $m);
    assert_eq(403, http('POST', "$base/settings/rules", http_build_query(['_csrf' => $m[1], 'overtime_mode' => 'off']), 'application/x-www-form-urlencoded', [$emp])[0]);
    [$code, $page] = $get($hr, '/settings/rules');
    assert_true($code === 200 && str_contains($page, 'How is overtime counted?') && str_contains($page, 'id="shift-dialog"') && str_contains($page, 'Max mission hours per month'));
    Settings::flush();
    $before = Settings::all();

    // sent back as it is: nothing changes, on both pages
    $save('/settings/rules');
    $save('/settings');
    $after = Settings::all();
    unset($before['kiosk_key'], $after['kiosk_key']);
    ksort($before);
    ksort($after);
    assert_eq(array_map('strval', $before), array_map('strval', $after), 'nothing changed');

    // hours instead of days: the draft payroll is worked out again, and the pages follow
    $run = PayrollService::generate('2025-06', null);
    DB::run('UPDATE payslips SET overtime_pay = 1 WHERE run_id = ?', [$run]);
    $save('/settings/rules', ['overtime_mode' => 'hours', 'overtime_hour_rate' => '1.7', 'permission_max_hours_month' => '3', 'day_divisor' => '40', 'late_after_grace' => '1'], ['payroll_finance_approval']);
    assert_eq(['hours', '1.7', '3', $before['day_divisor'], '1', '0'], array_map(static fn ($k) => Settings::get($k),
        ['overtime_mode', 'overtime_hour_rate', 'permission_max_hours_month', 'day_divisor', 'late_after_grace', 'payroll_finance_approval']), 'saved, except the wrong number');
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM payslips WHERE run_id = ? AND overtime_pay = 1', [$run]));
    [, $page] = $get($hr, '/settings/rules');
    assert_true(preg_match('/The draft payroll of [^<]*2025-06[^<]* was worked out again\./', $page) === 1, 'says which drafts follow');
    assert_true(str_contains($page, 'Day divisor (from 1 to 31)'), 'names the wrong number');
    assert_true(str_contains($get($hr, '/attendance/monthly?month=2025-06')[1], 'Overtime hours'));
    [, $page] = $get($hr, "/attendance/employee/$member?month=2025-06");
    assert_true(str_contains($page, 'name="overtime_after"') && str_contains($page, 'name="overtime_off"') && !str_contains($page, 'name="overtime_days"'), 'HR takes hours off');
    [, $page] = $get($emp, '/me/permissions');
    assert_true(str_contains($page, 'This month:') && str_contains($page, ' of 3:00 hours'), 'the employee sees the hours allowed');
    assert_true(str_contains($get($emp, '/me/missions')[1], 'Missions have no monthly limit.'));
    $save('/settings');
    assert_eq(['hours', '0'], [Settings::get('overtime_mode'), Settings::get('payroll_finance_approval')], 'the general page does not touch the rules');
    foreach (["/attendance?date=2025-06-01", "/employees/$member", "/payroll/$run", "/payroll/$run/export", '/attendance/monthly?month=2025-06&export=1'] as $path) {
        assert_eq(200, $get($hr, $path)[0], $path);
    }
    $save('/settings/rules', $before);
    if ($before['late_after_grace'] !== '1') {
        $save('/settings/rules', [], ['late_after_grace']);
    }

    // a shift edited from this page comes back to it
    $shift = DB::insert('shifts', ['name' => 'Rules shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00', 'grace_minutes' => 10, 'weekend_days' => '5']);
    preg_match('/name="_csrf" value="([^"]+)"/', $get($hr, '/settings/rules')[1], $m);
    $edit = static fn (array $extra) => http('POST', "$base/shifts/$shift", http_build_query(['_csrf' => $m[1], 'name' => 'Rules shift', 'start_time' => '08:30', 'end_time' => '16:30', 'grace_minutes' => 20, 'weekend_days' => ['5', '6']] + $extra),
        'application/x-www-form-urlencoded', [$hr])[0];
    assert_eq(302, $edit(['back' => 'rules']));
    assert_eq(['08:30:00', 20], [DB::val('SELECT start_time FROM shifts WHERE id = ?', [$shift]), (int) DB::val('SELECT grace_minutes FROM shifts WHERE id = ?', [$shift])]);
    DB::run('DELETE FROM shifts WHERE id = ?', [$shift]);
    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
});

test('web: HR changes the attendance policy: lateness tables in times of arrival, deductions in days, a department on a shift', function () use ($base, $member, $policy) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $emp = web_login($base, 'member.web', 'member123');
    $get = static fn (string $cookie, string $path) => http('GET', $base . $path, '', 'text/plain', [$cookie]);
    $token = static function (string $cookie) use ($get): string {
        preg_match('/name="_csrf" value="([^"]+)"/', $get($cookie, '/account')[1] . $get($cookie, '/me')[1], $m);
        return $m[1] ?? '';
    };
    $post = static fn (string $cookie, string $path, array $data) => http('POST', $base . $path, http_build_query(['_csrf' => $token($cookie)] + $data), 'application/x-www-form-urlencoded', [$cookie])[0];
    $before = array_map(static fn ($k) => Settings::get($k), array_combine(array_keys($policy), array_keys($policy)));
    foreach ($policy as $k => $v) {
        Settings::set($k, $v);
    }
    $shift = DB::insert('shifts', ['name' => 'Policy shift', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 15, 'weekend_days' => '5,6']);
    [$code, $page] = $get($hr, '/settings/rules');
    foreach (['9:16 AM – 9:30 AM', '9:31 AM – 10:00 AM', '10:01 AM or later', 'A quarter of a day', 'name="missing_punch_days"', 'name="tampering_days"', 'data-example="allowances"'] as $part) {
        assert_true($code === 200 && str_contains($page, $part), $part);
    }
    $form = ['name' => 'Policy shift', 'start_time' => '09:00', 'end_time' => '17:00', 'weekend_days' => ['5'], 'back' => 'rules'];
    $table = static fn () => DB::one('SELECT grace_minutes, late_rules FROM shifts WHERE id = ?', [$shift]);
    // 9:30 without a deduction swallows the quarter of a day
    $post($hr, "/shifts/$shift", $form + ['grace_until' => '09:30', 'late_until' => ['09:30', '10:00', ''], 'late_days' => ['0.25', '0.5', '1'], 'late_last' => '1.5']);
    assert_eq(['grace_minutes' => 30, 'late_rules' => '[[60,0.5],[null,1.5]]'], ['grace_minutes' => (int) $table()['grace_minutes']] + $table());
    $page = $get($hr, '/settings/rules')[1];
    assert_true(str_contains($page, '9:00 AM – 9:30 AM') && str_contains($page, 'A day and a half'));
    foreach ([['late_until' => ['10:00', '09:45'], 'late_days' => ['0.5', '1']], ['late_until' => ['10:00'], 'late_days' => ['x']], ['grace_until' => '15:00'], ['late_last' => '']] as $bad) {
        $post($hr, "/shifts/$shift", $form + $bad + ['grace_until' => '09:15', 'late_until' => [], 'late_days' => [], 'late_last' => '1']);
        assert_eq('[[60,0.5],[null,1.5]]', $table()['late_rules'], 'refused: ' . json_encode($bad));
    }
    // a night shift goes past midnight
    $post($hr, "/shifts/$shift", ['start_time' => '23:30', 'end_time' => '07:30'] + $form + ['grace_until' => '23:45', 'late_until' => ['00:15'], 'late_days' => ['0.25'], 'late_last' => '1']);
    assert_eq('[[45,0.25],[null,1]]', $table()['late_rules']);
    assert_true(str_contains($get($hr, '/shifts')[1], '11:46 PM – 12:15 AM'));

    // the rules page keeps what it was sent, and refuses a wrong number
    $fields = form_fields($get($hr, '/settings/rules')[1], '/settings/rules');
    $post($hr, '/settings/rules', ['missing_punch_days' => '0.25', 'absence_repeat_days' => '99', 'overtime_round_way' => 'sideways', 'late_mode' => 'table'] + array_diff_key($fields, ['_csrf' => 1, 'day_rate_allowances' => 1]));
    Settings::flush();
    assert_eq(['0.25', '3', 'near', 'table', '0'], array_map(static fn ($k) => Settings::get($k), ['missing_punch_days', 'absence_repeat_days', 'overtime_round_way', 'late_mode', 'day_rate_allowances']));

    // a whole department at once
    $dept = DB::insert('departments', ['name' => 'Policy department']);
    $people = array_map(static fn ($i) => DB::insert('employees', ['code' => "POLD-$i", 'first_name' => 'P', 'last_name' => (string) $i, 'department_id' => $dept, 'status' => $i === 3 ? 'inactive' : 'active']), [1, 2, 3]);
    assert_eq(403, $post($emp, "/shifts/$shift/assign", ['group' => "department-$dept"]));
    $post($hr, "/shifts/$shift/assign", ['group' => 'nosuch-1']);
    $post($hr, "/shifts/$shift/assign", ['group' => "department-$dept", 'back' => 'rules']);
    assert_true(str_contains($get($hr, '/settings/rules')[1], '2 employees moved to the shift Policy shift.'));
    assert_eq([(string) $shift, (string) $shift, null], array_map(static fn ($e) => ($v = DB::val('SELECT shift_id FROM employees WHERE id = ?', [$e])) === null ? null : (string) $v, $people));

    // HR gives a day another deduction and records a violation; the employee reads both
    $path = "/attendance/employee/$member?month=2025-06";
    $page = $get($hr, $path)[1];
    assert_true(str_contains($page, 'name="cut_days"') && str_contains($page, 'data-open="add-violation"') && str_contains($page, 'Deduction: 3 days'));
    assert_eq(403, $post($emp, "/attendance/employee/$member/adjust", ['month' => '2025-06', 'date' => '2025-06-10', 'cut_days' => '1', 'reason' => 'x']));
    $adjust = static function (array $data) use ($post, $get, $hr, $path, $member): void {
        assert_eq(302, $post($hr, "/attendance/employee/$member/adjust", ['month' => '2025-06'] + $data));
        $page = $get($hr, $path)[1];
        assert_true(str_contains($page, 'Saved. The employee was told'), 'saved: ' . trim(strip_tags(substr((string) strstr($page, 'class="alert'), 0, 400))));
    };
    $adjust(['date' => '2025-06-10', 'cut_days' => '1', 'late_minutes' => '0', 'early_minutes' => '0', 'reason' => 'they called']);
    $adjust(['date' => '2025-06-11', 'penalty_days' => '1', 'penalty_kind' => 'tampering', 'reason' => 'punched for someone else']);
    $page = $get($emp, '/me/attendance?month=2025-06')[1];
    foreach (['The deduction of 10 Jun 2025 is now: One day', 'Tampering with the attendance on 11 Jun 2025: One day deducted', 'punched for someone else', 'One day (by HR)'] as $part) {
        assert_true(str_contains($page, $part), $part);
    }
    assert_true(!str_contains($page, 'data-open="add-violation"'));
    foreach (['/attendance/monthly?month=2025-06', '/attendance/monthly?month=2025-06&export=1', '/attendance?date=2025-06-10'] as $p) {
        assert_eq(200, $get($hr, $p)[0], $p);
    }
    foreach ($before as $k => $v) {
        Settings::set($k, (string) $v);
    }
    DB::run('DELETE FROM attendance_adjustments WHERE employee_id = ?', [$member]);
    DB::run('DELETE FROM payslips WHERE employee_id IN (' . DB::in($people) . ')', $people);
    DB::run('DELETE FROM employees WHERE id IN (' . DB::in($people) . ')', $people);
    DB::run('DELETE FROM departments WHERE id = ?', [$dept]);
    DB::run('DELETE FROM shifts WHERE id = ?', [$shift]);
    PayrollService::recalculateDrafts();
});

test('web: absence is on its own with its days, on the month sheets, the payroll, the payslip and the Excel files; no total of deductions', function () use ($base, $policy) {
    $before = array_map(static fn ($k) => Settings::get($k), array_combine(array_keys($policy), array_keys($policy)));
    foreach ($policy as $k => $v) {
        Settings::set($k, $v);
    }
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $get = static fn (string $path) => http('GET', $base . $path, '', 'text/plain', [$hr]);
    $sheet = static fn (string $path): array => report_rows($get($path)[1]);
    // 1200 a month, a day is 40: one absent once, one absent twice and late once (half a day)
    $dept = DB::insert('departments', ['name' => 'Absence sheet']);
    $ids = [];
    foreach (['ABS-1' => ['2023-05-02'], 'ABS-2' => ['2023-05-02', '2023-05-03']] as $code => $absent) {
        $ids[$code] = $id = DB::insert('employees', ['code' => $code, 'first_name' => $code, 'last_name' => 'Sheet', 'hire_date' => '2023-01-01', 'base_salary' => 1200, 'department_id' => $dept]);
        for ($d = 1; $d <= 31; $d++) {
            $date = sprintf('2023-05-%02d', $d);
            if (!in_array($date, $absent, true) && !in_array((int) gmdate('w', wall_ts("$date 00:00:00")), [5, 6], true)) {
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date " . ($code === 'ABS-2' && $d === 8 ? '09:45:00' : '09:00:00'), 'source' => 'manual']);
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date 17:00:00", 'source' => 'manual']);
            }
        }
    }
    $run = PayrollService::generate('2023-05', null);
    $slip = array_map(static fn ($id) => DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $id]), $ids);
    assert_eq([['40.00', '0.00', '1160.00'], ['160.00', '20.00', '1020.00']], array_map(static fn ($s) => [$s['absence_deduction'], $s['late_deduction'], $s['net_pay']], array_values($slip)));

    [, $page] = $get("/payroll/$run");
    assert_true(str_contains($page, '40.00<br><small class="muted nowrap">One day × 40.00</small>') && str_contains($page, '160.00<br><small class="muted nowrap">2 absent<br>4 days × 40.00</small>'), 'the payroll says how');
    assert_true(!str_contains($page, 'colspan="4"') && !str_contains($page, '<div class="stat-label">Deductions</div>'), 'no total of deductions');
    $rows = $sheet("/payroll/$run/export");
    $row = array_values(array_filter($rows, static fn ($r) => $r[0] === 'ABS-2'))[0];
    $col = static fn (string $title, array $rows, array $row) => ($i = array_search($title, $rows[0], true)) === false ? null : (float) $row[$i];
    assert_eq([2.0, 40.0, 4.0, 160.0, 20.0, null], array_map(static fn ($t) => $col($t, $rows, $row), ['Absent', 'Day rate', 'Absence (days deducted)', 'Absence deduction', 'Late deduction', 'Total deductions']));

    [, $page] = $get('/payslips/' . $slip['ABS-2']['id']);
    assert_true(str_contains($page, '2 absent · 4 days × 40.00') && str_contains($page, 'Total deductions'), 'the payslip adds everything up at its end');
    [, $page] = $get("/employees/{$ids['ABS-2']}?tab=payroll");
    assert_true(str_contains($page, '2 absent · 4 days × 40.00'), 'the employee page');
    assert_eq(200, $get("/employees/{$ids['ABS-2']}/export?year=2023")[0]);

    [, $page] = $get("/attendance/monthly?month=2023-05&department_id=$dept");
    assert_true(!str_contains($page, 'Deductions (days)') && str_contains($page, 'Lateness and violations (days)'));
    assert_eq(1, substr_count($page, 'deducted: 4 days'), 'only where the days deducted are not the days absent');
    assert_true(str_contains($page, 'dir="ltr">0.5</b>') && !str_contains($page, 'dir="ltr">4.5</b>'), 'lateness without the absence');
    [, $page] = $get("/attendance/employee/{$ids['ABS-2']}?month=2023-05");
    assert_true(str_contains($page, 'deducted: 4 days') && !str_contains($page, 'Deductions (days)'));

    DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
    DB::run('DELETE FROM employees WHERE id IN (?, ?)', array_values($ids));
    DB::run('DELETE FROM departments WHERE id = ?', [$dept]);
    foreach ($before as $k => $v) {
        Settings::set($k, (string) $v);
    }
});

test('web: HR sends payroll to Finance; Finance returns it with a note, then approves; payslips appear only after', function () use ($base, $member) {
    Settings::set('payroll_finance_approval', '1');
    $finUser = DB::insert('users', ['username' => 'fin.web', 'password_hash' => password_hash('finance123', PASSWORD_DEFAULT), 'role' => 'finance']);
    $hrUser = (int) DB::val("SELECT id FROM users WHERE username = 'hr.full'");
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $fin = web_login($base, 'fin.web', 'finance123');
    $emp = web_login($base, 'member.web', 'member123');
    $run = PayrollService::generate('2025-05', $hrUser);
    $slip = (int) DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $member]);
    $token = static function (string $cookie) use ($base): string {
        [, $page] = http('GET', "$base/payroll", '', 'text/plain', [$cookie]);
        preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
        return $m[1] ?? '';
    };
    $post = static fn (string $cookie, string $path, array $data = []) =>
        http('POST', $base . $path, http_build_query(['_csrf' => $token($cookie)] + $data), 'application/x-www-form-urlencoded', [$cookie])[0];
    $status = static fn () => DB::val('SELECT status FROM payroll_runs WHERE id = ?', [$run]);

    // Finance sees payroll but nothing else of HR's, and cannot prepare it
    [$code, $page] = http('GET', "$base/payroll/$run", '', 'text/plain', [$fin]);
    assert_true($code === 200 && !str_contains($page, '/recalculate'));
    assert_eq(403, http('GET', "$base/employees", '', 'text/plain', [$fin])[0]);
    assert_eq(403, $post($fin, '/payroll', ['period' => '2025-07']));
    [, , $headers] = http('GET', "$base/", '', 'text/plain', [$fin]);
    assert_true((bool) preg_grep('#^Location: .*/payroll$#i', $headers), 'A Finance user without an employee lands on Payroll');

    assert_eq(403, $post($hr, "/payroll/$run/finalize")); // HR cannot skip Finance
    assert_eq(302, $post($hr, "/payroll/$run/submit"));
    assert_eq('submitted', $status());
    [, $page] = http('GET', "$base/payroll/$run", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Waiting for Finance approval: fin.web'), 'the banner names who in Finance approves');
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'payroll_submitted'", [$finUser]));
    assert_eq(400, $post($hr, "/payslips/$slip", ['bonus' => '100'])); // locked while Finance reviews
    assert_eq(400, $post($hr, "/payroll/$run/recalculate"));
    assert_throws(fn () => PayrollService::generate('2025-05', null), DomainException::class, 'waiting for Finance');
    assert_eq(403, $post($hr, "/payroll/$run/approve"));
    [, $page] = http('GET', "$base/payroll", '', 'text/plain', [$fin]);
    assert_true(str_contains($page, 'nav-badge'), 'Finance sees a badge for payroll waiting');

    $post($fin, "/payroll/$run/return"); // a note is required
    assert_eq('submitted', $status());
    $post($fin, "/payroll/$run/return", ['note' => 'Check the overtime']);
    assert_eq(['draft', 'Check the overtime'], array_values(DB::one('SELECT status, finance_note FROM payroll_runs WHERE id = ?', [$run])));
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'payroll_returned'", [$hrUser]));
    [, $page] = http('GET', "$base/payroll/$run", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Check the overtime'));
    assert_eq(404, http('GET', "$base/payslips/$slip", '', 'text/plain', [$emp])[0]);

    $post($hr, "/payroll/$run/submit");
    $post($hr, "/payroll/$run/withdraw"); // HR can take it back
    assert_eq('draft', $status());
    $post($hr, "/payroll/$run/submit");
    assert_eq(302, $post($fin, "/payroll/$run/approve", ['note' => 'OK']));
    assert_eq(['finalized', $finUser], [$status(), (int) DB::val('SELECT approved_by FROM payroll_runs WHERE id = ?', [$run])]);
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'payroll_approved'", [$hrUser]));
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id JOIN payslips p ON p.employee_id = u.employee_id WHERE p.id = ? AND n.kind = 'payslip_ready'", [$slip]), 'the employee is told the payslip is ready');
    assert_eq(200, http('GET', "$base/payslips/$slip", '', 'text/plain', [$emp])[0]);
    assert_eq(200, http('GET', "$base/payslips/$slip", '', 'text/plain', [$fin])[0]);

    // the employee sees their deductions in days of pay, not their pay: on My payslips and on the payslip itself
    DB::update('payslips', ['daily_rate' => 400, 'absence_deduction' => 800, 'late_deduction' => 200, 'unpaid_leave_deduction' => 0, 'other_deductions' => 0, 'total_deductions' => 1000], 'id = ?', [$slip]);
    foreach (['/me/payslips', "/payslips/$slip"] as $path) {
        [$code, $page] = http('GET', $base . $path, '', 'text/plain', [$emp]);
        assert_true($code === 200 && str_contains($page, 'Absence') && str_contains($page, 'Other deductions'), "$path shows the deductions");
        foreach (['>−2<', '>−0.5<'] as $days) {
            assert_true(str_contains($page, $days), "$path shows $days days");
        }
        assert_eq($path !== '/me/payslips', str_contains($page, '>−2.5<'), 'everything together only on the payslip');
        foreach (['Net pay', 'Gross', 'Earnings', 'Base salary', '800.00', '200.00'] as $hidden) {
            assert_true(!str_contains($page, $hidden), "$path hides $hidden from the employee");
        }
    }
    [, $page] = http('GET', "$base/payslips/$slip", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Net pay') && str_contains($page, 'Earnings'), 'HR sees the whole payslip');
    assert_true(str_contains($page, '>−0.5<') && str_contains($page, '200.00'), 'HR sees the deductions in days and in money');

    // the employee page's salary tab: net pay and the deductions that make it up, no earnings columns
    [$code, $page] = http('GET', "$base/employees/$member?tab=payroll", '', 'text/plain', [$hr]);
    preg_match('#<table class="salary-history">.*?</thead>#s', $page, $head);
    preg_match_all('#<th(?:\s[^>]*)?>([^<]*)#', $head[0] ?? '', $titles);
    assert_eq(['Month', 'Status', 'Net pay', 'Deductions (EGP)', '', 'Absence', 'Lateness and violations', 'Unpaid leave', 'Other deductions'], array_map('trim', $titles[1]));
    $p = DB::one('SELECT absence_deduction, net_pay FROM payslips WHERE id = ?', [$slip]);
    assert_true($code === 200 && str_contains($page, money($p['net_pay'])), 'net pay is shown');
    // someone with the Employees page but no payroll page sees the deductions only: no net pay, no payslip
    DB::insert('users', ['username' => 'emps.web', 'password_hash' => password_hash('emps1234', PASSWORD_DEFAULT), 'role' => 'hr', 'permissions' => 'employees']);
    $emps = web_login($base, 'emps.web', 'emps1234');
    [$code, $page] = http('GET', "$base/employees/$member?tab=payroll", '', 'text/plain', [$emps]);
    preg_match('#<table class="salary-history">.*?</table>#s', $page, $table);
    preg_match_all('#<th(?:\s[^>]*)?>([^<]*)#', $table[0] ?? '', $titles);
    assert_eq(['Month', 'Status', 'Deductions (days)', 'Absence', 'Lateness and violations', 'Unpaid leave', 'Other deductions'], array_map('trim', $titles[1]));
    assert_true(str_contains($table[0], '>−0.5<') && !str_contains($table[0], '200.00'), 'deductions in days, not money');
    assert_true($code === 200 && !str_contains($table[0], money($p['net_pay'])) && !str_contains($table[0], '/payslips/'), 'no net pay and no payslip link');
    // the same in the full-record Excel file (Payroll is its 7th sheet)
    $sheet = static function (string $cookie) use ($base, $member): string {
        [, $xlsx] = http('GET', "$base/employees/$member/export", '', 'text/plain', [$cookie]);
        $file = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($file, $xlsx);
        $xml = (string) \App\Services\Zip::open($file)?->getFromName('xl/worksheets/sheet7.xml');
        unlink($file);
        return $xml;
    };
    $xml = $sheet($emps);
    assert_true(str_contains($xml, 'Absence (days)') && str_contains($xml, '-0.5') && !str_contains($xml, 'Net pay'), 'export without net pay, deductions in days');
    assert_true(str_contains($sheet($hr), 'Net pay'), 'HR export keeps net pay');

    Settings::set('payroll_finance_approval', '0'); // turned off: HR finalizes directly
    $run2 = PayrollService::generate('2025-06', $hrUser);
    assert_eq(302, $post($hr, "/payroll/$run2/finalize"));
    assert_eq('finalized', DB::val('SELECT status FROM payroll_runs WHERE id = ?', [$run2]));
    Settings::set('payroll_finance_approval', '1');
});

test('permissions: role defaults until the admin chooses pages; admin opens everything', function () {
    $row = static fn (string $role, ?string $perms = null) => ['role' => $role, 'permissions' => $perms];
    assert_eq(array_keys(\App\Core\Auth::PERMISSIONS), \App\Core\Auth::permissions($row('admin', '')));
    assert_eq(\App\Core\Auth::ROLE_DEFAULTS['hr'], \App\Core\Auth::permissions($row('hr')));
    assert_eq(['payroll_approve'], \App\Core\Auth::permissions($row('finance')));
    assert_eq([], \App\Core\Auth::permissions($row('employee')));
    assert_eq(['employees', 'payroll'], \App\Core\Auth::permissions($row('hr', 'payroll,employees,unknown'))); // menu order, unknown dropped
    assert_eq([], \App\Core\Auth::permissions($row('hr', '')));                                              // chosen: nothing
    assert_true(\App\Core\Auth::can(['settings', 'payroll'], $row('employee', 'payroll')));
    assert_true(!\App\Core\Auth::can('settings', $row('finance')));
    assert_true(!\App\Core\Auth::isStaff($row('employee')) && \App\Core\Auth::isStaff($row('employee', 'import')));
});

test('web: the admin gives a user only Payroll; they open it and nothing else, and cannot manage users', function () use ($base) {
    DB::insert('users', ['username' => 'boss.web', 'password_hash' => password_hash('boss12345', PASSWORD_DEFAULT), 'role' => 'admin']);
    $limited = DB::insert('users', ['username' => 'pay.only', 'password_hash' => password_hash('payonly123', PASSWORD_DEFAULT), 'role' => 'hr']);
    $admin = web_login($base, 'boss.web', 'boss12345');
    [$code, $page] = http('GET', "$base/users", '', 'text/plain', [$admin]);
    assert_true($code === 200 && str_contains($page, 'name="permissions[]" value="payroll"'));
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $form = ['_csrf' => $m[1], 'username' => 'pay.only', 'password' => '', 'role' => 'hr', 'active' => '1', 'permissions' => ['payroll', 'not-a-page']];
    [$code] = http('POST', "$base/users/$limited", http_build_query($form), 'application/x-www-form-urlencoded', [$admin]);
    assert_eq(302, $code);
    assert_eq('payroll', DB::val('SELECT permissions FROM users WHERE id = ?', [$limited]));

    $user = web_login($base, 'pay.only', 'payonly123');
    [$code, , $headers] = http('GET', "$base/", '', 'text/plain', [$user]);
    assert_true($code === 302 && str_contains(implode("\n", $headers), '/payroll'), 'lands on the only page they have');
    [$code, $page] = http('GET', "$base/payroll", '', 'text/plain', [$user]);
    assert_true($code === 200 && !str_contains($page, 'href="' . '/employees"') && !str_contains($page, '/settings"'));
    foreach (['/employees', '/attendance', '/settings', '/users', '/leaves', '/companies', '/teams', '/import'] as $path) {
        [$code] = http('GET', $base . $path, '', 'text/plain', [$user]);
        assert_eq(403, $code, $path);
    }
    // HR (default pages) cannot change anyone's permissions either
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [, $page] = http('GET', "$base/employees", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    [$code] = http('POST', "$base/users/$limited", http_build_query(['_csrf' => $m[1], 'username' => 'pay.only', 'role' => 'admin']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(403, $code);
    assert_eq('hr', DB::val('SELECT role FROM users WHERE id = ?', [$limited]));
});

test('web: the CEO sees attendance, leaves, permissions, missions and payroll without changing them', function () use ($base, $annual) {
    $ceoEmp = DB::insert('employees', ['code' => 'CEO-SEE', 'first_name' => 'Chief', 'last_name' => 'Looker', 'hire_date' => '2024-01-01', 'base_salary' => 50000]);
    $worker = DB::insert('employees', ['code' => 'CEO-W', 'first_name' => 'Seen', 'last_name' => 'Worker', 'hire_date' => '2024-01-01', 'base_salary' => 9000]);
    DB::insert('attendance_logs', ['employee_id' => $worker, 'punch_time' => '2025-08-04 09:00:00', 'source' => 'manual']);
    DB::insert('users', ['username' => 'ceo.see', 'password_hash' => password_hash('ceosee123', PASSWORD_DEFAULT), 'role' => 'ceo', 'employee_id' => $ceoEmp]);
    assert_eq(['attendance_view', 'leaves_view', 'payroll_view'], Auth::permissions(DB::one("SELECT * FROM users WHERE username = 'ceo.see'")), 'the CEO role\'s pages');
    $leave = DB::insert('leave_requests', ['employee_id' => $worker, 'leave_type_id' => $annual, 'start_date' => '2025-08-10', 'end_date' => '2025-08-10', 'days' => 1, 'status' => 'pending', 'reason' => 'CEO can see this']);
    DB::insert('permission_requests', ['employee_id' => $worker, 'permission_date' => '2025-08-12', 'from_time' => '09:00:00', 'to_time' => '10:00:00', 'minutes' => 60, 'kind' => 'late_arrival', 'reason' => 'CEO sees permission', 'status' => 'pending']);
    DB::insert('missions', ['employee_id' => $worker, 'start_date' => '2025-08-13', 'end_date' => '2025-08-13', 'destination' => 'CEO sees mission', 'purpose' => 'Visit', 'status' => 'approved']);
    $run = PayrollService::generate('2025-08', null);
    $slip = (int) DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $worker]);
    $ceo = web_login($base, 'ceo.see', 'ceosee123');
    $get = static fn (string $path) => http('GET', "$base$path", '', 'text/plain', [$ceo]);

    [$code, $page] = $get('/');
    assert_eq(200, $code, 'the dashboard');
    assert_true(str_contains($page, 'href="/attendance"') && str_contains($page, 'href="/payroll"') && str_contains($page, 'href="/leaves"'), 'Attendance, Leaves and Payroll in the menu');
    assert_true(str_contains($page, 'href="/permissions"') && str_contains($page, 'href="/missions"'), 'Permissions and Missions in the menu');
    assert_true(!str_contains($page, 'href="/employees'), 'no links to employee pages the CEO cannot open');
    foreach (['/attendance?date=2025-08-04', '/attendance/monthly?month=2025-08', '/attendance/logs?from=2025-08-04&to=2025-08-04', "/attendance/employee/$worker?month=2025-08",
              '/schedules', '/payroll', "/payroll/$run", "/payslips/$slip", '/leaves?status=all', '/leaves/balances', '/permissions?status=all&month=2025-08', '/missions?status=all&month=2025-08'] as $path) {
        [$code, $page] = $get($path);
        assert_eq(200, $code, $path);
        assert_true(!str_contains($page, 'punch-dialog') && !str_contains($page, 'leave-dialog') && !str_contains($page, 'perm-dialog') && !str_contains($page, 'mission-dialog') && !str_contains($page, '/delete"') && !str_contains($page, '/recalculate') && !str_contains($page, '/approve"') && !str_contains($page, '/reject"'), "nothing to change on $path");
    }
    [, $page] = $get('/attendance/logs?from=2025-08-04&to=2025-08-04');
    assert_true(str_contains($page, 'Seen Worker') && str_contains($page, "/attendance/employee/$worker"), 'a name opens their attendance');
    [, $page] = $get("/payroll/$run");
    assert_true(str_contains($page, 'Seen Worker'), 'every payslip of the month');
    assert_eq(200, $get("/payroll/$run/export")[0], 'the payroll Excel');
    [, $page] = $get('/leaves');
    assert_true(str_contains($page, 'CEO can see this') && str_contains($page, "/attendance/employee/$worker") && !str_contains($page, 'href="/leave-types"'), 'the waiting leave, without the leave types tab');
    assert_eq(403, $get('/leave-types')[0], 'not the leave types');
    assert_true(str_contains($get('/permissions?status=all&month=2025-08')[1], 'CEO sees permission') && str_contains($get('/missions?status=all&month=2025-08')[1], 'CEO sees mission'), 'everyone\'s permissions and missions');
    assert_eq(403, $get('/employees')[0], 'not the employees page');

    preg_match('/name="_csrf" value="([^"]+)"/', $get('/attendance')[1], $m);
    $post = static fn (string $path, array $data = []) => http('POST', "$base$path", http_build_query(['_csrf' => $m[1]] + $data), 'application/x-www-form-urlencoded', [$ceo])[0];
    assert_eq(403, $post('/attendance/logs', ['employee_id' => $worker, 'punch_time' => '2025-08-04T17:00']), 'no manual punches');
    $log = (int) DB::val('SELECT id FROM attendance_logs WHERE employee_id = ?', [$worker]);
    assert_eq(403, $post("/attendance/logs/$log/delete"), 'no deleting punches');
    assert_eq(403, $post('/payroll', ['month' => '2025-09']), 'no preparing payroll');
    assert_eq(403, $post("/payroll/$run/recalculate"), 'no recalculating');
    assert_eq(403, $post("/payroll/$run/approve"), 'no approving');
    assert_eq(403, $post("/leaves/$leave/approve"), 'no deciding leaves');
    assert_eq(403, $post('/leaves', ['employee_id' => $worker, 'leave_type_id' => $annual, 'start_date' => '2025-08-11', 'end_date' => '2025-08-11', 'approve' => '1']), 'no adding leaves');
    assert_eq('pending', DB::val('SELECT status FROM leave_requests WHERE id = ?', [$leave]));
    assert_eq(1, (int) DB::val('SELECT COUNT(*) FROM leave_requests WHERE employee_id = ?', [$worker]));
    assert_eq(403, $post('/permissions', ['employee_id' => $worker, 'permission_date' => '2025-08-14', 'from_time' => '09:00', 'to_time' => '10:00', 'kind' => 'late_arrival']), 'no adding permissions');
    assert_eq(403, $post('/missions', ['employee_id' => $worker, 'start_date' => '2025-08-14', 'end_date' => '2025-08-14', 'destination' => 'X', 'purpose' => 'Y']), 'no adding missions');
    assert_eq([1, 1], [(int) DB::val('SELECT COUNT(*) FROM permission_requests WHERE employee_id = ?', [$worker]), (int) DB::val('SELECT COUNT(*) FROM missions WHERE employee_id = ?', [$worker])]);
    assert_eq(1, (int) DB::val('SELECT COUNT(*) FROM attendance_logs WHERE employee_id = ?', [$worker]));
});

test('web: someone with the Employees page cannot take over an admin login from the employee page', function () use ($base) {
    $bossEmp = DB::insert('employees', ['code' => 'BOSS', 'first_name' => 'Big', 'last_name' => 'Boss', 'hire_date' => '2024-01-01']);
    $plainEmp = DB::insert('employees', ['code' => 'PLAIN', 'first_name' => 'Plain', 'last_name' => 'Staff', 'hire_date' => '2024-01-01']);
    $bossHash = password_hash('bossboss1', PASSWORD_DEFAULT);
    DB::insert('users', ['username' => 'boss.emp', 'password_hash' => $bossHash, 'role' => 'admin', 'employee_id' => $bossEmp]);
    DB::insert('users', ['username' => 'emp.keeper', 'password_hash' => password_hash('keeper123', PASSWORD_DEFAULT), 'role' => 'hr', 'permissions' => 'employees']);
    $keeper = web_login($base, 'emp.keeper', 'keeper123');
    [, $page] = http('GET', "$base/employees/$bossEmp?tab=access", '', 'text/plain', [$keeper]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1];
    http('POST', "$base/employees/$bossEmp/account", http_build_query(['_csrf' => $csrf, 'username' => 'boss.emp', 'password' => 'hacked1234', 'role' => 'admin', 'active' => '1']), 'application/x-www-form-urlencoded', [$keeper]);
    assert_eq($bossHash, DB::val("SELECT password_hash FROM users WHERE username = 'boss.emp'"), 'admin password unchanged');
    http('POST', "$base/employees/$bossEmp/delete", http_build_query(['_csrf' => $csrf]), 'application/x-www-form-urlencoded', [$keeper]);
    assert_eq($bossEmp, (int) DB::val('SELECT id FROM employees WHERE id = ?', [$bossEmp]), 'admin employee not deleted');
    // a plain employee login is fine, and always gets the employee role
    http('POST', "$base/employees/$plainEmp/account", http_build_query(['_csrf' => $csrf, 'username' => 'plain.staff', 'password' => 'plain1234', 'role' => 'admin']), 'application/x-www-form-urlencoded', [$keeper]);
    assert_eq(['employee', null], array_values(DB::one("SELECT role, permissions FROM users WHERE username = 'plain.staff'")));
});

test('web: HR picks the role of a login like the admin does, except admin and a second CEO; office logins are the admin\'s to change', function () use ($base) {
    $ceoWas = Settings::get('ceo_id');
    $ceoLogins = array_column(DB::all("SELECT id FROM users WHERE role = 'ceo'"), 'id');
    DB::run("UPDATE users SET role = 'employee' WHERE role = 'ceo'");
    $fin = DB::insert('departments', ['name' => 'Finance RP', 'login_role' => 'finance', 'login_permissions' => 'payroll_approve']);
    DB::insert('users', ['username' => 'rp.hr', 'password_hash' => password_hash('rphrpass1', PASSWORD_DEFAULT), 'role' => 'hr']);
    $hr = web_login($base, 'rp.hr', 'rphrpass1');
    $options = static function (string $url, string $as): array {
        [, $page] = http('GET', $url, '', 'text/plain', [$as]);
        $select = preg_match('/<select name="role">.*?<\/select>/s', $page, $m) ? $m[0] : '';
        preg_match_all('/<option value="(\w+)"/', $select, $m);
        return $m[1];
    };
    [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1];
    $add = static function (string $code, string $role, string $as, string $csrf, ?int $dept = null) use ($base): ?array {
        http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => $code, 'first_name' => 'Rp', 'last_name' => $code, 'status' => 'active',
            'department_id' => $dept, 'username' => strtolower($code), 'password' => 'rolepick1', 'role' => $role]), 'application/x-www-form-urlencoded', [$as]);
        return DB::one('SELECT u.role, u.permissions FROM users u JOIN employees e ON e.id = u.employee_id WHERE e.code = ?', [$code]);
    };
    // adding an employee: every role but admin; what is picked wins over the department, which stays the default
    assert_eq(['dept', 'employee', 'finance', 'hr', 'ceo'], $options("$base/employees/create", $hr));
    assert_eq(['role' => 'finance', 'permissions' => null], $add('RP-FIN', 'finance', $hr, $csrf));
    assert_eq(['role' => 'hr', 'permissions' => null], $add('RP-HR', 'hr', $hr, $csrf));
    assert_eq(['role' => 'employee', 'permissions' => null], $add('RP-EMP', 'employee', $hr, $csrf, $fin));
    assert_eq(['role' => 'finance', 'permissions' => 'payroll_approve'], $add('RP-DEP', 'dept', $hr, $csrf, $fin));
    assert_eq(['role' => 'employee', 'permissions' => null], $add('RP-ADM', 'admin', $hr, $csrf), 'never an admin');
    // the CEO while there is none; the next one is the admin's to make
    assert_eq('ceo', $add('RP-CEO', 'ceo', $hr, $csrf)['role']);
    $ceo = (int) DB::val("SELECT id FROM employees WHERE code = 'RP-CEO'");
    assert_eq($ceo, (int) DB::val("SELECT value FROM settings WHERE `key` = 'ceo_id'"));
    assert_eq(['dept', 'employee', 'finance', 'hr'], $options("$base/employees/create", $hr));
    assert_eq('employee', $add('RP-CEO2', 'ceo', $hr, $csrf)['role']);
    assert_eq('ceo', DB::val('SELECT role FROM users WHERE employee_id = ?', [$ceo]), 'the CEO stays');

    // Fingerprint & login tab: an employee login can be given a role; then it opens office pages and only the admin changes it
    $emp = (int) DB::val("SELECT id FROM employees WHERE code = 'RP-EMP'");
    $save = static fn (string $as, string $csrf, array $f) => http('POST', "$base/employees/$emp/account", http_build_query(['_csrf' => $csrf, 'username' => 'rp-emp', 'active' => '1'] + $f), 'application/x-www-form-urlencoded', [$as]);
    $role = static fn () => DB::val('SELECT role FROM users WHERE employee_id = ?', [$emp]);
    assert_eq(['dept', 'employee', 'finance', 'hr'], $options("$base/employees/$emp?tab=access", $hr));
    $save($hr, $csrf, ['password' => 'newpass12']);
    assert_eq('employee', $role(), 'a new password alone keeps the role');
    $save($hr, $csrf, ['role' => 'admin']);
    assert_eq('employee', $role());
    $save($hr, $csrf, ['role' => 'finance']);
    assert_eq('finance', $role());
    assert_eq([], $options("$base/employees/$emp?tab=access", $hr));
    $save($hr, $csrf, ['role' => 'employee']);
    assert_eq('finance', $role(), 'now only the admin changes it');

    // HR without some pages cannot make an HR login that opens them; someone with only the Employees page picks no role
    DB::insert('users', ['username' => 'rp.hr2', 'password_hash' => password_hash('rphrpass2', PASSWORD_DEFAULT), 'role' => 'hr', 'permissions' => 'employees,attendance']);
    DB::insert('users', ['username' => 'rp.page', 'password_hash' => password_hash('rppage123', PASSWORD_DEFAULT), 'role' => 'employee', 'permissions' => 'employees']);
    foreach (['rp.hr2' => 'rphrpass2', 'rp.page' => 'rppage123'] as $user => $password) {
        $as = web_login($base, $user, $password);
        [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$as]);
        preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
        $got = $add($user === 'rp.hr2' ? 'RP-LESS' : 'RP-NONE', 'hr', $as, $m[1]);
        assert_eq($user === 'rp.hr2' ? ['role' => 'hr', 'permissions' => 'employees,attendance'] : ['role' => 'employee', 'permissions' => null], $got, $user);
        assert_eq($user === 'rp.hr2', $options("$base/employees/create", $as) !== [], $user);
    }
    DB::insert('users', ['username' => 'rp.admin', 'password_hash' => password_hash('rpadmin12', PASSWORD_DEFAULT), 'role' => 'admin']);
    $admin = web_login($base, 'rp.admin', 'rpadmin12');
    assert_eq(['dept', 'employee', 'finance', 'hr', 'ceo', 'admin'], $options("$base/employees/create", $admin), 'the admin picks any');

    DB::run("DELETE FROM employees WHERE code LIKE 'RP-%'"); // their logins go with them
    DB::run("DELETE FROM users WHERE username LIKE 'rp.%'");
    foreach ($ceoLogins as $id) {
        DB::update('users', ['role' => 'ceo'], 'id = ?', [(int) $id]);
    }
    Settings::set('ceo_id', (string) $ceoWas);
});

test('teams: the team leader approves first, sees the team, and the employee\'s own leader still wins', function () {
    $bank = DB::insert('companies', ['name' => 'Team Bank', 'kind' => 'bank']);
    $d = DB::insert('departments', ['name' => 'Collection']);
    $deptLeader = DB::insert('employees', ['code' => 'COL-DL', 'first_name' => 'Dept', 'last_name' => 'Lead', 'hire_date' => '2024-01-01', 'department_id' => $d]);
    DB::update('departments', ['team_leader_id' => $deptLeader], 'id = ?', [$d]);
    $leader = DB::insert('employees', ['code' => 'ACT-TL', 'first_name' => 'Active', 'last_name' => 'Lead', 'hire_date' => '2024-01-01', 'department_id' => $d]);
    $active = DB::insert('teams', ['company_id' => $bank, 'name' => 'Active', 'team_leader_id' => $leader]);
    $noLeader = DB::insert('teams', ['company_id' => $bank, 'name' => 'Inactive']);
    $a = DB::insert('employees', ['code' => 'ACT-1', 'first_name' => 'In', 'last_name' => 'Active', 'hire_date' => '2024-01-01', 'department_id' => $d, 'company_id' => $bank, 'team_id' => $active]);
    $b = DB::insert('employees', ['code' => 'INA-1', 'first_name' => 'In', 'last_name' => 'Inactive', 'hire_date' => '2024-01-01', 'department_id' => $d, 'company_id' => $bank, 'team_id' => $noLeader]);
    $c = DB::insert('employees', ['code' => 'ACT-2', 'first_name' => 'Own', 'last_name' => 'Leader', 'hire_date' => '2024-01-01', 'department_id' => $d, 'company_id' => $bank, 'team_id' => $active, 'team_leader_id' => $deptLeader]);
    $first = static function (int $emp): array {
        $id = RequestService::createPermission($emp, '2025-09-02', '09:00', '10:00', 'late_arrival', null);
        $step = Workflow::steps('permission', [$id])[$id][0];
        return [$step['role'], (int) $step['approver_id']];
    };
    assert_eq(['team_leader', $leader], $first($a));      // the team's leader
    assert_eq(['team_leader', $deptLeader], $first($b));  // team without a leader → the department's
    assert_eq(['team_leader', $deptLeader], $first($c));  // set on the employee → that one
    assert_eq([$a], Team::memberIds($leader));
    assert_true(in_array($b, Team::memberIds($deptLeader), true) && in_array($c, Team::memberIds($deptLeader), true) && !in_array($a, Team::memberIds($deptLeader), true));
});

test('teams: the import reads a Team column; a team name in one company picks it, our offices fit bank staff', function () {
    $cairo = DB::insert('branches', ['company_id' => null, 'name' => 'Cairo office']);
    $r = Importer::employees([
        ['Code', 'Name', 'Client', 'التيم', 'Branch'],
        ['TM-1', 'Team One', 'Import Team Bank', 'Recovery', 'Cairo office'],
        ['TM-2', 'Team Two', '', 'Recovery', 'Cairo office'],
    ]);
    assert_eq(2, $r['created']);
    $bank = (int) DB::val("SELECT id FROM companies WHERE name = 'Import Team Bank'");
    $team = (int) DB::val('SELECT id FROM teams WHERE company_id = ? AND name = ?', [$bank, 'Recovery']);
    assert_true($team > 0);
    foreach (['TM-1', 'TM-2'] as $code) {
        assert_eq([$bank, $team, $cairo], array_map('intval', array_values(DB::one('SELECT company_id, team_id, branch_id FROM employees WHERE code = ?', [$code]))), $code);
    }
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM branches WHERE company_id = ? AND name = 'Cairo office'", [$bank]), 'no copy of our office under the bank');
});

test('web: the employees list is code, name, job title, department, hire date; address and reference number are saved, shown and imported', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    assert_true(str_contains($page, 'name="reference_number"') && str_contains($page, 'name="address"'), 'the form asks for both');
    $dept = DB::insert('departments', ['name' => 'Addr Dept']);
    [$code] = http('POST', "$base/employees", http_build_query(['_csrf' => $m[1], 'code' => 'WEB-ADDR', 'first_name' => 'Addr', 'last_name' => 'Person', 'status' => 'active',
        'job_title' => 'Field collector', 'department_id' => $dept, 'hire_date' => '2024-02-01', 'reference_number' => ' REF-778 ', 'address' => '12 Tahrir St, Cairo']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $emp = DB::one("SELECT * FROM employees WHERE code = 'WEB-ADDR'");
    assert_eq(['REF-778', '12 Tahrir St, Cairo'], [$emp['reference_number'], $emp['address']]);
    [, $page] = http('GET', "$base/employees/{$emp['id']}", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'REF-778') && str_contains($page, '12 Tahrir St, Cairo'), 'shown on the employee page');

    foreach (['/employees', '/employees/core'] as $path) {
        [, $page] = http('GET', "$base$path?q=WEB-ADDR", '', 'text/plain', [$hr]);
        preg_match('#<thead>(.*?)</thead>#s', $page, $head);
        preg_match_all('#<th>(.*?)</th>#s', $head[1] ?? '', $th);
        assert_eq(['Code', 'Employee', 'Job title', 'Department', 'Hire date', 'Login', 'Status'], array_map('trim', $th[1]), $path);
        assert_true(preg_match('#<td class="mono">WEB-ADDR</td>.*?Addr Person.*?<td>Field collector</td>\s*<td>Addr Dept</td>\s*<td class="nowrap">01 Feb 2024</td>#s', $page) === 1, "$path row");
    }

    $r = Importer::employees([['Code', 'Name', 'Reference number', 'العنوان'], ['IMP-REF', 'Ref Person', 'R-1', 'Giza, Haram St']]);
    assert_eq(1, $r['created']);
    assert_eq(['R-1', 'Giza, Haram St'], array_values(DB::one("SELECT reference_number, address FROM employees WHERE code = 'IMP-REF'")));
});

test('web: HR puts an employee in a bank team at our office; another bank\'s team is refused; filters by team', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [, $page] = http('GET', "$base/teams", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1];
    $bank = DB::insert('companies', ['name' => 'Web Team Bank', 'kind' => 'bank']);
    $other = DB::insert('companies', ['name' => 'Web Other Bank', 'kind' => 'bank']);
    $office = DB::insert('branches', ['company_id' => null, 'name' => 'Assiut office']);
    [$code] = http('POST', "$base/teams", http_build_query(['_csrf' => $csrf, 'company_id' => $bank, 'name' => 'Active']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $team = (int) DB::val('SELECT id FROM teams WHERE company_id = ? AND name = ?', [$bank, 'Active']);
    assert_true($team > 0);

    $form = ['_csrf' => $csrf, 'code' => 'WEB-T1', 'first_name' => 'Team', 'last_name' => 'Placed', 'status' => 'active', 'team_id' => $team, 'company_id' => $other, 'branch_id' => $office];
    [$code, $page] = http('POST', "$base/employees", http_build_query($form), 'application/x-www-form-urlencoded', [$hr]);
    assert_true($code === 200 && str_contains($page, 'This team belongs to another client.'), 'refused: ' . $code);
    [$code] = http('POST', "$base/employees", http_build_query(['company_id' => ''] + $form), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $emp = (int) DB::val("SELECT id FROM employees WHERE code = 'WEB-T1'");
    assert_eq([$bank, $team, $office], array_map('intval', array_values(DB::one('SELECT company_id, team_id, branch_id FROM employees WHERE id = ?', [$emp]))));

    [, $page] = http('GET', "$base/employees?company_id=$bank&team_id=$team", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'WEB-T1') && !str_contains($page, 'WEB-B1'), 'team filter on employees');
    [, $page] = http('GET', "$base/employees/$emp", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Web Team Bank · Active · Assiut office'), 'employee page shows company · team · office');
    [$code, $page] = http('GET', "$base/attendance?team_id=$team", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($page, '/attendance/employee/' . $emp . '?') && substr_count($page, '/attendance/employee/') === 1, 'attendance by team: ' . $code);
    // moving the team to another bank moves its people too
    http('POST', "$base/teams/$team", http_build_query(['_csrf' => $csrf, 'company_id' => $other, 'name' => 'Active']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq($other, (int) DB::val('SELECT company_id FROM employees WHERE id = ?', [$emp]));
});

test('teams inside a team: the inner team\'s leader approves first, else the outer team\'s; the outer leader sees everyone inside', function () {
    $bank = DB::insert('companies', ['name' => 'Nest Bank', 'kind' => 'bank']);
    $d = DB::insert('departments', ['name' => 'Nest Dept']);
    $mk = static fn (string $code, array $more = []) => DB::insert('employees', ['code' => $code, 'first_name' => 'Nest', 'last_name' => $code, 'hire_date' => '2024-01-01', 'department_id' => $d] + $more);
    $deptLeader = $mk('NEST-DL');
    DB::update('departments', ['team_leader_id' => $deptLeader], 'id = ?', [$d]);
    $outerLead = $mk('NEST-OL');
    $innerLead = $mk('NEST-IL');
    $outer = DB::insert('teams', ['company_id' => $bank, 'name' => 'Active', 'team_leader_id' => $outerLead]);
    $inner = DB::insert('teams', ['company_id' => $bank, 'parent_id' => $outer, 'name' => 'PIL Active', 'team_leader_id' => $innerLead]);
    $bare = DB::insert('teams', ['company_id' => $bank, 'parent_id' => $outer, 'name' => 'PIL Bare']);
    DB::update('employees', ['company_id' => $bank, 'team_id' => $inner], 'id = ?', [$innerLead]);
    $a = $mk('NEST-A', ['company_id' => $bank, 'team_id' => $inner]);
    $b = $mk('NEST-B', ['company_id' => $bank, 'team_id' => $bare]);
    $c = $mk('NEST-C', ['company_id' => $bank, 'team_id' => $outer]);
    $first = static function (int $emp, string $date = '2025-09-02'): array {
        $id = RequestService::createPermission($emp, $date, '09:00', '10:00', 'late_arrival', null);
        $step = Workflow::steps('permission', [$id])[$id][0];
        return [$step['role'], (int) $step['approver_id']];
    };
    $set = static function (array $ids): array { sort($ids); return $ids; };
    assert_eq(['team_leader', $innerLead], $first($a), 'the inner team\'s leader');
    assert_eq(['team_leader', $outerLead], $first($b), 'no leader of its own: the outer team\'s');
    assert_eq(['team_leader', $outerLead], $first($innerLead), 'the inner leader\'s own requests go up to the outer leader');
    assert_eq(['team_leader', $outerLead], $first($c));
    assert_eq($set([$a, $b, $c, $innerLead]), $set(Team::memberIds($outerLead)), 'the outer leader sees everyone inside');
    assert_eq([$a], Team::memberIds($innerLead), 'the inner leader sees only their team');
    assert_eq([], array_values(array_intersect([$a, $b, $c, $innerLead], Team::memberIds($deptLeader))));

    // a filter on the outer team covers the teams inside it
    assert_eq($set([$a, $b, $c, $innerLead]), $set(array_keys(AttendanceEngine::employees(['team_id' => $outer]))));
    assert_eq($set([$a, $innerLead]), $set(array_keys(AttendanceEngine::employees(['team_id' => $inner]))));
    [$where, $params] = org_where(['team_id' => $outer]);
    assert_eq(4, (int) DB::val('SELECT COUNT(*) FROM employees e WHERE ' . implode(' AND ', $where), $params));
    $labels = array_column(array_filter(team_list($bank), static fn ($t) => true), 'name');
    assert_eq(['Active', 'PIL Active', 'PIL Bare'], $labels, 'a team, then the teams inside it');
    assert_true(str_contains(team_options(team_list($bank), ''), '>Active / PIL Active</option>'), 'selects show the outer team');

    // deleting the outer team leaves the inner ones on their own
    DB::run('DELETE FROM teams WHERE id = ?', [$outer]);
    assert_eq([null, null], [DB::val('SELECT parent_id FROM teams WHERE id = ?', [$inner]), DB::val('SELECT parent_id FROM teams WHERE id = ?', [$bare])]);
    assert_eq(['team_leader', $deptLeader], $first($b, '2025-09-03'), 'without the outer team: the department\'s leader');
});

test('web: HR puts a team inside a team; it takes the outer team\'s bank and moves with it; no deeper nesting', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [, $page] = http('GET', "$base/teams", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $post = static fn (string $path, array $data) => http('POST', $base . $path, http_build_query(['_csrf' => $m[1]] + $data), 'application/x-www-form-urlencoded', [$hr])[0];
    $bank = DB::insert('companies', ['name' => 'Web Nest Bank', 'kind' => 'bank']);
    $other = DB::insert('companies', ['name' => 'Web Nest Other', 'kind' => 'bank']);
    assert_eq(302, $post('/teams', ['company_id' => $bank, 'name' => 'Active Web']));
    $outer = (int) DB::val("SELECT id FROM teams WHERE name = 'Active Web'");
    assert_eq(302, $post('/teams', ['company_id' => $other, 'parent_id' => $outer, 'name' => 'PIL Web']));
    $inner = DB::one("SELECT id, company_id, parent_id FROM teams WHERE name = 'PIL Web'");
    assert_eq([$outer, $bank], [(int) $inner['parent_id'], (int) $inner['company_id']], 'inside Active Web, so in its bank');

    $post('/teams', ['company_id' => $bank, 'parent_id' => $inner['id'], 'name' => 'Deeper Web']);
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM teams WHERE name = 'Deeper Web'"), 'no team inside a team inside a team');
    [, $page] = http('GET', "$base/teams?company_id=$bank", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'a team inside a team cannot hold more teams'), 'says why');
    $third = DB::insert('teams', ['company_id' => $bank, 'name' => 'Third Web']);
    $post("/teams/$outer", ['company_id' => $bank, 'parent_id' => $third, 'name' => 'Active Web']);
    assert_eq(null, DB::val('SELECT parent_id FROM teams WHERE id = ?', [$outer]), 'a team holding teams stays on its own');
    $post("/teams/$third", ['company_id' => $bank, 'parent_id' => $third, 'name' => 'Third Web']);
    assert_eq(null, DB::val('SELECT parent_id FROM teams WHERE id = ?', [$third]), 'not inside itself');

    [, $page] = http('GET', "$base/teams?company_id=$bank", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'class="subteam"') && str_contains($page, 'inside Active Web') && str_contains($page, 'Add a team inside'), 'the teams page shows it under its team');
    [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '>Active Web / PIL Web</option>'), 'the employee form shows where the team sits');

    // moving the outer team to another bank moves the inner team and its people
    $emp = DB::insert('employees', ['code' => 'WEB-NEST', 'first_name' => 'Nested', 'last_name' => 'Web', 'hire_date' => '2024-01-01', 'company_id' => $bank, 'team_id' => $inner['id']]);
    $post("/teams/$outer", ['company_id' => $other, 'name' => 'Active Web']);
    assert_eq([$other, $other], [(int) DB::val('SELECT company_id FROM teams WHERE id = ?', [$inner['id']]), (int) DB::val('SELECT company_id FROM employees WHERE id = ?', [$emp])]);
    [, $page] = http('GET', "$base/employees/$emp", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Active Web / PIL Web'), 'the employee page shows the outer team');
});

test('head of collection: team leader → head of collection → HR; inner teams use the outer head; the head sees the team', function () use ($annual, $userFor, $hrUser) {
    $bank = DB::insert('companies', ['name' => 'Head Bank', 'kind' => 'bank']);
    $d = DB::insert('departments', ['name' => 'Head Dept']);
    $mk = static fn (string $code, array $more = []) => DB::insert('employees', ['code' => $code, 'first_name' => 'Head', 'last_name' => $code, 'hire_date' => '2024-01-01', 'department_id' => $d] + $more);
    $mgr = $mk('HD-MGR');
    DB::update('departments', ['manager_id' => $mgr], 'id = ?', [$d]); // the administrative manager, replaced by the head for team members
    $head = $mk('HD-HEAD');
    $outerLead = $mk('HD-OL');
    $innerLead = $mk('HD-IL');
    $outer = DB::insert('teams', ['company_id' => $bank, 'name' => 'Active', 'team_leader_id' => $outerLead, 'head_id' => $head]);
    $inner = DB::insert('teams', ['company_id' => $bank, 'parent_id' => $outer, 'name' => 'PIL Active', 'team_leader_id' => $innerLead]);
    $plain = DB::insert('teams', ['company_id' => $bank, 'name' => 'No Head', 'team_leader_id' => $outerLead]);
    $same = DB::insert('teams', ['company_id' => $bank, 'name' => 'Leader Is Head', 'team_leader_id' => $head, 'head_id' => $head]);
    foreach ([$outerLead => $outer, $head => $outer, $innerLead => $inner] as $who => $team) {
        DB::update('employees', ['company_id' => $bank, 'team_id' => $team], 'id = ?', [$who]);
    }
    $a = $mk('HD-A', ['company_id' => $bank, 'team_id' => $inner]);
    $c = $mk('HD-C', ['company_id' => $bank, 'team_id' => $outer]);
    $z = $mk('HD-Z', ['company_id' => $bank, 'team_id' => $plain]);
    $s = $mk('HD-S', ['company_id' => $bank, 'team_id' => $same]);
    $day = 1;
    $chain = static function (int $emp) use (&$day): array {
        $id = RequestService::createPermission($emp, sprintf('2025-10-%02d', $day++), '09:00', '10:00', 'late_arrival', null);
        return array_map(static fn ($st) => $st['role'] . ($st['approver_id'] ? ':' . $st['approver_id'] : ''), Workflow::steps('permission', [$id])[$id]);
    };
    assert_eq(["team_leader:$innerLead", "head:$head", 'hr'], $chain($a), 'inner team: its leader, then the outer team\'s head, then HR');
    assert_eq(["team_leader:$outerLead", "head:$head", 'hr'], $chain($c));
    assert_eq(["team_leader:$outerLead", "head:$head", 'hr'], $chain($innerLead), 'the inner leader goes up to the outer leader, then the head');
    assert_eq(['hr'], $chain($head), 'the head\'s own request goes straight to HR');
    assert_eq(["team_leader:$outerLead", "manager:$mgr", 'hr'], $chain($z), 'a team without a head keeps the administrative manager');
    assert_eq(["team_leader:$head", 'hr'], $chain($s), 'nobody approves twice');
    $head2 = $mk('HD-HEAD2');
    DB::update('teams', ['head_id' => $head2], 'id = ?', [$inner]);
    assert_eq(["team_leader:$innerLead", "head:$head2", 'hr'], $chain($a), 'an inner team\'s own head wins');
    DB::update('teams', ['head_id' => null], 'id = ?', [$inner]);
    Settings::set('approval_head', '0');
    assert_eq(["team_leader:$innerLead", "manager:$mgr", 'hr'], $chain($a), 'head step turned off: back to the administrative manager');
    Settings::set('approval_head', '1');

    // a leave goes to the team leader, then the head of collection, then HR, each in turn
    $leadUser = $userFor($innerLead);
    $headUser = $userFor($head);
    $id = LeaveService::create($a, $annual, '2025-11-03', '2025-11-03', 'family');
    assert_throws(fn () => Workflow::act('leave', $id, $headUser, true), DomainException::class, 'cannot approve'); // not the head's turn yet
    $before = Workflow::inboxCount($headUser); // the head also leads "Leader Is Head", whose request waits for them
    assert_eq('pending', Workflow::act('leave', $id, $leadUser, true));
    assert_eq(['head', $before + 1], [Workflow::current('leave', $id)['role'], Workflow::inboxCount($headUser)]);
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id WHERE u.employee_id = ? AND n.kind = 'approval_needed' AND n.request_id = ?", [$head, $id]), 'the head is notified');
    assert_eq('pending', Workflow::act('leave', $id, $headUser, true, 'ok'));
    assert_eq('hr', Workflow::current('leave', $id)['role']);
    assert_eq('approved', Workflow::act('leave', $id, $hrUser, true));
    assert_true(str_contains(Workflow::stepLabel(Workflow::steps('leave', [$id])[$id][1]), 'Head of collection — Head HD-HEAD'));

    // the head sees everyone in their teams (and the teams inside them) under My team
    $set = static function (array $ids): array { sort($ids); return $ids; };
    assert_eq($set([$a, $c, $outerLead, $innerLead, $s]), $set(Team::memberIds($head)));
    assert_true(!in_array($z, Team::memberIds($head), true));
});

test('web: HR chooses a team\'s head of collection; the Teams page shows it, and the inner team shows the outer head', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [, $page] = http('GET', "$base/teams", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'name="head_id"'), 'the team form asks for the head of collection');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $post = static fn (string $path, array $data) => http('POST', $base . $path, http_build_query(['_csrf' => $m[1]] + $data), 'application/x-www-form-urlencoded', [$hr])[0];
    $bank = DB::insert('companies', ['name' => 'Head Web Bank', 'kind' => 'bank']);
    $head = DB::insert('employees', ['code' => 'HW-HEAD', 'first_name' => 'Hala', 'last_name' => 'Head', 'hire_date' => '2024-01-01']);
    assert_eq(302, $post('/teams', ['company_id' => $bank, 'name' => 'Active Head', 'head_id' => $head]));
    $outer = (int) DB::val("SELECT id FROM teams WHERE name = 'Active Head'");
    assert_eq($head, (int) DB::val('SELECT head_id FROM teams WHERE id = ?', [$outer]));
    $post('/teams', ['company_id' => $bank, 'parent_id' => $outer, 'name' => 'PIL Head', 'head_id' => 999999]);
    assert_eq(null, DB::val("SELECT head_id FROM teams WHERE name = 'PIL Head'"), 'an unknown employee is not saved');
    [, $page] = http('GET', "$base/teams?company_id=$bank", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, '>Head of collection</th>') && str_contains($page, '>Hala Head</a>'), 'the head shows on the team');
    assert_true(str_contains($page, 'None — Hala Head (head of collection of Active Head) approves'), 'the inner team says who approves');
});

test('two heads of collection side by side: each has only their own teams; the approval chain follows the team', function () {
    $bank = DB::insert('companies', ['name' => 'Two Bank', 'kind' => 'bank']);
    $d = DB::insert('departments', ['name' => 'Collections', 'is_collection' => 1]);
    $mk = static fn (string $code, array $more = []) => DB::insert('employees', ['code' => $code, 'first_name' => 'Two', 'last_name' => $code, 'hire_date' => '2024-01-01', 'department_id' => $d] + $more);
    [$h1, $h2, $lead1, $lead2] = [$mk('TW-H1'), $mk('TW-H2'), $mk('TW-L1'), $mk('TW-L2')];
    $active = DB::insert('teams', ['company_id' => $bank, 'name' => 'Active', 'team_leader_id' => $lead1, 'head_id' => $h1]);
    $pil = DB::insert('teams', ['company_id' => $bank, 'parent_id' => $active, 'name' => 'PIL']);
    $cards = DB::insert('teams', ['company_id' => $bank, 'parent_id' => $active, 'name' => 'Cards', 'head_id' => $h2]); // inside Active, with the other head
    $late = DB::insert('teams', ['company_id' => $bank, 'name' => 'Late', 'team_leader_id' => $lead2, 'head_id' => $h2]);
    $in = static fn (string $code, int $team) => $mk($code, ['company_id' => $bank, 'team_id' => $team]);
    [$a, $p, $c, $l] = [$in('TW-A', $active), $in('TW-P', $pil), $in('TW-C', $cards), $in('TW-L', $late)];
    $loose = $mk('TW-X', ['team_leader_id' => $h1]); // led by the first head directly, in no team
    $set = static function (array $ids): array { sort($ids); return $ids; };

    $one = Team::teamsOf($h1);
    assert_eq([$active], array_keys($one['teams']), 'the first head: Active, and not the other head\'s teams');
    assert_eq($set([$lead1, $a, $p]), $set($one['teams'][$active]['members']), 'its people, its leader (not added to it) and the team inside');
    assert_eq([[$pil], [$p]], [array_keys($one['teams'][$active]['inside']), $one['teams'][$active]['inside'][$pil]['members']]);
    assert_eq([$loose], $one['others']);
    $two = Team::teamsOf($h2);
    assert_eq($set([$cards, $late]), $set(array_keys($two['teams'])), 'the second head: Late, and Cards inside a team of the first');
    assert_eq([[$c], $set([$lead2, $l]), []], [$two['teams'][$cards]['members'], $set($two['teams'][$late]['members']), $two['others']]);
    assert_eq('Two Bank · Active / Cards', Team::label($two['teams'][$cards]));
    foreach ([$h1 => $one, $h2 => $two] as $id => $split) { // the split leaves nobody out and adds nobody
        assert_eq($set(Team::memberIds($id)), $set([...$split['others'], ...array_merge(...array_column($split['teams'], 'members'))]));
    }
    $chain = static fn (int $id): array => array_map(static fn ($s) => $s[0] . ':' . ($s[1] ?? ''), Workflow::chain($id));
    assert_eq(["team_leader:$lead1", "head:$h1", 'hr:'], $chain($a));
    assert_eq(["team_leader:$lead2", "head:$h2", 'hr:'], $chain($l));
    assert_eq(['hr:'], $chain($h1), 'neither head approves for the other');
    $without = array_map('intval', array_column(Collection::withoutTeam(), 'id'));
    assert_eq([$loose], array_values(array_intersect($without, [$h1, $h2, $lead1, $lead2, $a, $p, $c, $l, $loose])), 'heads and team leaders are not missing a team');
    DB::update('employees', ['status' => 'inactive'], 'id = ?', [$loose]);
    assert_true(!Collection::needsTeam($loose), 'nor is someone who left');
    DB::update('employees', ['status' => 'active'], 'id = ?', [$loose]);
});

test('web: a head of collection opens My teams: a card per team, then its people by day and month; not the other head\'s teams', function () use ($base) {
    $id = static fn (string $code) => (int) DB::val('SELECT id FROM employees WHERE code = ?', [$code]);
    $team = static fn (string $name) => (int) DB::val("SELECT t.id FROM teams t JOIN companies c ON c.id = t.company_id WHERE c.name = 'Two Bank' AND t.name = ?", [$name]);
    foreach (['TW-H1' => 'two.h1', 'TW-H2' => 'two.h2', 'TW-L1' => 'two.l1'] as $code => $name) {
        DB::insert('users', ['username' => $name, 'password_hash' => password_hash('twopass123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $id($code)]);
    }
    $h1 = web_login($base, 'two.h1', 'twopass123');
    $get = static fn (string $path, string $who) => http('GET', $base . $path, '', 'text/plain', [$who]);
    [$code, $page] = $get('/team?date=2025-03-05', $h1);
    assert_eq(200, $code);
    assert_eq(2, substr_count($page, 'class="card team-card"'), 'Active, and the person led directly');
    assert_true(str_contains($page, '>Active</a></h2>') && str_contains($page, 'Two Bank') && str_contains($page, '>Two TW-L1</a>'), 'the team, its client and its leader');
    assert_true(str_contains($page, '<b>PIL</b></a>') && !str_contains($page, '>Late</a></h2>') && !str_contains($page, 'Cards'), 'the team inside, and nothing of the other head');
    assert_true(str_contains($page, 'team_id=' . $team('Active') . '&amp;date=2025-03-05&amp;status=absent"><b style="color:var(--danger)">3</b>'), 'who was absent, team by team');
    assert_true(str_contains($page, '<span>My teams</span>'), 'in the menu');

    [$code, $page] = $get('/team?team_id=' . $team('PIL') . '&date=2025-03-05', $h1);
    assert_true($code === 200 && str_contains($page, 'Two TW-P') && !str_contains($page, 'Two TW-A'), 'one team\'s day');
    assert_true(str_contains($page, 'team_id=' . $team('PIL') . '&amp;date=2025-03-04'), 'the day before, of the same team');
    [, $page] = $get('/team?team_id=all&date=2025-03-05', $h1);
    assert_true(str_contains($page, 'Two TW-P') && str_contains($page, 'Two TW-A') && str_contains($page, 'Two TW-X') && str_contains($page, 'Two Bank · Active / PIL'), 'everyone together, with their team');
    [, $page] = $get('/team?date=2025-03-05&status=absent', $h1);
    assert_true(str_contains($page, 'Two TW-A') && !str_contains($page, 'team-card'), 'a status lists the people');
    [, $page] = $get('/team?team_id=others&date=2025-03-05', $h1);
    assert_true(str_contains($page, 'Two TW-X') && !str_contains($page, 'Two TW-A'));
    [$code, $page] = $get('/team/monthly?month=2025-03&team_id=' . $team('PIL'), $h1);
    assert_true($code === 200 && str_contains($page, 'Two TW-P') && !str_contains($page, 'Two TW-A'), 'one team\'s month');
    [, $file] = $get('/team/monthly?month=2025-03&export=xlsx&team_id=' . $team('PIL'), $h1);
    $rows = report_rows($file);
    $cell = static fn (string $column) => $rows[1][array_search($column, $rows[0], true)];
    assert_eq([3, 'TW-P', 'Two Bank', 'Active / PIL', 'Total'], [count($rows), $rows[1][0], $cell('Client'), $cell('Team'), $rows[2][0]], 'the Excel file is of the team');
    $text = pdf_text($get('/team/monthly?month=2025-03&export=pdf&team_id=' . $team('PIL'), $h1)[1]);
    assert_true(str_contains($text, 'TW-P') && !str_contains($text, 'TW-A') && str_contains($text, 'Two Bank'), 'and so is the PDF');
    foreach (['/team?team_id=', '/team/monthly?team_id='] as $page) {
        assert_eq([403, 403, 403], [$get($page . $team('Late'), $h1)[0], $get($page . $team('Cards'), $h1)[0], $get($page . '999999', $h1)[0]], 'not the other head\'s teams');
    }
    assert_eq(403, $get('/team/' . $id('TW-L') . '?month=2025-03', $h1)[0], 'nor their people');
    [, $page] = $get('/team?date=2025-03-05', web_login($base, 'two.h2', 'twopass123'));
    assert_true(str_contains($page, '>Late</a></h2>') && str_contains($page, '>Active / Cards</a></h2>') && !str_contains($page, 'PIL'), 'the other head has the rest');
    [, $page] = $get('/team?date=2025-03-05', web_login($base, 'two.l1', 'twopass123'));
    assert_true(str_contains($page, 'Two TW-A') && !str_contains($page, 'team-card') && str_contains($page, '<span>My team</span>'), 'the leader of one team goes straight to its people, as before');
});

test('web: the Departments page shows who holds which teams in Collection, and HR is told who is in no team', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $get = static fn (string $path) => http('GET', $base . $path, '', 'text/plain', [$hr]);
    [$code, $page] = $get('/departments');
    assert_eq(200, $code);
    $section = substr($page, (int) strpos($page, 'id="collection"'), (int) strpos($page, '<dialog id="dept-dialog"') - (int) strpos($page, 'id="collection"'));
    $card = static function (string $name) use ($section): string {
        $part = substr($section, (int) strpos($section, '<b>' . $name . '</b>'));
        return substr($part, 0, strpos($part, 'head-card') ?: null);
    };
    assert_true(str_contains($card('Two TW-H1'), '<b>Active</b>') && str_contains($card('Two TW-H1'), 'Teams: 2 · 3 employees') && !str_contains($card('Two TW-H1'), '<b>Late</b>'), 'the first head');
    assert_true(str_contains($card('Two TW-H2'), '<b>Late</b>') && str_contains($card('Two TW-H2'), '<b>Active / Cards</b>') && str_contains($card('Two TW-H2'), 'Teams: 2 · 3 employees'), 'the second head');
    $x = (int) DB::val("SELECT id FROM employees WHERE code = 'TW-X'");
    assert_true(str_contains($section, 'href="/employees/' . $x . '/edit">Two TW-X (TW-X)</a>') && !str_contains($section, 'Two TW-A'), 'the one without a team');
    $bank = (int) DB::val("SELECT id FROM companies WHERE name = 'Two Bank'");
    $none = DB::insert('teams', ['company_id' => $bank, 'name' => 'Headless']);
    assert_true(str_contains($get('/departments')[1], 'Two Bank · Headless'), 'a team without a head');
    DB::run('DELETE FROM teams WHERE id = ?', [$none]);
    assert_true(str_contains($get('/employees/collectors')[1], 'Two TW-X (TW-X)</a>'), 'also on the Collectors page');

    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $post = static fn (string $path, array $data) => http('POST', $base . $path, http_build_query(['_csrf' => $m[1]] + $data), 'application/x-www-form-urlencoded', [$hr])[0];
    $flag = static fn (string $name) => (int) DB::val('SELECT is_collection FROM departments WHERE name = ?', [$name]);
    $post('/departments', ['name' => 'قسم التحصيل']);
    $post('/departments', ['name' => 'Head Collection TW']);
    assert_eq([1, 0], [$flag('قسم التحصيل'), $flag('Head Collection TW')], 'known by its name when new');
    $new = (int) DB::val("SELECT id FROM departments WHERE name = 'قسم التحصيل'");
    $post("/departments/$new", ['name' => 'قسم التحصيل']);
    assert_eq(0, $flag('قسم التحصيل'), 'HR unticks it');
    $post("/departments/$new", ['name' => 'قسم التحصيل', 'is_collection' => '1']);
    assert_eq(1, $flag('قسم التحصيل'));

    [, $form] = $get("/employees/$x/edit"); // saving someone without a team says so; with one it does not
    $fields = form_fields($form, "/employees/$x");
    $post("/employees/$x", $fields);
    assert_true(str_contains($get("/employees/$x")[1], 'is in the Collection department without a team'));
    $team = (int) DB::val('SELECT id FROM teams WHERE company_id = ? AND name = ?', [$bank, 'Late']);
    $post("/employees/$x", ['company_id' => $bank, 'team_id' => $team] + $fields);
    assert_eq($team, (int) DB::val('SELECT team_id FROM employees WHERE id = ?', [$x]));
    assert_true(!str_contains($get("/employees/$x")[1], 'without a team'));
});

test('upgrade: version 42 knows the Collection department by its name', function () {
    DB::pdo()->exec('ALTER TABLE departments DROP COLUMN is_collection');
    $head = DB::insert('departments', ['name' => 'Head Collection']);
    Settings::set('schema_version', '41');
    Installer::migrate();
    $flags = array_column(DB::all('SELECT name, is_collection FROM departments'), 'is_collection', 'name');
    assert_eq([1, 1, 0], [(int) $flags['Collections'], (int) $flags['قسم التحصيل'], (int) $flags['Head Collection']]);
    assert_eq((string) Installer::SCHEMA_VERSION, (string) Settings::get('schema_version'));
    DB::run('DELETE FROM departments WHERE id = ? OR name = ?', [$head, 'قسم التحصيل']);
});

test('web: HR picks the teams that work normally on a holiday; the list says who is not off', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $bank = DB::insert('companies', ['name' => 'Web Holiday Bank', 'kind' => 'bank']);
    $team = DB::insert('teams', ['company_id' => $bank, 'name' => 'Web Holiday Team']);
    [, $page] = http('GET', "$base/holidays?year=2031", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'name="working_teams[]" value="' . $team . '"') && str_contains($page, 'Web Holiday Bank · Web Holiday Team'), 'the form lists the teams');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $body = http_build_query(['_csrf' => $m[1], 'name' => 'Web Feast', 'date' => '2031-04-01', 'to_date' => '2031-04-02', 'working_teams' => [$team, 999999]]);
    assert_eq(302, http('POST', "$base/holidays", $body, 'application/x-www-form-urlencoded', [$hr])[0]);
    assert_eq(2, (int) DB::val("SELECT COUNT(*) FROM holiday_teams ht JOIN holidays h ON h.id = ht.holiday_id WHERE h.name = 'Web Feast' AND ht.team_id = ?", [$team]), 'both days, unknown teams ignored');
    [, $page] = http('GET', "$base/holidays?year=2031", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Everyone except: <b>Web Holiday Bank · Web Holiday Team</b>'), 'the list says the team works');
    $id = (int) DB::val("SELECT id FROM holidays WHERE holiday_date = '2031-04-01'");
    $body = http_build_query(['_csrf' => $m[1], 'name' => 'Web Feast']); // edited with nothing ticked: everyone is off
    http('POST', "$base/holidays/$id", $body, 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM holiday_teams WHERE holiday_id = ?', [$id]));
});

test('lists in pages: the page number is clamped and the page links keep the filters', function () {
    $_GET = ['q' => 'ahmed', 'company_id' => '2', 'page' => '3'];
    [$rows, $p] = paginate(range(1, 250));
    assert_eq([201, 250, 3, 3, 250, 201, 250], [$rows[0], $rows[count($rows) - 1], $p['page'], $p['pages'], $p['total'], $p['from'], $p['to']]);
    $html = pager($p);
    assert_true(str_contains($html, 'href="?q=ahmed&amp;company_id=2&amp;page=2"') && str_contains($html, 'aria-current="page">3<'), 'links keep the filters');
    assert_true(str_contains($html, 'Showing 201–250 of 250'), 'range text');
    $_GET = ['page' => '99'];
    assert_eq(3, paginate(range(1, 250))[1]['page'], 'past the end → last page');
    $_GET = ['page' => 'x'];
    assert_eq(1, paginate(range(1, 250))[1]['page'], 'not a number → first page');
    $_GET = [];
    [$rows, $p] = paginate([]);
    assert_eq([[], 1, 0], [$rows, $p['pages'], $p['from']]);
    assert_eq('', pager($p), 'no links when everything fits');
});

test('leave balances of many employees at once match one by one', function () {
    foreach (DB::all('SELECT DISTINCT YEAR(start_date) AS y FROM leave_requests') as ['y' => $year]) {
        $hire = array_column(DB::all('SELECT id, hire_date FROM employees'), 'hire_date', 'id');
        $many = LeaveService::balancesFor($hire, "$year-07-01");
        foreach (array_keys($hire) as $id) {
            assert_eq(LeaveService::balances((int) $id, "$year-07-01"), $many[$id], "employee $id, $year");
        }
    }
});

test('attendance worked out a few employees at a time equals all at once (payroll and exports use it)', function () {
    $all = AttendanceEngine::compute('2025-03-01', '2025-03-31', ['include_inactive' => true]);
    $chunked = iterator_to_array(AttendanceEngine::computeChunked('2025-03-01', '2025-03-31', ['include_inactive' => true], 3));
    assert_true(count($all) > 3, 'more than one chunk');
    assert_eq($all, $chunked);
});

test('web: long lists come 100 to a page; exports and counts still cover everyone', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $dept = DB::insert('departments', ['name' => 'Paging']);
    for ($i = 1; $i <= 130; $i++) {
        DB::insert('employees', ['code' => sprintf('PG-%03d', $i), 'first_name' => 'Paged', 'last_name' => sprintf('%03d', $i), 'department_id' => $dept, 'hire_date' => '2024-01-01']);
    }
    [$code, $page] = http('GET', "$base/employees?department_id=$dept", '', 'text/plain', [$hr]);
    assert_true($code === 200 && substr_count($page, 'PG-') === 100, 'first page: 100 rows');
    assert_true(str_contains($page, 'Showing 1–100 of 130') && str_contains($page, "href=\"?department_id=$dept&amp;page=2\""), 'page links');
    [, $page] = http('GET', "$base/employees?department_id=$dept&page=2", '', 'text/plain', [$hr]);
    assert_true(substr_count($page, 'PG-') === 30 && str_contains($page, 'PG-130') && !str_contains($page, 'PG-100<'), 'second page: the last 30');

    [$code, $xlsx] = http('GET', "$base/employees?department_id=$dept&export=xlsx", '', 'text/plain', [$hr]);
    $rows = report_rows($xlsx);
    assert_eq(131, count($rows), 'the export has everyone (+ header)');

    [, $page] = http('GET', "$base/attendance/monthly?department_id=$dept&page=2", '', 'text/plain', [$hr]);
    assert_eq(30, substr_count($page, '/attendance/employee/'), 'monthly attendance, second page');
    [, $page] = http('GET', "$base/attendance?department_id=$dept", '', 'text/plain', [$hr]);
    assert_true(substr_count($page, '/attendance/employee/') === 100 && str_contains($page, 'of 130'), 'daily attendance, first page');
    [$code, $page] = http('GET', "$base/leaves/balances?page=2", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($page, 'Showing 101–'), 'leave balances, second page');
});

test('absence streak: days off, holidays and today before the shift are skipped; work, leave or a mission ends it', function () {
    $days = static fn (array $statuses) => array_map(static fn ($st) => ['status' => $st], $statuses);
    $streak = static fn (array $statuses) => AttendanceEngine::absenceStreak($days($statuses));
    assert_eq(['days' => 3, 'since' => '2025-03-03', 'open' => false], $streak([
        '2025-03-02' => 'present', '2025-03-03' => 'absent', '2025-03-04' => 'weekend', '2025-03-05' => 'absent',
        '2025-03-06' => 'holiday', '2025-03-07' => 'absent', '2025-03-08' => 'pending',
    ]));
    assert_eq(['days' => 2, 'since' => '2025-03-03', 'open' => false], $streak(['2025-03-01' => 'absent', '2025-03-02' => 'leave', '2025-03-03' => 'absent', '2025-03-04' => 'absent']));
    assert_eq(1, $streak(['2025-03-01' => 'absent', '2025-03-02' => 'mission', '2025-03-03' => 'absent'])['days'], 'a mission ends it');
    assert_eq(['days' => 0, 'since' => null, 'open' => false], $streak(['2025-03-01' => 'absent', '2025-03-02' => 'late']));
    assert_eq(['days' => 2, 'since' => '2025-03-01', 'open' => true], $streak(['2025-03-01' => 'absent', '2025-03-02' => 'weekend', '2025-03-03' => 'absent']), 'absent the whole time: may go back further');
    assert_eq(['days' => 0, 'since' => null, 'open' => true], $streak(['2025-03-01' => 'holiday', '2025-03-02' => 'weekend', '2025-03-03' => 'upcoming']), 'only days off: look further back');
    assert_eq(['days' => 2, 'since' => '2025-03-02', 'open' => false], $streak(['2025-03-01' => 'not_hired', '2025-03-02' => 'absent', '2025-03-03' => 'absent']), 'counts from the hire date');
});

test('absence streaks: listed from N working days in a row, longest first, looked up further back for those absent all week', function () use ($annual) {
    $dept = DB::insert('departments', ['name' => 'Streaks']);
    $today = today();
    $mk = static fn (string $code, string $hire) => DB::insert('employees', ['code' => $code, 'first_name' => 'Streak', 'last_name' => $code, 'hire_date' => $hire, 'department_id' => $dept]);
    $four = $mk('ST-4', add_days($today, -400));
    $one = $mk('ST-1', add_days($today, -400));
    $gone = $mk('ST-GONE', add_days($today, -400));
    $onLeave = $mk('ST-LV', add_days($today, -400));
    $new = $mk('ST-NEW', add_days($today, -10));
    // the working days that are over, oldest first (nobody has punched yet, so they are all "absent")
    $past = array_keys(array_filter(AttendanceEngine::compute(add_days($today, -30), $today, ['employee_id' => $four])[$four]['days'], static fn ($d) => $d['status'] === 'absent'));
    $n = count($past);
    assert_true($n >= 10, 'enough working days to test with');
    $came = static function (int $e, string $date): void {
        DB::insert('attendance_logs', ['employee_id' => $e, 'punch_time' => "$date 09:00:00", 'source' => 'manual']);
        DB::insert('attendance_logs', ['employee_id' => $e, 'punch_time' => "$date 17:00:00", 'source' => 'manual']);
    };
    $came($four, $past[$n - 5]);    // then absent the last 4 working days
    $came($one, $past[$n - 2]);     // absent only the last one
    $came($onLeave, $past[$n - 5]); // absent, on leave, absent, absent
    DB::insert('leave_requests', ['employee_id' => $onLeave, 'leave_type_id' => $annual, 'start_date' => $past[$n - 3], 'end_date' => $past[$n - 3], 'days' => 1, 'status' => 'approved']);
    $newDays = array_keys(array_filter(AttendanceEngine::compute(add_days($today, -10), $today, ['employee_id' => $new])[$new]['days'], static fn ($d) => $d['status'] === 'absent'));

    $recent = AttendanceEngine::compute(add_days($today, -6), $today, ['department_id' => $dept]);
    $list = AttendanceEngine::absenceStreaks($recent, 3);
    $got = [];
    foreach ($list as $s) {
        $got[(int) $s['employee']['id']] = ['days' => $s['days'], 'since' => $s['since'], 'more' => $s['more']];
    }
    assert_eq([$gone, $new, $four], array_keys($got), 'longest first; one day absent or broken by a leave are not listed');
    assert_true($got[$gone]['more'] && $got[$gone]['days'] > 50, 'never came: longer than we look back');
    assert_eq(['days' => 4, 'since' => $past[$n - 4], 'more' => false], $got[$four]);
    assert_eq(['days' => count($newDays), 'since' => $newDays[0], 'more' => false], $got[$new], 'a new employee counts from the hire date');
    assert_eq([$gone, $new], array_map(static fn ($s) => (int) $s['employee']['id'], AttendanceEngine::absenceStreaks($recent, 5)), 'a higher setting lists fewer');
});

test('dashboard branches: head count and who came in today per branch, biggest first, "No branch" last', function () {
    $bank = DB::insert('companies', ['name' => 'Group Bank', 'kind' => 'bank']);
    $office = DB::insert('branches', ['name' => 'Group Office']);
    $bankBranch = DB::insert('branches', ['name' => 'Group Tower', 'company_id' => $bank]);
    $today = '2025-06-01';
    $row = static fn (string $status, ?int $branch) => ['employee' => ['branch_id' => $branch], 'days' => [$today => ['status' => $status]]];
    $data = [
        $row('present', $office), $row('late', $office), $row('absent', $office), $row('absent', $bankBranch),
        $row('mission', null), $row('leave', null), $row('pending', null), $row('weekend', null), $row('holiday', null), $row('present', null),
        $row('not_hired', $office),
    ];
    $b = DashboardController::branches($data, $today);
    assert_eq(['total' => 10, 'present' => 2, 'late' => 1, 'absent' => 2, 'leave' => 2, 'pending' => 1, 'off' => 2], $b['all'], 'not hired yet is left out; a mission counts with leave');
    assert_eq(['Group Office', 'Group Bank · Group Tower', 'No branch'], array_column($b['list'], 'label'), '"No branch" last although it is the biggest');
    assert_eq([3, 1, 6], array_column($b['list'], 'total'));
    assert_eq(['present' => 1, 'late' => 1, 'absent' => 1], array_intersect_key($b['list'][0], ['present' => 1, 'late' => 1, 'absent' => 1]));
    assert_true(str_contains($b['list'][1]['href'], "branch_id=$bankBranch") && $b['list'][2]['href'] === '', 'a branch opens its attendance');
    assert_eq(['/employees?branch_id=' . $office, '/employees?branch_id=none'], [$b['list'][0]['people'], $b['list'][2]['people']], 'and its employees');
});

test('web: the dashboard shows only the employees of each branch and who is on an absence streak; HR changes the number of days', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    $branch = DB::insert('branches', ['name' => 'Streak Branch']);
    DB::run("UPDATE employees SET branch_id = ? WHERE code IN ('ST-4', 'ST-1')", [$branch]);
    [$code, $page] = http('GET', "$base/", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    assert_true((bool) preg_match('#<a class="branch-ring" href="/employees\?branch_id=' . $branch . '">(?:(?!</a>).)*<b>Streak Branch</b>\s*<small>0 of 2 came in</small>#s', $page), 'the branch with its head count (neither came in today); it opens its employees');
    $everyone = DashboardController::branches(AttendanceEngine::compute(today(), today()), today())['all']['total'];
    assert_true((bool) preg_match('#<li class="total"><a href="/employees">.*?Total employees</span><b>' . number_format($everyone) . '</b>#s', $page), 'the total of employees');
    foreach (['Employees in each branch', 'id="streaks"', 'absent 3 working days in a row or more'] as $part) {
        assert_true(str_contains($page, $part), $part);
    }
    foreach (['Live punches', 'Absent today', 'Last 7 days', 'Requests waiting for HR'] as $gone) {
        assert_true(!str_contains($page, $gone), "no $gone");
    }
    $card = static fn (string $page) => substr($page, (int) strpos($page, 'id="streaks"'));
    [, $page] = http('GET', "$base/?streaks=all", '', 'text/plain', [$hr]);
    $list = $card($page);
    assert_true(str_contains($list, 'ST-4<') && str_contains($list, '<small>Streak Branch</small>') && str_contains($list, '4 working days') && str_contains($list, 'ST-GONE<') && !str_contains($list, 'ST-1<') && !str_contains($list, 'ST-LV<'), 'streak list');

    // Settings: send the form back as it is, with 5 days
    [, $form] = http('GET', "$base/settings/rules", '', 'text/plain', [$hr]);
    $doc = new DOMDocument();
    @$doc->loadHTML($form);
    $fields = [];
    foreach ((new DOMXPath($doc))->query('//form[@action="/settings/rules"]//input | //form[@action="/settings/rules"]//select | //form[@action="/settings/rules"]//textarea') as $el) {
        $name = $el->getAttribute('name');
        $type = $el->getAttribute('type');
        if ($name === '' || (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked'))) {
            continue;
        }
        if ($el->nodeName === 'select') {
            $sel = (new DOMXPath($doc))->query('.//option[@selected]', $el)->item(0);
            $fields[$name] = $sel ? $sel->getAttribute('value') : '';
        } else {
            $fields[$name] = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
        }
    }
    assert_eq('3', $fields['absence_streak_days'] ?? null, 'the setting is on the form');
    $before = Settings::all();
    $fields['absence_streak_days'] = '5';
    [$code] = http('POST', "$base/settings/rules", http_build_query($fields), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    Settings::flush();
    assert_eq('5', Settings::get('absence_streak_days'));
    $after = Settings::all();
    unset($before['absence_streak_days'], $after['absence_streak_days']);
    ksort($before);
    ksort($after);
    assert_eq($before, $after, 'nothing else changed');
    [, $page] = http('GET', "$base/?streaks=all", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'absent 5 working days in a row or more') && !str_contains($card($page), 'ST-4<') && str_contains($card($page), 'ST-GONE<'), 'fewer at 5 days');
    $fields['absence_streak_days'] = '1';
    http('POST', "$base/settings/rules", http_build_query($fields), 'application/x-www-form-urlencoded', [$hr]);
    Settings::flush();
    assert_eq('5', Settings::get('absence_streak_days'), 'below 2 is refused');
    Settings::set('absence_streak_days', '3');
});

test('web: home shows the requests waiting for the user and decides them; attendance is listed by team; My day shows what is still waiting', function () use ($base) {
    $client = DB::insert('companies', ['name' => 'Ring Client']);
    $lead = DB::insert('employees', ['code' => 'RG-L', 'first_name' => 'Ring', 'last_name' => 'Leader', 'hire_date' => '2024-01-01']);
    $team = DB::insert('teams', ['name' => 'Ring Team', 'company_id' => $client, 'team_leader_id' => $lead]);
    $mk = static fn (string $code) => DB::insert('employees', ['code' => $code, 'first_name' => 'Ring', 'last_name' => $code, 'hire_date' => '2024-01-01', 'company_id' => $client, 'team_id' => $team]);
    [$a, $b] = [$mk('RG-A'), $mk('RG-B')];
    foreach (['rg.lead' => ['hr', $lead, 'attendance'], 'rg.a' => ['employee', $a, null]] as $name => [$role, $id, $permissions]) { // the leader sees attendance, and decides only as team leader
        DB::insert('users', ['username' => $name, 'password_hash' => password_hash('rgpass123', PASSWORD_DEFAULT), 'role' => $role, 'employee_id' => $id, 'permissions' => $permissions]);
    }
    $get = static fn (string $jar, string $path) => http('GET', "$base$path", '', 'text/plain', [$jar]);
    $day = add_days(today(), 3);
    $ask = static function (string $reason) use ($a, $day): int {
        $id = DB::insert('missions', ['employee_id' => $a, 'destination' => $reason, 'start_date' => $day, 'end_date' => $day, 'purpose' => 'x', 'status' => 'pending']);
        Workflow::start('mission', $id, $a);
        return $id;
    };
    [$yes, $no] = [$ask('Ring place one'), $ask('Ring place two')];

    // the employee: both requests, and who has them
    $me = web_login($base, 'rg.a', 'rgpass123');
    [$code, $page] = $get($me, '/me');
    assert_true($code === 200 && str_contains($page, '<svg') && str_contains($page, 'No punch yet'), 'the ring of the day');
    assert_eq(2, preg_match_all('#<li><a href="/me/missions">[^<]*</a><b class="text-warn">Waiting for#', $page), 'the requests still waiting');

    // the leader decides from the home page
    $jar = web_login($base, 'rg.lead', 'rgpass123');
    [$code, $page] = $get($jar, '/');
    assert_eq(200, $code);
    assert_true(str_contains($page, 'id="waiting"'), 'waiting for this user');
    $decide = static function (int $id, string $what) use ($page, $base, $jar): void {
        assert_true(str_contains($page, "/approvals/mission/$id/$what\""), "$what is beside the request");
        assert_eq(302, http('POST', "$base/approvals/mission/$id/$what", http_build_query(form_fields($page, "/approvals/mission/$id/approve")), 'application/x-www-form-urlencoded', [$jar])[0]);
    };
    $decide($yes, 'approve');
    $decide($no, 'reject');
    $step = static fn (int $id) => Workflow::steps('mission', [$id])[$id][0]['status'];
    assert_eq(['approved', 'rejected'], [$step($yes), $step($no)]);
    assert_true(!str_contains($get($jar, '/')[1], 'id="waiting"'), 'nothing left to decide');

    // attendance by team: the header counts the whole team, also when only one status is listed
    DB::insert('attendance_logs', ['employee_id' => $a, 'device_pin' => 'RG-A', 'punch_time' => '2025-10-06 08:55:00', 'source' => 'manual']);
    [$code, $page] = $get($jar, "/attendance?date=2025-10-06&team_id=$team&company_id=$client");
    assert_eq(200, $code);
    $head = '#<tr class="team-row">.*?<b>Ring Team Ring Client</b><small>Team leader Ring Leader</small>\s*<small class="came">1 of 2 came in</small>#s';
    assert_eq(1, preg_match_all('/class="team-row"/', $page), 'one header line per team');
    assert_true((bool) preg_match($head, $page) && str_contains($page, 'RG-A<') && str_contains($page, 'RG-B<'), 'the team, its leader and who came in');
    [, $page] = $get($jar, "/attendance?date=2025-10-06&team_id=$team&company_id=$client&status=absent");
    assert_true((bool) preg_match($head, $page) && str_contains($page, 'RG-B</small>') && !str_contains($page, 'RG-A</small>'), 'only the absent, under the counts of the whole team');
});

test('web: a department gives its staff\'s logins their role and pages (Finance approves payroll, HR opens the HR pages)', function () use ($base) {
    $fin = DB::insert('departments', ['name' => 'Finance LR']);
    $hrd = DB::insert('departments', ['name' => 'HR LR']);
    $legal = DB::insert('departments', ['name' => 'Legal LR']);
    $mk = static fn (string $code, ?int $dept) => DB::insert('employees', ['code' => $code, 'first_name' => 'Lr', 'last_name' => $code, 'hire_date' => '2024-01-01', 'department_id' => $dept]);
    $login = static fn (int $emp) => DB::one('SELECT role, permissions FROM users WHERE employee_id = ?', [$emp]);
    $pages = static function (int $emp): array {
        $p = Auth::permissions(DB::one('SELECT * FROM users WHERE employee_id = ?', [$emp]));
        sort($p);
        return $p;
    };
    $hrDefaults = Auth::ROLE_DEFAULTS['hr'];
    sort($hrDefaults);
    DB::insert('users', ['username' => 'lr.admin', 'password_hash' => password_hash('lradmin12', PASSWORD_DEFAULT), 'role' => 'admin']);
    $admin = web_login($base, 'lr.admin', 'lradmin12');
    $hrEmp = $mk('LR-HR', $hrd);
    DB::insert('users', ['username' => 'lr.hr', 'password_hash' => password_hash('lrhrpass1', PASSWORD_DEFAULT), 'role' => 'hr', 'permissions' => 'employees,organization', 'employee_id' => $hrEmp]);
    $hr = web_login($base, 'lr.hr', 'lrhrpass1');
    $oldTimer = $mk('LR-OLD', $fin); // already in Finance, with an employee login
    DB::insert('users', ['username' => 'lr.old', 'password_hash' => password_hash('lroldpass', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $oldTimer]);
    $boss = $mk('LR-BOSS', $fin); // an admin who works in Finance
    DB::insert('users', ['username' => 'lr.boss', 'password_hash' => password_hash('lrbosspass', PASSWORD_DEFAULT), 'role' => 'admin', 'employee_id' => $boss]);

    [, $page] = http('GET', "$base/departments", '', 'text/plain', [$admin]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1];
    assert_true(str_contains($page, 'name="login_role"') && str_contains($page, 'name="apply_logins"'), 'the admin sets it on the Departments page');
    // the admin: Finance logins approve payroll; HR logins open the usual HR pages; the people already there follow
    [$code] = http('POST', "$base/departments/$fin", http_build_query(['_csrf' => $csrf, 'name' => 'Finance LR', 'login_role' => 'finance', 'permissions' => ['payroll_approve', 'nonsense'], 'apply_logins' => '1']), 'application/x-www-form-urlencoded', [$admin]);
    assert_eq(302, $code);
    assert_eq(['finance', 'payroll_approve'], array_values(DB::one('SELECT login_role, login_permissions FROM departments WHERE id = ?', [$fin])));
    assert_eq(['role' => 'finance', 'permissions' => 'payroll_approve'], $login($oldTimer), 'the login of someone already in Finance follows');
    assert_eq('admin', $login($boss)['role'], 'an admin login never changes');
    http('POST', "$base/departments/$hrd", http_build_query(['_csrf' => $csrf, 'name' => 'HR LR', 'login_role' => 'hr', 'permissions' => Auth::ROLE_DEFAULTS['hr']]), 'application/x-www-form-urlencoded', [$admin]);
    assert_eq(['role' => 'hr', 'permissions' => 'employees,organization'], $login($hrEmp), 'without "apply" the logins already there stay as they are');
    [, $page] = http('GET', "$base/departments", '', 'text/plain', [$admin]);
    assert_true(str_contains($page, 'Finance — reviews and approves payroll'), 'the table says what each department gives');

    // HR (not the admin) cannot change what a department gives
    [, $page] = http('GET', "$base/departments", '', 'text/plain', [$hr]);
    assert_true(!str_contains($page, 'name="login_role"'), 'not on their form');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $hrCsrf = $m[1];
    http('POST', "$base/departments/$legal", http_build_query(['_csrf' => $hrCsrf, 'name' => 'Legal LR', 'login_role' => 'hr', 'permissions' => ['settings'], 'apply_logins' => '1']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(null, DB::val('SELECT login_role FROM departments WHERE id = ?', [$legal]));
    http('POST', "$base/departments/$fin", http_build_query(['_csrf' => $hrCsrf, 'name' => 'Finance LR']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(['finance', 'payroll_approve'], array_values(DB::one('SELECT login_role, login_permissions FROM departments WHERE id = ?', [$fin])), 'saving the name keeps it');

    // HR adds a Finance employee with a login: it approves payroll at once
    [$code] = http('POST', "$base/employees", http_build_query(['_csrf' => $hrCsrf, 'code' => 'LR-NEW', 'first_name' => 'New', 'last_name' => 'Accountant', 'status' => 'active', 'department_id' => $fin, 'username' => 'lr.new', 'password' => 'lrnewpass1', 'role' => 'admin']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $new = (int) DB::val("SELECT id FROM employees WHERE code = 'LR-NEW'");
    assert_eq(['role' => 'finance', 'permissions' => 'payroll_approve'], $login($new));
    assert_true(Auth::can('payroll_approve', DB::one('SELECT * FROM users WHERE employee_id = ?', [$new])));
    $newLogin = web_login($base, 'lr.new', 'lrnewpass1');
    assert_eq(200, http('GET', "$base/payroll", '', 'text/plain', [$newLogin])[0], 'they open Payroll to approve it');
    // the admin adds an HR employee: "From their department" is the default
    [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$admin]);
    assert_true((bool) preg_match('/<option value="dept" selected/', $page), 'from the department by default');
    assert_true(str_contains($page, 'data-login="HR — '), 'the form says what each department gives');
    http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => 'LR-HR2', 'first_name' => 'New', 'last_name' => 'Recruiter', 'status' => 'active', 'department_id' => $hrd, 'username' => 'lr.hr2', 'password' => 'lrhr2pass', 'role' => 'dept']), 'application/x-www-form-urlencoded', [$admin]);
    $hr2 = (int) DB::val("SELECT id FROM employees WHERE code = 'LR-HR2'");
    assert_eq('hr', $login($hr2)['role']);
    assert_eq($hrDefaults, $pages($hr2), 'HR logins open the HR pages');
    // …and the admin can still choose another role for one person
    http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => 'LR-HR3', 'first_name' => 'Hr', 'last_name' => 'Trainee', 'status' => 'active', 'department_id' => $hrd, 'username' => 'lr.hr3', 'password' => 'lrhr3pass', 'role' => 'employee']), 'application/x-www-form-urlencoded', [$admin]);
    assert_eq(['role' => 'employee', 'permissions' => null], $login((int) DB::val("SELECT id FROM employees WHERE code = 'LR-HR3'")));

    // a login made later from the Access tab gets the department's pages too
    $later = $mk('LR-LATER', $fin);
    http('POST', "$base/employees/$later/account", http_build_query(['_csrf' => $hrCsrf, 'username' => 'lr.later', 'password' => 'lrlater12']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(['role' => 'finance', 'permissions' => 'payroll_approve'], $login($later));

    // moving to another department moves the pages: into HR, then to Legal (which gives none: back to an employee login)
    $move = static function (int $emp, ?int $dept, string $as) use ($base, $hrCsrf) {
        $e = DB::one('SELECT * FROM employees WHERE id = ?', [$emp]);
        $form = ['_csrf' => $hrCsrf, 'code' => $e['code'], 'first_name' => $e['first_name'], 'last_name' => $e['last_name'], 'status' => 'active', 'hire_date' => $e['hire_date'], 'department_id' => $dept];
        return http('POST', "$base/employees/$emp", http_build_query($form), 'application/x-www-form-urlencoded', [$as]);
    };
    $move($new, $hrd, $hr);
    assert_eq($hrDefaults, $pages($new));
    assert_eq('hr', $login($new)['role']);
    $move($new, $legal, $hr);
    assert_eq(['role' => 'employee', 'permissions' => ''], $login($new));
    assert_eq([], $pages($new), 'only their own pages');
    // HR cannot give their own login pages by moving themselves
    $move($hrEmp, $fin, $hr);
    assert_eq(['role' => 'hr', 'permissions' => 'employees,organization'], $login($hrEmp), 'their own login is unchanged');
    $move($hrEmp, $hrd, $hr);

    // Access tab: a login that differs from its department gets a button to match it
    [, $page] = http('GET', "$base/employees/$hrEmp?tab=access", '', 'text/plain', [$admin]);
    assert_true(str_contains($page, "/employees/$hrEmp/login-from-department"), 'the button is there');
    http('POST', "$base/employees/$hrEmp/login-from-department", http_build_query(['_csrf' => $hrCsrf]), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(['role' => 'hr', 'permissions' => 'employees,organization'], $login($hrEmp), 'not for their own login');
    http('POST', "$base/employees/$hrEmp/login-from-department", http_build_query(['_csrf' => $csrf]), 'application/x-www-form-urlencoded', [$admin]);
    assert_eq($hrDefaults, $pages($hrEmp), 'the admin can');
    [, $page] = http('GET', "$base/employees/$hrEmp?tab=access", '', 'text/plain', [$admin]);
    assert_true(!str_contains($page, "/employees/$hrEmp/login-from-department"), 'gone once it matches');

    // signing up stays an employee login whatever the department
    $signUp = DB::insert('employees', ['code' => 'LR-REG', 'first_name' => 'Reg', 'last_name' => 'Fin', 'hire_date' => '2024-01-01', 'department_id' => $fin, 'national_id' => '29101010101011']);
    $was = Settings::get('allow_registration');
    Settings::set('allow_registration', '1');
    assert_true(Registration::register('LR-REG', '29101010101011', 'lrregpass', 'lrregpass')['ok']);
    Settings::set('allow_registration', (string) $was);
    assert_eq('employee', $login($signUp)['role']);
});

test('web: HR sets each email\'s mode, time and recipients, then sends or drops the ones waiting for approval', function () use ($base) {
    DB::insert('users', ['username' => 'mail.hr', 'password_hash' => password_hash('mailhr123', PASSWORD_DEFAULT), 'role' => 'hr']);
    DB::insert('users', ['username' => 'mail.emp', 'password_hash' => password_hash('mailemp12', PASSWORD_DEFAULT), 'role' => 'employee']);
    $hr = web_login($base, 'mail.hr', 'mailhr123');
    [$code, $page] = http('GET', "$base/settings/emails", '', 'text/plain', [$hr]);
    assert_eq(200, $code);
    $fields = form_fields($page, '/settings/emails');
    assert_true(array_key_exists('mode[payslip]', $fields) && array_key_exists('time[absent]', $fields), 'every type is on the form');
    assert_true(!str_contains($page, 'name="mode[approval]"') || !preg_match('/name="mode\[approval\]".*?value="approve"/s', substr($page, strpos($page, 'name="mode[approval]"'), 400)), 'approval emails: no HR approval');
    $form = ['_csrf' => $fields['_csrf'],
        'mode' => ['payslip' => 'approve', 'absent' => 'auto', 'late' => 'off', 'monthly' => 'auto', 'decision' => 'auto', 'team_day' => 'auto', 'approval' => 'approve'],
        'time' => ['payslip' => '16:00', 'absent' => '09:30', 'late' => 'nonsense', 'monthly' => '', 'decision' => '', 'team_day' => '', 'approval' => ''],
        'to' => ['payslip' => ['employee', 'hr'], 'absent' => ['team_leader', 'hr', 'boss'], 'late' => ['employee'], 'monthly' => ['employee'], 'decision' => ['employee'], 'team_day' => ['employee']]];
    assert_eq(302, http('POST', "$base/settings/emails", http_build_query($form), 'application/x-www-form-urlencoded', [$hr])[0]);
    Settings::flush();
    assert_eq(['approve', '16:00', ['employee', 'hr']], [EmailTypes::mode('payslip'), EmailTypes::time('payslip'), EmailTypes::to('payslip')]);
    assert_eq(['auto', '09:30', ['team_leader', 'hr']], [EmailTypes::mode('absent'), EmailTypes::time('absent'), EmailTypes::to('absent')]);
    assert_eq(['off', '08:00'], [EmailTypes::mode('late'), EmailTypes::time('late')], 'a wrong time falls back to the default');
    assert_eq('08:00', EmailTypes::time('monthly'));
    assert_eq('auto', EmailTypes::mode('approval'));

    // two payslip emails wait for approval: HR unticks one and sends the other
    $mk = static fn (string $to) => DB::insert('email_queue', ['to_email' => $to, 'to_name' => $to, 'subject' => "Payslip for $to", 'body_html' => "<p>Hello <b>$to</b></p>",
        'body_text' => 'Hello', 'kind' => 'payslip', 'status' => 'held', 'created_at' => now()]);
    $one = $mk('web.one@test.co');
    $two = $mk('web.two@test.co');
    [, $page] = http('GET', "$base/settings/emails", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Emails waiting for your approval') && str_contains($page, 'web.one@test.co') && str_contains($page, 'go out at 4:00 PM'));
    [, $email] = http('GET', "$base/settings/email", '', 'text/plain', [$hr]);
    assert_true(str_contains($email, 'Waiting for approval'), 'the log says so');
    [$code, $preview, $headers] = http('GET', "$base/settings/emails/$one", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($preview, '<b>web.one@test.co</b>'), 'HR can look at it first');
    assert_true((bool) preg_grep('/^Content-Security-Policy:.*sandbox/i', $headers), 'shown sandboxed');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    assert_eq(302, http('POST', "$base/settings/emails/held", http_build_query(['_csrf' => $m[1], 'action' => 'send', 'ids' => [$one]]), 'application/x-www-form-urlencoded', [$hr])[0]);
    assert_eq(['pending', 'held'], [DB::val('SELECT status FROM email_queue WHERE id = ?', [$one]), DB::val('SELECT status FROM email_queue WHERE id = ?', [$two])]);
    assert_eq('16:00', substr((string) DB::val('SELECT send_after FROM email_queue WHERE id = ?', [$one]), 11, 5), 'it goes out at the payslip time');
    http('POST', "$base/settings/emails/held", http_build_query(['_csrf' => $m[1], 'action' => 'discard', 'ids' => [$two]]), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq('discarded', DB::val('SELECT status FROM email_queue WHERE id = ?', [$two]));

    // an employee login can't see, approve or read them
    $emp = web_login($base, 'mail.emp', 'mailemp12');
    assert_eq(403, http('GET', "$base/settings/emails", '', 'text/plain', [$emp])[0]);
    assert_eq(403, http('GET', "$base/settings/emails/$one", '', 'text/plain', [$emp])[0]);
    DB::run('DELETE FROM email_queue WHERE id IN (?, ?)', [$one, $two]);
    Settings::set('mail_next_due', '');
    foreach (['payslip', 'absent', 'late', 'monthly'] as $type) {
        DB::run('DELETE FROM settings WHERE `key` IN (?, ?, ?)', ["mail_{$type}_mode", "mail_{$type}_time", "mail_{$type}_to"]);
    }
    Settings::flush();
});

test('usernames: a new login is the employee code, else their fingerprint number', function () {
    $id = DB::insert('employees', ['code' => 'UN-1', 'first_name' => 'User', 'last_name' => 'Name', 'hire_date' => '2024-01-01', 'device_pin' => 'Q8']);
    $emp = DB::one('SELECT id, code, device_pin FROM employees WHERE id = ?', [$id]);
    assert_eq('UN-1', Username::forEmployee($emp));
    assert_true(Username::valid('Q8', $emp) && Username::valid('30', ['code' => '30']), 'their own short number or code is allowed');
    assert_true(!Username::valid('Q8') && !Username::valid('Q9', $emp), 'other short names are not');
    assert_true(!Username::valid('two words', $emp) && Username::valid('ahmed.ali'));
    $mk = static fn (string $u) => DB::insert('users', ['username' => $u, 'password_hash' => 'x', 'role' => 'employee']);
    $a = $mk('UN-1');
    assert_eq('Q8', Username::forEmployee($emp), 'the code is taken: the fingerprint number');
    assert_eq('UN-1', Username::forEmployee($emp, $a), 'the login that has it keeps it');
    $b = $mk('Q8');
    assert_eq('UN-1-Q8', Username::forEmployee($emp));
    $c = $mk('UN-1-Q8');
    assert_eq("emp$id", Username::forEmployee($emp));
    $d = $mk("emp$id");
    assert_eq("emp$id-2", Username::forEmployee($emp));
    DB::run('DELETE FROM users WHERE id IN (?, ?, ?, ?)', [$a, $b, $c, $d]);
    $noPin = DB::insert('employees', ['code' => 'UN-2', 'first_name' => 'No', 'last_name' => 'Pin', 'hire_date' => '2024-01-01']);
    assert_eq('UN-2', Username::forEmployee(DB::one('SELECT id, code, device_pin FROM employees WHERE id = ?', [$noPin])), 'no fingerprint number yet: the code');
});

test('usernames: the admin turns old number logins into employee codes, also when two swap names', function () {
    $mk = static function (string $code, ?string $username): int {
        $id = DB::insert('employees', ['code' => $code, 'first_name' => 'Swap', 'last_name' => 'Name', 'hire_date' => '2024-01-01']);
        DB::insert('users', ['username' => $username ?? "emp$id", 'password_hash' => 'x', 'role' => 'employee', 'employee_id' => $id]);
        return $id;
    };
    $ids = [$mk('770001', '770002'), $mk('770002', '770001'), $mk('770003', null), $mk('770004', 'typed.swap'), $mk('770005', '770006'), $mk('770007', '770008')];
    $taken = DB::insert('users', ['username' => '770005', 'password_hash' => 'x', 'role' => 'employee']);   // a login that stays has this name
    $name = static fn (int $id) => DB::val('SELECT username FROM users WHERE employee_id = ?', [$id]);
    $others = count(array_diff_key(Username::notCodes(), array_flip(array_column(DB::all('SELECT id FROM users WHERE employee_id IN (' . DB::in($ids) . ')', $ids), 'id'))));
    assert_eq($others + 4, count(Username::notCodes()));
    assert_eq($others + 4, Username::useCodes());
    assert_eq(['770001', '770002', '770003', 'typed.swap', '770006', '770007'], array_map($name, $ids));
    assert_eq([], Username::notCodes());
    DB::run('DELETE FROM users WHERE id = ? OR employee_id IN (' . DB::in($ids) . ')', [$taken, ...$ids]);
    DB::run('DELETE FROM employees WHERE id IN (' . DB::in($ids) . ')', $ids);
});

test('web: a login made with only a password is named after the employee code (new employee, Access tab, Users page)', function () use ($base) {
    DB::insert('users', ['username' => 'un.hr', 'password_hash' => password_hash('unhr12345', PASSWORD_DEFAULT), 'role' => 'hr']);
    DB::insert('users', ['username' => 'un.admin', 'password_hash' => password_hash('unadmin12', PASSWORD_DEFAULT), 'role' => 'admin']);
    $hr = web_login($base, 'un.hr', 'unhr12345');
    [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$hr]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $csrf = $m[1];
    assert_true(!preg_match('/name="username"[^>]*required/', $page), 'the username can stay empty');

    // a new employee with a password and no username
    [$code] = http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => 'UN-NEW', 'first_name' => 'Pin', 'last_name' => 'Login', 'status' => 'active', 'device_pin' => '8804', 'password' => 'unnew1234']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $new = (int) DB::val("SELECT id FROM employees WHERE code = 'UN-NEW'");
    assert_eq('UN-NEW', DB::val('SELECT username FROM users WHERE employee_id = ?', [$new]));
    $login = web_login($base, 'UN-NEW', 'unnew1234');
    assert_eq(200, http('GET', "$base/me", '', 'text/plain', [$login])[0], 'they sign in with their code');
    // code 08: the username and the number on the terminals, nothing else typed
    [$code] = http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => '08', 'first_name' => 'Code', 'last_name' => 'Eight', 'status' => 'active', 'password' => 'eight12345']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(302, $code);
    $eight = DB::one("SELECT e.id, e.device_pin, u.username FROM employees e JOIN users u ON u.employee_id = e.id WHERE e.code = '08'");
    assert_eq(['08', '08'], [$eight['device_pin'], $eight['username']]);
    assert_eq(200, http('GET', "$base/me", '', 'text/plain', [web_login($base, '08', 'eight12345')])[0]);
    // a terminal has someone else under that number: HR is told, and the number is not taken
    $dev = DB::insert('devices', ['serial_number' => 'UN-DEV', 'name' => 'Names', 'mode' => 'push', 'approved' => 0]);
    DB::insert('device_users', ['device_id' => $dev, 'pin' => '07', 'name' => 'Somebody Else', 'updated_at' => now()]);
    http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => '07', 'first_name' => 'Code', 'last_name' => 'Seven', 'status' => 'active']), 'application/x-www-form-urlencoded', [$hr]);
    $seven = DB::one("SELECT id, device_pin FROM employees WHERE code = '07'");
    assert_true(!in_array($seven['device_pin'], [null, '', '07'], true));
    assert_true(str_contains(http('GET', "$base/employees/{$seven['id']}", '', 'text/plain', [$hr])[1], 'Number 07 is not linked to them'), 'HR is told');
    DB::run('DELETE FROM employees WHERE id = ?', [$seven['id']]);
    DB::run('DELETE FROM devices WHERE id = ?', [$dev]);
    // the code changes: the login and the unused number follow it
    $form = ['_csrf' => $csrf, 'code' => '09', 'first_name' => 'Code', 'last_name' => 'Eight', 'status' => 'active', 'device_pin' => '08'];
    assert_eq(302, http('POST', "$base/employees/{$eight['id']}", http_build_query($form), 'application/x-www-form-urlencoded', [$hr])[0]);
    $row = static fn () => array_values(DB::one('SELECT e.code, e.device_pin, u.username FROM employees e JOIN users u ON u.employee_id = e.id WHERE e.id = ?', [$eight['id']]));
    assert_eq(['09', '09', '09'], $row());
    DB::update('users', ['role' => 'finance', 'permissions' => 'payroll'], 'employee_id = ?', [$eight['id']]);
    http('POST', "$base/employees/{$eight['id']}", http_build_query(['code' => '010', 'device_pin' => '09'] + $form), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(['010', '010', '09'], $row(), 'an office login: only the admin changes it');
    DB::run('DELETE FROM employees WHERE id = ?', [$eight['id']]);
    // a typed username still wins, and a short one that isn't their number is refused
    http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => 'UN-TYPED', 'first_name' => 'Typed', 'last_name' => 'Name', 'status' => 'active', 'device_pin' => '8805', 'username' => 'typed.name', 'password' => 'untyped12']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq('typed.name', DB::val("SELECT u.username FROM users u JOIN employees e ON e.id = u.employee_id WHERE e.code = 'UN-TYPED'"));
    http('POST', "$base/employees", http_build_query(['_csrf' => $csrf, 'code' => 'UN-SHORT', 'first_name' => 'Short', 'last_name' => 'Name', 'status' => 'active', 'device_pin' => '8806', 'username' => '77', 'password' => 'unshort12']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq(null, DB::val("SELECT id FROM employees WHERE code = 'UN-SHORT'"), 'not saved');

    // the Access tab of an employee without a login: the box shows the number, a password is enough
    $acc = DB::insert('employees', ['code' => 'UN-ACC', 'first_name' => 'Access', 'last_name' => 'Tab', 'hire_date' => '2024-01-01', 'device_pin' => 'Q9']);
    [, $page] = http('GET', "$base/employees/$acc?tab=access", '', 'text/plain', [$hr]);
    assert_true((bool) preg_match('/name="username" value="UN-ACC"/', $page), 'the code is filled in');
    http('POST', "$base/employees/$acc/account", http_build_query(['_csrf' => $csrf, 'username' => '', 'password' => 'unacc1234']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq('UN-ACC', DB::val('SELECT username FROM users WHERE employee_id = ?', [$acc]));
    // changing the password later keeps the name
    http('POST', "$base/employees/$acc/account", http_build_query(['_csrf' => $csrf, 'username' => '', 'password' => 'unacc5678']), 'application/x-www-form-urlencoded', [$hr]);
    assert_eq('UN-ACC', DB::val('SELECT username FROM users WHERE employee_id = ?', [$acc]));

    // the admin's Users page: pick the employee, leave the username empty
    $admin = web_login($base, 'un.admin', 'unadmin12');
    [, $page] = http('GET', "$base/users", '', 'text/plain', [$admin]);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $viaUsers = DB::insert('employees', ['code' => 'UN-USR', 'first_name' => 'Users', 'last_name' => 'Page', 'hire_date' => '2024-01-01', 'device_pin' => '8807']);
    assert_eq(302, http('POST', "$base/users", http_build_query(['_csrf' => $m[1], 'username' => '', 'password' => 'unusers12', 'role' => 'employee', 'employee_id' => $viaUsers, 'active' => '1']), 'application/x-www-form-urlencoded', [$admin])[0]);
    assert_eq('UN-USR', DB::val('SELECT username FROM users WHERE employee_id = ?', [$viaUsers]));
    // with no employee there is no number: a username is needed
    $before = (int) DB::val('SELECT COUNT(*) FROM users');
    http('POST', "$base/users", http_build_query(['_csrf' => $m[1], 'username' => '', 'password' => 'unusers12', 'role' => 'hr', 'employee_id' => '']), 'application/x-www-form-urlencoded', [$admin]);
    assert_eq($before, (int) DB::val('SELECT COUNT(*) FROM users'));
});

test('web: complaints and private requests are a chat between the employee and HR that only the admin and the CEO can also read', function () use ($base) {
    $old = Settings::get('ceo_id');
    $pw = static fn (string $p) => password_hash($p, PASSWORD_DEFAULT);
    $emp = DB::insert('employees', ['code' => 'CQ-EMP', 'first_name' => 'Cara', 'last_name' => 'Quill', 'hire_date' => '2024-01-01']);
    $lead = DB::insert('employees', ['code' => 'CQ-LEAD', 'first_name' => 'Lee', 'last_name' => 'Lead', 'hire_date' => '2024-01-01']);
    $ceo = DB::insert('employees', ['code' => 'CQ-CEO', 'first_name' => 'Chief', 'last_name' => 'Exec', 'hire_date' => '2024-01-01']);
    $other = DB::insert('employees', ['code' => 'CQ-OTHER', 'first_name' => 'Otto', 'last_name' => 'Other', 'hire_date' => '2024-01-01']);
    $team = DB::insert('teams', ['name' => 'CQ team', 'team_leader_id' => $lead]);
    DB::update('employees', ['team_id' => $team], 'id IN (?, ?)', [$emp, $lead]);
    $u = [
        'emp' => DB::insert('users', ['username' => 'cq.emp', 'password_hash' => $pw('cqemp1234'), 'role' => 'employee', 'employee_id' => $emp]),
        'hr' => DB::insert('users', ['username' => 'cq.hr', 'password_hash' => $pw('cqhr12345'), 'role' => 'hr',
            'employee_id' => DB::insert('employees', ['code' => 'CQ-HR', 'first_name' => 'Hana', 'last_name' => 'Hr', 'hire_date' => '2024-01-01'])]),
        'hr2' => DB::insert('users', ['username' => 'cq.hr2', 'password_hash' => $pw('cqhr21234'), 'role' => 'hr']),
        'hrx' => DB::insert('users', ['username' => 'cq.hrx', 'password_hash' => $pw('cqhrx1234'), 'role' => 'hr', 'permissions' => 'employees,requests']),
        'admin' => DB::insert('users', ['username' => 'cq.admin', 'password_hash' => $pw('cqadmin12'), 'role' => 'admin']),
        'lead' => DB::insert('users', ['username' => 'cq.lead', 'password_hash' => $pw('cqlead123'), 'role' => 'employee', 'employee_id' => $lead]),
        'ceo' => DB::insert('users', ['username' => 'cq.ceo', 'password_hash' => $pw('cqceo1234'), 'role' => 'employee', 'employee_id' => $ceo]),
        'other' => DB::insert('users', ['username' => 'cq.other', 'password_hash' => $pw('cqother12'), 'role' => 'employee', 'employee_id' => $other]),
    ];
    Settings::set('ceo_id', (string) $ceo);
    try {
        $s = [];
        foreach (['emp' => 'cqemp1234', 'hr' => 'cqhr12345', 'hrx' => 'cqhrx1234', 'admin' => 'cqadmin12', 'lead' => 'cqlead123', 'ceo' => 'cqceo1234', 'other' => 'cqother12'] as $k => $p) {
            $s[$k] = web_login($base, "cq.$k", $p);
        }
        $get = static fn (string $who, string $path) => http('GET', $base . $path, '', 'text/plain', [$s[$who]]);
        $csrf = static function (string $who) use ($get): string {
            preg_match('/name="_csrf" value="([^"]+)"/', $get($who, '/notifications')[1], $m);
            return $m[1];
        };
        $post = static fn (string $who, string $path, array $form) => http('POST', $base . $path, http_build_query(['_csrf' => $csrf($who)] + $form), 'application/x-www-form-urlencoded', [$s[$who]]);
        $main = static fn (string $html) => substr($html, (int) strpos($html, '<main')); // the page without the bell
        $notices = static fn (string $who, string $kind) => (int) DB::val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = ?', [$u[$who], $kind]);

        // the employee writes a private request
        [$code, $page] = $get('emp', '/me/complaints');
        assert_true($code === 200 && str_contains($page, 'name="subject"') && str_contains($page, 'Only HR, the admin and the CEO'), 'the form, and who reads it');
        assert_true(str_contains($get('emp', '/notifications')[1], 'href="/me/complaints"'), 'in the menu');
        [$code, , $headers] = $post('emp', '/me/complaints', ['kind' => 'request', 'subject' => 'Change of shift', 'body' => "My mother is ill.\nCan I start at 10?"]);
        $id = (int) DB::val("SELECT id FROM complaints WHERE employee_id = ? AND subject = 'Change of shift'", [$emp]);
        assert_true($code === 302 && $id > 0 && (bool) preg_grep("#^Location: /me/complaints/$id#", $headers), 'sent, and they see the chat');
        assert_eq(['request', 'open', 1, 0], array_values(DB::one('SELECT kind, status, hr_unread, employee_unread FROM complaints WHERE id = ?', [$id])));
        assert_eq([1, 1, 1, 1], [$notices('hr', 'complaint_new'), $notices('ceo', 'complaint_new'), $notices('admin', 'complaint_new'), (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND kind = 'complaint_new'", [$u['hr2']])], 'HR, the admin and the CEO hear of it');
        assert_eq([0, 0, 0, 0], [$notices('hrx', 'complaint_new'), $notices('lead', 'complaint_new'), $notices('other', 'complaint_new'), $notices('emp', 'complaint_new')], 'nobody else does');
        $post('emp', '/me/complaints', ['kind' => 'complaint', 'subject' => '   ', 'body' => 'x']);
        $post('emp', '/me/complaints', ['kind' => 'gossip', 'subject' => 'Bad kind', 'body' => 'x']);
        assert_eq(1, (int) DB::val('SELECT COUNT(*) FROM complaints WHERE employee_id = ?', [$emp]), 'no subject or a wrong kind: nothing is sent');
        assert_throws(static fn () => Complaint::open(DB::one('SELECT * FROM users WHERE id = ?', [$u['emp']]), 'complaint', 'Too long', str_repeat('a', Complaint::MAX_BODY + 1)), \DomainException::class);

        // who can read it
        foreach (['hrx', 'lead', 'other', 'emp'] as $who) {
            assert_eq(403, $get($who, '/complaints')[0], "$who: not the HR list");
            assert_eq(403, $get($who, "/complaints/$id")[0], "$who: not through HR");
        }
        foreach (['hrx', 'lead', 'other'] as $who) {
            [$code, $page] = $get($who, "/me/complaints/$id");
            assert_true(in_array($code, [403, 404], true) && !str_contains($page, 'My mother is ill'), "$who: not as the employee");
            assert_true(!str_contains($get($who, '/notifications')[1], 'href="/complaints"'), "$who: no menu link");
        }
        assert_true(in_array($post('other', "/me/complaints/$id", ['body' => 'Sneaky'])[0], [403, 404], true));
        assert_true(in_array($post('lead', "/complaints/$id", ['body' => 'Sneaky'])[0], [403, 404], true));
        assert_eq(1, (int) DB::val('SELECT COUNT(*) FROM complaint_messages WHERE complaint_id = ?', [$id]), 'they cannot write to it');

        // the CEO reads it first: it stays new for HR
        [$code, $page] = $get('ceo', '/complaints');
        assert_true($code === 200 && str_contains($main($page), 'Change of shift'), 'the CEO sees the list');
        assert_true(str_contains($get('ceo', '/notifications')[1], 'href="/complaints"'), 'and the menu link');
        [$code, $page] = $get('ceo', "/complaints/$id");
        assert_true($code === 200 && str_contains($page, 'My mother is ill.'));
        assert_eq(1, (int) DB::val('SELECT hr_unread FROM complaints WHERE id = ?', [$id]));
        // HR opens it, answers it and becomes the one who handles it
        [$code, $page] = $get('hr', '/complaints');
        assert_true($code === 200 && str_contains($main($page), 'Change of shift') && str_contains($page, 'row-new'), 'new for HR');
        assert_true(str_contains($get('hr', '/notifications')[1], 'href="/complaints"'), 'HR has the menu link');
        assert_eq(200, $get('hr', "/complaints/$id")[0]);
        assert_eq(0, (int) DB::val('SELECT hr_unread FROM complaints WHERE id = ?', [$id]), 'read by HR');
        assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND url = ? AND read_at IS NOT NULL", [$u['hr'], "/complaints/$id"]), 'its bell notice is read');
        assert_eq(302, $post('hr', "/complaints/$id", ['body' => 'Yes, from Sunday.'])[0]);
        assert_eq([$u['hr'], 1], array_map('intval', array_values(DB::one('SELECT handler_id, employee_unread FROM complaints WHERE id = ?', [$id]))));
        assert_eq(1, $notices('emp', 'complaint_reply'));
        // the employee reads the answer
        [$code, $page] = $get('emp', "/me/complaints/$id");
        assert_true($code === 200 && str_contains($page, 'Yes, from Sunday.') && str_contains($page, 'My mother is ill.'));
        assert_eq(0, (int) DB::val('SELECT employee_unread FROM complaints WHERE id = ?', [$id]));
        // the CEO writes too: the employee sees it came from the CEO, HR still handles it
        $post('ceo', "/complaints/$id", ['body' => 'Take care of your mother.']);
        assert_eq(['ceo', $u['hr']], [DB::val('SELECT side FROM complaint_messages WHERE complaint_id = ? ORDER BY id DESC LIMIT 1', [$id]), (int) DB::val('SELECT handler_id FROM complaints WHERE id = ?', [$id])]);
        assert_true(str_contains((string) DB::val("SELECT data FROM notifications WHERE user_id = ? AND kind = 'complaint_reply' ORDER BY id DESC LIMIT 1", [$u['emp']]), '"ceo"'));
        [, $page] = $get('emp', "/me/complaints/$id");
        assert_true(str_contains($page, 'Take care of your mother.') && str_contains($page, 'chat-ceo'), 'the CEO\'s message stands out');

        // HR closes it; the employee writing again reopens it and tells only the HR person who handles it
        assert_eq(302, $post('hr', "/complaints/$id/close", [])[0]);
        assert_eq('closed', DB::val('SELECT status FROM complaints WHERE id = ?', [$id]));
        assert_eq(1, $notices('emp', 'complaint_closed'));
        [, $page] = $get('hr', '/complaints');
        assert_true(!str_contains($main($page), 'Change of shift'), 'gone from the ongoing tab');
        assert_true(str_contains($main($get('hr', '/complaints?status=closed')[1]), 'Change of shift'), 'in the closed tab');
        $hr2Before = (int) DB::val('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$u['hr2']]);
        $post('emp', "/me/complaints/$id", ['body' => 'Thank you. One more thing.']);
        assert_eq(['open', 1], [DB::val('SELECT status FROM complaints WHERE id = ?', [$id]), (int) DB::val('SELECT hr_unread FROM complaints WHERE id = ?', [$id])]);
        assert_eq(1, $notices('hr', 'complaint_message'));
        assert_eq($hr2Before, (int) DB::val('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$u['hr2']]), 'the other HR people are not disturbed');
        $post('hr', "/complaints/$id/close", []);
        $post('hr', "/complaints/$id/reopen", []);
        assert_eq('open', DB::val('SELECT status FROM complaints WHERE id = ?', [$id]));
        assert_eq(4, (int) DB::val('SELECT COUNT(*) FROM complaint_messages WHERE complaint_id = ?', [$id]), 'the employee, HR, the CEO, the employee again');
        // the system admin sees them all and can answer like HR
        [$code, $page] = $get('admin', '/complaints');
        assert_true($code === 200 && str_contains($main($page), 'Change of shift'), 'the admin sees the list');
        assert_true(str_contains($page, 'href="/complaints"'), 'and the menu link');
        [$code, $page] = $get('admin', "/complaints/$id");
        assert_true($code === 200 && str_contains($page, 'My mother is ill.') && str_contains($page, 'Thank you. One more thing.'));
        assert_eq(302, $post('admin', "/complaints/$id", ['body' => 'Noted by the admin.'])[0]);
        assert_eq(['hr', $u['hr'], 5], [DB::val('SELECT side FROM complaint_messages WHERE complaint_id = ? ORDER BY id DESC LIMIT 1', [$id]), (int) DB::val('SELECT handler_id FROM complaints WHERE id = ?', [$id]), (int) DB::val('SELECT COUNT(*) FROM complaint_messages WHERE complaint_id = ?', [$id])], 'HR still handles it');
        assert_true(str_contains($get('emp', "/me/complaints/$id")[1], 'Noted by the admin.'), 'the employee reads it');
        // the employee only ever sees their own
        $mine = Complaint::open(DB::one('SELECT * FROM users WHERE id = ?', [$u['other']]), 'complaint', 'Noise', 'The office is loud.');
        assert_true(!str_contains($get('emp', '/me/complaints')[1], 'Noise'));
        assert_eq(404, $get('emp', "/me/complaints/$mine")[0]);
        // the CEO's own complaint opens as theirs, not as the CEO's
        assert_eq(2, $notices('ceo', 'complaint_new'), 'the CEO hears of the other one too');
        // HR and the CEO receive complaints: they have no My complaints page and cannot send one
        $before = (int) DB::val('SELECT COUNT(*) FROM complaints');
        foreach (['ceo', 'hr'] as $who) {
            assert_true(!str_contains($get($who, '/notifications')[1], 'href="/me/complaints"'), "$who: not in the menu");
            [$code, , $headers] = $get($who, '/me/complaints');
            assert_true($code === 302 && (bool) preg_grep('#^Location: /complaints$#', $headers), "$who: sent to Complaints and requests");
            $post($who, '/me/complaints', ['kind' => 'request', 'subject' => 'My own', 'body' => 'Hello HR']);
        }
        assert_eq($before, (int) DB::val('SELECT COUNT(*) FROM complaints'), 'nothing was sent');
        assert_throws(static fn () => Complaint::open(DB::one('SELECT * FROM users WHERE id = ?', [$u['ceo']]), 'request', 'My own', 'Hello HR'), \DomainException::class);
    } finally {
        Settings::set('ceo_id', (string) $old);
    }
});

test('absent days: counted from the first punch in the system, and leave days are not absences', function () {
    $year = (int) date('Y') - 1;
    $pdo = DB::pdo();
    $pdo->beginTransaction();
    try {
        DB::run('DELETE FROM attendance_logs');
        DB::run('DELETE FROM holidays');
        $shift = DB::insert('shifts', ['name' => 'Every day AB', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 15, 'weekend_days' => '']);
        $worker = DB::insert('employees', ['code' => 'AB-1', 'first_name' => 'Ab', 'last_name' => 'Worker', 'hire_date' => '2020-01-01', 'shift_id' => $shift]);
        $never = DB::insert('employees', ['code' => 'AB-2', 'first_name' => 'Ab', 'last_name' => 'Never', 'hire_date' => '2020-01-01', 'shift_id' => $shift]);
        $type = (int) DB::val('SELECT id FROM leave_types ORDER BY id LIMIT 1');
        DB::insert('leave_requests', ['employee_id' => $worker, 'leave_type_id' => $type, 'start_date' => "$year-12-20", 'end_date' => "$year-12-20", 'days' => 1, 'status' => 'approved']);
        for ($d = 1; $d <= 31; $d++) {
            if (in_array($d, [10, 11, 12, 20], true)) {
                continue;
            }
            $date = sprintf('%d-12-%02d', $year, $d);
            DB::insert('attendance_logs', ['employee_id' => $worker, 'punch_time' => "$date 08:55:00", 'source' => 'manual']);
            DB::insert('attendance_logs', ['employee_id' => $worker, 'punch_time' => "$date 17:05:00", 'source' => 'manual']);
        }
        assert_eq([$worker => 3, $never => 31], LeaveService::absences([$worker, $never], $year), 'only from 1 December, when the first punch came; the leave day is not one');
        assert_eq([$worker => 0, $never => 0], LeaveService::absences([$worker, $never], $year - 1), 'before the first punch: none');
        DB::run('DELETE FROM attendance_logs');
        assert_eq([$worker => 0], LeaveService::absences([$worker], $year), 'no punches at all: none');
    } finally {
        $pdo->rollBack();
    }
});

test('web: leave balances end with the absent days', function () use ($base) {
    DB::insert('users', ['username' => 'ab.hr', 'password_hash' => password_hash('abhr12345', PASSWORD_DEFAULT), 'role' => 'hr']);
    $hr = web_login($base, 'ab.hr', 'abhr12345');
    [$code, $page] = http('GET', "$base/leaves/balances", '', 'text/plain', [$hr]);
    assert_true($code === 200 && str_contains($page, 'Absent days'), 'a column on the balances page');
    $emp = (int) DB::val("SELECT id FROM employees WHERE code = 'CQ-EMP'");
    [, $page] = http('GET', "$base/employees/$emp", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Absent days in ' . date('Y')), 'on the employee\'s leave tab');
    $me = web_login($base, 'cq.emp', 'cqemp1234');
    assert_true(str_contains(http('GET', "$base/me", '', 'text/plain', [$me])[1], 'Absent days in ' . date('Y')), 'on My day');
    assert_true(str_contains(http('GET', "$base/me/leaves", '', 'text/plain', [$me])[1], 'Absent days in ' . date('Y')), 'under My leaves');
});

test('leave balances: the total balance of 21 days is annual 14 + casual 7, shown first, each type with its own days', function () {
    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    $casual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Casual leave'");
    assert_eq([$annual, '14.0', '7.0'], [(int) DB::val('SELECT counts_from_id FROM leave_types WHERE id = ?', [$casual]),
        (string) DB::val('SELECT days_per_year FROM leave_types WHERE id = ?', [$annual]), (string) DB::val('SELECT days_per_year FROM leave_types WHERE id = ?', [$casual])], 'a new install: 14 + 7');
    assert_eq([$casual => $annual], LeaveService::sharedBalances(DB::all('SELECT * FROM leave_types')));
    $emp = DB::insert('employees', ['code' => 'SB-1', 'first_name' => 'Shared', 'last_name' => 'Balance', 'hire_date' => '2020-01-01']);
    $req = static fn (int $type, string $date, float $days, string $status) => DB::insert('leave_requests',
        ['employee_id' => $emp, 'leave_type_id' => $type, 'start_date' => $date, 'end_date' => $date, 'days' => $days, 'status' => $status]);
    $row = static function (array $balances, int $type): array {
        foreach ($balances as $b) {
            if ((int) $b['type']['id'] === $type) {
                return $b;
            }
        }
        throw new RuntimeException("no row for type $type");
    };
    $req($annual, '2025-02-02', 3, 'approved');
    $req($casual, '2025-03-02', 2, 'approved');
    $req($casual, '2025-04-06', 1, 'pending');
    $b = LeaveService::balances($emp, '2025-12-31');
    $a = $row($b, $annual);
    $c = $row($b, $casual);
    assert_eq([14.0, 3.0, 0.0, 11.0], [$a['entitled'], $a['used'], $a['pending'], $a['remaining']], 'annual: its own 14 days');
    assert_eq([7.0, 2.0, 1.0, 4.0, $annual], [$c['entitled'], $c['used'], $c['pending'], $c['remaining'], (int) $c['counts_from']['id']], 'casual: its own 7 days');
    assert_eq(['ids' => [$annual, $casual], 'names' => ['Annual leave', 'Casual leave'], 'entitled' => 21.0, 'used' => 5.0, 'pending' => 1.0, 'remaining' => 15.0], $a['pool'], 'the total: 21');
    assert_eq(null, $c['pool'], 'the total is on the first type only');
    assert_eq([$a['pool']], LeaveService::pools($b));
    assert_eq($b, LeaveService::balancesFor([$emp => '2020-01-01'], '2025-12-31')[$emp], 'many at once gives the same');
    assert_throws(static fn () => LeaveService::create($emp, $casual, '2025-06-01', '2025-06-30', null), \DomainException::class, 'Not enough Casual leave balance (4 days left)');

    // shown as: Total balance 21 · Annual 14 · Casual 7 · Sick · Unpaid
    $shown = array_map(static fn ($r) => $r['pool'] ? 'total' : $r['balance']['type']['name'] . ($r['part'] ? ' (part)' : ''), LeaveService::display($b));
    assert_eq(['total', 'Annual leave (part)', 'Casual leave (part)', 'Sick leave', 'Unpaid leave'], array_slice($shown, 0, 5));

    // each type stops at its own days; the total is what is left of both
    $req($annual, '2025-05-04', 11, 'approved');
    $b = LeaveService::balances($emp, '2025-12-31');
    assert_eq([0.0, 4.0, 4.0], [$row($b, $annual)['remaining'], $row($b, $casual)['remaining'], LeaveService::pools($b)[0]['remaining']]);
    assert_throws(static fn () => LeaveService::create($emp, $annual, '2025-06-01', '2025-06-01', null), \DomainException::class, 'Not enough Annual leave balance (0 days left)');

    // HR takes casual leave out of the total: the same days, no total
    DB::update('leave_types', ['counts_from_id' => null], 'id = ?', [$casual]);
    $b = LeaveService::balances($emp, '2025-12-31');
    assert_eq([0.0, 4.0, []], [$row($b, $annual)['remaining'], $row($b, $casual)['remaining'], LeaveService::pools($b)]);
    assert_eq(['Annual leave', 'Casual leave'], array_slice(array_map(static fn ($r) => $r['balance']['type']['name'], LeaveService::display($b)), 0, 2));
    DB::update('leave_types', ['counts_from_id' => $annual], 'id = ?', [$casual]);

    // one level only, and only types with days per year
    assert_eq([2 => 1], LeaveService::sharedBalances([
        ['id' => 1, 'days_per_year' => '14.0', 'counts_from_id' => null],
        ['id' => 2, 'days_per_year' => '7.0', 'counts_from_id' => 1],
        ['id' => 3, 'days_per_year' => '2.0', 'counts_from_id' => 2],   // part of a type that is itself a part
        ['id' => 4, 'days_per_year' => null, 'counts_from_id' => null],
        ['id' => 5, 'days_per_year' => '3.0', 'counts_from_id' => 4],   // part of an unlimited type
        ['id' => 6, 'days_per_year' => '3.0', 'counts_from_id' => 6],   // part of itself
        ['id' => 7, 'days_per_year' => null, 'counts_from_id' => 1],    // an unlimited part
    ]));
    DB::run('DELETE FROM leave_requests WHERE employee_id = ?', [$emp]);
});

test('upgrading: casual leave joins annual leave once, 21 + 6 becomes 14 + 7, and HR\'s choices stay', function () {
    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    $casual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Casual leave'");
    $days = static fn () => [DB::val('SELECT counts_from_id FROM leave_types WHERE id = ?', [$casual]),
        (string) DB::val('SELECT days_per_year FROM leave_types WHERE id = ?', [$annual]), (string) DB::val('SELECT days_per_year FROM leave_types WHERE id = ?', [$casual])];
    // from before v22: annual 21 and casual 6, each on its own
    DB::pdo()->exec('ALTER TABLE leave_types DROP COLUMN counts_from_id');
    DB::update('leave_types', ['days_per_year' => 21], 'id = ?', [$annual]);
    DB::update('leave_types', ['days_per_year' => 6], 'id = ?', [$casual]);
    Settings::set('schema_version', '21');
    Installer::migrate();
    minute_rules();
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
    assert_eq([$annual, '14.0', '7.0'], [(int) $days()[0], $days()[1], $days()[2]], 'linked, and the 21 days split 14 + 7');
    // from v22 (linked, 21 + 6)
    DB::update('leave_types', ['days_per_year' => 21], 'id = ?', [$annual]);
    DB::update('leave_types', ['days_per_year' => 6], 'id = ?', [$casual]);
    Settings::set('schema_version', '22');
    Installer::migrate();
    minute_rules();
    assert_eq(['14.0', '7.0'], [$days()[1], $days()[2]]);
    // HR's own numbers and HR's unlinking stay
    DB::update('leave_types', ['days_per_year' => 15], 'id = ?', [$annual]);
    DB::update('leave_types', ['days_per_year' => 6], 'id = ?', [$casual]);
    Settings::set('schema_version', '22');
    Installer::migrate();
    minute_rules();
    assert_eq(['15.0', '6.0'], [$days()[1], $days()[2]], 'other numbers are kept');
    DB::update('leave_types', ['counts_from_id' => null, 'days_per_year' => 6], 'id = ?', [$casual]);
    DB::update('leave_types', ['days_per_year' => 21], 'id = ?', [$annual]);
    Settings::set('schema_version', '21');
    Installer::migrate();
    minute_rules();
    assert_eq([null, '21.0', '6.0'], $days(), 'not linked again, and not split');
    DB::update('leave_types', ['days_per_year' => 14], 'id = ?', [$annual]);
    DB::update('leave_types', ['counts_from_id' => $annual, 'days_per_year' => 7], 'id = ?', [$casual]);
});

test('web: My leaves, My day, the employee page and the balances page show the total balance first; HR sets it on Leave types', function () use ($base) {
    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    $casual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Casual leave'");
    $emp = (int) DB::val("SELECT id FROM employees WHERE code = 'SB-1'");
    DB::insert('users', ['username' => 'sb.emp', 'password_hash' => password_hash('sbemp1234', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emp]);
    $me = web_login($base, 'sb.emp', 'sbemp1234');
    foreach (['/me/leaves', '/me'] as $path) {
        $page = http('GET', "$base$path", '', 'text/plain', [$me])[1];
        $total = strpos($page, 'Total balance');
        assert_true($total !== false && !str_contains($page, 'Annual leave + Casual leave'), "$path: the total row, named Total balance only");
        $at = static fn (string $name) => strpos($page, "</span> $name");
        assert_true($at('Annual leave') !== false && $total < $at('Annual leave') && $at('Annual leave') < $at('Casual leave') && $at('Casual leave') < $at('Sick leave'),
            "$path: total, annual, casual, then sick leave");
        assert_true(str_contains($page, 'Unlimited') && !str_contains($page, '∞'), "$path: unlimited in words");
    }
    $hr = web_login($base, 'hr.full', 'hrfull123');
    assert_true(str_contains(http('GET', "$base/employees/$emp?tab=leaves", '', 'text/plain', [$hr])[1], 'Total balance'), 'on the employee page');
    $page = http('GET', "$base/leaves/balances", '', 'text/plain', [$hr])[1];
    assert_true(strpos($page, 'Total balance') !== false && strpos($page, 'Total balance') < strpos($page, 'Annual leave</th>'), 'the first column on the balances page');

    // the Leave types page: HR takes casual leave out of the total, then puts it back; no loops, no unlimited parts
    [, $page] = http('GET', "$base/leave-types", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'Total balance') && !str_contains($page, 'Annual leave + Casual leave') && str_contains($page, 'Part of the total balance of')
        && str_contains($page, 'name="counts_from_id"'));
    assert_eq(2, preg_match_all('#<td class="right num">21<br><small class="muted">first year: 15</small><br><small class="muted">long service: 30</small></td>#', $page), 'the total of 21 days on the annual and the casual row, 15 in the first year, 30 after long service');
    assert_true(str_contains($page, 'After 10 years or over age 50'));
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $save = static function (int $id, string $from, ?string $days = null, ?string $first = null, ?string $senior = null) use ($base, $hr, $m): void {
        $t = DB::one('SELECT * FROM leave_types WHERE id = ?', [$id]);
        http('POST', "$base/leave-types/$id", http_build_query(['_csrf' => $m[1], 'name' => $t['name'], 'first_year_days' => $first ?? (string) $t['first_year_days'], 'senior_days' => $senior ?? (string) $t['senior_days'], 'days_per_year' => $days ?? (string) (float) $t['days_per_year'],
            'counts_from_id' => $from, 'paid' => $t['paid'] ? '1' : '', 'waiting_months' => $t['waiting_months'], 'requires_attachment' => $t['requires_attachment'] ? '1' : '', 'color' => $t['color']]),
            'application/x-www-form-urlencoded', [$hr]);
    };
    $link = static fn (int $id) => DB::val('SELECT counts_from_id FROM leave_types WHERE id = ?', [$id]);
    $save($casual, '');
    assert_eq(null, $link($casual));
    $save($casual, (string) $annual);
    assert_eq($annual, (int) $link($casual));
    $save($annual, (string) $casual);
    assert_eq(null, $link($annual), 'no loops');
    $save($casual, (string) $casual);
    assert_eq($annual, (int) $link($casual), 'not part of itself');
    $save($casual, (string) $annual, '');
    assert_eq('7.0', (string) DB::val('SELECT days_per_year FROM leave_types WHERE id = ?', [$casual]), 'an unlimited part is refused');
    assert_eq('14.0', (string) DB::val('SELECT days_per_year FROM leave_types WHERE id = ?', [$annual]), 'the rest of the type is kept');
    $first = static fn (int $id) => DB::val('SELECT first_year_days FROM leave_types WHERE id = ?', [$id]);
    $save($annual, '', null, '10');
    assert_eq('10.0', $first($annual), 'HR changes the days of the first year');
    $save($annual, '', null, '-1');
    assert_eq('10.0', $first($annual), 'a wrong number is refused');
    $save($annual, '', null, '');
    assert_eq(null, $first($annual), 'empty: like the other years');
    $save($annual, '', null, '8');

    $long = static fn () => DB::val('SELECT senior_days FROM leave_types WHERE id = ?', [$annual]);
    assert_eq('23.0', $long(), 'kept by the other changes');
    $save($annual, '', null, null, '25');
    $save($annual, '', null, null, '-1');
    assert_eq('25.0', $long(), 'HR changes the days of long service; a wrong number is refused');
    $save($annual, '', null, null, '');
    assert_eq(null, $long(), 'empty: like the other years');
    $save($annual, '', null, null, '23');

    // why someone has 30 days: their years or their age, on the employee's own page and HR's
    DB::update('employees', ['hire_date' => '2010-01-01'], 'id = ?', [$emp]);
    assert_true(str_contains(http('GET', "$base/me", '', 'text/plain', [$me])[1], 'completed 10 years'));
    DB::update('employees', ['hire_date' => add_days(today(), -40), 'birth_date' => '1960-02-03'], 'id = ?', [$emp]);
    assert_true(str_contains(http('GET', "$base/me/leaves", '', 'text/plain', [$me])[1], 'over 50 years old'));
    DB::update('employees', ['birth_date' => null], 'id = ?', [$emp]);

    // the leave year on the pages: in the first year, and without a hire date
    DB::update('employees', ['hire_date' => add_days(today(), -40)], 'id = ?', [$emp]);
    $none = DB::insert('employees', ['code' => 'SB-0', 'first_name' => 'Aa', 'last_name' => 'Nodate', 'hire_date' => null]);
    assert_true(str_contains(http('GET', "$base/me", '', 'text/plain', [$me])[1], fmt_date(add_days(today(), -40))) && str_contains(http('GET', "$base/me/leaves", '', 'text/plain', [$me])[1], 'first year'));
    foreach (['', '?year=' . ((int) date('Y') + 1), '?year=' . ((int) date('Y') - 1)] as $q) {
        [$code, $page] = http('GET', "$base/leaves/balances$q", '', 'text/plain', [$hr]);
        assert_true($code === 200 && str_contains($page, 'no hire date') && str_contains($page, 'Employees without a hire date:'), "balances$q");
    }
    assert_eq(200, http('GET', "$base/employees/$emp/export", '', 'text/plain', [$hr])[0]);
    assert_true(str_contains($page, 'Employees whose age is not known:') && !str_contains($page, 'over 50 years old'));
    DB::update('employees', ['birth_date' => '1960-02-03'], 'id = ?', [$none]);
    assert_true(str_contains(http('GET', "$base/leaves/balances", '', 'text/plain', [$hr])[1], 'over 50 years old'), 'the page says why they have 30 days');
    DB::run('DELETE FROM employees WHERE id = ?', [$none]);
    DB::update('employees', ['hire_date' => '2020-01-01'], 'id = ?', [$emp]);
});

test('leave years start on the hire date: 15 days in the first year with 7 casual, 21 from the second', function () {
    $y = static fn (?string $hire, string $on) => array_values(LeaveService::leaveYear($hire, $on));
    assert_eq(['2025-10-01', '2026-09-30', 1], $y('2025-10-01', '2025-10-01'));
    assert_eq(['2025-10-01', '2026-09-30', 1], $y('2025-10-01', '2026-09-30'), 'the last day of the first year');
    assert_eq(['2026-10-01', '2027-09-30', 2], $y('2025-10-01', '2026-10-01'));
    assert_eq(['2029-10-01', '2030-09-30', 5], $y('2025-10-01', '2030-01-15'));
    assert_eq(['2025-10-01', '2026-09-30', 1], $y('2025-10-01', '2025-03-01'), 'before they start');
    assert_eq(['2025-01-01', '2025-12-31', 1], $y('2025-01-01', '2025-12-31'));
    assert_eq(['2025-03-01', '2026-02-28', 2], $y('2024-02-29', '2025-12-01'), 'hired on 29 February');
    assert_eq(['2024-02-29', '2025-02-28', 1], $y('2024-02-29', '2025-02-28'));
    assert_eq(['2026-01-01', '2026-12-31', 0], $y(null, '2026-05-05'), 'no hire date: the calendar year');

    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    $casual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Casual leave'");
    assert_eq(['8.0', null], [DB::val('SELECT first_year_days FROM leave_types WHERE id = ?', [$annual]), DB::val('SELECT first_year_days FROM leave_types WHERE id = ?', [$casual])]);
    $waiting = DB::val('SELECT waiting_months FROM leave_types WHERE id = ?', [$annual]);
    DB::update('leave_types', ['waiting_months' => 3], 'id = ?', [$annual]);
    $emp = DB::insert('employees', ['code' => 'LY-1', 'first_name' => 'Leave', 'last_name' => 'Year', 'hire_date' => '2025-10-01']);
    $left = static function (string $on) use ($emp, $annual, $casual): array {
        $b = array_column(array_map(static fn ($b) => ['id' => (int) $b['type']['id'], 'b' => $b], LeaveService::balances($emp, $on)), 'b', 'id');
        return [$b[$annual]['entitled'], $b[$casual]['entitled'], $b[$annual]['pool']['entitled'], $b[$annual]['remaining'], $b[$annual]['pool']['remaining']];
    };
    assert_eq([8.0, 7.0, 15.0, 8.0, 15.0], $left('2025-12-31'));
    assert_eq([14.0, 7.0, 21.0, 14.0, 21.0], $left('2026-10-01'));
    assert_throws(static fn () => LeaveService::create($emp, $annual, '2025-12-28', '2025-12-28', null), DomainException::class, 'after 3 months');
    // the first year does not start again on 1 January
    LeaveService::create($emp, $annual, '2026-01-04', '2026-01-08', null); // Sunday to Thursday
    LeaveService::create($emp, $annual, '2026-08-02', '2026-08-03', null);
    assert_eq([8.0, 7.0, 15.0, 1.0, 8.0], $left('2026-08-30'));
    assert_throws(static fn () => LeaveService::create($emp, $annual, '2026-09-06', '2026-09-07', null), DomainException::class, 'Not enough Annual leave balance (1 days left)');
    // over the anniversary: 30 September from the first year, 1 October from the second
    LeaveService::create($emp, $annual, '2026-09-30', '2026-10-01', null);
    assert_eq([0.0, 13.0], [$left('2026-09-30')[3], $left('2026-10-01')[3]]);
    assert_throws(static fn () => LeaveService::create($emp, $annual, '2026-09-08', '2026-09-08', null), DomainException::class, '(0 days left)');
    // everyone at once, each in their own year and on their own date
    $old = DB::insert('employees', ['code' => 'LY-2', 'first_name' => 'Old', 'last_name' => 'Hand', 'hire_date' => '2015-05-05']);
    $none = DB::insert('employees', ['code' => 'LY-3', 'first_name' => 'No', 'last_name' => 'Date', 'hire_date' => null]);
    $all = LeaveService::balancesFor([$emp => '2025-10-01', $old => '2015-05-05', $none => null], [$emp => '2026-09-30', $old => '2026-01-01', $none => '2026-01-01']);
    assert_eq([[$emp, 1, 15.0], [$old, 11, 30.0], [$none, 0, 21.0]], array_map(static fn ($id) => [$id, $all[$id][0]['year']['number'], LeaveService::pools($all[$id])[0]['entitled']], [$emp, $old, $none]));

    DB::update('leave_types', ['waiting_months' => $waiting], 'id = ?', [$annual]);
    DB::run('DELETE FROM leave_requests WHERE employee_id = ?', [$emp]);
    DB::run('DELETE FROM employees WHERE id IN (?, ?, ?)', [$emp, $old, $none]);
});

test('leave of long service: 30 days after 10 years or over age 50, the age from the birth date or the national ID', function () {
    // an Egyptian national ID holds the date of birth
    $born = static fn (?string $id, ?string $date = null) => birth_date(['national_id' => $id, 'birth_date' => $date]);
    assert_eq(['1975-06-15', '2001-02-28', '1975-06-15'], [$born('27506150100015'), $born('30102280100015'), $born('٢٧٥٠٦١٥٠١٠٠٠١٥')]);
    assert_eq('1975-06-15', $born('2 750615 01 00015'), 'spaces inside');
    assert_eq([null, null, null, null, null, null], [$born(null), $born(''), $born('2750615010001'), $born('27513150100015'), $born('47506150100015'), $born('39912310100015')], 'missing, short, month 13, wrong century, in the future');
    assert_eq('1980-01-01', $born('27506150100015', '1980-01-01'), 'the date HR wrote comes first');

    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    assert_eq(['10', '50', '23.0'], [Settings::get('leave_senior_years'), Settings::get('leave_senior_age'), DB::val('SELECT senior_days FROM leave_types WHERE id = ?', [$annual])]);
    $waiting = DB::val('SELECT waiting_months FROM leave_types WHERE id = ?', [$annual]);
    DB::update('leave_types', ['waiting_months' => 0], 'id = ?', [$annual]);
    $emp = DB::insert('employees', ['code' => 'LS-1', 'first_name' => 'Long', 'last_name' => 'Service', 'hire_date' => '2015-05-10']);
    $on = static function (string $date) use ($emp): array { // [annual, total, left of the total, why]
        $b = LeaveService::balances($emp, $date);
        $first = array_values(array_filter($b, static fn ($x) => $x['pool'] !== null))[0];
        return [$first['entitled'], $first['pool']['entitled'], $first['pool']['remaining'], $first['year']['senior']];
    };
    // by service: from the day 10 years are completed
    assert_eq([14.0, 21.0, 21.0, null], $on('2025-05-09'));
    assert_eq([23.0, 30.0, 30.0, 'service'], $on('2025-05-10'));
    assert_true(str_ends_with(leave_year_text(LeaveService::balances($emp, '2025-06-01')[0]['year']), 'completed 10 years'));

    // by age: from the 50th birthday, in the middle of a leave year
    DB::update('employees', ['hire_date' => '2022-01-01', 'national_id' => '27506150100015'], 'id = ?', [$emp]);
    assert_eq([[14.0, 21.0, 21.0, null], [23.0, 30.0, 30.0, 'age']], [$on('2025-06-14'), $on('2025-06-15')]);
    LeaveService::create($emp, $annual, '2025-02-02', '2025-02-19', null); // 14 days: Sunday to Wednesday
    assert_eq([7.0, 16.0], [$on('2025-06-14')[2], $on('2025-06-15')[2]], 'the days used before the birthday stay used');
    assert_throws(static fn () => LeaveService::create($emp, $annual, '2025-06-11', '2025-06-11', null), DomainException::class, '(0 days left)');
    LeaveService::create($emp, $annual, '2025-06-16', '2025-06-17', null);
    assert_eq(14.0, $on('2025-06-30')[2]);
    // over 50 in the first year of service, and without a hire date
    DB::update('employees', ['hire_date' => '2026-01-01'], 'id = ?', [$emp]);
    assert_eq([23.0, 30.0, 30.0, 'age'], $on('2026-03-01'));
    DB::update('employees', ['hire_date' => null], 'id = ?', [$emp]);
    assert_eq([23.0, 30.0, 30.0, 'age'], $on('2026-03-01'));

    // HR changes the numbers, or turns one of them off
    Settings::set('leave_senior_age', '55');
    assert_eq([null, 'After 10 years or over age 55'], [$on('2026-03-01')[3], leave_senior_rule()]);
    Settings::set('leave_senior_age', '0');
    DB::update('employees', ['hire_date' => '2010-01-01'], 'id = ?', [$emp]);
    assert_eq(['service', 'After 10 years'], [$on('2026-03-01')[3], leave_senior_rule()]);
    Settings::set('leave_senior_years', '20');
    assert_eq([14.0, 21.0, 21.0, null], $on('2026-03-01'));
    Settings::set('leave_senior_years', '0');
    assert_eq([null, ''], [$on('2045-03-01')[3], leave_senior_rule()]);
    Settings::set('leave_senior_years', '10');
    Settings::set('leave_senior_age', '50');

    // import: the date of birth, only when it is not in the national ID already
    $r = Importer::employees([['Code', 'Name', 'National ID', 'تاريخ الميلاد'], ['LS-1', 'Long Service', '27506150100015', '15/06/1975'], ['LS-2', 'No Id', '', '03/02/1970'], ['LS-3', 'Bad Date', '', 'soon']]);
    $saved = array_column(DB::all("SELECT code, birth_date FROM employees WHERE code LIKE 'LS-%'"), 'birth_date', 'code');
    assert_eq([1, ['LS-1' => null, 'LS-2' => '1970-02-03', 'LS-3' => null]], [count($r['errors']), $saved]);

    DB::update('leave_types', ['waiting_months' => $waiting], 'id = ?', [$annual]);
    DB::run('DELETE FROM leave_requests WHERE employee_id = ?', [$emp]);
    DB::run("DELETE FROM employees WHERE code LIKE 'LS-%'");
});

test('upgrade: version 40 adds the 30 days and the birth date, once', function () {
    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    $upgrade = static function (array $a, bool $drop = true) use ($annual): ?string {
        DB::update('leave_types', $a, 'id = ?', [$annual]);
        if ($drop) {
            DB::pdo()->exec('ALTER TABLE leave_types DROP COLUMN senior_days');
            DB::pdo()->exec('ALTER TABLE employees DROP COLUMN birth_date');
        }
        Settings::set('schema_version', '39');
        Installer::migrate();
        DB::val('SELECT birth_date FROM employees LIMIT 1');
        return DB::val('SELECT senior_days FROM leave_types WHERE id = ?', [$annual]);
    };
    assert_eq('23.0', $upgrade(['days_per_year' => 14]), '30 with the 7 casual days');
    assert_eq(null, $upgrade(['days_per_year' => 25]), 'more than 30 already');
    assert_eq('25.0', $upgrade(['days_per_year' => 14, 'senior_days' => 25], false), 'HR\'s number stays');
    DB::update('leave_types', ['senior_days' => 23], 'id = ?', [$annual]);
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
});

test('web: HR writes the birth date; the employee page says where it came from; the rules page has the years and the age', function () use ($base) {
    $hr = web_login($base, 'hr.full', 'hrfull123');
    [, $page] = http('GET', "$base/employees/create", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'name="birth_date"') && preg_match('/name="_csrf" value="([^"]+)"/', $page, $m) === 1);
    $post = static fn (string $path, array $d) => http('POST', "$base$path", http_build_query(['_csrf' => $m[1]] + $d), 'application/x-www-form-urlencoded', [$hr]);
    $person = ['code' => 'LSW-1', 'first_name' => 'Web', 'last_name' => 'Born', 'status' => 'active', 'national_id' => '27506150100015', 'hire_date' => '2022-01-01'];
    [, $page] = $post('/employees', ['birth_date' => add_days(today(), 1)] + $person);
    assert_true(str_contains($page, 'Enter a valid date.') && !DB::val("SELECT 1 FROM employees WHERE code = 'LSW-1'"), 'not in the future');
    $post('/employees', ['birth_date' => ''] + $person);
    $id = (int) DB::val("SELECT id FROM employees WHERE code = 'LSW-1'");
    $show = static fn () => http('GET', "$base/employees/$id", '', 'text/plain', [$hr])[1];
    assert_true(str_contains($show(), fmt_date('1975-06-15')) && str_contains($show(), 'from the national ID'));
    $post("/employees/$id", ['birth_date' => '1990-04-05'] + $person);
    assert_eq('1990-04-05', DB::val('SELECT birth_date FROM employees WHERE id = ?', [$id]));
    assert_true(str_contains($show(), fmt_date('1990-04-05')) && !str_contains($show(), 'from the national ID'));
    assert_eq(200, http('GET', "$base/employees/$id/export", '', 'text/plain', [$hr])[0]);
    [$code, $xlsx] = http('GET', "$base/employees?q=LSW-1&export=xlsx", '', 'text/plain', [$hr]);
    $rows = report_rows($xlsx);
    assert_eq('1990-04-05', $rows[1][array_search('Birth date', $rows[0], true)] ?? null, 'in its own column of the Excel file');

    [, $page] = http('GET', "$base/settings/rules", '', 'text/plain', [$hr]);
    assert_true(str_contains($page, 'name="leave_senior_years" value="10"') && str_contains($page, 'name="leave_senior_age" value="50"'));
    $post('/settings/rules', ['leave_senior_years' => '12', 'leave_senior_age' => '101'] + form_fields($page, '/settings/rules')); // the rest of the page stays
    Settings::flush();
    assert_eq(['12', '50'], [Settings::get('leave_senior_years'), Settings::get('leave_senior_age')], 'saved, except the wrong number');
    Settings::set('leave_senior_years', '10');
    DB::run('DELETE FROM employees WHERE id = ?', [$id]);
});

test('upgrade: version 39 gives the first year 15 days, whatever HR called or set the types, once', function () {
    $annual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Annual leave'");
    $casual = (int) DB::val("SELECT id FROM leave_types WHERE name = 'Casual leave'");
    $upgrade = static function (array $a, array $c, bool $drop = true) use ($annual, $casual): ?string {
        DB::update('leave_types', $a, 'id = ?', [$annual]);
        DB::update('leave_types', $c, 'id = ?', [$casual]);
        if ($drop) {
            DB::pdo()->exec('ALTER TABLE leave_types DROP COLUMN first_year_days');
        }
        Settings::set('schema_version', '38');
        Installer::migrate();
        return DB::val('SELECT first_year_days FROM leave_types WHERE id = ?', [$annual]);
    };
    $linked = ['days_per_year' => 7, 'counts_from_id' => $annual];
    assert_eq('8.0', $upgrade(['days_per_year' => 14], $linked), '15 with the 7 casual days');
    assert_eq('8.0', $upgrade(['name' => 'إجازة اعتيادية', 'days_per_year' => 14], $linked), 'an Arabic name');
    assert_eq('15.0', $upgrade(['days_per_year' => 21], ['counts_from_id' => null] + $linked), 'casual leave on its own');
    assert_eq(null, $upgrade(['days_per_year' => 8], $linked), 'no more than 15 already');
    DB::update('leave_types', ['first_year_days' => 5], 'id = ?', [$annual]);
    assert_eq('5.0', $upgrade(['days_per_year' => 14], $linked, false), 'HR\'s number stays');
    DB::update('leave_types', ['name' => 'Annual leave', 'first_year_days' => 8], 'id = ?', [$annual]);
});

test('names and texts: what the admin writes replaces the original everywhere, and the original comes back', function () {
    $ct = App\Services\CustomTexts::class;
    $id = static fn (string $key) => $ct::id($key);
    $say = static fn (string $lang, string $key, array $with = []) => App\Core\Lang::using($lang, static fn () => __($key, $with));
    $all = $ct::all();
    assert_eq(count($ct::NAMES), count($ct::names($all)), 'every main name is a text of the system');
    assert_eq(['ar' => 'بنك', 'en' => 'Bank'], $all[$id('kind:bank')]['original'], 'a key that is not English shows its English');

    $r = $ct::save(['ar' => [$id('Permissions') => "  التصاريح\n "], 'en' => [$id('Permissions') => 'Passes', $id(':n employees') => ':n people', 'nothing' => 'x']]);
    assert_eq([3, 0, []], [$r['saved'], $r['restored'], $r['wrong']]);
    assert_eq(['التصاريح', 'Passes', '4 people', 'Missions'], [$say('ar', 'Permissions'), $say('en', 'Permissions'), $say('en', ':n employees', [':n' => 4]), $say('en', 'Missions')]);
    assert_eq(':n موظف', $ct::all()[$id(':n employees')]['now']['ar'], 'the other language stays');
    assert_eq([['Permissions', 'Passes']], array_values(array_filter(array_map(null, array_keys($r['names']), $r['names']), static fn ($p) => $p[1] === 'Passes')), 'a changed name, to look for it in other texts');

    // what the system fills in must stay, and no tags
    $r = $ct::save(['en' => [$id(':n employees') => 'people', $id('Missions') => '<b>Tasks</b>', $id('Leaves') => str_repeat('a', $ct::MAX + 1)]]);
    assert_eq([0, 3], [$r['saved'], count($r['wrong'])]);
    assert_true(str_contains($r['wrong'][$id(':n employees')]['en']['why'], ':n'), 'it says what to keep');
    assert_eq('people', $r['wrong'][$id(':n employees')]['en']['value'], 'what was typed is not lost');
    assert_eq(['4 people', 'Missions'], [$say('en', ':n employees', [':n' => 4]), $say('en', 'Missions')]);

    // a page left open sends the old text with "was": it does not undo a newer change
    $r = $ct::save(['en' => [$id('Permissions') => 'Permissions']], ['en' => [$id('Permissions') => 'Permissions']]);
    assert_eq([0, 0, 'Passes'], [$r['saved'], $r['restored'], $say('en', 'Permissions')]);

    // empty, or the original text, brings the original back
    $r = $ct::save(['ar' => [$id('Permissions') => ''], 'en' => [$id('Permissions') => 'Permissions', $id(':n employees') => ' ']]);
    assert_eq([0, 3], [$r['saved'], $r['restored']]);
    assert_eq(['الأذونات', 'Permissions', '4 employees'], [$say('ar', 'Permissions'), $say('en', 'Permissions'), $say('en', ':n employees', [':n' => 4])]);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM custom_texts'));
});

test('names and texts: finding a text and changing a word everywhere', function () {
    $ct = App\Services\CustomTexts::class;
    $all = $ct::all();
    $keys = static fn (array $rows) => array_column($rows, 'key');
    assert_true(in_array('Permission', array_slice($keys($ct::search($all, 'اذن')), 0, 2), true), 'the spelling of the letters does not matter, the shortest text is first');
    assert_true(in_array(':n employees', $keys($ct::search($all, '3 employees')), true), 'the number on the page is :n in the text');
    assert_eq([], $ct::search($all, 'no such words here'));

    $new = static function (string $from, string $to) use ($ct, $all): array {
        $out = [];
        foreach ($ct::replacing($all, $from, $to) as $t) {
            $out[$t['key']] = $t['new'];
        }
        return $out;
    };
    $r = $new('mission', 'task');
    assert_eq(['Task', 'task', 'My tasks'], [$r['Mission']['en'], $r['mission']['en'], $r['My missions']['en']], 'capital letters and the plural follow');
    assert_true(!isset($r['Permission']), 'permission has another word inside');
    assert_eq($all[$ct::id('Mission')]['now']['ar'], $r['Mission']['ar'], 'only the language of the word changes');
    assert_eq('تم حفظ التصريح.', $new('اذن', 'تصريح')['Permission saved.']['ar'], 'after ال, in any spelling');
    assert_eq('طلب إذن خروج', $new('إذن', 'إذن خروج')['Request permission']['ar']);
    $people = $new('HR', 'People team');
    assert_eq('by People team', $people['by HR']['en']);
    assert_eq('HR', App\Core\Lang::using('en', static fn () => __('HR')), 'nothing is saved');
    assert_eq([], $new('n', 'x'), ':n is never touched');

    // done once, the same change finds nothing more
    $first = $ct::replacing($all, 'إذن', 'إذن خروج');
    $ct::save(['ar' => array_column(array_map(static fn ($t) => [$t['id'], $t['new']['ar']], $first), 1, 0)]);
    assert_eq([], $ct::replacing($ct::all(), 'إذن', 'إذن خروج'));
    DB::run('DELETE FROM custom_texts');
    App\Core\Lang::reset();
});

test('names and texts: a file exported with new column names can be imported, and Excel times stay AM and PM', function () {
    $ct = App\Services\CustomTexts::class;
    $ct::save(['ar' => [$ct::id('Code') => 'رقم الملف'], 'en' => [$ct::id('Hire date') => 'Started on', $ct::id('AM') => 'morning']]);
    $r = Importer::employees([['رقم الملف', 'Name', 'Started on'], ['TXT-1', 'Tarek Texts', '2024-03-01']]);
    assert_eq(1, $r['created'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
    assert_eq('2024-03-01', DB::val("SELECT hire_date FROM employees WHERE code = 'TXT-1'"));
    assert_eq(['9:05 morning', '9:05 AM'], [App\Core\Lang::using('en', static fn () => time12('09:05')), excel_time('09:05:00')]);
    DB::run('DELETE FROM custom_texts');
    App\Core\Lang::reset();
    DB::run("DELETE FROM employees WHERE code = 'TXT-1'");
});

test('web: only the admin changes the names and texts of the system, from Settings', function () use ($base) {
    $ct = App\Services\CustomTexts::class;
    DB::insert('users', ['username' => 'txt.admin', 'password_hash' => password_hash('txtadmin1', PASSWORD_DEFAULT), 'role' => 'admin']);
    DB::insert('users', ['username' => 'txt.hr', 'password_hash' => password_hash('txthr1234', PASSWORD_DEFAULT), 'role' => 'hr']);
    [$admin, $hr] = [web_login($base, 'txt.admin', 'txtadmin1'), web_login($base, 'txt.hr', 'txthr1234')];
    $get = static fn (string $cookie, string $path) => http('GET', "$base$path", '', 'text/plain', [$cookie]);
    $post = static function (string $cookie, string $page, array $change) use ($get, $base): array {
        $fields = array_merge(form_fields($get($cookie, $page)[1], '/settings/texts'), $change);
        return http('POST', "$base/settings/texts", http_build_query($fields), 'application/x-www-form-urlencoded', [$cookie]);
    };

    // HR has the Settings pages, but not this one
    assert_true(!str_contains($get($hr, '/settings')[1], '/settings/texts'), 'not in the menu of HR');
    assert_eq(403, $get($hr, '/settings/texts')[0]);
    preg_match('/name="csrf-token" content="([^"]+)"/', $get($hr, '/')[1], $m);
    assert_eq(403, http('POST', "$base/settings/texts", http_build_query(['_csrf' => $m[1], 'en' => [$ct::id('Missions') => 'Hacked']]), 'application/x-www-form-urlencoded', [$hr])[0]);
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM custom_texts'));

    [$code, $page] = $get($admin, '/settings/texts');
    assert_eq(200, $code);
    assert_true(str_contains($get($admin, '/settings')[1], 'href="/settings/texts"'), 'in the menu of the admin');
    $name = static fn (string $lang, string $key) => $lang . '[' . $ct::id($key) . ']';
    assert_true(str_contains($page, 'name="' . $name('ar', 'Missions') . '"') && str_contains($page, 'name="' . $name('en', 'Missions') . '"'), 'the main names are there to change');

    // a new name, seen by everyone, and escaped
    [$code, , $headers] = $post($admin, '/settings/texts', [$name('en', 'Missions') => 'Field "work" & visits', $name('ar', 'Missions') => 'المهام']);
    assert_eq(302, $code);
    assert_eq(2, (int) DB::val('SELECT COUNT(*) FROM custom_texts'), 'only what changed is kept');
    assert_true(str_contains($get($hr, '/missions')[1], 'Field &quot;work&quot; &amp; visits'), 'HR sees the new name');
    assert_true(str_contains($get($hr, '/missions')[1], '<html lang="en"'));
    $get($hr, '/lang/ar');
    assert_true(str_contains($get($hr, '/missions')[1], 'المهام'), 'in Arabic too');
    $get($hr, '/lang/en');

    // the name is a part of other texts: the page offers to change it there, shows them first, and saves what is confirmed
    [, $page] = $get($admin, '/settings/texts');
    assert_true(str_contains($page, 'texts-more') && str_contains($page, 'with='), 'the offer');
    [, $page] = $get($admin, '/settings/texts?q=mission&with=task');
    assert_true(str_contains($page, 'My tasks') && !str_contains($get($admin, '/settings/texts')[1], 'My tasks'), 'shown, not saved');
    $post($admin, '/settings/texts?q=mission&with=task', []);
    assert_true(str_contains($get($hr, '/missions')[1], 'task'), 'saved');
    assert_true(str_contains($get($admin, '/settings/texts?q=mission&with=task')[1], 'empty-state'), 'nothing left to change');

    // a lost :n is refused, and what was typed is shown again with the reason
    $post($admin, '/settings/texts?q=' . rawurlencode(':n employees'), [$name('en', ':n employees') => 'some people']);
    [, $page] = $get($admin, '/settings/texts');
    assert_true(str_contains($page, 'some people') && str_contains($page, 'Keep :n as it is'), 'the reason under the text');
    assert_true(!str_contains($get($admin, '/settings/texts')[1], 'some people'), 'once');

    // back to the originals
    foreach ([1, 2] as $_) {
        $fields = form_fields($get($admin, '/settings/texts?show=changed')[1], '/settings/texts');
        $post($admin, '/settings/texts?show=changed', array_map(static fn () => '', array_filter($fields, static fn ($k) => (bool) preg_match('/^(ar|en)\[/', $k), ARRAY_FILTER_USE_KEY)));
    }
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM custom_texts'));
    assert_true(str_contains($get($admin, '/settings/texts?show=changed')[1], 'empty-state'));
    App\Core\Lang::reset();
});

test('web: phone and laptop fingerprint is an extra that only the admin turns on; normally attendance comes from the terminals', function () use ($base) {
    DB::run("DELETE FROM settings WHERE `key` = 'browser_fingerprint'");
    Settings::flush();
    assert_true(!Settings::bool('browser_fingerprint'), 'off unless the admin turns it on');
    $emp = DB::insert('employees', ['code' => 'BFP-1', 'first_name' => 'Terminal', 'last_name' => 'Only', 'hire_date' => '2024-01-01', 'base_salary' => 9000]);
    DB::insert('users', ['username' => 'bfp.emp', 'password_hash' => password_hash('bfpemp123', PASSWORD_DEFAULT), 'role' => 'employee', 'employee_id' => $emp]);
    DB::insert('users', ['username' => 'bfp.hr', 'password_hash' => password_hash('bfphr1234', PASSWORD_DEFAULT), 'role' => 'hr']);
    DB::insert('users', ['username' => 'bfp.admin', 'password_hash' => password_hash('bfpadmin1', PASSWORD_DEFAULT), 'role' => 'admin']);
    $employee = web_login($base, 'bfp.emp', 'bfpemp123');
    $hr = web_login($base, 'bfp.hr', 'bfphr1234');
    $admin = web_login($base, 'bfp.admin', 'bfpadmin1');
    $get = static fn (string $cookie, string $path) => http('GET', "$base$path", '', 'text/plain', [$cookie]);
    $token = static function (string $cookie, string $path) use ($get): string {
        preg_match('/name="csrf-token" content="([^"]+)"/', $get($cookie, $path)[1], $m);
        return $m[1] ?? '';
    };
    $api = static fn (string $path) => http('POST', "$base$path", '{}', 'application/json', [$employee, 'Accept: application/json', 'X-CSRF-Token: ' . $token($employee, '/me')])[0];
    $kiosk = static fn () => http('GET', "$base/kiosk?key=" . Settings::get('kiosk_key'))[0];
    $saveSettings = static function (string $cookie, array $change, array $drop = []) use ($get, $base): void {
        $fields = array_diff_key(array_merge(form_fields($get($cookie, '/settings')[1], '/settings'), $change), array_flip($drop));
        assert_eq(302, http('POST', "$base/settings", http_build_query($fields), 'application/x-www-form-urlencoded', [$cookie])[0], 'settings saved');
        Settings::flush();
    };

    // off: the employee punches at the terminal only
    [$code, $page] = $get($employee, '/me');
    assert_eq(200, $code);
    assert_true(!str_contains($page, 'data-fp-punch') && !str_contains($page, 'href="/me/fingerprint"') && !str_contains($page, 'fingerprint.js'), 'no fingerprint button and no My fingerprint');
    assert_true(str_contains($page, 'data-terminal-only'), 'My day says to punch at the terminal');
    assert_eq(404, $get($employee, '/me/fingerprint')[0]);
    assert_eq(403, $api('/api/fingerprint/register/options'), 'no registering a phone');
    assert_eq(403, $api('/api/fingerprint/punch/options'), 'no punching from a phone');
    assert_eq(403, $kiosk(), 'no kiosk');
    assert_true(!str_contains($get($hr, "/employees/$emp?tab=access")[1], 'data-fp-enroll'), 'no kiosk enrolment on the employee page');
    [, $page] = $get($hr, '/settings');
    assert_true((bool) preg_match('/name="browser_fingerprint"[^>]* disabled/', $page) && !str_contains($page, '/kiosk?key='), 'HR sees the setting, cannot change it, and no kiosk link');
    $saveSettings($hr, ['browser_fingerprint' => '1']);
    assert_true(!Settings::bool('browser_fingerprint'), 'HR cannot turn it on');

    // the admin turns it on
    [, $page] = $get($admin, '/settings');
    assert_true(!(bool) preg_match('/name="browser_fingerprint"[^>]* disabled/', $page), 'the admin can tick it');
    $saveSettings($admin, ['browser_fingerprint' => '1']);
    assert_true(Settings::bool('browser_fingerprint'), 'on');
    assert_true(Settings::bool('allow_self_punch'), 'the hidden options were kept');
    [, $page] = $get($employee, '/me');
    assert_true(str_contains($page, 'data-fp-punch') && str_contains($page, 'href="/me/fingerprint"') && !str_contains($page, 'data-terminal-only'), 'the fingerprint button and My fingerprint');
    assert_eq(200, $get($employee, '/me/fingerprint')[0]);
    assert_eq(400, $api('/api/fingerprint/punch/options'), 'punching asks to register a fingerprint first');
    assert_eq(302, $kiosk(), 'the kiosk opens');
    assert_true(str_contains($get($hr, "/employees/$emp?tab=access")[1], 'data-fp-enroll'), 'kiosk enrolment on the employee page');
    assert_true(str_contains($get($hr, '/settings')[1], '/kiosk?key='), 'the kiosk link');
    $saveSettings($hr, [], ['browser_fingerprint']); // a browser does not send a disabled box
    assert_true(Settings::bool('browser_fingerprint'), 'HR saving the settings leaves it on');
    $saveSettings($admin, [], ['browser_fingerprint']);
    assert_true(!Settings::bool('browser_fingerprint'), 'the admin turns it off');

    // an upgrade keeps it on only where phones, laptops or the kiosk punched this past month
    DB::run("UPDATE attendance_logs SET source = 'manual' WHERE source IN ('webauthn','kiosk')"); // earlier tests' phone punches
    $log = DB::insert('attendance_logs', ['employee_id' => $emp, 'punch_time' => date('Y-m-d H:i:s', strtotime('-60 days')), 'source' => 'webauthn']);
    $upgrade = static function (): bool {
        DB::run("DELETE FROM settings WHERE `key` = 'browser_fingerprint'");
        Settings::flush();
        Settings::set('schema_version', '26');
        Installer::migrate();
        minute_rules();
        Settings::flush();
        assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
        return Settings::bool('browser_fingerprint');
    };
    assert_true(!$upgrade(), 'used two months ago: off');
    DB::update('attendance_logs', ['punch_time' => date('Y-m-d H:i:s', strtotime('-3 days')), 'source' => 'kiosk'], 'id = ?', [$log]);
    assert_true($upgrade(), 'used this month: stays on');
    DB::update('attendance_logs', ['source' => 'device'], 'id = ?', [$log]);
    assert_true(!$upgrade(), 'terminal punches only: off');
    DB::run('DELETE FROM attendance_logs WHERE id = ?', [$log]);
});

test('upgrade: early leave keeps the lateness rate; permissions follow the policy', function () {
    $keys = ['late_deduction_rate', 'early_deduction_rate', 'permission_max_hours_month', 'overtime_mode'];
    $old = array_intersect_key(Settings::all(), array_flip($keys));
    $upgrade = static function (string $limit): array {
        DB::run("DELETE FROM settings WHERE `key` IN ('early_deduction_rate', 'overtime_mode')");
        DB::run('DROP TABLE attendance_adjustments'); // version 34 did not have it
        Settings::flush();
        Settings::set('late_deduction_rate', '1.5');
        Settings::set('permission_max_hours_month', $limit);
        Settings::set('schema_version', '34');
        Installer::migrate();
        Settings::flush();
        assert_eq(0, (int) DB::val('SELECT COALESCE(SUM(overtime_off_minutes), 0) FROM attendance_adjustments'));
        return array_map(static fn ($k) => Settings::get($k), ['early_deduction_rate', 'permission_max_hours_month', 'overtime_mode']);
    };
    // version 35 set the limit to 2 hours; version 37 is the company's policy, 2 permissions of 2 hours, whatever was set
    assert_eq(['1.5', '4', 'hours'], $upgrade('0'));
    assert_eq(['1.5', '4', 'hours'], $upgrade('6'));
    minute_rules();
    foreach ($old as $k => $v) {
        Settings::set($k, (string) $v);
    }
});

// ================================================================= backup
/** Every table's content, to compare before and after. */
function db_state(array $except = []): array
{
    $out = [];
    foreach (DB::all('SHOW TABLES') as $row) {
        $t = array_values($row)[0];
        if (!in_array($t, $except, true)) {
            $out[$t] = DB::val("SELECT COUNT(*) FROM `$t`") . '/' . DB::run("CHECKSUM TABLE `$t`")->fetch()['Checksum'];
        }
    }
    return $out;
}

/** An empty folder outside the system for one test, deleted at the end. */
function backup_place(string $name): string
{
    $dir = sys_get_temp_dir() . "/sama-test-$name-" . getmypid();
    register_shutdown_function(static function () use ($dir): void {
        if (is_dir($dir)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    });
    return $dir;
}

/** A copy like $from with other lines in it, complete as far as anyone can tell. */
function backup_forged(string $from, string $to, callable $change): void
{
    $lines = explode("\n", (string) gzdecode((string) file_get_contents($from)));
    $body = $change(implode("\n", array_slice($lines, 0, -2)) . "\n");
    file_put_contents($to, gzencode($body . '-- complete: ' . hash('sha256', $body) . "\n"));
}

test('backup: the whole database and the uploaded files come back exactly, whatever is written in them', function () use ($testStorage) {
    $second = backup_place('second');
    Settings::set('backup_copy_to', $second);
    @mkdir("$testStorage/documents/7", 0777, true);
    file_put_contents("$testStorage/documents/7/ورقة 1.pdf", random_bytes(5000));
    DB::run("UPDATE email_queue SET status = 'sent' WHERE status IN ('pending', 'sending')"); // what waits is changed by a restore: only the two below
    DB::run("UPDATE device_commands SET status = 'done' WHERE status IN ('pending', 'sent')");
    $odd = "a'b\\c\nd \x00;\n-- complete: x \u{1F600} \"y\" \x1a\r\nسطر تاني;";
    DB::insert('custom_texts', ['lang' => 'ar', 'id' => 'backup-odd', 'source' => $odd, 'value' => '', 'updated_at' => '2026-01-01 00:00:00']);
    DB::insert('email_queue', ['to_email' => 'a@example.com', 'subject' => 's', 'body_html' => 'h', 'body_text' => 't', 'kind' => 'late', 'created_at' => '2026-01-01 00:00:00']);
    $device = DB::insert('devices', ['serial_number' => 'BACKUP-1', 'name' => 'Backup']);
    DB::insert('device_commands', ['device_id' => $device, 'command' => 'DATA DELETE USERINFO PIN=1', 'created_at' => '2026-01-01 00:00:00']);
    $was = db_state(['settings']);
    $sha = hash_file('sha256', "$testStorage/documents/7/ورقة 1.pdf");

    $b = Backup::run();
    assert_true($b['rows'] > 100 && $b['copy'] === true && $b['files'] >= 1, json_encode($b));
    assert_eq(null, Backup::problem());
    assert_eq($sha, hash_file('sha256', "$second/files/documents/7/ورقة 1.pdf"), 'the second place has the files');
    assert_eq(hash_file('sha256', (string) Backup::path($b['file'])), hash_file('sha256', "$second/database/{$b['file']}"));
    assert_eq([], glob("$second/database/*.part") ?: [], 'no half files');

    // the disaster
    DB::run('DELETE FROM attendance_logs');
    DB::run("UPDATE custom_texts SET source = 'gone'");
    DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
    DB::pdo()->exec('DROP TABLE leave_types');
    DB::pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
    unlink("$testStorage/documents/7/ورقة 1.pdf");
    Settings::set('mail_day_late', '2099-01-01');
    Settings::set('backup_keep_days', '45');
    $r = Backup::restore("$second/database/{$b['file']}");   // from the second place, as on a new computer

    assert_eq(1, $r['files']);
    assert_eq($sha, hash_file('sha256', "$testStorage/documents/7/ورقة 1.pdf"));
    assert_true(!Backup::restoring(), 'the system is open again');
    assert_eq(['held', 'failed'], [DB::val("SELECT status FROM email_queue WHERE to_email = 'a@example.com'"), DB::val('SELECT status FROM device_commands WHERE device_id = ?', [$device])],
        'an old email waits for HR and an old order to a terminal is dropped');
    assert_eq(['2099-01-01', '45', $second], [Settings::get('mail_day_late'), Settings::get('backup_keep_days'), Settings::get('backup_copy_to')], 'emails already sent are not sent again; the backup settings stay');
    DB::run("UPDATE email_queue SET status = 'pending' WHERE to_email = 'a@example.com'");
    DB::run("UPDATE device_commands SET status = 'pending', return_code = NULL, completed_at = NULL WHERE device_id = ?", [$device]);
    assert_eq($was, db_state(['settings']), 'every table as it was');
    assert_eq($odd, DB::val("SELECT source FROM custom_texts WHERE id = 'backup-odd'"));
    $before = array_values(array_filter(Backup::copies(), static fn ($c) => $c['before']));
    assert_eq($r['before'], $before[0]['name'] ?? null, 'what was there is kept in a copy of its own');

    DB::run('DELETE FROM custom_texts');
    DB::run("DELETE FROM email_queue WHERE to_email = 'a@example.com'");
    DB::run('DELETE FROM devices WHERE id = ?', [$device]);
    foreach (['backup_copy_to' => '', 'backup_keep_days' => '30', 'mail_day_late' => ''] as $k => $v) {
        Settings::set($k, $v);
    }
    App\Core\Lang::reset();
});

test('backup: damaged, cut and newer copies are refused, and a restore that fails leaves everything as it was', function () {
    $good = (string) Backup::path(Backup::copies()[0]['name']);
    $bad = backup_place('bad');
    mkdir("$bad/database", 0777, true);
    $file = "$bad/database/sama-2026-01-01-000000.sql.gz";
    $was = db_state(['settings']);
    file_put_contents($file, substr((string) file_get_contents($good), 0, -2000));
    assert_throws(fn () => Backup::restore($file), BackupException::class, 'damaged');
    file_put_contents($file, gzencode(str_replace('-- version', '-- Version', (string) gzdecode((string) file_get_contents($good)))));
    assert_throws(fn () => Backup::restore($file), BackupException::class, 'damaged');
    file_put_contents($file, gzencode("DROP DATABASE x;\n"));
    assert_throws(fn () => Backup::restore($file), BackupException::class, 'damaged');
    backup_forged($good, $file, static fn (string $sql) => preg_replace('/^-- version: \d+$/m', '-- version: 9999', $sql, 1));
    assert_throws(fn () => Backup::restore($file), BackupException::class, 'newer version');
    assert_eq($was, db_state(['settings']), 'nothing was touched');

    backup_forged($good, $file, static fn (string $sql) => $sql . "INSERT INTO nowhere VALUES (1);\n");
    try {
        Backup::restore($file);
        throw new RuntimeException('it should have failed');
    } catch (BackupException $e) {
        assert_true(str_contains(BackupException::text($e), 'nowhere') && str_contains(BackupException::text($e), 'as it was'), BackupException::text($e));
    }
    assert_eq($was, db_state(['settings']), 'the copy made first came back');
    assert_true(!Backup::restoring());
});

test('backup: an older copy is brought up to date after it is restored', function () {
    $old = backup_place('old');
    mkdir("$old/database", 0777, true);
    $file = "$old/database/sama-2026-01-01-000000.sql.gz";
    Backup::run();
    // as version 43 made it: team_days had no "extra", and there was no table custom_texts
    backup_forged((string) Backup::path(Backup::copies()[0]['name']), $file, static function (string $sql): string {
        $sql = preg_replace('/^-- version: \d+$/m', '-- version: 43', $sql, 1);
        $sql = preg_replace("/^((?:INSERT INTO|DROP TABLE IF EXISTS|CREATE TABLE) `custom_texts`.*)\n/m", '', $sql);
        $sql = preg_replace("/('schema_version',)'\d+'/", "$1'43'", $sql);
        $sql = preg_replace("/^INSERT INTO `team_days`.*\n/m", '', $sql);
        return preg_replace('/(CREATE TABLE `team_days`.*?)`extra`[^,]*,\s*/', '$1', $sql);
    });
    DB::insert('custom_texts', ['lang' => 'en', 'id' => 'newer', 'source' => 'x', 'value' => 'y', 'updated_at' => '2026-01-01 00:00:00']);
    Backup::restore($file);
    assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
    assert_true(in_array('extra', array_column(DB::all('SHOW COLUMNS FROM team_days'), 'Field'), true), 'the new column is there');
    assert_eq(0, (int) DB::val('SELECT COUNT(*) FROM custom_texts'), 'nothing newer is left behind');
});

test('backup: once a day, an hour after a failure, and the last few copies are never deleted', function () {
    $day = strtotime('2026-06-10 00:00:00');
    Settings::set('backup_auto', '1');
    Settings::set('backup_time', '02:00');
    Settings::set('backup_try_after', '0');
    $lastWas = (string) Settings::get('backup_last');
    $made = static fn (string $at) => Settings::set('backup_last', json_encode(['at' => strtotime($at), 'file' => 'x']));
    $made('2026-06-09 08:12:00');
    assert_eq([false, true], [Backup::isDue($day + 7100), Backup::isDue($day + 7300)], 'from 2:00');
    $made('2026-06-10 02:01:00');
    assert_eq([false, false, true], [Backup::isDue($day + 7300), Backup::isDue($day + 86400 + 3600), Backup::isDue($day + 86400 + 7300)]);
    $made('2026-06-05 09:00:00');
    assert_true(Backup::isDue($day + 3600), 'the computer was off for days: with the first page');
    assert_eq('The last backup is 4 days old.', Backup::problem($day));
    Settings::set('backup_auto', '0');
    assert_true(!Backup::isDue($day + 7300));
    Settings::set('backup_auto', '1');

    // on Windows: beside the page
    $command = '';
    Backup::startDue(static function (string $c) use (&$command): bool {
        $command = $c;
        return true;
    });
    assert_true(str_contains($command, 'php.exe"') && str_contains($command, '\scripts\backup.php" --due > NUL') && str_starts_with($command, 'start "" /B'), $command);
    assert_true(!Backup::isDue(), 'other pages do not start it too');
    assert_true(Backup::isDue(time() + 3700), 'and it is tried again after an hour when nothing came of it');

    $dir = Backup::folder() . '/database';
    foreach (Backup::copies() as $c) {
        unlink("$dir/{$c['name']}");
    }
    foreach (range(1, 12) as $n) {
        touch("$dir/sama-2020-01-" . sprintf('%02d', $n) . '-020000.sql.gz');
    }
    touch("$dir/notes.txt");
    Backup::run();
    assert_eq(['2020-01-12', '2020-01-11', '2020-01-10', '2020-01-09'], array_map(static fn ($c) => date('Y-m-d', $c['at']), array_slice(Backup::copies(), 1)), 'the last five stay although they are old');
    assert_true(is_file("$dir/notes.txt"), 'nothing else is deleted');
    unlink("$dir/notes.txt");
    Backup::startDue();   // elsewhere: right here, and only when due
    assert_eq(5, count(Backup::copies()));
    Settings::set('backup_auto', '0');
    Settings::set('backup_last', $lastWas);
});

test('backup: the folder is outside the system, and a second place that is gone is said to the admin', function () {
    assert_throws(fn () => Backup::checkFolder('backup'), BackupException::class, 'whole path');
    assert_throws(fn () => Backup::checkFolder('/tmp/../etc/x'), BackupException::class, 'whole path');
    assert_throws(fn () => Backup::checkFolder(BASE_PATH . '/public/copies'), BackupException::class, 'outside the system');
    assert_true(!is_dir(BASE_PATH . '/public/copies'), 'not even created');
    assert_throws(fn () => Backup::checkFolder(Backup::storage() . '/documents/x'), BackupException::class, 'outside the system');
    assert_throws(fn () => Backup::checkFolder('/proc/nowhere'), BackupException::class, 'Cannot write');
    $ok = backup_place('ok');
    assert_eq($ok, Backup::checkFolder("$ok/"));

    $admin = DB::insert('users', ['username' => 'bk.admin', 'password_hash' => 'x', 'role' => 'admin']);
    Settings::set('backup_copy_to', '/proc/nowhere');
    $b = Backup::run();
    assert_eq(false, $b['copy']);
    assert_true($b['size'] > 0 && str_contains((string) Backup::problem(), 'Cannot write to /proc/nowhere'), 'the copy on this computer is made all the same');
    $told = fn () => DB::all('SELECT * FROM notifications WHERE user_id = ?', [$admin]);
    assert_eq(1, count($told()));
    assert_eq('The backup did not work', Notifier::text($told()[0])['title']);
    Backup::run();
    assert_eq(1, count($told()), 'once until it is read');
    Settings::set('backup_copy_to', '');
    Backup::run();
    assert_eq(null, Backup::problem());
    DB::run('DELETE FROM users WHERE id = ?', [$admin]);
});

test('web: backup page: only the admin makes, downloads and restores copies; pages wait while one is put back', function () use ($base, $testStorage) {
    DB::insert('users', ['username' => 'bk.admin', 'password_hash' => password_hash('bkadmin12', PASSWORD_DEFAULT), 'role' => 'admin']);
    DB::insert('users', ['username' => 'bk.hr', 'password_hash' => password_hash('bkhr12345', PASSWORD_DEFAULT), 'role' => 'hr']);
    [$admin, $hr] = [web_login($base, 'bk.admin', 'bkadmin12'), web_login($base, 'bk.hr', 'bkhr12345')];
    $get = static fn (string $cookie, string $path) => http('GET', "$base$path", '', 'text/plain', [$cookie]);
    $csrf = static function (string $cookie) use ($get): string {
        preg_match('/name="csrf-token" content="([^"]+)"/', $get($cookie, '/account')[1], $m);
        return $m[1];
    };
    $post = static fn (string $cookie, string $path, array $data = []) => http('POST', "$base$path", http_build_query(['_csrf' => $csrf($cookie)] + $data), 'application/x-www-form-urlencoded', [$cookie]);
    $name = Backup::copies()[0]['name'];
    foreach (['/settings/backup', '/settings/backup/all', "/settings/backup/$name"] as $path) {
        assert_eq(403, $get($hr, $path)[0], $path);
    }
    foreach (['', '/run', "/$name/restore"] as $path) {
        assert_eq(403, $post($hr, "/settings/backup$path", ['password' => 'bkhr12345'])[0], $path);
    }
    assert_true(!str_contains($get($hr, '/settings')[1], '/settings/backup'), 'not in the menu of HR');

    assert_eq(302, $post($admin, '/settings/backup/run')[0]);
    $newest = Backup::copies()[0]['name'];
    [$code, $page] = $get($admin, '/settings/backup');
    assert_true($code === 200 && str_contains($page, $newest) && str_contains($page, 'Backup made: ' . $newest) && str_contains($page, 'on this computer only'), 'made, and the page asks for a second place');
    [$code, $file] = $get($admin, "/settings/backup/$newest");
    assert_eq([200, hash_file('sha256', (string) Backup::path($newest))], [$code, hash('sha256', $file)]);
    foreach (['..%2F..%2Fconfig%2Fconfig.php', 'README.txt', 'sama-2020-01-01-000000.sql.gz'] as $wrong) {
        assert_eq(404, $get($admin, "/settings/backup/$wrong")[0], $wrong);
    }
    [$code, $zip] = $get($admin, '/settings/backup/all');
    file_put_contents($tmp = "$testStorage/all.zip", $zip);
    $z = App\Services\Zip::open($tmp);
    assert_eq(200, $code);
    assert_eq($file, $z->getFromName("database/$newest"));
    assert_eq(file_get_contents("$testStorage/documents/7/ورقة 1.pdf"), $z->getFromName('files/documents/7/ورقة 1.pdf'));
    if (class_exists(ZipArchive::class)) {
        $native = new ZipArchive();
        assert_eq(true, $native->open($tmp, ZipArchive::CHECKCONS), 'other programs open it');
        $native->close();
    }
    unlink($tmp);

    // settings: a wrong place is said and what was typed stays in the form
    $save = ['backup_auto' => '', 'backup_time' => '03:30', 'backup_keep_days' => '60', 'backup_folder' => Backup::folder(), 'backup_copy_to' => '/proc/x'];
    $post($admin, '/settings/backup', $save);
    [, $page] = $get($admin, '/settings/backup');
    assert_true(str_contains($page, 'Cannot write to /proc/x') && str_contains($page, 'value="/proc/x"') && str_contains($page, 'value="03:30"'), 'the reason and the typed values');
    Settings::flush();
    assert_eq(['02:00', ''], [Settings::get('backup_time'), Settings::get('backup_copy_to')], 'not saved');
    $post($admin, '/settings/backup', ['backup_copy_to' => Backup::folder()] + $save);
    assert_true(str_contains($get($admin, '/settings/backup')[1], 'is the same folder') || !str_starts_with(Backup::folder(), '/'), 'not the same folder twice');
    $place = backup_place('web');
    $post($admin, '/settings/backup', ['backup_copy_to' => $place] + $save);
    Settings::flush();
    assert_eq(['03:30', '60', '', $place], [Settings::get('backup_time'), Settings::get('backup_keep_days'), Settings::get('backup_folder'), Settings::get('backup_copy_to')]);

    // restore: with the admin's password only
    DB::insert('custom_texts', ['lang' => 'en', 'id' => 'later', 'source' => 'x', 'value' => 'y', 'updated_at' => '2026-01-01 00:00:00']);
    $post($admin, "/settings/backup/$newest/restore", ['password' => 'wrong']);
    assert_true(str_contains($get($admin, '/settings/backup')[1], 'Nothing was changed'));
    assert_eq(1, (int) DB::val("SELECT COUNT(*) FROM custom_texts WHERE id = 'later'"));
    $post($admin, "/settings/backup/$newest/restore", ['password' => 'bkadmin12']);
    [$code, $page] = $get($admin, '/settings/backup');
    assert_true($code === 200 && str_contains($page, "The system is back to $newest"), 'still signed in');
    assert_eq(0, (int) DB::val("SELECT COUNT(*) FROM custom_texts WHERE id = 'later'"));

    touch("$testStorage/restoring.flag");
    [$code, $page] = $get($admin, '/');
    assert_true($code === 503 && str_contains($page, 'A backup is being restored'), 'pages wait');
    assert_eq(503, http('GET', "$base/iclock/getrequest?SN=X")[0], 'terminals ask again later');
    touch("$testStorage/restoring.flag", time() - 7200);
    assert_eq(200, $get($admin, '/')[0], 'not for ever if the computer was switched off meanwhile');
    unlink("$testStorage/restoring.flag");

    foreach (['backup_time' => '02:00', 'backup_keep_days' => '30', 'backup_copy_to' => ''] as $k => $v) {
        Settings::set($k, $v);
    }
    DB::run("DELETE FROM users WHERE username LIKE 'bk.%'");
});

test('web: reports of absence and attendance say what the pages say; each person gets only what they may see', function () use ($base, $policy) {
    $before = array_map(static fn ($k) => Settings::get($k), array_combine(array_keys($policy), array_keys($policy)));
    foreach ($policy as $k => $v) {
        Settings::set($k, $v);
    }
    $dept = DB::insert('departments', ['name' => 'Reported']);
    $lead = DB::insert('employees', ['code' => 'RP-L', 'first_name' => 'Rep', 'last_name' => 'Leader', 'hire_date' => '2022-01-01']);
    $ids = [];
    // May 2023: Friday and Saturday are off. RP-1 absent on the 2nd, 3rd and 4th, RP-2 late on the 8th, RP-3 (another leader's) always there
    foreach (['RP-1' => $lead, 'RP-2' => $lead, 'RP-3' => null] as $code => $leader) {
        $ids[$code] = $id = DB::insert('employees', ['code' => $code, 'first_name' => 'Person', 'last_name' => $code, 'hire_date' => '2023-01-01', 'base_salary' => 1200, 'department_id' => $dept, 'team_leader_id' => $leader]);
        for ($d = 1; $d <= 31; $d++) {
            $date = sprintf('2023-05-%02d', $d);
            if (!in_array((int) gmdate('w', wall_ts("$date 00:00:00")), [5, 6], true) && !($code === 'RP-1' && $d >= 2 && $d <= 4)) {
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date " . ($code === 'RP-2' && $d === 8 ? '09:45:00' : '09:00:00'), 'source' => 'manual']);
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => "$date 17:00:00", 'source' => 'manual']);
            }
        }
    }
    $run = PayrollService::generate('2023-05', null);
    DB::update('payroll_runs', ['status' => 'finalized'], 'id = ?', [$run]);
    $login = static function (string $name, string $role, ?int $emp, ?string $permissions = null) use ($base): string {
        DB::insert('users', ['username' => $name, 'password_hash' => password_hash('report12345', PASSWORD_DEFAULT), 'role' => $role, 'employee_id' => $emp] + ($permissions === null ? [] : ['permissions' => $permissions]));
        return web_login($base, $name, 'report12345');
    };
    $get = static fn (string $cookie, string $path) => http('GET', $base . $path, '', 'text/plain', [$cookie]);
    $column = static fn (array $rows, string $name): array => array_map(static fn ($r) => $r[array_search($name, $rows[0], true)] ?? '', array_slice($rows, 1));
    try {
        $admin = $login('rep.admin', 'admin', null);
        [$code, $page] = $get($admin, '/reports');
        assert_true($code === 200 && str_contains($page, '/reports/absence-months') && str_contains($page, '/reports/payroll') && str_contains($page, '/reports/users'));

        $may = "from=2023-05-01&to=2023-05-31&department_id=$dept";
        [$code, $page] = $get($admin, "/reports/absence-days?$may");
        assert_true($code === 200 && substr_count($page, '>RP-1<') === 3 && !str_contains($page, '>RP-2<') && str_contains($page, 'export=pdf') && str_contains($page, 'export=xlsx'), 'three days');
        $rows = report_rows($get($admin, "/reports/absence-days?$may&export=xlsx")[1]);
        assert_eq([['2023-05-02', '2023-05-03', '2023-05-04', 'Total'], ['1', '3', '3', '7']], [$column($rows, 'Date'), $column($rows, 'Deduction (days)')], 'the first day is one, the ones after it three');
        // only part of the month: what a day costs still depends on the days before it
        $rows = report_rows($get($admin, "/reports/absence-days?from=2023-05-03&to=2023-05-03&department_id=$dept&export=xlsx")[1]);
        assert_eq([['2023-05-03', '3']], array_map(null, array_slice($column($rows, 'Date'), 0, 1), array_slice($column($rows, 'Deduction (days)'), 0, 1)));
        $rows = report_rows($get($admin, "/reports/absence-months?year=2023&employee_id={$ids['RP-1']}&export=xlsx")[1]);
        assert_eq('3', $column($rows, 'May')[0], 'by month');
        $rows = report_rows($get($admin, "/reports/absence-runs?$may&export=xlsx")[1]);
        assert_eq([['RP-1'], ['3']], [array_slice($column($rows, 'Code'), 0, 1), array_slice($column($rows, 'Days in a row'), 0, 1)], 'in a row');
        $rows = report_rows($get($admin, "/reports/late-days?$may&export=xlsx")[1]);
        assert_eq(['2023-05-08', 'RP-2'], [$column($rows, 'Date')[0], $column($rows, 'Code')[0]], 'late');
        $rows = report_rows($get($admin, "/reports/attendance-months?month=2023-05&department_id=$dept&export=xlsx")[1]);
        assert_eq([['RP-1', 'RP-2', 'RP-3'], ['3', '0', '0'], ['0', '1', '0']], array_map(static fn ($c) => array_slice($column($rows, $c), 0, 3), ['Code', 'Absent', 'Late days']));
        $text = pdf_text($get($admin, "/reports/attendance-sheet?month=2023-05&department_id=$dept&export=pdf")[1]);
        assert_true(str_contains($text, 'RP-1') && str_contains($text, 'P = Present') && str_contains($text, 'May 2023') && str_contains($text, 'Reported'), 'the month sheet as PDF, with its letters and filters');
        assert_true(str_contains($get($admin, "/reports/attendance-days?from=2023-01-01&to=2023-12-31&department_id=$dept")[1], fmt_date('2023-04-03')), 'a long period is cut, and the page says so');
        assert_eq([404, 200], [$get($admin, '/reports/nothing')[0], $get($admin, '/reports/employees?q=%27%22&department_id=x&from=2023-99-99')[0]]);

        // the buttons of the pages give the same report
        foreach (["/attendance?date=2023-05-02&department_id=$dept", "/attendance/monthly?month=2023-05&department_id=$dept", "/attendance/employee/{$ids['RP-1']}?month=2023-05", "/employees?department_id=$dept", "/employees/{$ids['RP-1']}/export?year=2023",
            "/payroll/$run/export", '/leaves', '/leaves/balances', '/permissions', '/missions', '/approvals', '/schedules', '/devices/link', '/messages', '/complaints'] as $path) {
            [$code, $file, $headers] = $get($admin, $path . (str_contains($path, '?') ? '&' : '?') . 'export=pdf');
            assert_true($code === 200 && str_starts_with($file, '%PDF-') && str_contains(is_array($headers) ? implode("\n", $headers) : (string) $headers, '.pdf"'), "$path as PDF");
        }
        $slips = pdf_text($get($admin, "/payroll/$run/payslips?company_id=")[1]);
        assert_true(str_contains($slips, 'Person RP-1') && str_contains($slips, 'Person RP-3') && str_contains($slips, 'Net pay'), 'all payslips in one file');

        // pages one by one: payroll without the rest, and the rest without payroll
        $pay = $login('rep.pay', 'finance', null, 'payroll');
        assert_eq([200, 200, 404, 404], array_map(static fn ($k) => $get($pay, "/reports/$k")[0], ['payroll', 'payroll-months', 'absence-days', 'employees']));
        $att = $login('rep.att', 'hr', null, 'attendance');
        assert_eq([200, 404, 404, 404], array_map(static fn ($k) => $get($att, "/reports/$k")[0], ['absence-days', 'payroll', 'leaves', 'users']));

        // a team leader: their people only, and no payroll
        $leader = $login('rep.lead', 'employee', $lead);
        [$code, $page] = $get($leader, '/reports');
        assert_true($code === 200 && str_contains($page, '/reports/absence-days') && !str_contains($page, '/reports/payroll') && !str_contains($page, '/reports/employees"') && !str_contains($page, '/reports/adjustments'));
        $rows = report_rows($get($leader, '/reports/attendance-months?month=2023-05&export=xlsx')[1]);
        assert_eq(['RP-1', 'RP-2', 'Total'], $column($rows, 'Code'), 'only their people');
        assert_true(!str_contains(pdf_text($get($leader, "/reports/attendance-days?$may&export=pdf")[1]), 'RP-3'), 'also when they ask for the whole department');
        assert_true(!str_contains($get($leader, '/reports/absence-days')[1], 'RP-3'), 'nor in the list of names');
        assert_eq([403, 404, 404, 404], [$get($leader, "/reports/attendance-days?employee_id={$ids['RP-3']}&export=xlsx")[0], $get($leader, '/reports/payroll?export=xlsx')[0], $get($leader, '/reports/employees')[0], $get($leader, '/reports/users')[0]]);

        // an employee: their own pages, and their own payslip without the money
        $worker = $login('rep.one', 'employee', $ids['RP-1']);
        assert_eq([403, 404], [$get($worker, '/reports')[0], $get($worker, '/reports/absence-days?export=pdf')[0]]);
        assert_true(!str_contains($get($worker, '/me')[1], 'href="/reports"') && str_contains($get($leader, '/me')[1], 'href="/reports"'), 'not in their menu');
        $rows = report_rows($get($worker, '/me/attendance?month=2023-05&export=xlsx&employee_id=' . $ids['RP-3'])[1]);
        assert_true(count($rows) === 33 && array_unique(array_slice($column($rows, 'Code'), 0, 31)) === ['RP-1'], 'their month, whatever is asked');
        foreach (['/me/leaves', '/me/permissions', '/me/missions', '/me/payslips', '/me/attendance'] as $path) {
            $text = pdf_text($get($worker, "$path?export=pdf")[1]);
            assert_true(str_contains($text, 'Person RP-1') && !str_contains($text, 'RP-3'), "$path as PDF");
        }
        $slip = DB::one('SELECT * FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $ids['RP-1']]);
        $own = pdf_text($get($worker, "/payslips/{$slip['id']}?export=pdf")[1]);
        assert_true(str_contains($own, 'Total deductions') && !str_contains($own, 'Net pay') && !str_contains($own, money($slip['net_pay'], false)) && !str_contains($own, '40.00'), 'their payslip: days, not money');
        assert_true(!str_contains(pdf_text($get($worker, '/me/payslips?export=pdf')[1]), 'Net pay'));
        assert_true(str_contains(pdf_text($get($admin, "/payslips/{$slip['id']}?export=pdf")[1]), money($slip['net_pay'], false)), 'HR and Finance see the money');
        $other = DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $ids['RP-3']]);
        assert_eq([404, 403, 403], [$get($worker, "/payslips/$other?export=pdf")[0], $get($worker, "/payroll/$run/payslips")[0], $get($worker, "/attendance/employee/{$ids['RP-3']}?export=pdf")[0]]);
    } finally {
        DB::run("DELETE FROM users WHERE username LIKE 'rep.%'");
        DB::run('DELETE FROM payroll_runs WHERE id = ?', [$run]);
        DB::run("DELETE FROM employees WHERE code LIKE 'RP-%'");
        DB::run('DELETE FROM departments WHERE id = ?', [$dept]);
        foreach ($before as $k => $v) {
            Settings::set($k, (string) $v);
        }
    }
});

test('xlsx: a total that adds up its column follows the filter of the sheet; any other total stays as it is', function () {
    $file = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
    file_put_contents($file, Xlsx::write([['name' => 'Pay', 'headers' => ['Code', 'Net', 'Days', 'Rate', 'Mixed'], 'rows' => [['007', '10.10', 1, 50, 1], ['E2', '20.20', '', 70, 'x'], ['E3', '30.30', 2.5, 60, 2]],
        'totals' => [0 => 'Total', 1 => '60.60', 2 => 3.5, 3 => 60, 4 => 3]]], false, ['logo' => '', 'lines' => ['Co', 'Pay', '', '']]));
    $xml = (string) App\Services\Zip::open($file)?->getFromName('xl/worksheets/sheet1.xml');
    $rows = report_rows((string) file_get_contents($file));
    unlink($file);
    preg_match_all('#<f>([^<]*)</f><v>([^<]*)</v>#', $xml, $m);
    assert_eq([['SUBTOTAL(109,B7:B9)', 'SUBTOTAL(109,C7:C9)'], ['60.6', '3.5']], [$m[1], $m[2]], 'not the average, nor a column with words');
    assert_eq(['Total', '60.6', '3.5', '60', '3'], $rows[4], 'read back as numbers');
    assert_true(str_contains($xml, '<autoFilter ref="A6:E9"/>'), 'the filter leaves the total alone');
});

test('web: one payroll for every branch: each with its total, the sheet branch by branch, and a closed month that stays when people move', function () use ($base) {
    $cairo = DB::insert('branches', ['name' => 'Pay القاهرة']);
    $alex = DB::insert('branches', ['name' => 'Pay Alex']);
    $ids = [];
    foreach (['PB-1' => ['Zed', $cairo, 3000], 'PB-2' => ['Mai', $alex, 2000], 'PB-3' => ['Adam', $cairo, 1000], 'PB-4' => ['Basma', null, 500]] as $code => [$name, $branch, $salary]) {
        $ids[$code] = $id = DB::insert('employees', ['code' => $code, 'first_name' => $name, 'last_name' => 'Pay', 'hire_date' => '2023-01-01', 'base_salary' => $salary, 'branch_id' => $branch]);
        for ($d = 1; $d <= 30; $d++) {
            foreach (['09:00:00', '17:00:00'] as $time) {
                DB::insert('attendance_logs', ['employee_id' => $id, 'punch_time' => sprintf('2023-06-%02d %s', $d, $time), 'source' => 'manual']);
            }
        }
    }
    $login = static function (string $name, string $role, string $permissions) use ($base): string {
        DB::insert('users', ['username' => $name, 'password_hash' => password_hash('branch12345', PASSWORD_DEFAULT), 'role' => $role, 'permissions' => $permissions]);
        return web_login($base, $name, 'branch12345');
    };
    $run = PayrollService::generate('2023-06', null);
    try {
        $hr = $login('pb.hr', 'hr', 'payroll,employees');
        $fin = $login('pb.fin', 'finance', 'payroll_approve');
        $get = static fn (string $path, ?string $cookie = null) => http('GET', $base . $path, '', 'text/plain', [$cookie ?? $hr]);
        $post = static function (string $cookie, string $path, array $data = []) use ($base, $get): int {
            preg_match('/name="_csrf" value="([^"]+)"/', $get('/payroll', $cookie)[1] . $get('/account', $cookie)[1], $m);
            return http('POST', $base . $path, http_build_query(['_csrf' => $m[1]] + $data), 'application/x-www-form-urlencoded', [$cookie])[0];
        };
        $net = static fn (string ...$codes): float => (float) DB::val('SELECT SUM(net_pay) FROM payslips WHERE run_id = ? AND employee_id IN (' . DB::in($codes) . ')', [$run, ...array_map(static fn ($c) => $ids[$c], $codes)]);
        // the tile of a branch as [net pay, people, chosen, where it leads]; null when there is none
        $tile = static function (string $page, string $name): ?array {
            return preg_match('#<(a|div) class="branch-tile[^"]*"([^>]*)><b>' . preg_quote($name, '#') . '</b>\s*<span class="num">([^<]*)</span><small>[^<]*: (\d+)</small>#u', $page, $m)
                ? [(float) str_replace(',', '', $m[3]), (int) $m[4], str_contains($m[2], 'aria-current'), $m[1] === 'a'] : null;
        };
        $order = static fn (string $page): array => preg_match_all('#<small class="muted">(PB-\d)#', $page, $m) ? $m[1] : [];

        // the page: every branch with what it costs, everyone branch after branch, and who has none
        [$code, $page] = $get("/payroll/$run");
        assert_eq(200, $code);
        assert_eq([[$net('PB-1', 'PB-3'), 2, false, true], [$net('PB-2'), 1, false, true]], [$tile($page, 'Pay القاهرة'), $tile($page, 'Pay Alex')]);
        assert_eq([(float) DB::val('SELECT SUM(net_pay) FROM payslips WHERE run_id = ?', [$run]), (int) DB::val('SELECT COUNT(*) FROM payslips WHERE run_id = ?', [$run]), true, true], $tile($page, 'All branches'));
        assert_eq(['PB-2', 'PB-3', 'PB-1'], array_slice($order($page), 0, 3), 'Alex, then Cairo by name');
        assert_true(str_contains($page, 'Choose their branch before you close the month') && str_contains($page, 'branch_id=none') && !str_contains($page, 'It goes for everyone in the month'));
        [, $page] = $get("/payroll/$run?branch_id=none");
        assert_true(str_contains($page, 'href="/employees/' . $ids['PB-4'] . '/edit"') && str_contains($page, '2023-06 · No branch') && !str_contains($page, 'PB-1'), 'those without a branch, to choose it');

        // one branch: its name, its people and its total
        [, $page] = $get("/payroll/$run?branch_id=$cairo");
        assert_eq(['PB-3', 'PB-1'], $order($page));
        assert_eq([2, true], array_slice($tile($page, 'Pay القاهرة'), 1, 2), 'the chosen one');
        assert_eq([$net('PB-2'), 1, false, true], $tile($page, 'Pay Alex'), 'the others stay beside it');
        assert_true(str_contains($page, 'Payroll 2023-06 · Pay القاهرة') && str_contains($page, 'Total · Pay القاهرة') && str_contains($page, money($net('PB-1', 'PB-3'))), 'whose numbers these are');
        assert_true(str_contains($page, 'It goes for everyone in the month'), 'sending is for the whole month');

        // the sheet: one for all, the branch next to the name, the total a formula of the rows on the screen
        $file = $get("/payroll/$run/export?export=xlsx")[1];
        $rows = report_rows($file);
        assert_eq(['Code', 'Employee', 'Branch'], array_slice($rows[0], 0, 3));
        $people = array_map(static fn ($r) => [$r[0], $r[2]], array_slice($rows, 1, -1));
        assert_eq([['PB-2', 'Pay Alex'], ['PB-3', 'Pay القاهرة'], ['PB-1', 'Pay القاهرة'], ['PB-4', 'No branch']], array_values(array_filter($people, static fn ($r) => str_starts_with($r[0], 'PB-'))));
        $blocks = array_values(array_filter(array_column($people, 1), static fn ($b, $i) => $i === 0 || $b !== $people[$i - 1][1], ARRAY_FILTER_USE_BOTH));
        assert_true($blocks === array_unique($blocks) && end($blocks) === 'No branch', 'each branch in one block, those without one at the end');
        $path = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($path, $file);
        $xml = (string) App\Services\Zip::open($path)?->getFromName('xl/worksheets/sheet1.xml');
        unlink($path);
        assert_true(str_contains($xml, '<f>SUBTOTAL(109,AB7:AB' . (count($rows) + 4) . ')</f>') && $rows[0][27] === 'Net pay', 'the net pay follows the filter');
        [, $file, $headers] = $get("/payroll/$run/export?export=xlsx&branch_id=$cairo");
        $rows = report_rows($file);
        assert_eq([['PB-3', 'PB-1', 'Total'], $net('PB-1', 'PB-3')], [array_column(array_slice($rows, 1), 0), (float) end($rows)[27]]);
        assert_true(str_contains(implode("\n", $headers), "filename=\"payroll-2023-06-Pay.xlsx\"; filename*=UTF-8''payroll-2023-06-Pay-" . rawurlencode('القاهرة') . '.xlsx'), 'the branch is in the name of the file');
        $text = pdf_text($get("/payroll/$run/export?export=pdf&branch_id=$alex")[1]);
        assert_true(str_contains($text, 'Branch: Pay Alex') && str_contains($text, 'PB-2') && !str_contains($text, 'PB-1'));
        assert_true(str_contains(pdf_text($get("/payroll/$run/export?export=pdf")[1]), "Pay Alex\n"), 'a column in the PDF');
        assert_eq(1, substr_count(pdf_text($get("/payroll/$run/payslips?branch_id=$alex")[1]), "Net pay\n"), 'the payslips of one branch');
        $rows = report_rows($get('/reports/payroll-branches?month=2023-06&export=xlsx')[1]);
        assert_eq([['Pay Alex', '1', $net('PB-2')], ['Pay القاهرة', '2', $net('PB-1', 'PB-3')]], array_values(array_filter(array_map(static fn ($r) => [$r[0], $r[1], (float) $r[7]], $rows), static fn ($r) => str_starts_with($r[0], 'Pay '))));
        $rows = report_rows($get('/reports/payroll-deductions?month=2023-06&export=xlsx')[1]);
        assert_eq('Branch', $rows[0][2]);

        // an open month follows the employee; from the moment it is sent it stays as it was
        $branch = static fn (string $code): string => preg_match('#<small class="muted">' . $code . '.*?</td>\s*<td>(.*?)</td>#s', $get("/payroll/$run")[1], $m) ? trim(strip_tags($m[1])) : '';
        $move = static fn (string $code, ?int $to) => DB::update('employees', ['branch_id' => $to], 'id = ?', [$ids[$code]]);
        $move('PB-1', $alex);
        assert_eq('Pay Alex', $branch('PB-1'), 'a draft');
        assert_eq(302, $post($hr, "/payroll/$run/submit"));
        $move('PB-1', $cairo);
        $move('PB-4', $cairo);
        assert_eq(['Pay Alex', 'No branch'], [$branch('PB-1'), $branch('PB-4')], 'sent to Finance');
        assert_true(!str_contains($get("/payroll/$run")[1], 'Choose their branch before you close the month'), 'nothing to choose any more');
        $post($hr, "/payroll/$run/withdraw");
        assert_eq(['Pay القاهرة', 'Pay القاهرة'], [$branch('PB-1'), $branch('PB-4')], 'taken back');
        $post($hr, "/payroll/$run/submit");
        $move('PB-1', $alex);
        assert_eq(302, $post($fin, "/payroll/$run/approve"));
        assert_eq(['finalized', 'Pay القاهرة'], [DB::val('SELECT status FROM payroll_runs WHERE id = ?', [$run]), $branch('PB-1')], 'as HR sent it');
        $slip = (int) DB::val('SELECT id FROM payslips WHERE run_id = ? AND employee_id = ?', [$run, $ids['PB-1']]);
        assert_true(str_contains($get("/payslips/$slip")[1], 'Branch: Pay القاهرة'), 'on the payslip too');
        assert_eq(['PB-3', 'PB-4', 'PB-1'], $order($get("/payroll/$run?branch_id=$cairo")[1]), 'and in the filter');

        // the upgrade: closed months get the branch people are in now, drafts nothing
        $draft = PayrollService::generate('2023-07', null);
        DB::pdo()->exec('ALTER TABLE payslips DROP FOREIGN KEY fk_slip_branch, DROP COLUMN branch_id, DROP COLUMN branch_name');
        Settings::set('schema_version', '44');
        Settings::flush();
        Installer::migrate();
        Settings::flush();
        assert_eq((string) Installer::SCHEMA_VERSION, Settings::get('schema_version'));
        $kept = static fn (int $r) => DB::val('SELECT branch_name FROM payslips WHERE run_id = ? AND employee_id = ?', [$r, $ids['PB-1']]);
        assert_eq(['Pay Alex', null], [$kept($run), $kept($draft)]);
        DB::run('DELETE FROM payroll_runs WHERE id = ?', [$draft]);

        // a branch deleted later is still written in the closed month
        DB::run('DELETE FROM branches WHERE id = ?', [$alex]);
        assert_eq('Pay Alex', $branch('PB-1'));
        assert_eq([$net('PB-1', 'PB-2'), 2, false, false], $tile($get("/payroll/$run")[1], 'Pay Alex'), 'its total too, with nothing to filter by');
    } finally {
        DB::run("DELETE FROM users WHERE username LIKE 'pb.%'");
        DB::run('DELETE FROM payroll_runs WHERE id = ? OR period = ?', [$run, '2023-07']);
        DB::run("DELETE FROM employees WHERE code LIKE 'PB-%'");
        DB::run('DELETE FROM branches WHERE id IN (?, ?)', [$cairo, $alex]);
    }
});

stop_server($server);
$reviewShift = DB::insert('shifts', ['name' => 'Regression', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 10, 'weekend_days' => '5,6']);
$reviewEmp = DB::insert('employees', ['code' => 'REG101', 'first_name' => 'Regression', 'last_name' => 'One', 'hire_date' => '2024-01-01', 'shift_id' => $reviewShift, 'device_pin' => '891723']);

test('attendance imports reject conflicting IDs and roll an overnight checkout into tomorrow', function () use ($reviewEmp) {
    $result = Importer::attendance([
        ['Code', 'Device PIN', 'Date', 'Check in', 'Check out'],
        ['REG101', '891723', '2025-03-03', '22:00', '06:00'],
        ['T1', '891723', '2025-03-04', '09:00', '17:00'],
    ], null);
    assert_eq([2, 1, 1], [$result['created'], $result['skipped'], count($result['errors'])]);
    assert_eq('2025-03-04 06:00:00', DB::val('SELECT MAX(punch_time) FROM attendance_logs WHERE employee_id = ?', [$reviewEmp]));
});

test('an overlapping mission and permission excuse the same minutes only once', function () use ($reviewEmp) {
    $d = '2025-03-05';
    foreach (['10:00:00', '17:00:00'] as $time) {
        DB::insert('attendance_logs', ['employee_id' => $reviewEmp, 'punch_time' => "$d $time", 'source' => 'manual']);
    }
    RequestService::createPermission($reviewEmp, $d, '09:15', '09:30', 'late_arrival', null, true);
    RequestService::createMission($reviewEmp, $d, $d, '09:00', '09:30', 'Office', null, true);
    assert_eq(30, AttendanceEngine::compute($d, $d)[$reviewEmp]['days'][$d]['late']);
});

test('one leave request reserves working days in both leave years and checks the second balance', function () use ($reviewEmp) {
    $type = DB::insert('leave_types', ['name' => 'Year boundary', 'days_per_year' => 1, 'waiting_months' => 0]);
    $hired = DB::val('SELECT hire_date FROM employees WHERE id = ?', [$reviewEmp]);
    $pending = static function (string $on) use ($reviewEmp, $type): float {
        $rows = array_filter(LeaveService::balances($reviewEmp, $on), static fn ($b) => (int) $b['type']['id'] === $type);
        return reset($rows)['pending'];
    };
    foreach ([null, '2024-01-01', '2024-10-08'] as $hire) { // the calendar year, a hire date on 1 January, and one in the middle of the year
        DB::update('employees', ['hire_date' => $hire], 'id = ?', [$reviewEmp]);
        [$last, $first, $later] = $hire === '2024-10-08' ? ['2025-10-07', '2025-10-08', '2025-10-13'] : ['2025-12-31', '2026-01-01', '2026-01-05'];
        $id = LeaveService::create($reviewEmp, $type, $last, $first, null);
        assert_eq([1.0, 1.0, 0.0], [$pending($last), $pending($first), $pending('2028-01-01')]);
        assert_eq(2, count(json_decode(DB::val('SELECT days_by_year FROM leave_requests WHERE id = ?', [$id]), true)));
        assert_throws(fn () => LeaveService::create($reviewEmp, $type, $later, $later, null), DomainException::class);
        DB::update('leave_requests', ['days_by_year' => null], 'id = ?', [$id]);
        assert_eq([1.0, 1.0], [$pending($last), $pending($first)], 'worked out from the calendar when nothing was saved with it');
        if ($hire !== '2024-10-08') {
            DB::update('leave_requests', ['days_by_year' => '{"2025":2,"2026":3}'], 'id = ?', [$id]);
            assert_eq([2.0, 3.0], [$pending($last), $pending($first)], 'saved by calendar year, before version 39');
        }
        DB::run('DELETE FROM leave_requests WHERE id = ?', [$id]);
    }
    DB::update('employees', ['hire_date' => $hired], 'id = ?', [$reviewEmp]);
});

test('recalculation refuses a submitted or finalized payroll even after a stale draft check', function () {
    $id = DB::insert('payroll_runs', ['period' => '2042-03', 'status' => 'submitted']);
    foreach (['submitted', 'finalized'] as $status) {
        DB::update('payroll_runs', ['status' => $status], 'id = ?', [$id]);
        assert_throws(fn () => PayrollService::calculate($id, '2042-03'), DomainException::class);
        assert_throws(fn () => PayrollService::generate('2042-03', null), DomainException::class);
    }
});

test('reports: a PDF has the words, Arabic from right to left with joined letters, and the numbers as they are', function () {
    $report = ['title' => 'تقرير الغياب', 'file' => 'x', 'info' => ['Month' => 'ديسمبر 2026'], 'sheets' => [
        ['name' => 'x', 'headers' => ['Employee', 'Absent', 'Net pay', 'Client'], 'rows' => [['أحمد (QA) سعيد', 3, '1234.50', 'hidden'], ['Mona 7', 0, '-20.00', 'hidden']], 'totals' => [0 => 'الإجمالي', 1 => 3], 'excel_only' => ['Client']],
    ]];
    $pdf = App\Core\Lang::using('ar', static fn () => App\Services\ReportFile::pdf($report));
    $text = pdf_text($pdf);
    $rtl = static fn (string $t): string => implode('', array_reverse(preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY)));
    assert_true(str_contains($text, $rtl('تقرير الغياب')), 'drawn from the right');
    assert_true(str_contains($text, $rtl('سعيد') . ' (QA) ' . $rtl('أحمد')), 'Latin inside Arabic, with its brackets');
    assert_true(str_contains($text, '1,234.50') && str_contains($text, '-20.00') && str_contains($text, 'Mona 7') && str_contains($text, '2026'), 'numbers and Latin are not turned');
    assert_true(!str_contains($text, 'hidden') && !str_contains($text, $rtl('العميل')), 'a column for Excel only');
    assert_true(!str_contains($text, '?'), 'every letter is in the font');
    // hundreds of lines go on to the next pages, with the column names again
    $long = ['title' => 'Long', 'file' => 'x', 'info' => [], 'sheets' => [['name' => 'x', 'headers' => ['Code', 'Employee'], 'rows' => array_map(static fn ($i) => ["C$i", "Person $i"], range(1, 200))]]];
    $text = pdf_text(App\Core\Lang::using('en', static fn () => App\Services\ReportFile::pdf($long)));
    $pages = (int) (preg_match('/Page 1 of (\d+)/', $text, $m) ? $m[1] : 0);
    assert_true($pages >= 3 && substr_count($text, "Code\n") === $pages && str_contains($text, "C200\n") && str_contains($text, "Page $pages of $pages"), "$pages pages");
    // an empty report is a page that says so
    assert_true(str_contains(pdf_text(App\Core\Lang::using('en', static fn () => App\Services\ReportFile::pdf(['title' => 'Empty', 'file' => 'x', 'sheets' => [['name' => 'x', 'headers' => ['Code'], 'rows' => []]]]))), 'Nothing to show.'));
});

test('reports: every one of them opens in Arabic and English, each line has all its columns, and every column has an Arabic name', function () {
    $admin = ['id' => 0, 'role' => 'admin', 'employee_id' => null, 'permissions' => null];
    $all = App\Services\Reports::forUser($admin);
    assert_true(count($all) >= 40, count($all) . ' reports');
    foreach (['en', 'ar'] as $lang) {
        App\Core\Lang::using($lang, static function () use ($all, $admin, $lang): void {
            foreach (array_keys($all) as $key) {
                $report = App\Services\Reports::find($key, $admin);
                assert_true($report !== null && $report['only'] === null, $key);
                $f = ['from' => '2025-03-01', 'to' => '2025-03-31', 'month' => '2025-03', 'year' => 2025] + App\Services\Reports::filters($report);
                $sheet = App\Services\Reports::build($report, $f)['sheets'][0];
                foreach ($sheet['rows'] as $row) {
                    assert_eq(count($sheet['headers']), count($row), "$key: a column for each value");
                    assert_true(array_is_list($row), "$key: values in the order of the columns");
                }
                assert_eq([], array_values(array_diff($sheet['excel_only'] ?? [], $sheet['headers'])), "$key: names of columns that exist");
                foreach ($lang === 'ar' ? $sheet['headers'] : [] as $h) {
                    assert_true(preg_match('/\p{Arabic}|^\d+$/u', __($h)) === 1 || !preg_match('/^[A-Z][a-z]+( [a-z(]|$)/', $h) || str_contains($h, ' · '), "$key: \"$h\" has no Arabic name");
                }
            }
        });
    }
});

test('menu: a few sections, each with the pages the user may open; the open page is the longest address that matches', function () {
    $emp = DB::insert('employees', ['code' => 'NAV-1', 'first_name' => 'Nav', 'last_name' => 'One', 'hire_date' => '2024-01-01']);
    $lead = DB::insert('employees', ['code' => 'NAV-2', 'first_name' => 'Nav', 'last_name' => 'Lead', 'hire_date' => '2024-01-01']);
    $clerk = DB::insert('employees', ['code' => 'NAV-3', 'first_name' => 'Nav', 'last_name' => 'Clerk', 'hire_date' => '2024-01-01']);
    try {
        $user = static fn (string $name, string $role, ?int $employee = null) => DB::one('SELECT * FROM users WHERE id = ?', [DB::insert('users', ['username' => $name, 'password_hash' => 'x', 'role' => $role, 'employee_id' => $employee])]);
        $keys = static fn (array $u, string $path = '/') => array_column(Nav::sections($u, $path), 'key');
        $open = static function (array $u, string $path): array {
            $out = [];
            foreach (Nav::sections($u, $path) as $s) {
                foreach ($s['items'] as $i) {
                    if ($i['active']) {
                        $out[] = $s['key'] . ' ' . $i['href'];
                    }
                }
                assert_eq($s['active'], in_array(true, array_column($s['items'], 'active'), true), "$path: a section is open when one of its pages is");
            }
            return $out;
        };
        $admin = $user('nav.admin', 'admin');
        $hr = $user('nav.hr', 'hr', $clerk);
        $worker = $user('nav.emp', 'employee', $emp);
        assert_eq(['home', 'employees', 'attendance', 'requests', 'payroll', 'reports', 'complaints', 'company', 'settings'], $keys($admin), 'nine sections for the admin');
        assert_eq(['home', 'employees', 'attendance', 'requests', 'payroll', 'reports', 'complaints', 'company', 'settings', 'me'], $keys($hr), 'HR has their own page too');
        assert_eq(['day', 'month', 'asks', 'payslips', 'mail', 'complain'], $keys($worker, '/me'), 'an employee sees only their own pages');
        $pages = static fn (array $u) => array_merge(...array_map(static fn ($s) => array_column($s['items'], 'href'), Nav::sections($u, '/')));
        assert_true(in_array('/users', $pages($admin), true) && !in_array('/users', $pages($hr), true), 'only the admin has the users page');
        assert_eq(count($pages($hr)), count(array_unique($pages($hr))), 'no page twice');

        assert_eq(['home /'], $open($admin, '/'));
        assert_eq(['employees /employees'], $open($admin, '/employees/12'), 'an employee belongs to All employees');
        assert_eq(['employees /employees/core'], $open($admin, '/employees/core'));
        assert_eq(['attendance /attendance/monthly'], $open($admin, '/attendance/monthly'));
        assert_eq(['requests /leaves/balances'], $open($admin, '/leaves/balances'));
        assert_eq(['settings /settings/emails'], $open($admin, '/settings/emails'), 'not /settings/email');
        assert_eq(['payroll /payroll'], $open($admin, '/payroll/7'));
        assert_eq(['asks /me/leaves'], $open($worker, '/me/leaves'));
        assert_eq([], $open($admin, '/account'), 'the account page is not in the menu');

        // someone who gets requests to approve, with a team
        DB::update('employees', ['team_leader_id' => $lead], 'id = ?', [$emp]);
        $leader = $user('nav.lead', 'employee', $lead);
        assert_eq(['day', 'team', 'approvals', 'month', 'asks', 'payslips', 'mail', 'complain'], $keys($leader, '/team'), 'a team leader has My team and Approvals');
        assert_eq(['team /team'], $open($leader, '/team/' . $emp));
    } finally {
        DB::run("DELETE FROM users WHERE username LIKE 'nav.%'");
        DB::update('employees', ['team_leader_id' => null], 'id = ?', [$emp]);
        DB::run('DELETE FROM employees WHERE id IN (?, ?, ?)', [$emp, $lead, $clerk]);
    }
});

finish();
