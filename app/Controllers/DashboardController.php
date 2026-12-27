<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\Workflow;

/** Home: who came in today (the company, each branch, each team), the requests waiting for this user, and who has stopped coming (انقطاع). */
final class DashboardController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        if (!Auth::can(Auth::SEE_ATTENDANCE, $user)) { // the dashboard is about attendance
            redirect(home_path($user));
        }
        $today = today();
        // today for the branches; the whole week to see who has been absent all along
        $data = AttendanceEngine::compute(add_days($today, -6), $today);

        $minStreak = max(2, (int) Settings::get('absence_streak_days', '3'));
        $streaks = AttendanceEngine::absenceStreaks($data, $minStreak);
        $streakIds = array_map(static fn ($s) => (int) $s['employee']['id'], $streaks);
        $lastSeen = $streakIds ? array_column(DB::all(
            'SELECT employee_id, MAX(punch_time) AS last FROM attendance_logs WHERE employee_id IN (' . DB::in($streakIds) . ') GROUP BY employee_id',
            $streakIds
        ), 'last', 'employee_id') : [];

        // the teams working today, with their hours and who came in (Team hours page has the rest)
        $byTeam = [];
        foreach ($data as $row) {
            if ($row['employee']['team_id']) {
                $byTeam[(int) $row['employee']['team_id']][] = $row;
            }
        }
        $teams = [];
        $teamsOff = 0;
        $leaders = team_leader_names();
        foreach (team_list() as $t) {
            $day = ScheduleController::dayOf($byTeam[(int) $t['id']] ?? [], $today);
            if ($day['working'] > 0) {
                $teams[] = $t + ['day' => $day, 'leader' => $leaders[(int) $t['id']] ?? null];
            } elseif ($day['members'] > 0) {
                $teamsOff++;
            }
        }

        $waiting = Workflow::mine($user);
        $shown = array_slice($waiting, 0, 4);

        view('dashboard/index', [
            'title'     => day_name((int) date('w'), false) . ' ' . fmt_day($today),
            'waiting'   => $shown,
            'waitingCount' => count($waiting),
            'balances'  => ApprovalController::balances($shown),
            'teams'     => $teams,
            'teamsOff'  => $teamsOff,
            'branches'  => self::branches($data, $today),
            'streaks'   => $streaks,
            'minStreak' => $minStreak,
            'lastSeen'  => $lastSeen,
        ]);
    }

    /** Today's bucket for the charts: present, late, absent, leave (with missions), pending (not in yet) or off. */
    public static function bucket(string $status): string
    {
        return match ($status) {
            'present', 'late', 'absent', 'pending' => $status,
            'leave', 'mission' => 'leave',
            default => 'off',
        };
    }

    /**
     * Head count and today's attendance per branch, biggest first, "No branch" last.
     * @return array{all: array, list: list<array>} each row: label, href, total and one count per bucket()
     */
    public static function branches(array $data, string $today): array
    {
        $blank = ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'pending' => 0, 'off' => 0];
        $known = array_column(branch_list(), null, 'id');
        $all = $blank;
        $list = [];
        foreach ($data as $row) {
            $status = $row['days'][$today]['status'] ?? 'not_hired';
            if ($status === 'not_hired') {
                continue;
            }
            $bucket = self::bucket($status);
            $all['total']++;
            $all[$bucket]++;
            $id = $row['employee']['branch_id'];
            $b = $id ? ($known[$id] ?? null) : null;
            $key = $b ? 'b' . $b['id'] : 'none';
            $list[$key] ??= [
                'label' => $b ? ($b['company'] ? $b['company'] . ' · ' . $b['name'] : $b['name']) : __('No branch'),
                'href'  => $b ? url('/attendance', ['branch_id' => $b['id'], 'company_id' => $b['company_id']]) : '',
                'people' => url('/employees', ['branch_id' => $b ? $b['id'] : 'none']),
            ] + $blank;
            $list[$key]['total']++;
            $list[$key][$bucket]++;
        }
        $none = $list['none'] ?? null;
        unset($list['none']);
        uasort($list, static fn ($a, $b) => [$b['total'], $a['label']] <=> [$a['total'], $b['label']]);
        if ($none) {
            $list['none'] = $none;
        }
        return ['all' => $all, 'list' => array_values($list)];
    }
}
