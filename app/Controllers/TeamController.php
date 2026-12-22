<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\AttendanceEngine;
use App\Services\LeaveService;
use App\Services\MonthAdjustment;
use App\Services\Team;
use App\Services\Workflow;

/** "My team": attendance of the people a team leader / administrative manager is responsible for. */
final class TeamController
{
    public function today(): void
    {
        $ids = $this->members();
        $date = valid_date(input('date')) ? (string) input('date') : today();
        $status = (string) input('status', '');
        $rows = [];
        foreach (AttendanceEngine::compute($date, $date, ['employee_ids' => $ids]) as $row) {
            $rows[] = ['employee' => $row['employee'], 'day' => $row['days'][$date]];
        }
        $counts = array_count_values(array_map(static fn ($r) => $r['day']['status'], $rows));
        if ($status !== '') {
            $rows = array_values(array_filter($rows, static fn ($r) => $r['day']['status'] === $status));
        }
        if (input('export')) {
            excel_download("team-$date.xlsx",
                ['Code', 'Employee', 'Department', 'Hours', 'Check in', 'Check out', 'Worked (min)', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Status', 'Note'],
                array_map(static fn ($r) => [
                    $r['employee']['code'], full_name($r['employee']), $r['employee']['department'], day_hours($r['day']),
                    $r['day']['in'] ? fmt_time($r['day']['in']) : '', $r['day']['out'] ? fmt_time($r['day']['out']) : '',
                    $r['day']['worked'], $r['day']['late'], $r['day']['early'], $r['day']['overtime'], overtime_hours($r['day']), self::statusText($r['day']['status']),
                    $r['day']['holiday'] ?? ($r['day']['leave']['name'] ?? ($r['day']['mission'] ?? '')),
                ], $rows));
        }
        view('team/today', [
            'title' => __('My team'),
            'date' => $date,
            'rows' => $rows,
            'counts' => $counts,
            'status' => $status,
            'size' => count($ids),
            'pendingApprovals' => Workflow::inboxCount(Auth::user()),
        ]);
    }

    public function monthly(): void
    {
        $ids = $this->members();
        $month = valid_month(input('month')) ? (string) input('month') : date('Y-m');
        [$from, $to] = month_bounds($month);
        $pager = null;
        if (!input('export')) { // a big team: work out just the page shown
            [$ids, $pager] = paginate(array_keys(AttendanceEngine::employees(['employee_ids' => $ids])));
        }
        $rows = [];
        foreach (AttendanceEngine::compute($from, $to, ['employee_ids' => $ids]) as $row) {
            $rows[] = ['employee' => $row['employee'], 'days' => $row['days'], 'total' => AttendanceEngine::totals($row)];
        }
        if (input('export')) {
            excel_download("team-$month.xlsx",
                ['Code', 'Employee', 'Department', 'Working days', 'Present', 'Late days', 'Absent', 'Leave', 'Missions', 'Worked hours', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Missing check-out'],
                array_map(static fn ($r) => [
                    $r['employee']['code'], full_name($r['employee']), $r['employee']['department'], $r['total']['scheduled'], $r['total']['present'],
                    $r['total']['late_days'], $r['total']['absent'], $r['total']['paid_leave'] + $r['total']['unpaid_leave'], $r['total']['mission'],
                    round($r['total']['worked'] / 60, 2), $r['total']['late'], $r['total']['early'], $r['total']['overtime'], overtime_hours($r['total']), $r['total']['incomplete'],
                ], $rows));
        }
        view('team/monthly', [
            'title' => __('My team') . ' — ' . __('Monthly'),
            'month' => $month,
            'dates' => date_range($from, $to),
            'rows' => $rows,
            'pager' => $pager,
        ]);
    }

    public function member(string $id): void
    {
        $user = Auth::requireLogin();
        $id = (int) $id;
        if (!Team::canView($user, $id)) {
            abort(403, __('This employee is not in your team.'));
        }
        $month = valid_month(input('month')) ? (string) input('month') : date('Y-m');
        [$from, $to] = month_bounds($month);
        $row = AttendanceEngine::compute($from, $to, ['employee_id' => $id])[$id] ?? null;
        if (!$row) {
            abort(404, __('Employee not found.'));
        }
        view('team/member', [
            'title' => full_name($row['employee']),
            'month' => $month,
            'emp' => $row['employee'],
            'days' => $row['days'],
            'total' => AttendanceEngine::totals($row),
            'punches' => AttendanceController::punchesByDay($id, $from, $to),
            'adjust' => MonthAdjustment::page($id, $month),
            'balances' => LeaveService::balances($id, (int) date('Y')),
            'absent' => LeaveService::absences([$id], (int) date('Y'))[$id],
            'requests' => $this->openRequests($id),
        ]);
    }

    /** @return list<int> the signed-in user's team, or 403 */
    private function members(): array
    {
        $user = Auth::requireEmployee();
        $ids = Team::memberIds((int) $user['employee_id']);
        if (!$ids) {
            abort(403, __('You are not a team leader or manager of any employees.'));
        }
        return $ids;
    }

    /** Pending and upcoming approved leaves / permissions / missions of a member. */
    private function openRequests(int $employeeId): array
    {
        $today = today();
        $out = [];
        foreach (DB::all("SELECT r.*, t.name AS type_name FROM leave_requests r JOIN leave_types t ON t.id = r.leave_type_id
                           WHERE r.employee_id = ? AND (r.status = 'pending' OR (r.status = 'approved' AND r.end_date >= ?)) ORDER BY r.start_date", [$employeeId, $today]) as $r) {
            $out[] = ['type' => 'leave', 'label' => $r['type_name'], 'when' => fmt_date($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' → ' . fmt_date($r['end_date']) : ''), 'row' => $r];
        }
        foreach (DB::all("SELECT * FROM permission_requests WHERE employee_id = ? AND (status = 'pending' OR (status = 'approved' AND permission_date >= ?)) ORDER BY permission_date", [$employeeId, $today]) as $r) {
            $out[] = ['type' => 'permission', 'label' => permission_kind($r['kind']), 'when' => fmt_date($r['permission_date']) . ' · ' . substr($r['from_time'], 0, 5) . '–' . substr($r['to_time'], 0, 5), 'row' => $r];
        }
        foreach (DB::all("SELECT * FROM missions WHERE employee_id = ? AND (status = 'pending' OR (status = 'approved' AND end_date >= ?)) ORDER BY start_date", [$employeeId, $today]) as $r) {
            $out[] = ['type' => 'mission', 'label' => $r['destination'], 'when' => fmt_date($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' → ' . fmt_date($r['end_date']) : ''), 'row' => $r];
        }
        foreach (['leave', 'permission', 'mission'] as $type) {
            $ids = array_map(static fn ($o) => (int) $o['row']['id'], array_filter($out, static fn ($o) => $o['type'] === $type));
            $steps = Workflow::steps($type, $ids);
            foreach ($out as &$o) {
                if ($o['type'] === $type) {
                    $o['steps'] = $steps[(int) $o['row']['id']] ?? [];
                }
            }
            unset($o);
        }
        return $out;
    }

    private static function statusText(string $s): string
    {
        return __(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'weekend' => 'Weekend',
            'holiday' => 'Holiday', 'mission' => 'Mission', 'pending' => 'Not yet'][$s] ?? $s);
    }
}
