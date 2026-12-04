<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\DeviceService;

final class DashboardController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        if (!Auth::can('attendance', $user)) { // the dashboard is about today's attendance
            redirect(home_path($user));
        }
        $today = today();
        $from = add_days($today, -6);
        $data = AttendanceEngine::compute($from, $today); // one pass for today's cards and the 7-day chart
        $counts = ['total' => count($data), 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'pending' => 0, 'off' => 0];
        $inside = 0;
        foreach ($data as $row) {
            $d = $row['days'][$today];
            match ($d['status']) {
                'present' => $counts['present']++,
                'late' => $counts['late']++,
                'absent' => $counts['absent']++,
                'leave', 'mission' => $counts['leave']++,
                'pending' => $counts['pending']++,
                'weekend', 'holiday' => $counts['off']++,
                default => null,
            };
            $inside += $d['open'] ? 1 : 0;
        }

        // Last 7 days attendance rate
        $week = [];
        foreach ($data as $row) {
            foreach ($row['days'] as $date => $d) {
                $week[$date] ??= ['present' => 0, 'late' => 0, 'absent' => 0, 'scheduled' => 0];
                if (!$d['offday'] && !in_array($d['status'], ['not_hired', 'upcoming'], true)) {
                    $week[$date]['scheduled']++;
                }
                if (isset($week[$date][$d['status']])) {
                    $week[$date][$d['status']]++;
                }
            }
        }
        ksort($week);

        $minStreak = max(2, (int) Settings::get('absence_streak_days', '3'));
        $streaks = AttendanceEngine::absenceStreaks($data, $minStreak);
        $streakIds = array_map(static fn ($s) => (int) $s['employee']['id'], $streaks);
        $lastSeen = $streakIds ? array_column(DB::all(
            'SELECT employee_id, MAX(punch_time) AS last FROM attendance_logs WHERE employee_id IN (' . DB::in($streakIds) . ') GROUP BY employee_id',
            $streakIds
        ), 'last', 'employee_id') : [];

        view('dashboard/index', [
            'title'    => __('Dashboard'),
            'counts'   => $counts,
            'inside'   => $inside,
            'week'     => $week,
            'groups'   => self::groups($data, $today),
            'streaks'  => $streaks,
            'minStreak' => $minStreak,
            'lastSeen' => $lastSeen,
            'punches'  => $this->recentPunches(),
            'devices'  => DB::all('SELECT * FROM devices ORDER BY approved DESC, name'),
            'requests' => array_slice(\App\Services\Workflow::inbox($user)['mine'], 0, 6),
            'pendingTotal' => (int) DB::val("SELECT COUNT(*) FROM approval_steps WHERE status = 'pending'"),
            'absentees' => array_values(array_filter(
                array_map(static fn ($r) => $r['employee'] + ['day' => $r['days'][$today]], $data),
                static fn ($e) => $e['day']['status'] === 'absent'
            )),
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
     * Head count and today's attendance per branch, company / bank, department and team.
     * Each group: label, link, total and one count per bucket(); largest first, a long tail folded into "Other".
     */
    public static function groups(array $data, string $today): array
    {
        $blank = ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'pending' => 0, 'off' => 0];
        $branches = array_column(branch_list(), null, 'id');
        $out = ['all' => $blank, 'branch' => [], 'company' => [], 'department' => [], 'team' => []];
        $add = static function (array &$into, string $key, string $label, string $href, string $bucket) use ($blank): void {
            $into[$key] ??= ['label' => $label, 'href' => $href] + $blank;
            $into[$key]['total']++;
            $into[$key][$bucket]++;
        };
        foreach ($data as $row) {
            $e = $row['employee'];
            $status = $row['days'][$today]['status'] ?? 'not_hired';
            if ($status === 'not_hired') {
                continue;
            }
            $bucket = self::bucket($status);
            $out['all']['total']++;
            $out['all'][$bucket]++;
            $b = $e['branch_id'] ? ($branches[$e['branch_id']] ?? null) : null;
            $add($out['branch'], $b ? 'b' . $b['id'] : 'none', $b ? ($b['company'] ? $b['company'] . ' · ' . $b['name'] : $b['name']) : __('No branch'),
                $b ? url('/attendance', ['branch_id' => $b['id'], 'company_id' => $b['company_id']]) : '', $bucket);
            $add($out['company'], 'c' . (int) $e['company_id'], $e['company'] ?? __('Our own staff (no company)'),
                url('/employees', ['company_id' => $e['company_id'] ?: 'none']), $bucket);
            $add($out['department'], 'd' . (int) $e['department_id'], $e['department'] ?? __('No department'),
                $e['department_id'] ? url('/employees', ['department_id' => $e['department_id']]) : '', $bucket);
            if ($e['team_id']) {
                $add($out['team'], 't' . $e['team_id'], ($e['company'] ? $e['company'] . ' · ' : '') . $e['team'],
                    url('/employees', ['company_id' => $e['company_id'], 'team_id' => $e['team_id']]), $bucket);
            }
        }
        foreach (['branch', 'company', 'department', 'team'] as $kind) {
            $groups = $out[$kind];
            $none = $groups['none'] ?? null; // "no branch" always comes last
            unset($groups['none']);
            uasort($groups, static fn ($a, $b) => [$b['total'], $a['label']] <=> [$a['total'], $b['label']]);
            if (count($groups) > 8) {
                $rest = array_slice($groups, 7, null, true);
                $groups = array_slice($groups, 0, 7, true);
                $other = ['label' => __('Other (:n)', [':n' => count($rest)]), 'href' => ''] + $blank;
                foreach ($rest as $g) {
                    foreach ($blank as $k => $_) {
                        $other[$k] += $g[$k];
                    }
                }
                $groups['other'] = $other;
            }
            if ($none) {
                $groups['none'] = $none;
            }
            $out[$kind] = array_values($groups);
        }
        return $out;
    }

    public function live(): void
    {
        Auth::requirePermission('attendance');
        json_response([
            'punches' => array_map(static fn ($p) => [
                'name'   => full_name($p),
                'code'   => $p['code'],
                'time'   => fmt_time($p['punch_time']),
                'date'   => substr($p['punch_time'], 0, 10),
                'source' => source_label($p['source']),
                'type'   => $p['punch_type'],
                'device' => $p['device_name'],
            ], $this->recentPunches()),
            'devices' => array_map(static fn ($d) => [
                'id' => (int) $d['id'],
                'online' => DeviceService::isOnline($d['last_seen_at']),
            ], DB::all('SELECT id, last_seen_at FROM devices')),
        ]);
    }

    private function recentPunches(): array
    {
        return DB::all(
            "SELECT a.punch_time, a.punch_type, a.source, a.device_pin, d.name AS device_name,
                    COALESCE(e.first_name, CONCAT('PIN ', a.device_pin)) AS first_name, COALESCE(e.last_name, '') AS last_name,
                    COALESCE(e.code, '') AS code
               FROM attendance_logs a
               LEFT JOIN employees e ON e.id = a.employee_id
               LEFT JOIN devices d ON d.id = a.device_id
              ORDER BY a.punch_time DESC, a.id DESC LIMIT 12"
        );
    }
}
