<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * Turns raw punches into daily attendance records.
 *
 * Every employee day is a 24-hour window that starts 4 hours before the shift start
 * (so overnight shifts and late check-outs land on the right day). The first punch in the
 * window is the check-in and the last one the check-out, whatever key was pressed on the
 * terminal — the same "first in / last out" rule most fingerprint attendance software uses.
 */
final class AttendanceEngine
{
    public const PRE_SHIFT_SECONDS = 4 * 3600;

    public static function defaultShift(): array
    {
        $id = Settings::get('default_shift_id');
        $row = $id ? DB::one('SELECT * FROM shifts WHERE id = ?', [$id]) : null;
        $row ??= DB::one('SELECT * FROM shifts ORDER BY id LIMIT 1');
        return $row ?? [
            'id' => null, 'name' => 'Default', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
            'grace_minutes' => 15, 'weekend_days' => '5,6',
        ];
    }

    public static function shiftInfo(array $s): array
    {
        $start = self::toMinutes($s['start_time']);
        $end = self::toMinutes($s['end_time']);
        if ($end <= $start) {
            $end += 1440; // overnight
        }
        $weekend = array_map('intval', array_filter(explode(',', (string) $s['weekend_days']), 'strlen'));
        return [
            'name'    => $s['name'] ?? $s['shift_name'] ?? '',
            'start'   => $start,
            'end'     => $end,
            'minutes' => $end - $start,
            'grace'   => (int) $s['grace_minutes'],
            'weekend' => $weekend,
            'label'   => substr($s['start_time'], 0, 5) . '–' . substr($s['end_time'], 0, 5),
        ];
    }

    /** @return array<int,array> employees keyed by id, each with a resolved 'shift' */
    public static function employees(array $filter = []): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filter['employee_id'])) {
            $where[] = 'e.id = ?';
            $params[] = $filter['employee_id'];
        }
        if (array_key_exists('employee_ids', $filter)) {
            if (!$filter['employee_ids']) {
                return [];
            }
            $where[] = 'e.id IN (' . DB::in($filter['employee_ids']) . ')';
            array_push($params, ...array_map('intval', $filter['employee_ids']));
        }
        if (!empty($filter['department_id'])) {
            $where[] = 'e.department_id = ?';
            $params[] = $filter['department_id'];
        }
        if (!empty($filter['company_id'])) {
            $where[] = 'e.company_id = ?';
            $params[] = $filter['company_id'];
        }
        if (!empty($filter['team_id'])) { // with the teams inside it
            $where[] = '(e.team_id = ? OR e.team_id IN (SELECT id FROM teams WHERE parent_id = ?))';
            array_push($params, $filter['team_id'], $filter['team_id']);
        }
        if (!empty($filter['branch_id'])) {
            $where[] = 'e.branch_id = ?';
            $params[] = $filter['branch_id'];
        }
        if (empty($filter['include_inactive']) && empty($filter['employee_id'])) {
            $where[] = "e.status = 'active'";
        }
        $rows = DB::all(
            'SELECT e.id, e.code, e.first_name, e.last_name, e.hire_date, e.department_id, e.company_id, e.team_id, t.parent_id AS team_parent_id, e.branch_id, e.base_salary,
                    e.allowances, e.status, d.name AS department, c.name AS company, t.name AS team, b.name AS branch,
                    s.name AS shift_name, s.start_time, s.end_time, s.grace_minutes, s.weekend_days
               FROM employees e
               LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN companies c ON c.id = e.company_id
               LEFT JOIN teams t ON t.id = e.team_id
               LEFT JOIN branches b ON b.id = e.branch_id
               LEFT JOIN shifts s ON s.id = e.shift_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY e.first_name, e.last_name',
            $params
        );
        $default = null;
        $out = [];
        foreach ($rows as $r) {
            if ($r['start_time'] === null) {
                $default ??= self::defaultShift();
                $r['shift_name'] = $default['name'];
                $r['start_time'] = $default['start_time'];
                $r['end_time'] = $default['end_time'];
                $r['grace_minutes'] = $default['grace_minutes'];
                $r['weekend_days'] = $default['weekend_days'];
            }
            $r['shift'] = self::shiftInfo($r);
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /**
     * Same rows as compute(), a few hundred employees at a time, so a whole month for thousands
     * of employees (payroll, Excel exports) stays well inside PHP's memory limit.
     * @return \Generator<int,array{employee:array,days:array<string,array>}>
     */
    public static function computeChunked(string $from, string $to, array $filter = [], int $size = 250): \Generator
    {
        foreach (array_chunk(array_keys(self::employees($filter)), $size) as $ids) {
            yield from self::compute($from, $to, ['employee_ids' => $ids] + $filter);
        }
    }

    /**
     * @return array<int,array{employee:array,days:array<string,array>}>
     */
    public static function compute(string $from, string $to, array $filter = []): array
    {
        $employees = self::employees($filter);
        if (!$employees) {
            return [];
        }
        $ids = array_keys($employees);
        $in = DB::in($ids);

        $holidays = self::holidays($from, $to);

        $leaves = [];
        $rows = DB::all(
            "SELECT lr.employee_id, lr.start_date, lr.end_date, lt.name, lt.paid, lt.color
               FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id
              WHERE lr.status = 'approved' AND lr.start_date <= ? AND lr.end_date >= ? AND lr.employee_id IN ($in)",
            [$to, $from, ...$ids]
        );
        foreach ($rows as $l) {
            $last = min($l['end_date'], $to);
            for ($d = max($l['start_date'], $from); $d <= $last; $d = add_days($d, 1)) {
                $leaves[(int) $l['employee_id']][$d] = ['name' => $l['name'], 'paid' => (bool) $l['paid'], 'color' => $l['color']];
            }
        }

        $punches = [];
        $rows = DB::all(
            "SELECT employee_id, punch_time FROM attendance_logs
              WHERE employee_id IN ($in) AND punch_time >= ? AND punch_time < ?
              ORDER BY punch_time",
            [...$ids, add_days($from, -1) . ' 00:00:00', add_days($to, 2) . ' 00:00:00']
        );
        foreach ($rows as $p) {
            $punches[(int) $p['employee_id']][] = wall_ts($p['punch_time']);
        }

        // Approved permissions and part-day missions excuse lateness / early leave inside their time window.
        $windows = [];
        $rows = DB::all(
            "SELECT employee_id, permission_date, from_time, to_time, minutes FROM permission_requests
              WHERE status = 'approved' AND permission_date BETWEEN ? AND ? AND employee_id IN ($in)",
            [$from, $to, ...$ids]
        );
        foreach ($rows as $p) {
            $d = $p['permission_date'];
            $windows[(int) $p['employee_id']][$d][] = [wall_ts("$d {$p['from_time']}"), wall_ts("$d {$p['to_time']}"), 'permission', (int) $p['minutes']];
        }
        $missions = [];
        $rows = DB::all(
            "SELECT employee_id, start_date, end_date, from_time, to_time, destination FROM missions
              WHERE status = 'approved' AND start_date <= ? AND end_date >= ? AND employee_id IN ($in)",
            [$to, $from, ...$ids]
        );
        foreach ($rows as $m) {
            $last = min($m['end_date'], $to);
            for ($d = max($m['start_date'], $from); $d <= $last; $d = add_days($d, 1)) {
                $missions[(int) $m['employee_id']][$d] = $m['destination'];
                if ($m['from_time'] !== null) {
                    $windows[(int) $m['employee_id']][$d][] = [wall_ts("$d {$m['from_time']}"), wall_ts("$d {$m['to_time']}"), 'mission', 0];
                }
            }
        }

        $today = today();
        $nowTs = wall_ts(now());
        $otMin = Settings::int('overtime_min_minutes');
        $dates = date_range($from, $to);
        $result = [];

        foreach ($employees as $id => $emp) {
            $list = $punches[$id] ?? [];
            $n = count($list);
            $ptr = 0;
            $days = [];
            foreach ($dates as $date) {
                $dayTs = wall_ts($date . ' 00:00:00');
                $winStart = $dayTs + $emp['shift']['start'] * 60 - self::PRE_SHIFT_SECONDS;
                $winEnd = $winStart + 86400;
                while ($ptr < $n && $list[$ptr] < $winStart) {
                    $ptr++;
                }
                $dayPunches = [];
                while ($ptr < $n && $list[$ptr] < $winEnd) {
                    $dayPunches[] = $list[$ptr++];
                }
                $holiday = isset($holidays[$date]) && self::holidayApplies($holidays[$date], $emp)
                    ? $holidays[$date]['name'] : null;
                $days[$date] = self::dayRecord(
                    $emp, $date, $dayTs, $winEnd, $dayPunches, $holiday, $leaves[$id][$date] ?? null,
                    $missions[$id][$date] ?? null, $windows[$id][$date] ?? [], $today, $nowTs, $otMin
                );
            }
            $result[$id] = ['employee' => $emp, 'days' => $days];
        }
        return $result;
    }

    private static function dayRecord(
        array $emp, string $date, int $dayTs, int $winEnd, array $punches, ?string $holiday, ?array $leave,
        ?string $mission, array $windows, string $today, int $nowTs, int $otMin
    ): array {
        $s = $emp['shift'];
        $dow = (int) gmdate('w', $dayTs);
        $start = $dayTs + $s['start'] * 60;
        $end = $dayTs + $s['end'] * 60;
        $weekend = in_array($dow, $s['weekend'], true);
        $offday = $holiday !== null || $weekend;

        $r = [
            'date' => $date, 'dow' => $dow, 'status' => '', 'in' => null, 'out' => null,
            'punches' => count($punches), 'worked' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0,
            'holiday' => $holiday, 'leave' => $leave, 'mission' => $mission, 'offday' => $offday,
            'permission' => array_sum(array_map(static fn ($w) => $w[3], $windows)),
            'open' => false, 'incomplete' => false,
            'shift_start' => wall_date($start), 'shift_end' => wall_date($end),
        ];

        if ($emp['hire_date'] && $date < $emp['hire_date']) {
            $r['status'] = 'not_hired';
            return $r;
        }
        if ($date > $today) {
            $r['status'] = 'upcoming';
            return $r;
        }

        if ($punches) {
            $first = $punches[0];
            $last = count($punches) > 1 ? $punches[count($punches) - 1] : null;
            $r['in'] = wall_date($first);
            $r['out'] = $last !== null ? wall_date($last) : null;
            $r['worked'] = $last !== null ? intdiv($last - $first, 60) : 0;

            if ($offday) {
                $r['status'] = 'present';
                $r['overtime'] = $r['worked'] >= $otMin ? $r['worked'] : 0;
            } else {
                $lateSeconds = $first - $start;
                if ($lateSeconds > 0) {
                    $lateSeconds -= self::covered($start, $first, $windows);
                }
                $r['late'] = $lateSeconds > $s['grace'] * 60 ? intdiv($lateSeconds, 60) : 0;
                if ($last !== null) {
                    $earlySeconds = $last < $end ? $end - $last - self::covered($last, $end, $windows) : 0;
                    $r['early'] = max(0, intdiv($earlySeconds, 60));
                    $ot = $last > $end ? intdiv($last - $end, 60) : 0;
                    $r['overtime'] = $ot >= $otMin ? $ot : 0;
                }
                $r['status'] = $r['late'] > 0 ? 'late' : 'present';
            }
            if ($last === null) {
                $r[$nowTs < $winEnd ? 'open' : 'incomplete'] = true;
            }
            return $r;
        }

        $r['status'] = match (true) {
            $holiday !== null => 'holiday',
            $weekend => 'weekend',
            $leave !== null => 'leave',
            $mission !== null => 'mission',
            $date === $today && $nowTs < $start + $s['grace'] * 60 => 'pending',
            default => 'absent',
        };
        return $r;
    }

    /**
     * Working days absent in a row up to today (انقطاع), counted backwards from the last day.
     * Weekends, holidays and "not in yet" today are skipped; a day at work, on leave or on a
     * mission ends the run. "open" = the run reaches the first day given, so it may be longer.
     * @return array{days:int, since:?string, open:bool}
     */
    public static function absenceStreak(array $days): array
    {
        $count = 0;
        $since = null;
        foreach (array_reverse($days, true) as $date => $d) {
            if (in_array($d['status'], ['weekend', 'holiday', 'pending', 'upcoming'], true)) {
                continue;
            }
            if ($d['status'] !== 'absent') {
                return ['days' => $count, 'since' => $since, 'open' => false];
            }
            $count++;
            $since = (string) $date;
        }
        // reached the first day: the streak (or a run of days off, e.g. an Eid week) may go back further
        return ['days' => $count, 'since' => $since, 'open' => true];
    }

    /**
     * Employees absent at least $minDays working days in a row up to today, longest first.
     * $recent is compute() for the last few days (the dashboard already has it); only people
     * absent the whole time are looked up further back, so this stays cheap.
     * @return list<array{employee:array, days:int, since:?string, more:bool}> more = longer than we looked back
     */
    public static function absenceStreaks(array $recent, int $minDays, int $lookBackDays = 90): array
    {
        $out = [];
        $further = [];
        foreach ($recent as $id => $row) {
            $s = self::absenceStreak($row['days']);
            if ($s['open']) {
                $further[] = (int) $id;
            } elseif ($s['days'] >= $minDays) {
                $out[$id] = ['employee' => $row['employee'], 'days' => $s['days'], 'since' => $s['since'], 'more' => false];
            }
        }
        if ($further) {
            $today = today();
            foreach (self::computeChunked(add_days($today, -$lookBackDays), $today, ['employee_ids' => $further]) as $id => $row) {
                $s = self::absenceStreak($row['days']);
                if ($s['days'] >= $minDays) {
                    $out[$id] = ['employee' => $row['employee'], 'days' => $s['days'], 'since' => $s['since'], 'more' => $s['open']];
                }
            }
        }
        uasort($out, static fn ($a, $b) => [$b['days'], $a['since']] <=> [$a['days'], $b['since']]);
        return array_values($out);
    }

    /** Totals for a list of day records (one employee). */
    public static function summarize(array $days): array
    {
        $t = [
            'scheduled' => 0, 'present' => 0, 'late_days' => 0, 'absent' => 0, 'paid_leave' => 0,
            'unpaid_leave' => 0, 'offday_worked' => 0, 'worked' => 0, 'late' => 0, 'early' => 0,
            'overtime' => 0, 'incomplete' => 0, 'mission' => 0, 'permission' => 0,
        ];
        foreach ($days as $d) {
            if ($d['status'] === 'not_hired' || $d['status'] === 'upcoming') {
                continue;
            }
            if (!$d['offday']) {
                $t['scheduled']++;
            }
            if ($d['punches'] > 0) {
                $t[$d['offday'] ? 'offday_worked' : 'present']++;
            }
            match ($d['status']) {
                'late' => $t['late_days']++,
                'absent' => $t['absent']++,
                'mission' => $t['mission']++,
                'leave' => $d['leave']['paid'] ? $t['paid_leave']++ : $t['unpaid_leave']++,
                default => null,
            };
            $t['worked'] += $d['worked'];
            $t['late'] += $d['late'];
            $t['early'] += $d['early'];
            $t['overtime'] += $d['overtime'];
            $t['incomplete'] += $d['incomplete'] ? 1 : 0;
            $t['permission'] += $d['permission'];
        }
        return $t;
    }

    /**
     * Public holidays in a range, with the departments and teams that work normally on each one.
     *
     * @return array<string,array{id:int,name:string,working:list<int>,working_teams:list<int>}> keyed by date
     */
    public static function holidays(string $from, string $to): array
    {
        $out = [];
        $rows = DB::all(
            'SELECT h.id, h.holiday_date, h.name,
                    (SELECT GROUP_CONCAT(hd.department_id) FROM holiday_departments hd WHERE hd.holiday_id = h.id) AS working,
                    (SELECT GROUP_CONCAT(ht.team_id) FROM holiday_teams ht WHERE ht.holiday_id = h.id) AS working_teams
               FROM holidays h WHERE h.holiday_date BETWEEN ? AND ?',
            [$from, $to]
        );
        $ids = static fn (?string $list) => $list ? array_map('intval', explode(',', $list)) : [];
        foreach ($rows as $h) {
            $out[$h['holiday_date']] = [
                'id' => (int) $h['id'],
                'name' => $h['name'],
                'working' => $ids($h['working']),
                'working_teams' => $ids($h['working_teams']),
            ];
        }
        return $out;
    }

    /**
     * Whether a holiday is a day off for this employee: not when their department works normally on it, nor when their
     * team (or the team it sits in) does.
     *
     * @param array{department_id?:mixed,team_id?:mixed,team_parent_id?:mixed} $emp
     */
    public static function holidayApplies(array $holiday, array $emp): bool
    {
        if (!empty($emp['department_id']) && in_array((int) $emp['department_id'], $holiday['working'], true)) {
            return false;
        }
        foreach (['team_id', 'team_parent_id'] as $key) {
            if (!empty($emp[$key]) && in_array((int) $emp[$key], $holiday['working_teams'] ?? [], true)) {
                return false;
            }
        }
        return true;
    }

    /** Seconds of [$from, $to] covered by approved permission / mission windows. */
    private static function covered(int $from, int $to, array $windows): int
    {
        $covered = 0;
        foreach ($windows as [$wFrom, $wTo]) {
            $covered += max(0, min($to, $wTo) - max($from, $wFrom));
        }
        return min($covered, max(0, $to - $from));
    }

    /** The attendance date whose window contains the given wall-clock time. */
    public static function attendanceDate(array $shift, string $datetime): string
    {
        return gmdate('Y-m-d', wall_ts($datetime) - ($shift['start'] * 60 - self::PRE_SHIFT_SECONDS));
    }

    /**
     * Records a self-service punch (browser fingerprint or kiosk) and decides in/out.
     *
     * @return array{type:string,time:string}
     */
    public static function recordPunch(int $employeeId, string $source, string $verifyMode): array
    {
        $emp = self::employees(['employee_id' => $employeeId])[$employeeId] ?? null;
        if (!$emp || $emp['status'] !== 'active') {
            throw new \DomainException(__('Employee is not active.'));
        }
        $now = now();
        $interval = max(0, Settings::int('min_punch_interval'));
        $last = DB::val('SELECT MAX(punch_time) FROM attendance_logs WHERE employee_id = ?', [$employeeId]);
        if ($last && $interval > 0 && wall_ts($now) - wall_ts($last) < $interval * 60 && $last <= $now) {
            throw new \DomainException(__('You already punched at :time.', [':time' => fmt_time($last)]));
        }

        $date = self::attendanceDate($emp['shift'], $now);
        $winStart = wall_date(wall_ts($date . ' 00:00:00') + $emp['shift']['start'] * 60 - self::PRE_SHIFT_SECONDS);
        $count = (int) DB::val(
            'SELECT COUNT(*) FROM attendance_logs WHERE employee_id = ? AND punch_time >= ? AND punch_time <= ?',
            [$employeeId, $winStart, $now]
        );
        $type = $count % 2 === 0 ? 'in' : 'out';

        DB::insert('attendance_logs', [
            'employee_id' => $employeeId,
            'punch_time'  => $now,
            'punch_type'  => $type,
            'source'      => $source,
            'verify_mode' => $verifyMode,
        ]);
        return ['type' => $type, 'time' => $now];
    }

    private static function toMinutes(string $time): int
    {
        $parts = explode(':', $time);
        return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
    }
}
