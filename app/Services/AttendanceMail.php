<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Lang;
use App\Core\Settings;

/**
 * Attendance emails to employees (Settings → Email notifications):
 *   - every morning from 08:00: yesterday's lateness and absence;
 *   - on the first days of a month: last month's attendance summary.
 * Each employee also gets the same notice in the bell. runDue() is called by scripts/send-emails.php and after
 * web pages, and sends each day / month only once.
 */
final class AttendanceMail
{
    public const SEND_HOUR = 8;          // yesterday is sent from 08:00 (night shifts and late downloads are in by then)
    public const MONTHLY_UNTIL_DAY = 3;  // a month's summary goes out on days 1–3 of the next month, never later

    /** True when a day or a month is waiting to be sent (cheap: a few cached setting reads). */
    public static function isDue(?int $now = null): bool
    {
        [$daily, $monthly, $yesterday, $lastMonth] = self::plan($now ?? time());
        return ($daily && (string) Settings::get('attendance_mail_day') < $yesterday)
            || ($monthly && (string) Settings::get('attendance_mail_month') < $lastMonth);
    }

    /** @return array{0:bool,1:bool,2:string,3:string} daily on, monthly on today, yesterday, last month */
    private static function plan(int $now): array
    {
        if (!Mailer::enabled() || (int) date('G', $now) < self::SEND_HOUR) {
            return [false, false, '', ''];
        }
        return [
            Settings::bool('email_late') || Settings::bool('email_absent'),
            Settings::bool('email_monthly') && (int) date('j', $now) <= self::MONTHLY_UNTIL_DAY,
            date('Y-m-d', strtotime(date('Y-m-d', $now) . ' -1 day')),
            date('Y-m', strtotime(date('Y-m-01', $now) . ' -1 month')),
        ];
    }

    /** @return array{day:?string, month:?string, late:int, absent:int, summaries:int} */
    public static function runDue(?int $now = null): array
    {
        $result = ['day' => null, 'month' => null, 'late' => 0, 'absent' => 0, 'summaries' => 0];
        if (!self::isDue($now)) {
            return $result;
        }
        [$daily, $monthly, $yesterday, $lastMonth] = self::plan($now ?? time());
        if (!(int) DB::val('SELECT GET_LOCK(?, 0)', ['sama_attendance_mail'])) {
            return $result; // another request is sending them right now
        }
        try {
            Settings::flush(); // re-read the markers now that we hold the lock
            if ($daily && (string) Settings::get('attendance_mail_day') < $yesterday) {
                Settings::set('attendance_mail_day', $yesterday); // first: a crash skips a day rather than sending it twice
                $result = ['day' => $yesterday] + self::daily($yesterday) + $result;
            }
            if ($monthly && (string) Settings::get('attendance_mail_month') < $lastMonth) {
                Settings::set('attendance_mail_month', $lastMonth);
                $result['month'] = $lastMonth;
                $result['summaries'] = self::monthly($lastMonth);
            }
        } finally {
            DB::val('SELECT RELEASE_LOCK(?)', ['sama_attendance_mail']);
        }
        return $result;
    }

    /** Lateness and absence of one day. @return array{late:int, absent:int} */
    public static function daily(string $date): array
    {
        $count = ['late' => 0, 'absent' => 0];
        $want = ['late' => Settings::bool('email_late'), 'absent' => Settings::bool('email_absent')];
        foreach (AttendanceEngine::computeChunked($date, $date) as $id => $row) {
            $d = $row['days'][$date] ?? null;
            $kind = match (true) {
                $d === null => null,
                $d['status'] === 'late' && $d['late'] > 0 => 'late',
                $d['status'] === 'absent' => 'absent',
                default => null,
            };
            if ($kind === null || !$want[$kind]) {
                continue;
            }
            $data = ['date' => $date, 'late' => (int) $d['late'], 'start' => substr((string) $d['shift_start'], 11, 5), 'in' => $d['in'] ? substr((string) $d['in'], 11, 5) : null];
            self::deliver((int) $id, 'attendance_' . $kind, $data, '/me/attendance?month=' . substr($date, 0, 7));
            $count[$kind]++;
        }
        return $count;
    }

    /** Last month's summary for every active employee who was scheduled to work. @return int how many */
    public static function monthly(string $month): int
    {
        [$from, $to] = month_bounds($month);
        $n = 0;
        foreach (AttendanceEngine::computeChunked($from, $to) as $id => $row) {
            $t = AttendanceEngine::summarize($row['days']);
            if ($t['scheduled'] === 0) {
                continue; // hired after the month
            }
            $data = ['month' => $month] + array_intersect_key($t, array_flip(['scheduled', 'present', 'late_days', 'late', 'absent', 'paid_leave', 'unpaid_leave', 'mission', 'worked', 'overtime', 'early']));
            self::deliver((int) $id, 'attendance_month', $data, '/me/attendance?month=' . $month);
            $n++;
        }
        return $n;
    }

    private static function deliver(int $employeeId, string $kind, array $data, string $link): void
    {
        Notifier::employees([$employeeId], $kind, $data, $link);
        $emp = DB::one('SELECT first_name, last_name, code, email FROM employees WHERE id = ?', [$employeeId]);
        if (!$emp || !filter_var((string) $emp['email'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        Lang::using(Notifier::language(), static function () use ($emp, $kind, $data, $link): void {
            $text = Notifier::text(['kind' => $kind, 'data' => json_encode($data), 'request_type' => null]);
            $rows = [__('Employee') => full_name($emp) . ' (' . $emp['code'] . ')'];
            if ($kind === 'attendance_late') {
                $rows += [__('Date') => fmt_date($data['date']), __('Shift starts') => $data['start'], __('Check in') => (string) $data['in'], __('Late') => fmt_minutes($data['late'])];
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
                    __('Overtime') => fmt_minutes((int) $data['overtime']),
                ];
            }
            $intro = $kind === 'attendance_month' ? '' : Mailer::paragraph($text['body']);
            Mailer::queue((string) $emp['email'], full_name($emp), Notifier::prefix() . $text['title'],
                Mailer::page($text['title'], $intro . Mailer::rows($rows), $link, __('My attendance')));
        });
    }
}
