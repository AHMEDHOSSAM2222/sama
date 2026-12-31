<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Lang;
use App\Core\Settings;

/**
 * The rows of every report in the Reports list. Each function takes the filters read by Reports (from, to, month, year, status, department_id,
 * company_id, team_id, branch_id, employee_id, and employee_ids: the only people the reader may see) and gives:
 *
 *   headers   column names, in English: ReportFile and the page translate them
 *   rows      a list per row, in the order of the headers
 *   totals    column => value of the last line (optional)
 *   excel_only  columns left out of the page and the PDF, which have less room (optional)
 *   empty     what to say when there are no rows (optional)
 */
final class ReportData
{
    private const WHO = ['Code', 'Employee', 'Department', 'Client', 'Team', 'Branch'];
    /** On the pay sheets the branch is next to the name: the month is closed for all of them together. */
    private const PAY_WHO = ['Code', 'Employee', 'Branch', 'Department', 'Client', 'Team'];

    // ================================================================== people and filters

    /** The first columns of a row about an employee, as WHO names them. */
    private static function who(array $e): array
    {
        return [$e['code'], full_name($e), $e['department'], $e['company'], self::team($e), $e['branch']];
    }

    private static function team(array $e): string
    {
        return $e['team'] === null ? '' : (!empty($e['parent_team']) ? $e['parent_team'] . ' / ' : '') . $e['team'];
    }

    /** The filters for the attendance engine. */
    private static function people(array $f): array
    {
        $out = array_filter(array_intersect_key($f, array_flip(['department_id', 'company_id', 'team_id', 'branch_id', 'employee_id'])));
        return isset($f['employee_ids']) ? ['employee_ids' => $f['employee_ids']] + $out : $out;
    }

    /** The same filters as SQL on employees "e". @return array{0:string, 1:list<int>} */
    private static function where(array $f): array
    {
        [$where, $params] = org_where(['company_id' => $f['company_id'] ?? null, 'team_id' => $f['team_id'] ?? null, 'branch_id' => $f['branch_id'] ?? null]);
        foreach (['department_id' => 'e.department_id', 'employee_id' => 'e.id'] as $key => $column) {
            if (!empty($f[$key])) {
                $where[] = "$column = ?";
                $params[] = (int) $f[$key];
            }
        }
        if (isset($f['employee_ids'])) {
            $where[] = $f['employee_ids'] ? 'e.id IN (' . DB::in($f['employee_ids']) . ')' : '1 = 0';
            array_push($params, ...$f['employee_ids']);
        }
        return [implode('', array_map(static fn ($w) => " AND $w", $where)), $params];
    }

    /** Employee columns and joins for reports read straight from the tables. */
    private const EMPLOYEE = self::PERSON . ', b.name AS branch';
    private const PERSON = 'e.code, e.first_name, e.last_name, d.name AS department, c.name AS company, tm.name AS team, tp.name AS parent_team';
    private const JOINS = ' LEFT JOIN departments d ON d.id = e.department_id LEFT JOIN companies c ON c.id = e.company_id LEFT JOIN teams tm ON tm.id = e.team_id
        LEFT JOIN teams tp ON tp.id = tm.parent_id LEFT JOIN branches b ON b.id = e.branch_id ';

    /**
     * Everyone's days in the period, without the days before they joined or still to come. 'total' counts the period.
     * $months: 'day_cuts' and 'day_removed' are worked out from the 1st of the month, because the second absence of a month costs more than the first.
     */
    private static function attendance(array $f, bool $months = false): \Generator
    {
        $start = $months ? substr($f['from'], 0, 7) . '-01' : $f['from'];
        $shown = static fn (array $d): bool => !in_array($d['status'], ['not_hired', 'upcoming'], true);
        foreach (AttendanceEngine::computeChunked($start, $f['to'], self::people($f)) as $row) {
            $whole = AttendanceEngine::totals($row);
            $days = array_filter($row['days'], static fn (array $d, string $date): bool => $date >= $f['from'] && $shown($d), ARRAY_FILTER_USE_BOTH);
            if (!$days) {
                continue;
            }
            $total = $start === $f['from'] ? $whole : AttendanceEngine::totals(['days' => $days] + $row);
            yield ['employee' => $row['employee'], 'days' => $days, 'total' => $total, 'day_cuts' => $whole['day_cuts'], 'day_removed' => $whole['day_removed']];
        }
    }

    public static function dayStatus(string $status): string
    {
        return __(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'weekend' => 'Weekend', 'company_off' => 'Company day off',
            'holiday' => 'Holiday', 'mission' => 'Mission', 'pending' => 'Not yet'][$status] ?? '—');
    }

    /** What is worth saying about a day beside its times. */
    private static function dayNote(array $d, array $removed = []): string
    {
        return implode(' · ', array_filter([
            $d['holiday'], $d['leave']['name'] ?? null, $d['mission'], special_note($d),
            $d['incomplete'] ? __('Missing punch') : null,
            $d['permission'] ? __('Permission') . ' ' . fmt_minutes((int) $d['permission']) : null,
            !empty($removed['absent']) ? __('Absence taken off by HR') : null,
            ($m = ($removed['late'] ?? 0) + ($removed['early'] ?? 0)) ? __('HR took off :n', [':n' => fmt_minutes((int) $m)]) : null,
        ], static fn ($t) => (string) $t !== ''));
    }

    private static function weekday(string $date): string
    {
        return day_name((int) gmdate('w', wall_ts($date . ' 00:00:00')), false);
    }

    /** The overtime column that Settings do not count, which stays out of the page and the PDF. */
    private static function otherOvertime(): array
    {
        return match (Settings::get('overtime_mode')) { 'days' => ['Overtime (hours)'], 'hours' => ['Overtime (days)'], default => [] };
    }

    /** By date, then by name. */
    private static function byDate(array $rows, int $name): array
    {
        usort($rows, static fn ($a, $b) => [$a[0], (string) $a[$name]] <=> [$b[0], (string) $b[$name]]);
        return $rows;
    }

    /** Sums of some columns, with the word Total in the first. */
    private static function totals(array $rows, array $columns): ?array
    {
        if (!$rows) {
            return null;
        }
        $out = [0 => __('Total')];
        foreach ($columns as $c) {
            $sum = array_sum(array_map(static fn ($r) => (float) $r[$c], $rows));
            $money = is_string($rows[0][$c]) && preg_match('/^-?\d+\.\d\d$/', $rows[0][$c]);
            $out[$c] = $money ? number_format($sum, 2, '.', '') : (fmod($sum, 1.0) === 0.0 ? (int) $sum : round($sum, 2));
        }
        return $out;
    }

    private static function percent(int|float $part, int|float $of): string
    {
        return $of ? round($part * 100 / $of, 1) . '%' : '';
    }

    // ================================================================== absence

    public static function absenceDays(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f, true) as $r) {
            foreach ($r['days'] as $date => $d) {
                if ($d['status'] === 'absent') {
                    $off = $r['day_removed'][$date] ?? [];
                    $rows[] = [$date, self::weekday($date), ...self::who($r['employee']), day_hours($d),
                        !empty($off['absent']) ? 0 : ($r['day_cuts'][$date] ?? null), self::dayNote($d, $off)];
                }
            }
        }
        return ['headers' => ['Date', 'Day', ...self::WHO, 'Hours', 'Deduction (days)', 'Note'], 'rows' => $rows = self::byDate($rows, 3),
            'totals' => self::totals($rows, [9]), 'excel_only' => ['Client'], 'empty' => __('Nobody was absent in this period.')];
    }

    /** Absent days of each month of the year, side by side. */
    public static function absenceMonths(array $f): array
    {
        $months = [];
        for ($m = 1; $m <= 12 && sprintf('%d-%02d-01', $f['year'], $m) <= today(); $m++) {
            $months[] = sprintf('%d-%02d', $f['year'], $m);
        }
        $rows = [];
        foreach ($months as $i => $month) { // a month at a time: the second absence and what HR took off are counted in each
            [$from, $to] = month_bounds($month);
            foreach (AttendanceEngine::computeChunked($from, min($to, today()), self::people($f)) as $id => $row) {
                $t = AttendanceEngine::totals($row);
                if ($t['absent'] || $t['cut']['absent']) {
                    $rows[$id] ??= [...self::who($row['employee']), ...array_fill(0, count($months), 0), 0, 0];
                    $rows[$id][6 + $i] = $t['absent'];
                    $rows[$id][6 + count($months)] += $t['absent'];
                    $rows[$id][7 + count($months)] += $t['cut']['absent'];
                }
            }
        }
        $total = 6 + count($months);
        usort($rows, static fn ($a, $b) => [$b[$total], $a[1]] <=> [$a[$total], $b[1]]);
        return ['headers' => [...self::WHO, ...array_map(static fn ($m) => preg_replace('/^\d+ | \d{4}$/', '', fmt_date($m . '-01')), $months), 'Total', 'Deduction (days)'],
            'rows' => $rows, 'totals' => self::totals($rows, range(6, $total + 1)), 'excel_only' => ['Client', 'Branch'], 'empty' => __('Nobody was absent in this period.')];
    }

    public static function absenceEmployees(array $f): array
    {
        $rows = [];
        $fromFirst = str_ends_with($f['from'], '-01');
        foreach (self::attendance($f, true) as $r) {
            $dates = [];
            $cut = 0.0;
            foreach ($r['days'] as $date => $d) {
                if ($d['status'] === 'absent' && empty($r['day_removed'][$date]['absent'])) {
                    $dates[] = substr($date, 8, 2) . '/' . substr($date, 5, 2);
                    $cut += $r['day_cuts'][$date] ?? 0;
                }
            }
            if ($r['total']['absent']) {
                $rows[] = [...self::who($r['employee']), $r['total']['scheduled'], $r['total']['absent'], self::percent($r['total']['absent'], $r['total']['scheduled']),
                    $fromFirst ? $r['total']['cut']['absent'] : $cut, implode('، ', $dates)];
            }
        }
        usort($rows, static fn ($a, $b) => [$b[7], $a[1]] <=> [$a[7], $b[1]]);
        $sep = Lang::current() === 'ar' ? '، ' : ', ';
        foreach ($rows as &$r) {
            $r[10] = str_replace('، ', $sep, $r[10]);
        }
        unset($r);
        return ['headers' => [...self::WHO, 'Working days', 'Absent (days)', 'Absence %', 'Deduction (days)', 'Days absent on'], 'rows' => $rows,
            'totals' => self::totals($rows, [6, 7, 9]), 'excel_only' => ['Client', 'Branch'], 'empty' => __('Nobody was absent in this period.')];
    }

    /** Two or more working days absent one after another; days off between them do not end it. */
    public static function absenceRuns(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f) as $r) {
            $run = [];
            $close = static function (bool $still) use (&$run, &$rows, $r): void {
                if (count($run) >= 2) {
                    $rows[] = [...self::who($r['employee']), $run[0], $run[count($run) - 1], count($run), $still ? __('Still absent') : ''];
                }
                $run = [];
            };
            foreach ($r['days'] as $date => $d) {
                if ($d['status'] === 'absent') {
                    $run[] = $date;
                } elseif (!in_array($d['status'], ['weekend', 'company_off', 'holiday', 'pending'], true)) {
                    $close(false);
                }
            }
            $close($f['to'] >= today() && $r['employee']['status'] === 'active');
        }
        usort($rows, static fn ($a, $b) => [$b[8], $a[6], $a[1]] <=> [$a[8], $b[6], $b[1]]);
        return ['headers' => [...self::WHO, 'From', 'To', 'Days in a row', 'Note'], 'rows' => $rows, 'excel_only' => ['Client'],
            'empty' => __('Nobody was absent two days in a row in this period.')];
    }

    /** Sums per team, and per department for people without a team. @return array<string, array> */
    private static function groups(array $f): array
    {
        $out = [];
        foreach (self::attendance($f) as $r) {
            $e = $r['employee'];
            $g = &$out[$e['team_id'] ? 't' . $e['team_id'] : 'd' . $e['department_id']];
            $g ??= ['label' => $e['team_id'] ? self::team($e) : ($e['department'] ?? __('No department')), 'company' => $e['company'], 'core' => !$e['team_id'], 'people' => 0, 'absentees' => 0,
                'scheduled' => 0, 'present' => 0, 'late_days' => 0, 'absent' => 0, 'leave' => 0, 'mission' => 0, 'worked' => 0, 'late' => 0, 'cut' => 0.0, 'cut_absent' => 0.0,
                'overtime' => 0, 'overtime_off' => 0, 'overtime_after' => 0, 'overtimers' => 0];
            $t = $r['total'];
            $g['people']++;
            $g['absentees'] += $t['absent'] ? 1 : 0;
            $g['leave'] += $t['paid_leave'] + $t['unpaid_leave'];
            $g['cut'] += $t['cut_days'];
            $g['cut_absent'] += $t['cut']['absent'];
            $g['overtimers'] += $t['overtime'] || $t['overtime_off'] || $t['overtime_after'] ? 1 : 0;
            foreach (['scheduled', 'present', 'late_days', 'absent', 'mission', 'worked', 'late', 'overtime', 'overtime_off', 'overtime_after'] as $k) {
                $g[$k] += $t[$k];
            }
            unset($g);
        }
        uasort($out, static fn ($a, $b) => [$a['core'], (string) $a['company'], $a['label']] <=> [$b['core'], (string) $b['company'], $b['label']]);
        return $out;
    }

    public static function absenceTeams(array $f): array
    {
        $rows = array_values(array_map(static fn ($g) => [$g['label'], $g['company'], $g['people'], $g['absentees'], $g['scheduled'], $g['absent'], self::percent($g['absent'], $g['scheduled']), $g['cut_absent']], self::groups($f)));
        return ['headers' => ['Team or department', 'Client', 'Employees', 'Employees absent', 'Working days', 'Absent (days)', 'Absence %', 'Deduction (days)'], 'rows' => $rows,
            'totals' => ($t = self::totals($rows, [2, 3, 4, 5, 7])) ? $t + [6 => self::percent($t[5], $t[4])] : null];
    }

    // ================================================================== attendance

    public static function attendanceDays(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f, true) as $r) {
            foreach ($r['days'] as $date => $d) {
                if (($f['status'] ?? '') === '' || $d['status'] === $f['status']) {
                    $rows[] = [$date, self::weekday($date), ...self::who($r['employee']), day_hours($d), excel_time($d['in']), excel_time($d['out']), $d['worked'], $d['late'], $d['early'],
                        $d['overtime'], overtime_hours($d), self::dayStatus($d['status']), $r['day_cuts'][$date] ?? 0, self::dayNote($d, $r['day_removed'][$date] ?? [])];
                }
            }
        }
        return ['headers' => ['Date', 'Day', ...self::WHO, 'Hours', 'Check in', 'Check out', 'Worked (min)', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Status', 'Deduction (days)', 'Note'],
            'rows' => $rows = self::byDate($rows, 3), 'totals' => self::totals($rows, [11, 12, 13, 14, 15, 17]),
            'excel_only' => ['Client', 'Department', 'Worked (min)', ...($f['from'] === $f['to'] ? ['Date', 'Day'] : []), ...self::otherOvertime()]];
    }

    public static function attendanceMonths(array $f): array
    {
        $rows = [];
        foreach (AttendanceEngine::computeChunked($f['from'], $f['to'], self::people($f)) as $row) {
            $t = AttendanceEngine::totals($row);
            $rows[] = [...self::who($row['employee']),
                $t['scheduled'], $t['present'], $t['late_days'], $t['absent'], $t['paid_leave'], $t['unpaid_leave'], $t['mission'], $t['offday_worked'],
                round($t['worked'] / 60, 2), $t['late'], $t['early'], $t['overtime'], overtime_hours($t), $t['incomplete'],
                $t['cut']['absent'], round($t['cut_days'] - $t['cut']['absent'], 3),
                $t['removed']['absent'], $t['removed']['overtime'], overtime_hours($t['removed']), $t['removed']['late'] + $t['removed']['early']];
        }
        return ['headers' => [...self::WHO, 'Working days', 'Present', 'Late days', 'Absent', 'Paid leave', 'Unpaid leave', 'Missions', 'Off-day work', 'Worked hours', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)',
            'Missing check-out', 'Absence deduction (days)', 'Lateness and violations deduction (days)', 'Absent days taken off by HR', 'Overtime days taken off by HR', 'Overtime hours taken off by HR', 'Late (min) taken off by HR'],
            'rows' => $rows, 'totals' => self::totals($rows, range(6, 25)),
            'excel_only' => ['Client', 'Branch', 'Off-day work', 'Absent days taken off by HR', 'Overtime days taken off by HR', 'Overtime hours taken off by HR', 'Late (min) taken off by HR', ...self::otherOvertime()]];
    }

    /** The letters of the attendance sheet. @return array<string, array{0:string, 1:string}> status => [letter, name] */
    public static function letters(): array
    {
        $ar = Lang::current() === 'ar';
        return ['present' => [$ar ? 'ح' : 'P', __('Present')], 'late' => [$ar ? 'ت' : 'L', __('Late')], 'absent' => [$ar ? 'غ' : 'A', __('Absent')], 'leave' => [$ar ? 'ج' : 'V', __('Leave')],
            'mission' => [$ar ? 'م' : 'M', __('Mission')], 'holiday' => [$ar ? 'ع' : 'H', __('Holiday')], 'company_off' => [$ar ? 'ش' : 'C', __('Company day off')], 'weekend' => ['·', __('Weekend')]];
    }

    /** A letter for every day of the month beside each name. */
    public static function attendanceSheet(array $f): array
    {
        $letters = self::letters();
        $dates = date_range($f['from'], $f['to']);
        $rows = [];
        foreach (AttendanceEngine::computeChunked($f['from'], $f['to'], self::people($f)) as $row) {
            $t = AttendanceEngine::totals($row);
            $rows[] = [...self::who($row['employee']), ...array_map(static fn ($d) => $letters[$row['days'][$d]['status']][0] ?? '', $dates),
                $t['present'], $t['late_days'], $t['absent'], $t['paid_leave'] + $t['unpaid_leave']];
        }
        return ['headers' => [...self::WHO, ...array_map(static fn ($d) => (string) (int) substr($d, 8), $dates), 'Present', 'Late', 'Absent', 'Leave'], 'rows' => $rows,
            'excel_only' => ['Department', 'Client', 'Team', 'Branch'], 'colours' => [$letters['absent'][0] => 'absent', $letters['late'][0] => 'late', $letters['leave'][0] => 'leave'],
            'legend' => implode(' · ', array_map(static fn ($l) => $l[0] . ' = ' . $l[1], array_diff_key($letters, ['weekend' => 1])))];
    }

    /** Days with something in $minutes ('late' or 'early'). */
    private static function lateOrEarly(array $f, string $minutes, string $time, string $timeHeader, string $header, string $empty): array
    {
        $rows = [];
        foreach (self::attendance($f, true) as $r) {
            foreach ($r['days'] as $date => $d) {
                if ($d[$minutes] > 0) {
                    $off = $r['day_removed'][$date] ?? [];
                    $rows[] = [$date, self::weekday($date), ...self::who($r['employee']), day_hours($d), excel_time($d[$time]), $d[$minutes], $r['day_cuts'][$date] ?? 0, self::dayNote($d, $off)];
                }
            }
        }
        return ['headers' => ['Date', 'Day', ...self::WHO, 'Hours', $timeHeader, $header, 'Deduction (days)', 'Note'], 'rows' => $rows = self::byDate($rows, 3),
            'totals' => self::totals($rows, [10, 11]), 'excel_only' => ['Client', 'Branch'], 'empty' => $empty];
    }

    public static function late(array $f): array
    {
        return self::lateOrEarly($f, 'late', 'in', 'Check in', 'Late (min)', __('Nobody was late in this period.'));
    }

    public static function early(array $f): array
    {
        return self::lateOrEarly($f, 'early', 'out', 'Check out', 'Early leave (min)', __('Nobody left early in this period.'));
    }

    public static function lateEmployees(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f) as $r) {
            $t = $r['total'];
            if ($t['late'] || $t['early'] || $t['incomplete']) {
                $rows[] = [...self::who($r['employee']), $t['late_days'], $t['late'], $t['late_days'] ? (int) round($t['late'] / $t['late_days']) : 0, $t['early'], $t['incomplete'], round($t['cut_days'] - $t['cut']['absent'], 3)];
            }
        }
        usort($rows, static fn ($a, $b) => [$b[7], $a[1]] <=> [$a[7], $b[1]]);
        return ['headers' => [...self::WHO, 'Late days', 'Late (min)', 'Average late (min)', 'Early leave (min)', 'Missing punch', 'Deduction (days)'], 'rows' => $rows,
            'totals' => self::totals($rows, [6, 7, 9, 10, 11]), 'excel_only' => ['Client'], 'empty' => __('Nobody was late in this period.')];
    }

    public static function missingPunch(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f, true) as $r) {
            foreach ($r['days'] as $date => $d) {
                if ($d['incomplete']) {
                    $rows[] = [$date, self::weekday($date), ...self::who($r['employee']), day_hours($d), excel_time($d['in']), $r['day_cuts'][$date] ?? 0,
                        implode(' · ', array_filter([$d['holiday'], $d['mission'], special_note($d)]))];
                }
            }
        }
        return ['headers' => ['Date', 'Day', ...self::WHO, 'Hours', 'The only punch', 'Deduction (days)', 'Note'], 'rows' => $rows = self::byDate($rows, 3),
            'totals' => self::totals($rows, [10]), 'excel_only' => ['Client'], 'empty' => __('Nobody missed a punch in this period.')];
    }

    public static function attendanceTeams(array $f): array
    {
        $rows = array_values(array_map(static fn ($g) => [$g['label'], $g['company'], $g['people'], $g['scheduled'], $g['present'], self::percent($g['present'], $g['scheduled']), $g['late_days'], $g['late'], $g['absent'], $g['leave'],
            $g['mission'], round($g['worked'] / 60, 1), $g['overtime'], overtime_hours($g), round($g['cut'], 2)], self::groups($f)));
        return ['headers' => ['Team or department', 'Client', 'Employees', 'Working days', 'Present', 'Attendance %', 'Late days', 'Late (min)', 'Absent', 'Leave', 'Missions', 'Worked hours', 'Overtime (days)', 'Overtime (hours)', 'Deduction (days)'],
            'rows' => $rows, 'totals' => ($t = self::totals($rows, [2, 3, 4, 6, 7, 8, 9, 10, 11, 12, 13, 14])) ? $t + [5 => self::percent($t[4], $t[3])] : null, 'excel_only' => self::otherOvertime()];
    }

    public static function punches(array $f): array
    {
        [$where, $params] = self::where($f);
        $all = $where === ''; // punches of numbers nobody has are listed too
        if (in_array($f['source'] ?? '', ['device', 'webauthn', 'kiosk', 'manual'], true)) {
            $where .= ' AND a.source = ?';
            $params[] = $f['source'];
        }
        if (!empty($f['unmatched'])) {
            $where .= ' AND a.employee_id IS NULL';
        }
        $rows = DB::all('SELECT a.*, ' . self::EMPLOYEE . ', dv.name AS device_name
               FROM attendance_logs a ' . ($all ? 'LEFT ' : '') . 'JOIN employees e ON e.id = a.employee_id ' . self::JOINS . ' LEFT JOIN devices dv ON dv.id = a.device_id
              WHERE a.punch_time >= ? AND a.punch_time < ?' . $where . ' ORDER BY a.punch_time DESC, a.id DESC LIMIT 100000',
            [$f['from'] . ' 00:00:00', add_days($f['to'], 1) . ' 00:00:00', ...$params]);
        return ['headers' => ['Time', 'Code', 'Employee', 'Department', 'Team', 'Device PIN', 'Type', 'Source', 'Verify', 'Device', 'Note'], 'excel_only' => ['Type', 'Verify'],
            'rows' => array_map(static fn ($l) => [excel_time($l['punch_time'], true), $l['code'], full_name($l), $l['department'], self::team($l), $l['device_pin'], $l['punch_type'], source_label($l['source']),
                $l['verify_mode'], $l['device_name'], $l['note']], $rows)];
    }

    /** What HR took off or added to people's months. */
    public static function adjustments(array $f): array
    {
        [$where, $params] = self::where($f);
        $rows = DB::all('SELECT a.*, ' . self::EMPLOYEE . ", COALESCE(TRIM(CONCAT(ue.first_name, ' ', ue.last_name)), u.username) AS by_name
               FROM attendance_adjustments a JOIN employees e ON e.id = a.employee_id " . self::JOINS . '
               LEFT JOIN users u ON u.id = a.created_by LEFT JOIN employees ue ON ue.id = u.employee_id
              WHERE a.period BETWEEN ? AND ?' . $where . ' ORDER BY a.period, e.first_name, e.last_name, a.id', [substr($f['from'], 0, 7), substr($f['to'], 0, 7), ...$params]);
        return ['headers' => ['Month', ...self::WHO, 'Change', 'Reason', 'By', 'On', 'Status'], 'excel_only' => ['Client', 'Branch', 'Department'], 'empty' => __('HR changed nothing in this period.'),
            'rows' => array_map(static fn ($a) => [$a['period'], ...self::who($a), MonthAdjustment::text($a), $a['reason'], $a['by_name'], substr($a['created_at'], 0, 10),
                $a['cancelled_at'] ? __('Cancelled') : __('Counts')], $rows)];
    }

    // ================================================================== overtime

    public static function overtimeDays(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f) as $r) {
            foreach ($r['days'] as $date => $d) {
                if ($d['overtime'] || $d['overtime_off'] || $d['overtime_after']) {
                    $rows[] = [$date, self::weekday($date), ...self::who($r['employee']), day_hours($d), excel_time($d['in']), excel_time($d['out']), $d['overtime'], overtime_hours($d),
                        $d['offday'] ? __('Worked on a day off') : __('Stayed after the shift'), special_note($d)];
                }
            }
        }
        return ['headers' => ['Date', 'Day', ...self::WHO, 'Hours', 'Check in', 'Check out', 'Overtime (days)', 'Overtime (hours)', 'Type', 'Note'], 'rows' => $rows = self::byDate($rows, 3),
            'totals' => self::totals($rows, [11, 12]), 'excel_only' => ['Client', 'Branch', ...self::otherOvertime()], 'empty' => __('No overtime in this period.')];
    }

    public static function overtimeEmployees(array $f): array
    {
        $rows = [];
        foreach (self::attendance($f) as $r) {
            $t = $r['total'];
            $times = count(array_filter($r['days'], static fn ($d) => $d['overtime'] || $d['overtime_off'] || $d['overtime_after']));
            if ($times) {
                $rows[] = [...self::who($r['employee']), $times, $t['overtime'], round($t['overtime_off'] / 60, 2), round($t['overtime_after'] / 60, 2), overtime_hours($t), $t['removed']['overtime'], overtime_hours($t['removed'])];
            }
        }
        usort($rows, static fn ($a, $b) => [$b[7], $b[10], $a[1]] <=> [$a[7], $a[10], $b[1]]);
        $mode = Settings::get('overtime_mode');
        return ['headers' => [...self::WHO, 'Times', 'Overtime (days)', 'On days off (hours)', 'After the shift (hours)', 'Overtime (hours)', 'Overtime days taken off by HR', 'Overtime hours taken off by HR'], 'rows' => $rows,
            'totals' => self::totals($rows, range(6, 12)), 'empty' => __('No overtime in this period.'),
            'excel_only' => ['Client', ...($mode === 'days' ? ['On days off (hours)', 'After the shift (hours)', 'Overtime (hours)', 'Overtime hours taken off by HR'] : ($mode === 'hours' ? ['Overtime (days)', 'Overtime days taken off by HR'] : []))]];
    }

    public static function overtimeTeams(array $f): array
    {
        $rows = [];
        foreach (self::groups($f) as $g) {
            if ($g['overtimers']) {
                $rows[] = [$g['label'], $g['company'], $g['people'], $g['overtimers'], $g['overtime'], round($g['overtime_off'] / 60, 2), round($g['overtime_after'] / 60, 2), overtime_hours($g)];
            }
        }
        $mode = Settings::get('overtime_mode');
        return ['headers' => ['Team or department', 'Client', 'Employees', 'Employees with overtime', 'Overtime (days)', 'On days off (hours)', 'After the shift (hours)', 'Overtime (hours)'], 'rows' => $rows,
            'totals' => self::totals($rows, range(2, 7)), 'empty' => __('No overtime in this period.'),
            'excel_only' => $mode === 'days' ? ['On days off (hours)', 'After the shift (hours)', 'Overtime (hours)'] : ($mode === 'hours' ? ['Overtime (days)'] : [])];
    }

    /** Days whose hours were changed for a team: overtime asked for, other hours, a company day off. */
    public static function specialDays(array $f): array
    {
        $rows = DB::all("SELECT x.*, t.name AS team, p.name AS parent_team, c.name AS company, u.username, CONCAT(e.first_name, ' ', e.last_name) AS by_name
               FROM team_days x LEFT JOIN teams t ON t.id = x.team_id LEFT JOIN teams p ON p.id = t.parent_id LEFT JOIN companies c ON c.id = t.company_id
               LEFT JOIN users u ON u.id = x.created_by LEFT JOIN employees e ON e.id = u.employee_id
              WHERE x.work_date BETWEEN ? AND ?" . (!empty($f['team_id']) ? ' AND x.team_id = ' . (int) $f['team_id'] : '') . ' ORDER BY x.work_date, c.name, t.name', [$f['from'], $f['to']]);
        return ['headers' => ['Date', 'Day', 'Client', 'Team', 'Type', 'Hours', 'Note', 'By'], 'empty' => __('No special days in this period.'),
            'rows' => array_map(static fn ($x) => [$x['work_date'], self::weekday($x['work_date']), $x['company'], $x['team'] === null ? __('All teams') : self::team($x),
                $x['start_time'] === null ? __('Company day off') : __($x['extra'] ? 'Overtime' : 'Special day'), $x['start_time'] === null ? '' : time_range($x['start_time'], $x['end_time']), $x['note'], $x['by_name'] ?? $x['username']], $rows)];
    }

    // ================================================================== requests

    /** @return array{0:string, 1:list} the period and the status of a request */
    private static function requested(array $f, string $first, string $last): array
    {
        $where = '';
        $params = [];
        if (!empty($f['from'])) {
            $where .= " AND $last >= ? AND $first <= ?";
            array_push($params, $f['from'], $f['to']);
        }
        if (in_array($f['status'] ?? '', ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $where .= ' AND r.status = ?';
            $params[] = $f['status'];
        }
        [$people, $more] = self::where($f);
        return [$where . $people, [...$params, ...$more]];
    }

    /** Whose turn a pending request is, or who decided it. */
    private static function decided(array $request, array $steps): string
    {
        $last = null;
        foreach ($steps as $s) {
            if ($s['status'] === 'pending' && $request['status'] === 'pending') {
                return __('Waiting for') . ': ' . Workflow::stepLabel($s);
            }
            $last = trim((string) ($s['acted_by_full'] ?? '')) ?: $last;
        }
        return (string) ($last ?? ($request['reviewer'] ?? ''));
    }

    public static function leaves(array $f): array
    {
        [$where, $params] = self::requested($f, 'r.start_date', 'r.end_date');
        $rows = DB::all('SELECT r.*, lt.name AS type_name, lt.paid, u.username AS reviewer, ' . self::EMPLOYEE . '
               FROM leave_requests r JOIN employees e ON e.id = r.employee_id JOIN leave_types lt ON lt.id = r.leave_type_id ' . self::JOINS . ' LEFT JOIN users u ON u.id = r.reviewed_by
              WHERE 1 = 1' . $where . ' ORDER BY r.start_date DESC, r.id DESC LIMIT 100000', $params);
        $steps = Workflow::steps('leave', array_map('intval', array_column($rows, 'id')));
        $rows = array_map(static fn ($r) => [...self::who($r), $r['type_name'], $r['start_date'], $r['end_date'], (float) $r['days'], __($r['paid'] ? 'Paid' : 'Unpaid'), $r['reason'], __(ucfirst($r['status'])),
            self::decided($r, $steps[(int) $r['id']] ?? [])], $rows);
        return ['headers' => [...self::WHO, 'Type', 'From', 'To', 'Days', 'Pay', 'Reason', 'Status', 'Decided by'], 'rows' => $rows, 'totals' => self::totals($rows, [9]), 'excel_only' => ['Client', 'Branch', 'Pay']];
    }

    public static function leaveBalances(array $f): array
    {
        [$where, $params] = self::where($f);
        $people = DB::all('SELECT e.id, e.hire_date, ' . self::EMPLOYEE . ' FROM employees e ' . self::JOINS . " WHERE e.status = 'active'" . $where . ' ORDER BY e.first_name, e.last_name', $params);
        $balances = LeaveService::balancesFor(array_column($people, 'hire_date', 'id'), LeaveService::yearDate((int) $f['year']));
        $absent = LeaveService::absences(array_column($people, 'id'), (int) $f['year']);
        $headers = [...self::WHO, 'Hire date', 'Leave year from', 'To'];
        foreach ($balances ? LeaveService::display(reset($balances)) : [] as $c) {
            $name = $c['pool'] ? __('Total balance') : $c['balance']['type']['name'];
            array_push($headers, $name . ' · ' . __('Entitled'), $name . ' · ' . __('Used'), $name . ' · ' . __('Remaining'));
        }
        $rows = [];
        foreach ($people as $e) {
            $row = [...self::who($e), $e['hire_date'], $balances[(int) $e['id']][0]['year']['from'] ?? '', $balances[(int) $e['id']][0]['year']['to'] ?? ''];
            foreach (LeaveService::display($balances[(int) $e['id']]) as $c) {
                $b = $c['pool'] ?? $c['balance'];
                array_push($row, $b['entitled'] === null ? __('Unlimited') : (float) $b['entitled'], (float) $b['used'], $b['remaining'] === null ? '' : (float) $b['remaining']);
            }
            $rows[] = [...$row, $absent[(int) $e['id']] ?? 0];
        }
        $headers[] = 'Absent days';
        return ['headers' => $headers, 'rows' => $rows, 'excel_only' => ['Department', 'Client', 'Branch', 'Leave year from', 'To']];
    }

    /** The leave balance of one employee: the total first, then its parts. $balances: LeaveService::balances(). */
    public static function balance(array $balances): array
    {
        return ['name' => 'Leave balance', 'headers' => ['Type', 'Entitled', 'Used', 'Pending', 'Remaining', 'Available from', 'Leave year from', 'To'],
            'rows' => array_map(static fn ($r) => ($p = $r['pool'])
                ? [__('Total balance'), $p['entitled'], $p['used'], $p['pending'], $p['remaining'], '', $balances[0]['year']['from'], $balances[0]['year']['to']]
                : [$r['balance']['type']['name'], $r['balance']['entitled'] ?? __('Unlimited'), $r['balance']['used'], $r['balance']['pending'],
                    $r['balance']['remaining'] ?? __('Unlimited'), $r['balance']['available_from'] ?? '', $r['balance']['year']['from'], $r['balance']['year']['to']], LeaveService::display($balances))];
    }

    public static function permissions(array $f): array
    {
        [$where, $params] = self::requested($f, 'r.permission_date', 'r.permission_date');
        $rows = DB::all('SELECT r.*, ' . self::EMPLOYEE . ' FROM permission_requests r JOIN employees e ON e.id = r.employee_id ' . self::JOINS . '
              WHERE 1 = 1' . $where . ' ORDER BY r.permission_date DESC, r.from_time DESC, r.id DESC LIMIT 100000', $params);
        $steps = Workflow::steps('permission', array_map('intval', array_column($rows, 'id')));
        $rows = array_map(static fn ($r) => [...self::who($r), $r['permission_date'], excel_time($r['from_time']), excel_time($r['to_time']), (int) $r['minutes'], permission_kind($r['kind']), $r['reason'], __(ucfirst($r['status'])),
            self::decided($r, $steps[(int) $r['id']] ?? [])], $rows);
        return ['headers' => [...self::WHO, 'Date', 'From', 'To', 'Minutes', 'Type', 'Reason', 'Status', 'Decided by'], 'rows' => $rows, 'totals' => self::totals($rows, [9]), 'excel_only' => ['Client', 'Branch']];
    }

    public static function missions(array $f): array
    {
        [$where, $params] = self::requested($f, 'r.start_date', 'r.end_date');
        $rows = DB::all('SELECT r.*, ' . self::EMPLOYEE . ' FROM missions r JOIN employees e ON e.id = r.employee_id ' . self::JOINS . '
              WHERE 1 = 1' . $where . ' ORDER BY r.start_date DESC, r.id DESC LIMIT 100000', $params);
        $steps = Workflow::steps('mission', array_map('intval', array_column($rows, 'id')));
        return ['headers' => [...self::WHO, 'From date', 'To date', 'From', 'To', 'Destination', 'Purpose', 'Status', 'Decided by'], 'excel_only' => ['Client', 'Branch', 'Department'],
            'rows' => array_map(static fn ($r) => [...self::who($r), $r['start_date'], $r['end_date'], excel_time($r['from_time']), excel_time($r['to_time']), $r['destination'], $r['purpose'], __(ucfirst($r['status'])),
                self::decided($r, $steps[(int) $r['id']] ?? [])], $rows)];
    }

    // ================================================================== payroll

    /**
     * The payslips of $f['month'] (or the one $f['slip_id']) with who they are for, one branch after the other and those without a branch last.
     * A draft goes by the branch each employee is in now, a closed month by the one kept with the payslip.
     */
    public static function slips(array $f): array
    {
        $branch = "IF(r.status = 'draft', b.name, COALESCE(pb.name, p.branch_name))";
        [$where, $params] = self::where(['branch_id' => null] + $f);
        if (($f['branch_id'] ?? null) === 'none') {
            $where .= " AND $branch IS NULL";
        } elseif (!empty($f['branch_id'])) {
            $where .= " AND IF(r.status = 'draft', e.branch_id, p.branch_id) = ?";
            $params[] = (int) $f['branch_id'];
        }
        return DB::all("SELECT p.*, r.period, r.status AS run_status, e.team_id, e.department_id, e.job_title, IF(r.status = 'draft', e.branch_id, p.branch_id) AS branch_id, $branch AS branch, " . self::PERSON . '
               FROM payslips p JOIN payroll_runs r ON r.id = p.run_id JOIN employees e ON e.id = p.employee_id ' . self::JOINS . ' LEFT JOIN branches pb ON pb.id = p.branch_id
              WHERE ' . (isset($f['slip_id']) ? 'p.id' : 'r.period') . ' = ?' . $where . " ORDER BY $branch IS NULL, $branch, e.first_name, e.last_name", [$f['slip_id'] ?? $f['month'], ...$params]);
    }

    /** The first columns of a pay sheet, as PAY_WHO names them. */
    private static function payWho(array $s): array
    {
        return [$s['code'], full_name($s), $s['branch'] ?? __('No branch'), $s['department'], $s['company'], self::team($s)];
    }

    /** Left out of the page and the PDF of a pay sheet: the branch too when nobody has one. */
    private static function payExtra(array $slips): array
    {
        return ['Department', 'Client', ...(array_filter(array_column($slips, 'branch')) ? [] : ['Branch'])];
    }

    private static function noPayroll(): string
    {
        return __('No payroll was worked out for this month yet.');
    }

    public static function payroll(array $f): array
    {
        $rows = array_map(static fn ($s) => [...self::payWho($s), $s['base_salary'], $s['earned_base'], $s['allowances'], $s['working_days'], $s['present_days'],
            (float) $s['absent_days'], (float) $s['paid_leave_days'], (float) $s['unpaid_leave_days'], $s['late_minutes'], $s['early_leave_minutes'], (float) $s['overtime_days'], round((int) $s['overtime_minutes'] / 60, 2),
            $s['overtime_pay'], $s['bonus'], round((float) $s['daily_rate'], 2), deduction_days($s, 'absence_deduction') ?? 0, $s['absence_deduction'], $s['late_deduction'], $s['unpaid_leave_deduction'], $s['other_deductions'],
            $s['gross_pay'], $s['net_pay'], $s['note']], $slips = self::slips($f));
        return ['headers' => [...self::PAY_WHO, 'Base salary', 'Earned base', 'Allowances', 'Working days', 'Present', 'Absent', 'Paid leave', 'Unpaid leave',
            'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Overtime pay', 'Bonus', 'Day rate', 'Absence (days deducted)', 'Absence deduction', 'Late deduction', 'Unpaid leave deduction',
            'Other deductions', 'Gross', 'Net pay', 'Note'], 'rows' => $rows, 'totals' => self::totals($rows, [6, 7, 8, 18, 19, 22, 23, 24, 25, 26, 27]), 'empty' => self::noPayroll(),
            'excel_only' => [...self::payExtra($slips), 'Base salary', 'Working days', 'Present', 'Paid leave', 'Unpaid leave', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Day rate', 'Absence (days deducted)', 'Note']];
    }

    public static function payrollDeductions(array $f): array
    {
        $rows = [];
        $slips = self::slips($f);
        foreach ($slips as $s) {
            if ((float) $s['total_deductions'] > 0) {
                $rows[(string) $s['branch']][] = [...self::payWho($s), (float) $s['absent_days'], deduction_days($s, 'absence_deduction') ?? '', $s['absence_deduction'], deduction_days($s, 'late_deduction') ?? '', $s['late_deduction'], $s['unpaid_leave_deduction'], $s['other_deductions'],
                    $s['total_deductions'], cuts_text($s['cuts'])];
            }
        }
        foreach ($rows as &$branch) { // in each branch the most first
            usort($branch, static fn ($a, $b) => [(float) $b[13], $a[1]] <=> [(float) $a[13], $b[1]]);
        }
        unset($branch);
        $rows = array_merge(...array_values($rows));
        return ['headers' => [...self::PAY_WHO, 'Absent', 'Absence (days deducted)', 'Absence deduction', 'Lateness and violations (days)', 'Lateness and violations', 'Unpaid leave', 'Other deductions', 'Total deductions', 'Details'], 'rows' => $rows,
            'totals' => self::totals($rows, [6, 7, 8, 9, 10, 11, 12, 13]), 'excel_only' => self::payExtra($slips), 'empty' => __('No deductions in this month.')];
    }

    public static function payrollTeams(array $f): array
    {
        $groups = [];
        foreach (self::slips($f) as $s) {
            $g = &$groups[$s['team_id'] ? 't' . $s['team_id'] : 'd' . $s['department_id']];
            $g ??= ['label' => $s['team_id'] ? self::team($s) : ($s['department'] ?? __('No department')), 'company' => $s['company'], 'core' => !$s['team_id'], 'people' => 0, 'sum' => array_fill(0, 6, 0.0)];
            $g['people']++;
            foreach (['earned_base', 'allowances', 'overtime_pay', 'bonus', 'total_deductions', 'net_pay'] as $i => $k) {
                $g['sum'][$i] += (float) $s[$k];
            }
            unset($g);
        }
        usort($groups, static fn ($a, $b) => [$a['core'], (string) $a['company'], $a['label']] <=> [$b['core'], (string) $b['company'], $b['label']]);
        $rows = array_map(static fn ($g) => [$g['label'], $g['company'], $g['people'], ...array_map(static fn ($n) => number_format($n, 2, '.', ''), $g['sum'])], $groups);
        return ['headers' => ['Team or department', 'Client', 'Employees', 'Earned base', 'Allowances', 'Overtime pay', 'Bonus', 'Total deductions', 'Net pay'], 'rows' => $rows,
            'totals' => self::totals($rows, range(2, 8)), 'empty' => self::noPayroll()];
    }

    /** What each branch costs in the month. */
    public static function payrollBranches(array $f): array
    {
        $rows = array_map(static fn ($g) => [$g['label'], $g['people'], ...array_map(static fn ($n) => number_format($n, 2, '.', ''), array_values($g['sum']))], self::byBranch(self::slips($f)));
        return ['headers' => ['Branch', 'Employees', 'Earned base', 'Allowances', 'Overtime pay', 'Bonus', 'Total deductions', 'Net pay'], 'rows' => $rows,
            'totals' => self::totals($rows, range(1, 7)), 'empty' => self::noPayroll()];
    }

    /**
     * Payslips added up by branch, in the order of slips(). 'id' is what the branch filter takes: null for a branch deleted since, 'none' for nobody's.
     *
     * @return list<array{id:int|string|null, label:string, people:int, sum:array<string,float>}>
     */
    public static function byBranch(array $slips): array
    {
        $groups = [];
        foreach ($slips as $s) {
            $g = &$groups[$s['branch'] === null ? 'none' : ($s['branch_id'] ?: "\0" . $s['branch'])];
            $g ??= ['id' => $s['branch'] === null ? 'none' : ((int) $s['branch_id'] ?: null), 'label' => $s['branch'] ?? __('No branch'), 'people' => 0,
                'sum' => array_fill_keys(['earned_base', 'allowances', 'overtime_pay', 'bonus', 'total_deductions', 'net_pay'], 0.0)];
            $g['people']++;
            foreach ($g['sum'] as $k => $sum) {
                $g['sum'][$k] = $sum + (float) $s[$k];
            }
            unset($g);
        }
        return array_values($groups);
    }

    public static function payrollMonths(array $f): array
    {
        $rows = array_map(static fn ($r) => [$r['period'], $r['status'] === 'submitted' ? __('Waiting for Finance') : __(ucfirst($r['status'])), (int) $r['people'], $r['base'], $r['allowances'], $r['overtime'], $r['bonus'], $r['deductions'], $r['net']],
            DB::all("SELECT r.period, r.status, COUNT(p.id) AS people, COALESCE(SUM(p.earned_base), 0) AS base, COALESCE(SUM(p.allowances), 0) AS allowances, COALESCE(SUM(p.overtime_pay), 0) AS overtime, COALESCE(SUM(p.bonus), 0) AS bonus,
                       COALESCE(SUM(p.total_deductions), 0) AS deductions, COALESCE(SUM(p.net_pay), 0) AS net
                  FROM payroll_runs r LEFT JOIN payslips p ON p.run_id = r.id" . (!empty($f['year']) ? ' WHERE r.period LIKE ' . "'" . (int) $f['year'] . "-%'" : '') . ' GROUP BY r.id, r.period, r.status ORDER BY r.period'));
        return ['headers' => ['Month', 'Status', 'Employees', 'Earned base', 'Allowances', 'Overtime pay', 'Bonus', 'Total deductions', 'Net pay'], 'rows' => $rows, 'totals' => self::totals($rows, range(3, 8)),
            'empty' => __('No payroll was worked out in this year yet.')];
    }

    /** One employee's own months: days taken off, and the amounts only for those who see pay. */
    public static function payslips(array $f): array
    {
        $rows = DB::all("SELECT p.*, r.period FROM payslips p JOIN payroll_runs r ON r.id = p.run_id WHERE p.employee_id = ? AND r.status = 'finalized' ORDER BY r.period DESC", [$f['employee_id']]);
        $days = static fn (array $s, string $k) => deduction_days($s, $k) ?? '';
        $out = array_map(static fn ($s) => [$s['period'], (int) $s['working_days'], (int) $s['present_days'], (float) $s['absent_days'], $days($s, 'absence_deduction'), $days($s, 'late_deduction'), $days($s, 'unpaid_leave_deduction'),
            $days($s, 'other_deductions'), $days($s, 'total_deductions'), ...(!empty($f['sees_pay']) ? [$s['gross_pay'], $s['total_deductions'], $s['net_pay']] : [])], $rows);
        return ['headers' => ['Month', 'Working days', 'Present', 'Absent', 'Absence (days deducted)', 'Lateness and violations (days)', 'Unpaid leave (days)', 'Other deductions (days)', 'Total deductions (days)',
            ...(!empty($f['sees_pay']) ? ['Gross', 'Total deductions', 'Net pay'] : [])], 'rows' => $out];
    }

    /**
     * One payslip as a report. Employees see their days and what was taken off in days; the money is for HR and Finance ($seesPay).
     * $slip is one of slips().
     */
    public static function payslip(array $slip, bool $seesPay, array $adjustments): array
    {
        $rows = $bold = [];
        $line = static function (string $item, string $details = '', mixed $days = '', mixed $money = '', bool $strong = false) use (&$rows, &$bold, $seesPay): void {
            if ($strong) {
                $bold[] = count($rows);
            }
            $rows[] = $seesPay ? [__($item), $details, $days, $money] : [__($item), $details, $days];
        };
        $line('Attendance', '', '', '', true);
        foreach (['Working days' => 'working_days', 'Present' => 'present_days', 'Absent' => 'absent_days', 'Paid leave' => 'paid_leave_days', 'Unpaid leave' => 'unpaid_leave_days'] as $label => $field) {
            $line($label, '', (float) $slip[$field]);
        }
        $line('Late / early leave', fmt_minutes((int) $slip['late_minutes']) . ' / ' . fmt_minutes((int) $slip['early_leave_minutes']));
        $line('Overtime', fmt_ot($slip['overtime_days'], $slip['overtime_minutes'], true), deduction_days($slip, 'overtime_pay') ?: '');
        if ($seesPay) {
            $line('Earnings', '', '', '', true);
            $line('Base salary', (float) $slip['earned_base'] < (float) $slip['base_salary'] ? __('pro-rated') : '', '', $slip['earned_base']);
            foreach (['Allowances' => 'allowances', 'Overtime' => 'overtime_pay', 'Bonus' => 'bonus'] as $label => $field) {
                $line($label, '', '', $slip[$field]);
            }
            $line('Gross pay', '', '', $slip['gross_pay'], true);
        }
        $line('Deductions', '', '', '', true);
        foreach (['Absence' => 'absence_deduction', 'Lateness and violations' => 'late_deduction', 'Unpaid leave' => 'unpaid_leave_deduction', 'Other deductions' => 'other_deductions'] as $label => $field) {
            $why = match ($field) { 'absence_deduction' => absence_text($slip, $seesPay), 'late_deduction' => cuts_text($slip['cuts']), default => '' };
            $line($label, $why, deduction_days($slip, $field) ?? '', $slip[$field]);
        }
        $line('Total deductions', '', deduction_days($slip, 'total_deductions') ?? '', $slip['total_deductions'], true);
        if ($adjustments) {
            $line('HR changes to this month', '', '', '', true);
            foreach ($adjustments as $a) {
                $line(MonthAdjustment::text($a), (string) $a['reason']);
            }
        }
        if ((string) $slip['note'] !== '') {
            $line('Note', (string) $slip['note']);
        }
        $title = __('Payslip');
        return ['title' => $title, 'file' => 'payslip-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $slip['code']) . '-' . $slip['period'],
            'info' => ['Month' => fmt_month($slip['period']), 'Employee' => full_name($slip) . ' · ' . $slip['code'], 'Job title' => (string) $slip['job_title'], 'Department' => (string) $slip['department'], 'Branch' => (string) $slip['branch']],
            'sheets' => [['name' => $title, 'headers' => ['Item', 'Details', 'Days', ...($seesPay ? [(string) Settings::get('currency')] : [])], 'rows' => $rows, 'bold' => $bold,
                'totals' => $seesPay ? [0 => __('Net pay'), 3 => $slip['net_pay']] : null]]];
    }

    // ================================================================== employees

    private static function employeeList(string $where, array $params, array $f, string $order = 'e.first_name, e.last_name'): array
    {
        [$people, $more] = self::where($f);
        return DB::all('SELECT e.*, ' . self::EMPLOYEE . ", s.name AS shift_name, CONCAT(l.first_name, ' ', l.last_name) AS leader
               FROM employees e " . self::JOINS . ' LEFT JOIN shifts s ON s.id = e.shift_id LEFT JOIN employees l ON l.id = COALESCE(e.team_leader_id, tm.team_leader_id, tp.team_leader_id) AND l.id <> e.id
              WHERE ' . $where . $people . " ORDER BY $order", [...$params, ...$more]);
    }

    public static function employees(array $f): array
    {
        $status = $f['status'] ?? 'active';
        $list = self::employeeList(in_array($status, ['active', 'inactive'], true) ? 'e.status = ?' : '1 = 1', in_array($status, ['active', 'inactive'], true) ? [$status] : [], $f);
        return ['headers' => [...self::WHO, 'Job title', 'Team leader', 'Shift', 'Hire date', 'Phone', 'Email', 'National ID', 'Birth date', 'Reference number', 'Address', 'Device PIN', 'Status'],
            'rows' => array_map(static fn ($e) => [...self::who($e), $e['job_title'], $e['leader'], $e['shift_name'], $e['hire_date'], $e['phone'], $e['email'], $e['national_id'], birth_date($e), $e['reference_number'], $e['address'], $e['device_pin'],
                __($e['status'] === 'active' ? 'Active' : 'Left')], $list),
            'excel_only' => ['Shift', 'Email', 'National ID', 'Birth date', 'Reference number', 'Address', 'Device PIN', ...($status === 'active' ? ['Status'] : [])]];
    }

    public static function newEmployees(array $f): array
    {
        return ['headers' => ['Hire date', ...self::WHO, 'Job title', 'Team leader', 'Phone', 'Status'], 'excel_only' => ['Client'], 'empty' => __('Nobody joined in this period.'),
            'rows' => array_map(static fn ($e) => [$e['hire_date'], ...self::who($e), $e['job_title'], $e['leader'], $e['phone'], __($e['status'] === 'active' ? 'Active' : 'Left')],
                self::employeeList('e.hire_date BETWEEN ? AND ?', [$f['from'], $f['to']], $f, 'e.hire_date, e.first_name, e.last_name'))];
    }

    public static function leftEmployees(array $f): array
    {
        return ['headers' => ['Last working day', ...self::WHO, 'Job title', 'Hire date', 'Time with us', 'Reason for leaving', 'Note'], 'excel_only' => ['Client'], 'empty' => __('Nobody left in this period.'),
            'rows' => array_map(static function (array $e): array {
                $time = $e['hire_date'] ? (new \DateTimeImmutable($e['hire_date']))->diff(new \DateTimeImmutable($e['left_on'])) : null;
                return [$e['left_on'], ...self::who($e), $e['job_title'], $e['hire_date'], $time ? __(':y years, :m months', [':y' => $time->y, ':m' => $time->m]) : '',
                    $e['left_reason'] ? __(\App\Controllers\EmployeeController::LEFT_REASONS[$e['left_reason']] ?? $e['left_reason']) : '', $e['left_note']];
            }, self::employeeList("e.status = 'inactive' AND e.left_on BETWEEN ? AND ?", [$f['from'], $f['to']], $f, 'e.left_on, e.first_name, e.last_name'))];
    }

    /** What HR still has to fill in for each employee. */
    public static function missingData(array $f): array
    {
        $rows = [];
        foreach (self::employeeList("e.status = 'active'", [], $f) as $e) {
            $missing = array_keys(array_filter([
                'Hire date' => !$e['hire_date'], 'National ID' => !$e['national_id'], 'Phone' => !$e['phone'], 'Email' => !$e['email'], 'Address' => !$e['address'], 'Job title' => !$e['job_title'],
                'Department' => !$e['department_id'], 'Branch' => !$e['branch_id'], 'Device PIN' => !$e['device_pin'],
            ]));
            if ($missing) {
                $rows[] = [...self::who($e), count($missing), implode(' · ', array_map('__', $missing))];
            }
        }
        usort($rows, static fn ($a, $b) => [$b[6], $a[1]] <=> [$a[6], $b[1]]);
        return ['headers' => [...self::WHO, 'Missing', 'What is missing'], 'rows' => $rows, 'excel_only' => ['Client'], 'empty' => __('Everything is filled in.')];
    }

    public static function documents(array $f): array
    {
        [$where, $params] = self::where($f);
        $rows = DB::all('SELECT x.*, u.username, ' . self::EMPLOYEE . ' FROM employee_documents x JOIN employees e ON e.id = x.employee_id ' . self::JOINS . ' LEFT JOIN users u ON u.id = x.uploaded_by
              WHERE 1 = 1' . $where . ' ORDER BY x.expires_on IS NULL, x.expires_on, e.first_name, e.last_name', $params);
        $soon = add_days(today(), 30);
        return ['headers' => [...self::WHO, 'Title', 'Category', 'File', 'Uploaded', 'Expires', 'Status'], 'excel_only' => ['Client', 'Branch', 'Department'], 'empty' => __('No documents yet.'),
            'rows' => array_map(static fn ($x) => [...self::who($x), $x['title'], $x['category'] ? __($x['category']) : '', $x['original_name'], substr($x['created_at'], 0, 10), $x['expires_on'],
                match (true) { $x['expires_on'] === null => '', $x['expires_on'] < today() => __('Expired'), $x['expires_on'] <= $soon => __('Expires soon'), default => __('Valid') }], $rows)];
    }

    // ================================================================== the company

    private const PEOPLE_IN = "(SELECT COUNT(*) FROM employees e WHERE e.%s = x.id AND e.status = 'active')";

    public static function branches(array $f = []): array
    {
        $rows = DB::all('SELECT x.*, c.name AS company, CONCAT(m.first_name, " ", m.last_name) AS manager, ' . sprintf(self::PEOPLE_IN, 'branch_id') . " AS employees,
                (SELECT COUNT(DISTINCT e.team_id) FROM employees e WHERE e.branch_id = x.id AND e.status = 'active') AS teams, (SELECT COUNT(*) FROM devices d WHERE d.branch_id = x.id) AS devices
               FROM branches x LEFT JOIN companies c ON c.id = x.company_id LEFT JOIN employees m ON m.id = x.manager_id ORDER BY c.name IS NOT NULL, c.name, x.name");
        $rows = array_map(static fn ($b) => [$b['name'], $b['company'], $b['address'], $b['phone'], $b['manager'], (int) $b['teams'], (int) $b['employees'], (int) $b['devices']], $rows);
        return ['headers' => ['Branch', 'Client', 'Address', 'Phone', 'Manager', 'Teams', 'Employees', 'Fingerprint terminals'], 'rows' => $rows, 'totals' => self::totals($rows, [6, 7])];
    }

    public static function teams(array $f = []): array
    {
        $rows = DB::all("SELECT x.*, p.name AS parent_team, x.name AS team, c.name AS company, CONCAT(l.first_name, ' ', l.last_name) AS leader, CONCAT(h.first_name, ' ', h.last_name) AS head,
                " . sprintf(self::PEOPLE_IN, 'team_id') . " AS employees,
                (SELECT GROUP_CONCAT(DISTINCT b.name ORDER BY b.name SEPARATOR ', ') FROM employees e JOIN branches b ON b.id = e.branch_id WHERE e.team_id = x.id AND e.status = 'active') AS branches
               FROM teams x LEFT JOIN teams p ON p.id = x.parent_id LEFT JOIN companies c ON c.id = x.company_id LEFT JOIN employees l ON l.id = COALESCE(x.team_leader_id, p.team_leader_id)
               LEFT JOIN employees h ON h.id = COALESCE(x.head_id, p.head_id) ORDER BY c.name IS NULL, c.name, COALESCE(p.name, x.name), x.parent_id IS NOT NULL, x.name");
        $rows = array_map(static fn ($t) => [self::team($t), $t['company'], $t['leader'], $t['head'], $t['branches'], ($days = AttendanceEngine::parseSchedule($t['schedule'])) ? schedule_label($days) : '', (int) $t['employees']], $rows);
        return ['headers' => ['Team', 'Client', 'Team leader', 'Head of collection', 'Branch', 'Hours', 'Employees'], 'rows' => $rows, 'totals' => self::totals($rows, [6])];
    }

    public static function teamMembers(array $f): array
    {
        $rows = self::employeeList("e.status = 'active' AND e.team_id IS NOT NULL", [], $f, 'c.name IS NULL, c.name, COALESCE(tp.name, tm.name), tp.id IS NOT NULL, tm.name, e.first_name, e.last_name');
        return ['headers' => ['Client', 'Team', 'Team leader', 'Code', 'Employee', 'Job title', 'Branch', 'Hire date', 'Phone'],
            'rows' => array_map(static fn ($e) => [$e['company'], self::team($e), $e['leader'], $e['code'], full_name($e), $e['job_title'], $e['branch'], $e['hire_date'], $e['phone']], $rows)];
    }

    public static function clients(array $f = []): array
    {
        $rows = DB::all('SELECT x.*, (SELECT COUNT(*) FROM teams t WHERE t.company_id = x.id) AS teams, (SELECT COUNT(*) FROM branches b WHERE b.company_id = x.id) AS branches, '
            . sprintf(self::PEOPLE_IN, 'company_id') . ' AS employees FROM companies x ORDER BY x.name');
        $rows = array_map(static fn ($c) => [$c['name'], $c['contact_name'], $c['phone'], $c['address'], (int) $c['branches'], (int) $c['teams'], (int) $c['employees']], $rows);
        return ['headers' => ['Client', 'Contact', 'Phone', 'Address', 'Branches', 'Teams', 'Employees'], 'rows' => $rows, 'totals' => self::totals($rows, [4, 5, 6])];
    }

    public static function departments(array $f = []): array
    {
        $rows = DB::all("SELECT x.*, CONCAT(m.first_name, ' ', m.last_name) AS manager, CONCAT(l.first_name, ' ', l.last_name) AS leader, " . sprintf(self::PEOPLE_IN, 'department_id') . ' AS employees
               FROM departments x LEFT JOIN employees m ON m.id = x.manager_id LEFT JOIN employees l ON l.id = x.team_leader_id ORDER BY x.name');
        $rows = array_map(static fn ($d) => [$d['name'], $d['manager'], $d['leader'], (int) $d['employees']], $rows);
        return ['headers' => ['Department', 'Manager', 'Team leader', 'Employees'], 'rows' => $rows, 'totals' => self::totals($rows, [3])];
    }

    public static function shifts(array $f = []): array
    {
        $rows = DB::all('SELECT x.*, ' . sprintf(self::PEOPLE_IN, 'shift_id') . ' AS employees FROM shifts x ORDER BY x.start_time, x.name');
        return ['headers' => ['Shift', 'From', 'To', 'Grace (min)', 'Days off', 'Employees'],
            'rows' => array_map(static fn ($s) => [$s['name'], excel_time($s['start_time']), excel_time($s['end_time']), (int) $s['grace_minutes'],
                implode(Lang::current() === 'ar' ? '، ' : ', ', array_map(static fn ($d) => day_name((int) $d, false), array_filter(explode(',', (string) $s['weekend_days']), static fn ($d) => $d !== ''))), (int) $s['employees']], $rows)];
    }

    public static function holidays(array $f): array
    {
        $rows = DB::all("SELECT h.*, (SELECT GROUP_CONCAT(d.name ORDER BY d.name SEPARATOR ', ') FROM holiday_departments x JOIN departments d ON d.id = x.department_id WHERE x.holiday_id = h.id) AS departments,
                (SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') FROM holiday_teams x JOIN teams t ON t.id = x.team_id WHERE x.holiday_id = h.id) AS teams
               FROM holidays h WHERE YEAR(h.holiday_date) = ? ORDER BY h.holiday_date", [(int) $f['year']]);
        return ['headers' => ['Date', 'Day', 'Name', 'Who works on it'], 'rows' => array_map(static fn ($h) => [$h['holiday_date'], self::weekday($h['holiday_date']), $h['name'], implode(', ', array_filter([$h['departments'], $h['teams']]))], $rows)];
    }

    public static function leaveTypes(array $f = []): array
    {
        $all = static fn ($n) => $n === null ? '' : (float) $n;
        return ['headers' => ['Type', 'Days per year', 'In the first year', 'Long service or age', 'Pay', 'Starts after (months)', 'Needs an attachment', 'Requests'],
            'rows' => array_map(static fn ($t) => [$t['name'], $t['days_per_year'] === null ? __('Unlimited') : (float) $t['days_per_year'], $all($t['first_year_days']), $all($t['senior_days']), __($t['paid'] ? 'Paid' : 'Unpaid'), (int) $t['waiting_months'],
                __($t['requires_attachment'] ? 'Yes' : 'No'), (int) $t['used']],
                DB::all('SELECT t.*, (SELECT COUNT(*) FROM leave_requests r WHERE r.leave_type_id = t.id) AS used FROM leave_types t ORDER BY t.name'))];
    }

    public static function terminals(array $f = []): array
    {
        return ['headers' => ['Name', 'Serial number', 'Branch', 'Place', 'Address', 'Users', 'Fingerprints', 'Punches', 'Last contact', 'Status'],
            'rows' => array_map(static fn ($d) => [$d['name'], $d['serial_number'], $d['branch'], $d['location'], $d['ip_address'], $d['user_count'], $d['fp_count'], $d['log_count'], $d['last_contact_at'] ?? $d['last_seen_at'], __($d['approved'] ? 'Approved' : 'Waiting')],
                DB::all('SELECT d.*, b.name AS branch FROM devices d LEFT JOIN branches b ON b.id = d.branch_id ORDER BY d.name'))];
    }

    public static function users(array $f = []): array
    {
        return ['headers' => ['Username', 'Code', 'Employee', 'Department', 'Role', 'Pages', 'Last login', 'Status'],
            'rows' => array_map(static fn ($u) => [$u['username'], $u['code'], full_name($u), $u['department'], role_label((string) $u['role']),
                $u['role'] === 'admin' ? __('Everything') : implode(' · ', array_map(static fn ($p) => __(\App\Core\Auth::PERMISSIONS[$p][0]), \App\Core\Auth::permissions($u))), $u['last_login_at'], __($u['active'] ? 'Active' : 'Inactive')],
                DB::all('SELECT u.id, u.username, u.role, u.permissions, u.employee_id, u.active, u.last_login_at, ' . self::EMPLOYEE . ' FROM users u LEFT JOIN employees e ON e.id = u.employee_id ' . self::JOINS . ' ORDER BY u.role, u.username'))];
    }

    public static function messages(array $f): array
    {
        return ['headers' => ['Date', 'Subject', 'Sent to', 'Employees', 'Read it', 'By'],
            'rows' => array_map(static fn ($m) => [substr($m['created_at'], 0, 10), $m['subject'], $m['audience'], (int) $m['recipients'], (int) $m['read_count'], trim((string) $m['sender']) ?: $m['username']],
                DB::all("SELECT m.*, u.username, CONCAT(e.first_name, ' ', e.last_name) AS sender, (SELECT COUNT(*) FROM hr_message_recipients r WHERE r.message_id = m.id AND r.read_at IS NOT NULL) AS read_count
                       FROM hr_messages m LEFT JOIN users u ON u.id = m.created_by LEFT JOIN employees e ON e.id = u.employee_id WHERE m.created_at >= ? AND m.created_at < ? ORDER BY m.id DESC", [$f['from'] ?? '1970-01-01', add_days($f['to'] ?? today(), 1)]))];
    }

    /** Subjects and dates only: what was written stays on the complaint's own page. */
    public static function complaints(array $f): array
    {
        [$where, $params] = self::where($f);
        $dates = !empty($f['from']) ? ' AND x.created_at >= ? AND x.created_at < ?' : '';
        $status = in_array($f['status'] ?? '', ['open', 'closed'], true) ? " AND x.status = '" . $f['status'] . "'" : '';
        return ['headers' => ['Date', ...self::WHO, 'Type', 'Subject', 'Status', 'Closed on', 'Handled by'], 'excel_only' => ['Client', 'Branch'],
            'rows' => array_map(static fn ($c) => [substr($c['created_at'], 0, 10), ...self::who($c), __(Complaint::KINDS[$c['kind']] ?? $c['kind']), $c['subject'], __($c['status'] === 'open' ? 'Ongoing' : 'Closed'), $c['closed_at'] ? substr($c['closed_at'], 0, 10) : '',
                trim((string) $c['handler']) ?: $c['handler_username']],
                DB::all('SELECT x.*, ' . self::EMPLOYEE . ", h.username AS handler_username, CONCAT(he.first_name, ' ', he.last_name) AS handler FROM complaints x JOIN employees e ON e.id = x.employee_id " . self::JOINS . '
                       LEFT JOIN users h ON h.id = x.handler_id LEFT JOIN employees he ON he.id = h.employee_id WHERE 1 = 1' . $dates . $status . $where . ' ORDER BY x.created_at DESC, x.id DESC',
                    [...($dates ? [$f['from'], add_days($f['to'], 1)] : []), ...$params]))];
    }
}
