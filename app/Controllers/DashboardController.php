<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\AttendanceEngine;
use App\Services\DeviceService;

final class DashboardController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        if (!Auth::isStaff()) {
            redirect('/me');
        }
        $today = today();
        $data = AttendanceEngine::compute($today, $today);
        $counts = ['total' => count($data), 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'pending' => 0, 'off' => 0];
        $inside = 0;
        foreach ($data as $row) {
            $d = $row['days'][$today];
            match ($d['status']) {
                'present' => $counts['present']++,
                'late' => $counts['late']++,
                'absent' => $counts['absent']++,
                'leave' => $counts['leave']++,
                'pending' => $counts['pending']++,
                'weekend', 'holiday' => $counts['off']++,
                default => null,
            };
            $inside += $d['open'] ? 1 : 0;
        }

        // Last 7 days attendance rate
        $from = add_days($today, -6);
        $week = [];
        foreach (AttendanceEngine::compute($from, $today) as $row) {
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

        view('dashboard/index', [
            'title'    => __('Dashboard'),
            'counts'   => $counts,
            'inside'   => $inside,
            'week'     => $week,
            'punches'  => $this->recentPunches(),
            'devices'  => DB::all('SELECT * FROM devices ORDER BY approved DESC, name'),
            'pending'  => DB::all(
                "SELECT lr.*, e.first_name, e.last_name, lt.name AS type_name, lt.color
                   FROM leave_requests lr JOIN employees e ON e.id = lr.employee_id
                   JOIN leave_types lt ON lt.id = lr.leave_type_id
                  WHERE lr.status = 'pending' ORDER BY lr.created_at LIMIT 6"
            ),
            'absentees' => array_values(array_filter(
                array_map(static fn ($r) => $r['employee'] + ['day' => $r['days'][$today]], $data),
                static fn ($e) => $e['day']['status'] === 'absent'
            )),
        ]);
    }

    public function live(): void
    {
        Auth::requireRole('admin', 'hr');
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
