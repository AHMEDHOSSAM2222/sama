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
 * A day's window ends where the next day's begins, so days with different hours never lose a punch.
 *
 * Hours come from the employee's team when the team (or the team it sits in) has its own weekly
 * hours, else from the employee's shift; a team's special day (team_days) overrides both for one date.
 */
final class AttendanceEngine
{
    public const PRE_SHIFT_SECONDS = 4 * 3600;

    /** Days of the week in the order the week is shown: Saturday first. */
    public const WEEK = [6, 0, 1, 2, 3, 4, 5];

    public static function defaultShift(): array
    {
        $id = Settings::get('default_shift_id');
        $row = $id ? DB::one('SELECT * FROM shifts WHERE id = ?', [$id]) : null;
        $row ??= DB::one('SELECT * FROM shifts ORDER BY id LIMIT 1');
        return $row ?? [
            'id' => null, 'name' => 'Default', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
            'grace_minutes' => 15, 'weekend_days' => '5,6', 'late_rules' => null,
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
            'label'   => time_range($s['start_time'], $s['end_time']),
            'days'    => array_fill_keys(array_values(array_diff(range(0, 6), $weekend)), [$start, $end]),
            'team'    => null,
            'late_table' => AttendancePolicy::table($s['late_rules'] ?? null),
        ];
    }

    /**
     * A team's weekly hours as stored ({"0":["09:00","17:00"], …}, 0 = Sunday): day => [start, end] in minutes
     * (end past 1440 when the day ends after midnight). Days not listed are days off.
     * @return array<int,array{0:int,1:int}>
     */
    public static function parseSchedule(?string $json): array
    {
        $days = [];
        $time = static fn ($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
        foreach ((array) json_decode((string) $json, true) as $dow => $hours) {
            if (is_array($hours) && count($hours) === 2 && $time($hours[0] ?? null) && $time($hours[1] ?? null) && $hours[0] !== $hours[1]
                && in_array((int) $dow, range(0, 6), true)) {
                $start = self::toMinutes($hours[0]);
                $end = self::toMinutes($hours[1]);
                $days[(int) $dow] = [$start, $end <= $start ? $end + 1440 : $end];
            }
        }
        ksort($days);
        return $days;
    }

    /** The other way round: day => [start, end] minutes to the stored JSON (null when the team works no day). */
    public static function encodeSchedule(array $days): ?string
    {
        ksort($days);
        $out = [];
        foreach ($days as $dow => [$start, $end]) {
            $out[(string) $dow] = [self::clock($start), self::clock($end)];
        }
        return $out ? json_encode((object) $out) : null; // an object even for days 0, 1, 2… in a row
    }

    /** "HH:MM" for minutes since midnight (also past midnight). */
    public static function clock(int $minutes): string
    {
        $minutes %= 1440;
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** What 'shift' holds for the members of a team with its own weekly hours; lateness follows the table of the member's shift. */
    public static function teamShift(array $days, int $grace, string $team, ?string $lateRules = null): array
    {
        $count = [];
        foreach (self::WEEK as $dow) { // the usual hours: the ones most days have
            if (isset($days[$dow])) {
                $key = $days[$dow][0] . '-' . $days[$dow][1];
                $count[$key] = ($count[$key] ?? 0) + 1;
            }
        }
        arsort($count);
        [$start, $end] = array_map('intval', explode('-', (string) array_key_first($count)));
        return [
            'name'    => __(':team team hours', [':team' => $team]),
            'start'   => $start,
            'end'     => $end,
            'minutes' => (int) round(array_sum(array_map(static fn ($d) => $d[1] - $d[0], $days)) / max(1, count($days))),
            'grace'   => $grace,
            'weekend' => array_values(array_diff(range(0, 6), array_keys($days))),
            'label'   => schedule_label($days),
            'days'    => $days,
            'team'    => $team,
            'late_table' => AttendancePolicy::table($lateRules),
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
            if (!empty($filter['from'])) { // people who left still show for the days they worked
                $where[] = "(e.status = 'active' OR e.left_on >= ?)";
                $params[] = $filter['from'];
            } else {
                $where[] = "e.status = 'active'";
            }
        }
        $rows = DB::all(
            'SELECT e.id, e.code, e.first_name, e.last_name, e.hire_date, e.left_on, e.department_id, e.company_id, e.team_id, t.parent_id AS team_parent_id, e.branch_id, e.base_salary,
                    e.allowances, e.status, d.name AS department, c.name AS company, t.name AS team, b.name AS branch,
                    s.name AS shift_name, s.start_time, s.end_time, s.grace_minutes, s.weekend_days, s.late_rules,
                    t.schedule AS team_schedule, t.schedule_grace AS team_grace, p.name AS parent_team, p.schedule AS parent_schedule, p.schedule_grace AS parent_grace
               FROM employees e
               LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN companies c ON c.id = e.company_id
               LEFT JOIN teams t ON t.id = e.team_id
               LEFT JOIN teams p ON p.id = t.parent_id
               LEFT JOIN branches b ON b.id = e.branch_id
               LEFT JOIN shifts s ON s.id = e.shift_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY e.first_name, e.last_name',
            $params
        );
        $default = null;
        $teams = []; // team id => its hours, worked out once per team
        $out = [];
        foreach ($rows as $r) {
            if ($r['start_time'] === null) {
                $default ??= self::defaultShift();
                $r['shift_name'] = $default['name'];
                $r['start_time'] = $default['start_time'];
                $r['end_time'] = $default['end_time'];
                $r['grace_minutes'] = $default['grace_minutes'];
                $r['weekend_days'] = $default['weekend_days'];
                $r['late_rules'] = $default['late_rules'];
            }
            $team = $r['team_id'] ? (int) $r['team_id'] : 0;
            if ($team && !array_key_exists($team, $teams)) { // the team's own hours, else the hours of the team it sits in
                $own = self::parseSchedule($r['team_schedule']);
                $outer = $own ? [] : self::parseSchedule($r['parent_schedule']);
                $teams[$team] = $own || $outer ? [
                    'days' => $own ?: $outer,
                    'grace' => $own ? $r['team_grace'] : $r['parent_grace'],
                    'name' => (string) ($own ? $r['team'] : $r['parent_team']),
                ] : null;
            }
            $plan = $team ? $teams[$team] : null;
            $r['shift'] = $plan
                ? self::teamShift($plan['days'], $plan['grace'] !== null ? (int) $plan['grace'] : (int) $r['grace_minutes'], $plan['name'], $r['late_rules'])
                : self::shiftInfo($r);
            unset($r['team_schedule'], $r['team_grace'], $r['parent_schedule'], $r['parent_grace']);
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
        foreach (array_chunk(array_keys(self::employees($filter + ['from' => $from])), $size) as $ids) {
            yield from self::compute($from, $to, ['employee_ids' => $ids] + $filter);
        }
    }

    /**
     * 'adjustments': what HR took off the month (MonthAdjustment); the days show the punches as they are, totals() counts both.
     * @return array<int,array{employee:array,days:array<string,array>,adjustments:list<array>}>
     */
    public static function compute(string $from, string $to, array $filter = []): array
    {
        $employees = self::employees($filter + ['from' => $from]);
        if (!$employees) {
            return [];
        }
        $ids = array_keys($employees);
        $in = DB::in($ids);

        $holidays = self::holidays($from, $to);
        $teamDays = self::teamDays($from, add_days($to, 1));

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
                } else { // the whole day: whoever still passes by the office is not late
                    $windows[(int) $m['employee_id']][$d][] = [wall_ts("$d 00:00:00"), wall_ts("$d 00:00:00") + 2 * 86400, 'mission', 0];
                }
            }
        }

        $today = today();
        $nowTs = wall_ts(now());
        $rules = self::rules();
        $dates = date_range($from, $to);
        $adjustments = MonthAdjustment::active($ids, $from, $to);
        $result = [];

        $after = add_days($to, 1);
        foreach ($employees as $id => $emp) {
            $list = $punches[$id] ?? [];
            $n = count($list);
            $ptr = 0;
            $days = [];
            $plan = self::dayPlan($emp, $from, $teamDays);
            foreach ($dates as $i => $date) {
                $dayTs = wall_ts($date . ' 00:00:00');
                $next = self::dayPlan($emp, $dates[$i + 1] ?? $after, $teamDays);
                $winStart = $dayTs + $plan['from'] * 60 - self::PRE_SHIFT_SECONDS;
                $winEnd = $dayTs + 86400 + $next['from'] * 60 - self::PRE_SHIFT_SECONDS; // where the next day's window starts
                while ($ptr < $n && $list[$ptr] < $winStart) {
                    $ptr++;
                }
                $dayPunches = [];
                while ($ptr < $n && $list[$ptr] < $winEnd) {
                    $dayPunches[] = $list[$ptr++];
                }
                $days[$date] = self::dayRecord(
                    $emp, $date, $dayTs, $winEnd, $dayPunches, self::holidayFor($holidays, $emp, $date, $plan), $leaves[$id][$date] ?? null,
                    $missions[$id][$date] ?? null, $windows[$id][$date] ?? [], $today, $nowTs, $rules, $plan
                );
                $plan = $next;
            }
            $result[$id] = ['employee' => $emp, 'days' => $days, 'adjustments' => $adjustments[$id] ?? []];
        }
        return $result;
    }

    /** How overtime and lateness are counted (Settings → Attendance and pay). */
    private static function rules(): array
    {
        $mode = (string) Settings::get('overtime_mode');
        $afterGrace = Settings::bool('late_after_grace') && !AttendancePolicy::byTable(); // the table is in times of day
        return [
            'off_days' => in_array($mode, ['days', 'both'], true), // a day off worked counts as a day …
            'off_hours' => $mode === 'hours',                      // … or its hours
            'after_hours' => in_array($mode, ['hours', 'both'], true),
            'off_min' => Settings::int('overtime_min_minutes'),
            'after_min' => Settings::int('overtime_after_minutes'),
            'half_day' => (int) round(Settings::float('overtime_half_day_hours') * 60),
            'round' => max(1, Settings::int('overtime_round_minutes')),
            'round_near' => Settings::get('overtime_round_way') === 'near',
            'after_grace' => $afterGrace,
            'show_free' => Settings::bool('late_show_free') && !$afterGrace,
        ] + AttendancePolicy::rules();
    }

    /** Overtime minutes of a day as Settings round them: to the nearest hour, 2:30 is 3 and 2:29 is 2. */
    private static function rounded(int $minutes, array $rules): int
    {
        $rest = $minutes % $rules['round'];
        return $minutes - $rest + ($rules['round_near'] && $rest * 2 >= $rules['round'] ? $rules['round'] : 0);
    }

    private static function dayRecord(
        array $emp, string $date, int $dayTs, int $winEnd, array $punches, ?string $holiday, ?array $leave,
        ?string $mission, array $windows, string $today, int $nowTs, array $rules, array $plan
    ): array {
        $s = $emp['shift'];
        $dow = (int) gmdate('w', $dayTs);
        $start = $dayTs + $plan['start'] * 60;
        $end = $dayTs + $plan['end'] * 60;
        $weekend = $plan['off'];
        $offday = $holiday !== null || $weekend;

        $r = [
            'date' => $date, 'dow' => $dow, 'status' => '', 'in' => null, 'out' => null,
            'punches' => count($punches), 'worked' => 0, 'late' => 0, 'early' => 0,
            'overtime' => 0, 'overtime_off' => 0, 'overtime_after' => 0, // days; minutes on a day off; minutes after the shift
            'holiday' => $holiday, 'leave' => $leave, 'mission' => $mission, 'offday' => $offday,
            'permission' => array_sum(array_map(static fn ($w) => $w[3], $windows)),
            'open' => false, 'incomplete' => false,
            'late_free' => false,                        // late, but inside the grace period: no deduction
            'missing' => false,                          // one punch only, and nothing approved explains the other one
            'cut' => ['late' => 0.0, 'early' => 0.0, 'missing' => 0.0], // days of pay the rules take for the day (absences: totals())
            'shift_start' => wall_date($start), 'shift_end' => wall_date($end),
            'special' => $plan['special'], // the team's hours were changed for this date
            'plan_start' => wall_date($dayTs + $plan['from'] * 60), 'plan_end' => wall_date($dayTs + $plan['to'] * 60), // what the team was told
            'extra' => $plan['extra'] && ($offday || $plan['from'] < $plan['start'] || $plan['to'] > $plan['end']), // … with overtime in it
            'gift' => $plan['gift'] && $holiday === null, // a day off from the company
            'extra_done' => null, // whether they did it; null: it doesn't matter, or is not known yet
        ];

        if (($emp['hire_date'] && $date < $emp['hire_date']) || (!empty($emp['left_on']) && $date > $emp['left_on'])) { // not on staff that day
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
                $r['extra_done'] = $r['extra'] ? true : null;
                if ($last !== null && $r['worked'] >= max(1, $rules['off_min'])) { // a day worked on a day off or a holiday
                    if ($rules['off_days']) {
                        $r['overtime'] = $r['worked'] < $rules['half_day'] ? 0.5 : 1;
                    } elseif ($rules['off_hours']) {
                        $r['overtime_off'] = self::rounded($r['worked'], $rules);
                    }
                }
            } else {
                $lateSeconds = $first - $start;
                if ($lateSeconds > 0) {
                    $lateSeconds -= self::covered($start, $first, $windows);
                }
                $late = max(0, intdiv($lateSeconds, 60)); // whole minutes, as the clock shows them: 9:15:40 is still 9:15
                if ($late > $s['grace']) {
                    $r['late'] = $late - ($rules['after_grace'] ? $s['grace'] : 0);
                } elseif ($late > 0 && $rules['show_free']) {
                    $r['late'] = $late;
                    $r['late_free'] = true;
                }
                if ($last === null && $nowTs >= $winEnd) {
                    $r['missing'] = !array_filter($windows, static fn ($w) => ($w[0] <= $start && $w[1] > $start) || ($w[0] < $end && $w[1] >= $end));
                    if ($rules['missing_days'] > 0 && $first * 2 > $start + $end) {
                        $r['late'] = 0; // the punch is the check-out: the check-in is what is missing
                        $r['late_free'] = false;
                    }
                }
                if ($last !== null) {
                    $earlySeconds = $last < $end && $nowTs >= $end ? $end - $last - self::covered($last, $end, $windows) : 0; // before the end they may still come back
                    $r['early'] = max(0, intdiv($earlySeconds, 60));
                    $stayed = intdiv(max(0, $last - $end), 60);
                    if ($r['extra']) { // asked to come before the usual start: that counts too
                        $stayed += intdiv(max(0, min($last, $start) - max($first, $dayTs + $plan['from'] * 60)), 60);
                    }
                    if ($rules['after_hours'] && $stayed >= max(1, $rules['after_min'])) {
                        $r['overtime_after'] = self::rounded($stayed, $rules);
                    }
                    if ($r['extra'] && ($stayed >= max(1, $rules['after_min']) || $nowTs >= $dayTs + $plan['to'] * 60)) {
                        $r['extra_done'] = $stayed >= max(1, $rules['after_min']);
                    }
                }
                $r['status'] = $r['late'] > 0 ? 'late' : 'present';
            }
            if ($last === null) {
                $r[$nowTs < $winEnd ? 'open' : 'incomplete'] = true;
            }
            $r['cut'] = AttendancePolicy::day($r, $rules, $s['late_table']);
            return $r;
        }

        $r['status'] = match (true) {
            $holiday !== null => 'holiday',
            $r['gift'] => 'company_off',
            $weekend => 'weekend',
            $leave !== null => 'leave',
            $mission !== null => 'mission',
            $date === $today && $nowTs < $start + $s['grace'] * 60 => 'pending',
            default => 'absent',
        };
        if ($r['extra'] && $offday && $leave === null && $mission === null && $nowTs >= $dayTs + $plan['to'] * 60) {
            $r['extra_done'] = false; // did not come: nothing is taken off
        }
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
            if (in_array($d['status'], ['weekend', 'company_off', 'holiday', 'pending', 'upcoming'], true)) {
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
            'overtime' => 0, 'overtime_off' => 0, 'overtime_after' => 0, 'incomplete' => 0, 'mission' => 0, 'permission' => 0,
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
            $t['overtime_off'] += $d['overtime_off'];
            $t['overtime_after'] += $d['overtime_after'];
            $t['incomplete'] += $d['incomplete'] ? 1 : 0;
            $t['permission'] += $d['permission'];
        }
        return $t;
    }

    /**
     * A whole month (or several) of compute() with HR's changes to it: what the reports show and the payroll counts.
     * 'removed' says how much was taken off, 'day_removed' the same for single days (and 'set' / 'penalty', the
     * deduction HR gave the day or added to it). The deductions, in days of pay: 'cut' by reason, 'cut_days' together,
     * 'day_cuts' by date; 'cut_minutes' instead when lateness is counted by the minute.
     * @param array{days:array<string,array>, adjustments:list<array>, employee?:array} $row
     */
    public static function totals(array $row): array
    {
        $days = $row['days'];
        $removed = ['absent' => 0, 'overtime' => 0, 'overtime_off' => 0, 'overtime_after' => 0, 'late' => 0, 'early' => 0, 'late_days' => 0];
        $byDay = [];
        $month = ['absent' => 0.0, 'overtime' => 0.0, 'overtime_off' => 0, 'overtime_after' => 0];
        $absentOff = []; // month => absent days HR took off it
        $set = [];       // date => the deduction HR gave it
        $penalty = 0.0;
        foreach ($row['adjustments'] as $a) {
            $date = $a['work_date'];
            if ($date === null) {
                $month['absent'] += (float) $a['absent_days'];
                $month['overtime'] += (float) $a['overtime_days'];
                $month['overtime_off'] += (int) $a['overtime_off_minutes'];
                $month['overtime_after'] += (int) $a['overtime_after_minutes'];
                $absentOff[$a['period']] = ($absentOff[$a['period']] ?? 0.0) + (float) $a['absent_days'];
                continue;
            }
            if (!isset($days[$date])) {
                continue;
            }
            $byDay[$date] ??= ['absent' => 0, 'late' => 0, 'early' => 0, 'set' => null, 'penalty' => 0.0];
            if ((float) $a['absent_days'] && $days[$date]['status'] === 'absent') { // not when a punch or a leave was added since
                $days[$date]['status'] = 'excused';
                $byDay[$date]['absent'] = 1;
                $removed['absent']++;
            }
            foreach (['late', 'early'] as $k) {
                $cut = min($days[$date][$k], (int) $a[$k . '_minutes']);
                $days[$date][$k] -= $cut;
                $byDay[$date][$k] += $cut;
                $removed[$k] += $cut;
            }
            if ($days[$date]['status'] === 'late' && $days[$date]['late'] === 0) {
                $days[$date]['status'] = 'present';
                $removed['late_days']++;
            }
            if (($a['cut_days'] ?? null) !== null) { // the last one counts
                $set[$date] = (float) $a['cut_days'];
            }
            $byDay[$date]['penalty'] += (float) ($a['penalty_days'] ?? 0);
            $penalty += (float) ($a['penalty_days'] ?? 0);
        }
        $t = self::summarize($days);
        foreach ($month as $k => $cut) {
            $cut = min($t[$k], $cut);
            $t[$k] = self::whole($t[$k] - $cut);
            $removed[$k] = self::whole($removed[$k] + $cut);
        }
        return self::deductions($days, $set, $byDay, $absentOff, $row['employee']['shift']['late_table'] ?? AttendancePolicy::LATE_TABLE, $penalty)
            + $t + ['removed' => $removed];
    }

    /** The deductions of totals(), after HR's changes. */
    private static function deductions(array $days, array $set, array $byDay, array $absentOff, array $table, float $penalty): array
    {
        $rules = AttendancePolicy::rules();
        $cut = ['absent' => 0.0, 'late' => 0.0, 'early' => 0.0, 'missing' => 0.0, 'penalty' => $penalty];
        $minutes = 0.0;
        $dayCuts = [];
        $absences = []; // month => its absences: the ones the rules count, the ones HR gave a deduction
        foreach ($days as $date => $d) {
            if ($d['status'] === 'absent') {
                $absences[substr((string) $date, 0, 7)][isset($set[$date]) ? 'set' : 'rule'][] = (string) $date;
                continue;
            }
            $part = AttendancePolicy::day($d, $rules, $table);
            $byMinute = AttendancePolicy::minutes($d, $rules);
            if (!array_sum($part) && !$byMinute) {
                continue; // nothing to take off, so nothing of HR's either (a punch or a permission was added since)
            }
            if (isset($set[$date])) {
                $reason = array_key_first(array_filter($part)) ?? ($d['late'] ? 'late' : 'early');
                $part = [$reason => $set[$date]] + ['late' => 0.0, 'early' => 0.0, 'missing' => 0.0];
                $byMinute = 0.0;
                $byDay[$date]['set'] = $set[$date];
            }
            foreach ($part as $k => $v) {
                $cut[$k] += $v;
            }
            $minutes += $byMinute;
            if (array_sum($part)) {
                $dayCuts[$date] = array_sum($part);
            }
        }
        foreach ($absences as $period => $list) {
            $rule = $list['rule'] ?? [];
            $given = $list['set'] ?? [];
            $off = min((float) ($absentOff[$period] ?? 0), count($rule) + count($given));
            $fromRule = min($off, count($rule)); // HR takes days off a month's absences, not single dates: the dearest go first
            $cut['absent'] += AttendancePolicy::absences(count($rule) - $fromRule, $rules);
            $share = $given ? 1 - ($off - $fromRule) / count($given) : 0;
            foreach ($given as $date) {
                $cut['absent'] += $set[$date] * $share;
                $byDay[$date]['set'] = $set[$date];
                $dayCuts[$date] = $set[$date];
            }
            foreach ($off > 0 ? [] : $rule as $i => $date) { // which ones were taken off is not known
                $dayCuts[$date] = AttendancePolicy::absence($i + 1, $rules);
            }
        }
        foreach ($byDay as $date => $b) {
            if ($b['penalty'] > 0) {
                $dayCuts[$date] = ($dayCuts[$date] ?? 0) + $b['penalty'];
            }
        }
        ksort($dayCuts);
        $cut = array_map(static fn ($n) => round($n, 3), $cut);
        return ['cut' => $cut, 'cut_days' => round(array_sum($cut), 3), 'cut_minutes' => $minutes, 'day_cuts' => array_filter($dayCuts), 'day_removed' => $byDay];
    }

    /** 3.0 as 3, 2.5 as it is. */
    private static function whole(int|float $n): int|float
    {
        return fmod((float) $n, 1.0) === 0.0 ? (int) $n : $n;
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
     * Team hours changed for single dates (special days): team id => date => [start, end] in minutes,
     * or null when the team is off that day. The third value says that the time beyond the usual hours is overtime.
     * @return array<int,array<string,?array{0:int,1:int,2:bool}>>
     */
    public static function teamDays(string $from, string $to): array
    {
        $out = [];
        foreach (DB::all('SELECT team_id, work_date, start_time, end_time, extra FROM team_days WHERE work_date BETWEEN ? AND ?', [$from, $to]) as $r) {
            $hours = null;
            if ($r['start_time'] !== null && $r['end_time'] !== null) {
                $start = self::toMinutes($r['start_time']);
                $end = self::toMinutes($r['end_time']);
                $hours = [$start, $end <= $start ? $end + 1440 : $end, (bool) $r['extra']];
            }
            $out[(int) $r['team_id']][$r['work_date']] = $hours;
        }
        return $out;
    }

    /**
     * The hours an employee works on a date: their team's special day (or that of the team it sits in) when there is
     * one, else their usual hours for that day of the week. A day off keeps the usual start, so punches still land.
     *
     * start and end are the hours that must be worked (lateness, early leave, absence); from and to are the hours the
     * team was told. They differ on a special day whose time beyond the usual hours is overtime (extra): told 9–7 instead
     * of 9–5, the day still ends at 5 and what follows is overtime; told to come on a day off, it stays a day off.
     * gift: the company gave the team a day off on a day it usually works.
     * @return array{start:int,end:int,from:int,to:int,off:bool,special:bool,extra:bool,gift:bool}
     */
    public static function dayPlan(array $emp, string $date, array $teamDays): array
    {
        $s = $emp['shift'];
        $usual = $s['days'][(int) gmdate('w', wall_ts($date . ' 00:00:00'))] ?? null;
        $plan = static fn (array $must, bool $off, bool $special = false, bool $extra = false, ?array $told = null, bool $gift = false): array => [
            'start' => $must[0], 'end' => $must[1], 'from' => $told[0] ?? $must[0], 'to' => $told[1] ?? $must[1],
            'off' => $off, 'special' => $special, 'extra' => $extra, 'gift' => $gift,
        ];
        foreach (['team_id', 'team_parent_id'] as $key) {
            $team = (int) ($emp[$key] ?? 0);
            if (!$team || !isset($teamDays[$team]) || !array_key_exists($date, $teamDays[$team])) {
                continue;
            }
            $told = $teamDays[$team][$date];
            if ($told === null) {
                return $plan([$s['start'], $s['end']], true, true, gift: $usual !== null);
            }
            if (!$told[2]) { // an ordinary day at other hours
                return $plan($told, false, true);
            }
            if ($usual === null) {
                return $plan($told, true, true, true);
            }
            $length = $usual[1] - $usual[0];
            $must = match (true) {
                $told[0] <= $usual[0] && $told[1] >= $usual[1] => $usual,          // stays later, or comes earlier too
                $told[1] - $told[0] > $length => [$told[0], $told[0] + $length],   // moved and longer: overtime after the usual length
                default => $told,                                                 // moved only, or shorter
            };
            return $plan($must, false, true, true, $told);
        }
        return $usual ? $plan($usual, false) : $plan([$s['start'], $s['end']], true);
    }

    /** The name of the holiday the employee gets off on a date, if any. An ordinary special working day of their team overrides it; on one with overtime the holiday stays, and its work is overtime. */
    public static function holidayFor(array $holidays, array $emp, string $date, array $plan): ?string
    {
        if (!isset($holidays[$date]) || ($plan['special'] && !$plan['off'] && !$plan['extra'])) {
            return null;
        }
        return self::holidayApplies($holidays[$date], $emp) ? $holidays[$date]['name'] : null;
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
        // Count the union, even when a permission overlaps a timed mission.
        usort($windows, static fn ($a, $b) => $a[0] <=> $b[0]);
        $covered = 0;
        foreach ($windows as [$wFrom, $wTo]) {
            $covered += max(0, min($to, $wTo) - max($from, $wFrom));
            $from = max($from, $wTo);
        }
        return $covered;
    }

    /** The attendance date whose window contains the given wall-clock time (an employee from employees()). */
    public static function attendanceDate(array $emp, string $datetime): string
    {
        $t = wall_ts($datetime);
        $day = gmdate('Y-m-d', $t);
        $teamDays = self::teamDays(add_days($day, -1), add_days($day, 1));
        foreach ([add_days($day, 1), $day] as $d) { // windows follow each other, so the latest one started is it
            if (self::windowStart($emp, $d, $teamDays) <= $t) {
                return $d;
            }
        }
        return add_days($day, -1);
    }

    /** When the employee's window for a date opens: 4 hours before that day's start. */
    public static function windowStart(array $emp, string $date, ?array $teamDays = null): int
    {
        $teamDays ??= self::teamDays($date, $date);
        return wall_ts($date . ' 00:00:00') + self::dayPlan($emp, $date, $teamDays)['from'] * 60 - self::PRE_SHIFT_SECONDS;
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

        $date = self::attendanceDate($emp, $now);
        $winStart = wall_date(self::windowStart($emp, $date));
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

    /** "HH:MM" as minutes since midnight. */
    public static function minutesOf(string $time): int
    {
        return self::toMinutes($time);
    }

    private static function toMinutes(string $time): int
    {
        $parts = explode(':', $time);
        return (int) $parts[0] * 60 + (int) ($parts[1] ?? 0);
    }
}
