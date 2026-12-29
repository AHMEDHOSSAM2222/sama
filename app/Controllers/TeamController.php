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

/**
 * "My team": attendance of the people a team leader / administrative manager is responsible for. A head of collection
 * (or the leader of several teams) starts from their teams, and opens one to see its people by day or month.
 */
final class TeamController
{
    public function today(): void
    {
        $scope = $this->scope();
        $ids = $scope['ids'];
        $date = valid_date(input('date')) ? (string) input('date') : today();
        $status = (string) input('status', '');
        if ($scope['split'] && $scope['team'] === null && $status === '' && !input('export')) {
            $this->teams($scope, $date);
            return;
        }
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
                ['Code', 'Employee', 'Department', 'Team', 'Hours', 'Check in', 'Check out', 'Worked (min)', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Status', 'Note'],
                array_map(static fn ($r) => [
                    $r['employee']['code'], full_name($r['employee']), $r['employee']['department'], $scope['names'][(int) $r['employee']['id']] ?? '', day_hours($r['day']),
                    excel_time($r['day']['in']), excel_time($r['day']['out']),
                    $r['day']['worked'], $r['day']['late'], $r['day']['early'], $r['day']['overtime'], overtime_hours($r['day']), self::statusText($r['day']['status']),
                    $r['day']['holiday'] ?? ($r['day']['leave']['name'] ?? ($r['day']['mission'] ?? '')),
                ], $rows));
        }
        view('team/today', [
            'title' => $scope['title'] ?? __($scope['split'] ? 'My teams' : 'My team'),
            'date' => $date,
            'rows' => $rows,
            'counts' => $counts,
            'status' => $status,
            'size' => count($ids),
            'scope' => $scope,
        ]);
    }

    /** The teams of a head of collection, each with who came in on the day. */
    private function teams(array $scope, string $date): void
    {
        $statuses = [];
        foreach (AttendanceEngine::compute($date, $date, ['employee_ids' => $scope['ids']]) as $id => $row) {
            $statuses[$id] = $row['days'][$date]['status'];
        }
        $count = static fn (array $ids): array => array_count_values(array_intersect_key($statuses, array_flip($ids)));
        view('team/teams', [
            'title' => __('My teams'),
            'date' => $date,
            'scope' => $scope,
            'counts' => array_count_values($statuses),
            'count' => $count,
        ]);
    }

    public function monthly(): void
    {
        $scope = $this->scope();
        $ids = $scope['ids'];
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
                ['Code', 'Employee', 'Department', 'Team', 'Working days', 'Present', 'Late days', 'Absent', 'Leave', 'Missions', 'Worked hours', 'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Missing check-out'],
                array_map(static fn ($r) => [
                    $r['employee']['code'], full_name($r['employee']), $r['employee']['department'], $scope['names'][(int) $r['employee']['id']] ?? '', $r['total']['scheduled'], $r['total']['present'],
                    $r['total']['late_days'], $r['total']['absent'], $r['total']['paid_leave'] + $r['total']['unpaid_leave'], $r['total']['mission'],
                    round($r['total']['worked'] / 60, 2), $r['total']['late'], $r['total']['early'], $r['total']['overtime'], overtime_hours($r['total']), $r['total']['incomplete'],
                ], $rows));
        }
        view('team/monthly', [
            'title' => ($scope['title'] ?? __($scope['split'] ? 'My teams' : 'My team')) . ' — ' . __('Monthly'),
            'month' => $month,
            'dates' => date_range($from, $to),
            'rows' => $rows,
            'pager' => $pager,
            'scope' => $scope,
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
            'balances' => LeaveService::balances($id, today()),
            'absent' => LeaveService::absences([$id], (int) date('Y'))[$id],
            'requests' => $this->openRequests($id),
        ]);
    }

    /**
     * The signed-in user's people, or one of their teams (?team_id=, 'others' for those in none of them); 403 for
     * someone without a team, and for a team that is not theirs.
     * 'split': they start from their teams; 'team': the one chosen ('all' = everyone together, null = nothing chosen);
     * 'names': the team of each person; 'options': the teams to choose from.
     */
    private function scope(): array
    {
        $user = Auth::requireEmployee();
        $me = (int) $user['employee_id'];
        ['teams' => $teams, 'others' => $others] = Team::teamsOf($me);
        $ids = Team::memberIds($me);
        $head = Team::isHead($me);
        if (!$ids && !$head) {
            abort(403, __('You are not a team leader or manager of any employees.'));
        }
        $flat = [];
        $names = [];
        foreach ($teams as $t) {
            foreach ([$t, ...array_values($t['inside'])] as $one) { // the inner team's name replaces the outer one's
                $flat[$one['id']] = $one;
                $names = array_fill_keys($one['members'], Team::label($one)) + $names;
            }
        }
        $chosen = input('team_id');
        $scope = [
            'split' => $head || count($teams) > 1, 'team' => null, 'title' => null, 'ids' => $ids, 'teams' => $teams, 'others' => $others,
            'names' => $names, 'options' => $flat, 'pending' => Workflow::inboxCount($user),
        ];
        if ($chosen === null || $chosen === '' || (!$scope['split'] && $chosen === 'all')) {
            return $scope;
        }
        if ($chosen === 'all') {
            return ['team' => 'all'] + $scope;
        }
        if ($chosen === 'others') {
            return ['team' => 'others', 'title' => __('Others you are responsible for'), 'ids' => $others] + $scope;
        }
        $team = is_string($chosen) && ctype_digit($chosen) ? ($flat[(int) $chosen] ?? null) : null;
        if (!$team) {
            abort(403, __('This team is not one of yours.'));
        }
        return ['team' => $team['id'], 'title' => Team::label($team), 'ids' => $team['members']] + $scope;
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
            $out[] = ['type' => 'permission', 'label' => permission_kind($r['kind']), 'when' => fmt_date($r['permission_date']) . ' · ' . time_range($r['from_time'], $r['to_time']), 'row' => $r];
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
        return __(['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'weekend' => 'Weekend', 'company_off' => 'Company day off',
            'holiday' => 'Holiday', 'mission' => 'Mission', 'pending' => 'Not yet'][$s] ?? $s);
    }
}
