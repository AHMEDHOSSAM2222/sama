<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\AttendanceEngine;
use App\Services\MonthAdjustment;

final class AttendanceController
{
    public function daily(): void
    {
        Auth::requirePermission(...Auth::SEE_ATTENDANCE);
        $date = valid_date(input('date')) ? input('date') : today();
        $dept = input_int('department_id');
        $org = org_filter();
        $status = (string) input('status', '');

        $rows = [];
        foreach (AttendanceEngine::compute($date, $date, ['department_id' => $dept] + $org) as $row) {
            $rows[] = ['employee' => $row['employee'], 'day' => $row['days'][$date]];
        }
        $counts = array_count_values(array_map(static fn ($r) => $r['day']['status'], $rows));
        $groups = self::groups($rows); // whole teams, also when only one status is listed
        if ($status !== '') {
            $rows = array_values(array_filter($rows, static fn ($r) => $r['day']['status'] === $status));
        }
        if (input('export')) {
            excel_download("attendance-$date.xlsx",
                ['Code', 'Employee', 'Department', 'Client', 'Team', 'Branch', 'Hours', 'Check in', 'Check out', 'Worked (min)', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Status'],
                array_map(static fn ($r) => [
                    $r['employee']['code'], full_name($r['employee']), $r['employee']['department'], $r['employee']['company'], $r['employee']['team'], $r['employee']['branch'], day_hours($r['day']),
                    excel_time($r['day']['in']), excel_time($r['day']['out']),
                    $r['day']['worked'], $r['day']['late'], $r['day']['early'], $r['day']['overtime'], overtime_hours($r['day']), $r['day']['status'],
                ], $rows));
        }
        [$rows, $pager] = paginate(self::byTeam($rows));
        view('attendance/daily', [
            'title' => __('Attendance of :date', [':date' => day_name((int) gmdate('w', wall_ts($date . ' 00:00:00')), false) . ' ' . fmt_day($date)]),
            'groups' => $groups,
            'liveDevices' => $date === today() && Auth::can('devices')
                ? DB::all("SELECT id, name FROM devices WHERE mode = 'pull' AND approved = 1 ORDER BY name") : [],
            'date' => $date,
            'rows' => $rows,
            'pager' => $pager,
            'counts' => $counts,
            'filters' => ['department_id' => $dept] + $org + ['status' => $status],
            'departments' => DB::all('SELECT * FROM departments ORDER BY name'),
            'companies' => company_list(),
            'branches' => branch_list(),
            'employees' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name"),
        ]);
    }

    /** The team an employee is listed under on the day, or the department of someone without a team. */
    public static function groupOf(array $emp): string
    {
        return $emp['team_id'] ? 't' . $emp['team_id'] : 'd' . $emp['department_id'];
    }

    /** Teams first (by client, then name), then the departments of core staff; the people inside keep their order. */
    private static function byTeam(array $rows): array
    {
        $key = static fn (array $e): array => $e['team_id']
            ? [0, $e['company'] === null, (string) $e['company'], (string) ($e['parent_team'] ?? $e['team']), $e['parent_team'] !== null, (string) $e['team'], (int) $e['team_id']]
            : [1, $e['department'] === null, (string) $e['department'], '', false, '', (int) $e['department_id']];
        usort($rows, static fn ($a, $b) => $key($a['employee']) <=> $key($b['employee']));
        return $rows;
    }

    /**
     * What the header line of each team says about its day.
     * @return array<string, array{label:string, leader:?string, total:int, came:int, present:int, late:int, absent:int, leave:int, pending:int, off:int}>
     */
    private static function groups(array $rows): array
    {
        $leaders = team_leader_names();
        $out = [];
        foreach ($rows as $r) {
            if ($r['day']['status'] === 'not_hired') {
                continue;
            }
            $e = $r['employee'];
            $g = &$out[self::groupOf($e)];
            $g ??= [
                'label' => $e['team_id'] ? implode(' ', array_filter([($e['parent_team'] ? $e['parent_team'] . ' / ' : '') . $e['team'], $e['company']])) : ($e['department'] ?? __('No department')),
                'leader' => $e['team_id'] ? $leaders[(int) $e['team_id']] ?? null : null,
                'total' => 0, 'came' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'pending' => 0, 'off' => 0,
            ];
            $bucket = DashboardController::bucket($r['day']['status']);
            $g['total']++;
            $g[$bucket]++;
            $g['came'] += in_array($bucket, ['present', 'late'], true) ? 1 : 0;
            unset($g);
        }
        return $out;
    }

    public function logs(): void
    {
        Auth::requirePermission(...Auth::SEE_ATTENDANCE);
        $from = valid_date(input('from')) ? input('from') : add_days(today(), -6);
        $to = valid_date(input('to')) ? input('to') : today();
        $emp = input_int('employee_id');
        $source = (string) input('source', '');
        $unmatched = input('unmatched') === '1';

        $where = ['a.punch_time >= ?', 'a.punch_time < ?'];
        $params = [$from . ' 00:00:00', add_days($to, 1) . ' 00:00:00'];
        if ($emp) {
            $where[] = 'a.employee_id = ?';
            $params[] = $emp;
        }
        if (in_array($source, ['device', 'webauthn', 'kiosk', 'manual'], true)) {
            $where[] = 'a.source = ?';
            $params[] = $source;
        }
        if ($unmatched) {
            $where[] = 'a.employee_id IS NULL';
        }
        $whereSql = implode(' AND ', $where);
        $export = (bool) input('export');
        $pager = $export ? null : page_info((int) DB::val("SELECT COUNT(*) FROM attendance_logs a WHERE $whereSql", $params));
        $logs = DB::all(
            'SELECT a.*, e.code, e.first_name, e.last_name, d.name AS device_name, u.username AS created_by_name
               FROM attendance_logs a
               LEFT JOIN employees e ON e.id = a.employee_id
               LEFT JOIN devices d ON d.id = a.device_id
               LEFT JOIN users u ON u.id = a.created_by
              WHERE ' . $whereSql . '
              ORDER BY a.punch_time DESC, a.id DESC ' . ($pager ? "LIMIT {$pager['per']} OFFSET {$pager['offset']}" : 'LIMIT 100000'),
            $params
        );
        if ($export) {
            excel_download("punches-$from-$to.xlsx", ['Time', 'Code', 'Employee', 'Device PIN', 'Type', 'Source', 'Verify', 'Device', 'Note'],
                array_map(static fn ($l) => [excel_time($l['punch_time'], true), $l['code'], full_name($l), $l['device_pin'], $l['punch_type'], $l['source'], $l['verify_mode'], $l['device_name'], $l['note']], $logs));
        }
        view('attendance/logs', [
            'title' => __('Punch log'),
            'logs' => $logs,
            'pager' => $pager,
            'filters' => compact('from', 'to', 'source') + ['employee_id' => $emp, 'unmatched' => $unmatched],
            'employees' => DB::all('SELECT id, code, first_name, last_name FROM employees ORDER BY first_name'),
        ]);
    }

    public function storeLog(): void
    {
        $user = Auth::requirePermission('attendance');
        $emp = DB::one('SELECT id FROM employees WHERE id = ?', [input_int('employee_id')]);
        $date = (string) input('date', '');
        $time = (string) input('time', '');
        $type = (string) input('punch_type', 'auto');
        if (!$emp || !valid_date($date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            flash('error', __('Choose an employee, a date and a time.'));
            back('/attendance/logs');
        }
        DB::insert('attendance_logs', [
            'employee_id' => $emp['id'],
            'punch_time'  => $date . ' ' . $time . ':00',
            'punch_type'  => in_array($type, ['auto', 'in', 'out'], true) ? $type : 'auto',
            'source'      => 'manual',
            'verify_mode' => 'manual',
            'note'        => mb_substr((string) input('note', ''), 0, 255) ?: null,
            'created_by'  => $user['id'],
        ]);
        flash('success', __('Punch added.'));
        back('/attendance/logs');
    }

    public function deleteLog(string $id): void
    {
        Auth::requirePermission('attendance');
        DB::run('DELETE FROM attendance_logs WHERE id = ?', [(int) $id]);
        flash('success', __('Punch deleted.'));
        back('/attendance/logs');
    }

    public function monthly(): void
    {
        Auth::requirePermission(...Auth::SEE_ATTENDANCE);
        $month = valid_month(input('month')) ? input('month') : date('Y-m');
        $dept = input_int('department_id');
        $org = org_filter();
        [$from, $to] = month_bounds($month);
        $filter = ['department_id' => $dept] + $org;
        $pager = null;
        if (!input('export')) {
            [$pageIds, $pager] = paginate(array_keys(AttendanceEngine::employees($filter + ['from' => $from])));
            $filter['employee_ids'] = $pageIds;
        }
        $rows = [];
        foreach (AttendanceEngine::computeChunked($from, $to, $filter) as $row) { // the export keeps only the totals
            $rows[] = ['employee' => $row['employee'], 'days' => $pager ? $row['days'] : [], 'total' => AttendanceEngine::totals($row)];
        }
        if (input('export')) {
            excel_download("attendance-$month.xlsx",
                ['Code', 'Employee', 'Department', 'Client', 'Team', 'Branch', 'Working days', 'Present', 'Late days', 'Absent', 'Paid leave', 'Unpaid leave', 'Off-day work', 'Worked hours', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Missing check-out', 'Absence deduction (days)', 'Lateness and violations deduction (days)', 'Absent days taken off by HR', 'Overtime days taken off by HR', 'Overtime hours taken off by HR', 'Late (min) taken off by HR'],
                array_map(static fn ($r) => [
                    $r['employee']['code'], full_name($r['employee']), $r['employee']['department'], $r['employee']['company'], $r['employee']['team'], $r['employee']['branch'],
                    $r['total']['scheduled'], $r['total']['present'], $r['total']['late_days'], $r['total']['absent'],
                    $r['total']['paid_leave'], $r['total']['unpaid_leave'], $r['total']['offday_worked'],
                    round($r['total']['worked'] / 60, 2), $r['total']['late'], $r['total']['early'], $r['total']['overtime'], overtime_hours($r['total']), $r['total']['incomplete'],
                    $r['total']['cut']['absent'], round($r['total']['cut_days'] - $r['total']['cut']['absent'], 3),
                    $r['total']['removed']['absent'], $r['total']['removed']['overtime'], overtime_hours($r['total']['removed']), $r['total']['removed']['late'] + $r['total']['removed']['early'],
                ], $rows));
        }
        view('attendance/monthly', [
            'title' => __('Monthly attendance'),
            'month' => $month,
            'dates' => date_range($from, $to),
            'rows' => $rows,
            'pager' => $pager,
            'filters' => ['department_id' => $dept] + $org,
            'departments' => DB::all('SELECT * FROM departments ORDER BY name'),
            'companies' => company_list(),
            'branches' => branch_list(),
        ]);
    }

    public function employee(string $id): void
    {
        Auth::requirePermission(...Auth::SEE_ATTENDANCE);
        $month = valid_month(input('month')) ? input('month') : date('Y-m');
        [$from, $to] = month_bounds($month);
        $data = AttendanceEngine::compute($from, $to, ['employee_id' => (int) $id]);
        if (!$data) {
            abort(404, __('Employee not found.'));
        }
        $row = reset($data);
        view('attendance/employee', [
            'title' => full_name($row['employee']),
            'month' => $month,
            'emp' => $row['employee'],
            'days' => $row['days'],
            'total' => AttendanceEngine::totals($row),
            'punches' => $this->punchesByDay((int) $id, $from, $to),
            'adjust' => MonthAdjustment::page((int) $id, $month),
            'backUrl' => Auth::can('employees') ? url('/employees/' . (int) $id) : null, // the CEO sees attendance without the employee files
            'monthUrl' => '/attendance/employee/' . (int) $id,
        ]);
    }

    /** HR takes absent days or overtime off a month, one day's absence or lateness, sets the deduction of a day, or records a violation. */
    public function adjust(string $id): void
    {
        $user = Auth::requirePermission('attendance');
        $month = (string) input('month', '');
        if (!valid_month($month) || !DB::val('SELECT id FROM employees WHERE id = ?', [(int) $id])) {
            abort(404, __('Employee not found.'));
        }
        try {
            MonthAdjustment::add((int) $id, $month, [
                'date' => input('date'), 'absent_days' => input('absent_days'), 'overtime_days' => input('overtime_days'),
                'overtime_off' => input('overtime_off'), 'overtime_after' => input('overtime_after'),
                'late_minutes' => input('late_minutes'), 'early_minutes' => input('early_minutes'),
                'cut_days' => input('cut_days'), 'penalty_days' => input('penalty_days'), 'penalty_kind' => input('penalty_kind'),
            ], (string) input('reason', ''), $user);
            flash('success', __('Saved. The employee was told and sees the change on their attendance page.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/attendance/employee/' . (int) $id . '?month=' . $month);
    }

    public function cancelAdjustment(string $id): void
    {
        $user = Auth::requirePermission('attendance');
        try {
            MonthAdjustment::cancel((int) $id, $user);
            flash('success', __('The change was cancelled and the employee was told.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/attendance/monthly');
    }

    /** @return array<string,list<array>> punches grouped by calendar date */
    public static function punchesByDay(int $employeeId, string $from, string $to): array
    {
        $out = [];
        $rows = DB::all(
            'SELECT a.punch_time, a.punch_type, a.source, a.verify_mode, d.name AS device_name FROM attendance_logs a
               LEFT JOIN devices d ON d.id = a.device_id
              WHERE a.employee_id = ? AND a.punch_time >= ? AND a.punch_time < ? ORDER BY a.punch_time',
            [$employeeId, add_days($from, -1) . ' 00:00:00', add_days($to, 2) . ' 00:00:00']
        );
        foreach ($rows as $r) {
            $out[substr($r['punch_time'], 0, 10)][] = $r;
        }
        return $out;
    }
}
