<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Lang;
use App\Core\Settings;

/**
 * Attendance emails (Settings → Emails: when and to whom), each at its own time of day:
 *   - lateness and absence of the day before (default 08:00);
 *   - last month's attendance summary, on the first days of the month.
 * Each goes to whoever is ticked: the employee (and the same notice in their bell), their team leader (one list for
 * the team) and HR (one list for everyone). runDue() is called by scripts/send-emails.php and after web pages, and
 * sends each day / month only once.
 */
final class AttendanceMail
{
    public const MONTHLY_UNTIL_DAY = 3;  // a month's summary goes out on days 1–3 of the next month, never later

    /** True when a day or a month is waiting to be sent (cheap: a few cached setting reads). */
    public static function isDue(?int $now = null): bool
    {
        return self::due($now ?? time()) !== [];
    }

    /** @return array<string,string> type => the day (late, absent) or month (monthly) waiting to go out */
    private static function due(int $now): array
    {
        if (!Mailer::enabled()) {
            return [];
        }
        $out = [];
        $yesterday = date('Y-m-d', strtotime(date('Y-m-d', $now) . ' -1 day'));
        foreach (['late', 'absent'] as $type) {
            if (EmailTypes::mode($type) !== 'off' && EmailTypes::timeHasCome($type, $now) && (string) Settings::get("mail_day_$type") < $yesterday) {
                $out[$type] = $yesterday;
            }
        }
        $day = (int) date('j', $now);
        $lastMonth = date('Y-m', strtotime(date('Y-m-01', $now) . ' -1 month'));
        if (EmailTypes::mode('monthly') !== 'off' && $day <= self::MONTHLY_UNTIL_DAY && ($day > 1 || EmailTypes::timeHasCome('monthly', $now))
            && (string) Settings::get('attendance_mail_month') < $lastMonth) {
            $out['monthly'] = $lastMonth;
        }
        return $out;
    }

    /** @return array{day:?string, month:?string, late:int, absent:int, summaries:int} */
    public static function runDue(?int $now = null): array
    {
        $result = ['day' => null, 'month' => null, 'late' => 0, 'absent' => 0, 'summaries' => 0];
        $now ??= time();
        if (!self::due($now)) {
            return $result;
        }
        if (!DB::lock('sama_attendance_mail')) {
            return $result; // another request is sending them right now
        }
        try {
            Settings::flush(); // re-read the markers now that we hold the lock
            $due = self::due($now);
            foreach ($due as $type => $when) { // first: a crash skips a day rather than sending it twice
                Settings::set($type === 'monthly' ? 'attendance_mail_month' : "mail_day_$type", $when);
            }
            $kinds = array_values(array_intersect(['late', 'absent'], array_keys($due)));
            if ($kinds) {
                $result['day'] = $due[$kinds[0]];
                $result = self::daily($due[$kinds[0]], $kinds) + $result;
            }
            if (isset($due['monthly'])) {
                $result['month'] = $due['monthly'];
                $result['summaries'] = self::monthly($due['monthly']);
            }
        } finally {
            DB::unlock('sama_attendance_mail');
        }
        return $result;
    }

    /**
     * Lateness and absence of one day. @param ?list<string> $kinds late / absent (default: those switched on)
     * @return array{late:int, absent:int} how many employees were late / absent
     */
    public static function daily(string $date, ?array $kinds = null): array
    {
        $kinds ??= array_values(array_filter(['late', 'absent'], static fn ($k) => EmailTypes::mode($k) !== 'off'));
        $found = ['late' => [], 'absent' => []];
        foreach (AttendanceEngine::computeChunked($date, $date) as $id => $row) {
            $d = $row['days'][$date] ?? null;
            $kind = match (true) {
                $d === null => null,
                $d['status'] === 'late' && $d['late'] > 0 && !$d['late_free'] => 'late', // no email for the grace period
                $d['status'] === 'absent' => 'absent',
                default => null,
            };
            if ($kind === null || !in_array($kind, $kinds, true)) {
                continue;
            }
            $data = ['date' => $date, 'late' => (int) $d['late'], 'start' => substr((string) $d['shift_start'], 11, 5), 'in' => $d['in'] ? substr((string) $d['in'], 11, 5) : null];
            $found[$kind][(int) $id] = ['employee' => $row['employee'], 'data' => $data];
            if (in_array('employee', EmailTypes::to($kind), true)) {
                self::deliver((int) $id, 'attendance_' . $kind, $data, '/me/attendance?month=' . substr($date, 0, 7));
            }
        }
        foreach ($found as $kind => $people) {
            if ($people) {
                self::lists($kind, $people, ['date' => $date]);
            }
        }
        return ['late' => count($found['late']), 'absent' => count($found['absent'])];
    }

    /** Last month's summary for every employee who was scheduled to work. @return int how many */
    public static function monthly(string $month): int
    {
        [$from, $to] = month_bounds($month);
        $people = [];
        $toEmployee = in_array('employee', EmailTypes::to('monthly'), true);
        foreach (AttendanceEngine::computeChunked($from, $to) as $id => $row) {
            $t = AttendanceEngine::totals($row);
            if ($t['scheduled'] === 0) {
                continue; // hired after the month
            }
            $data = ['month' => $month] + array_intersect_key($t, array_flip(['scheduled', 'present', 'late_days', 'late', 'absent', 'paid_leave', 'unpaid_leave', 'mission', 'worked', 'overtime', 'overtime_off', 'overtime_after', 'early']));
            $people[(int) $id] = ['employee' => $row['employee'], 'data' => $data];
            if ($toEmployee) {
                self::deliver((int) $id, 'attendance_month', $data, '/me/attendance?month=' . $month);
            }
        }
        if ($people) {
            self::lists('monthly', $people, ['month' => $month]);
        }
        return count($people);
    }

    /**
     * The same day or month as one list: to each team leader for their team, and to HR for everyone.
     * @param array<int, array{employee:array, data:array}> $people
     */
    private static function lists(string $type, array $people, array $when): void
    {
        $leaders = EmailTypes::sends($type, 'team_leader') ? EmailTypes::teamLeaders(array_keys($people)) : [];
        $hr = EmailTypes::sends($type, 'hr') ? EmailTypes::hrEmails() : [];
        if (!$leaders && !$hr) {
            return;
        }
        uasort($people, static fn ($a, $b) => strcmp(full_name($a['employee']), full_name($b['employee'])));
        Lang::using(Notifier::language(), static function () use ($type, $people, $when, $leaders, $hr): void {
            $title = match ($type) {
                'late' => __('Late on :date', [':date' => fmt_date($when['date'])]),
                'absent' => __('Absent on :date', [':date' => fmt_date($when['date'])]),
                default => __('Attendance in :month', [':month' => $when['month']]),
            };
            $headers = match ($type) {
                'late' => [__('Employee'), __('Team / department'), __('Shift starts'), __('Check in'), __('Late')],
                'absent' => [__('Employee'), __('Team / department')],
                default => [__('Employee'), __('Present'), __('Late days'), __('Absent'), __('Leave') . ' (' . __('Paid') . ' / ' . __('Unpaid') . ')', overtime_label()],
            };
            $row = static function (array $p) use ($type): array {
                $e = $p['employee'];
                $d = $p['data'];
                $who = full_name($e) . ' (' . $e['code'] . ')';
                $where = (string) ($e['team'] ?: $e['department'] ?: '—');
                return match ($type) {
                    'late' => [$who, $where, time12($d['start']), time12($d['in']), fmt_minutes($d['late'])],
                    'absent' => [$who, $where],
                    default => [$who, $d['present'] . ' / ' . $d['scheduled'], $d['late_days'] . ' (' . (fmt_minutes((int) $d['late']) ?: '0:00') . ')',
                        $d['absent'], $d['paid_leave'] . ' / ' . $d['unpaid_leave'], overtime_text($d)],
                };
            };
            $link = $type === 'monthly' ? '/attendance/monthly?month=' . $when['month'] : '/attendance?date=' . $when['date'];
            foreach ($leaders as $leader) {
                $rows = array_map($row, array_values(array_intersect_key($people, array_flip($leader['employees']))));
                $intro = Mailer::paragraph(__('Your team: :n employee(s).', [':n' => count($rows)]));
                Mailer::queue($leader['email'], $leader['name'], Notifier::prefix() . $title,
                    Mailer::page($title, $intro . Mailer::table($headers, $rows), $type === 'monthly' ? '/team/monthly?month=' . $when['month'] : '/team', __('My team')), type: $type);
            }
            if ($hr) {
                $html = Mailer::page($title, Mailer::paragraph(__('Everyone: :n employee(s).', [':n' => count($people)]))
                    . Mailer::table($headers, array_map($row, array_values($people))), $link, __('Open attendance'));
                foreach ($hr as $email => $name) {
                    Mailer::queue($email, $name, Notifier::prefix() . $title, $html, type: $type);
                }
            }
        });
    }

    private static function deliver(int $employeeId, string $kind, array $data, string $link): void
    {
        Notifier::employees([$employeeId], $kind, $data, $link);
        $emp = DB::one('SELECT first_name, last_name, code, email FROM employees WHERE id = ?', [$employeeId]);
        if (!$emp || !filter_var((string) $emp['email'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $type = ['attendance_late' => 'late', 'attendance_absent' => 'absent'][$kind] ?? 'monthly';
        Lang::using(Notifier::language(), static function () use ($emp, $kind, $data, $link, $type): void {
            $text = Notifier::text(['kind' => $kind, 'data' => json_encode($data), 'request_type' => null]);
            $rows = [__('Employee') => full_name($emp) . ' (' . $emp['code'] . ')'];
            if ($kind === 'attendance_late') {
                $rows += [__('Date') => fmt_date($data['date']), __('Shift starts') => time12($data['start']), __('Check in') => time12($data['in']), __('Late') => fmt_minutes($data['late'])];
            } elseif ($kind === 'attendance_absent') {
                $rows += [__('Date') => fmt_date($data['date'])];
            } else {
                $rows += [
                    __('Present') => $data['present'] . ' / ' . $data['scheduled'],
                    __('Late days') => $data['late_days'] . ' (' . fmt_minutes((int) $data['late']) . ')',
                    __('Early leave') => fmt_minutes((int) $data['early']),
                    __('Absent') => $data['absent'],
                    __('Leave') => __('Paid') . ' ' . $data['paid_leave'] . ' · ' . __('Unpaid') . ' ' . $data['unpaid_leave'],
                    __('Mission') => $data['mission'],
                    __('Worked hours') => fmt_minutes((int) $data['worked']),
                    overtime_label() => ($ot = overtime_text($data)) === '—' ? '0' : $ot,
                ];
            }
            $intro = $kind === 'attendance_month' ? '' : Mailer::paragraph($text['body']);
            Mailer::queue((string) $emp['email'], full_name($emp), Notifier::prefix() . $text['title'],
                Mailer::page($text['title'], $intro . Mailer::rows($rows), $link, __('My attendance')), type: $type);
        });
    }
}
