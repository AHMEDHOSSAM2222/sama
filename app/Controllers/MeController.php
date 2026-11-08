<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\LeaveService;

/** Employee self-service. */
final class MeController
{
    public function today(): void
    {
        $user = Auth::requireEmployee();
        $id = (int) $user['employee_id'];
        $emp = AttendanceEngine::employees(['employee_id' => $id])[$id];
        $date = AttendanceEngine::attendanceDate($emp['shift'], now());
        $data = AttendanceEngine::compute($date, $date, ['employee_id' => $id]);
        $day = $data[$id]['days'][$date];
        $winStart = wall_date(wall_ts($date . ' 00:00:00') + $emp['shift']['start'] * 60 - AttendanceEngine::PRE_SHIFT_SECONDS);

        $month = date('Y-m');
        [$from, $to] = month_bounds($month);
        $monthData = AttendanceEngine::compute($from, $to, ['employee_id' => $id]);

        view('me/today', [
            'title' => __('My day'),
            'emp' => $emp,
            'day' => $day,
            'punches' => DB::all(
                'SELECT a.punch_time, a.punch_type, a.source, d.name AS device_name FROM attendance_logs a
                   LEFT JOIN devices d ON d.id = a.device_id
                  WHERE a.employee_id = ? AND a.punch_time >= ? ORDER BY a.punch_time',
                [$id, $winStart]
            ),
            'passkeys' => (int) DB::val('SELECT COUNT(*) FROM webauthn_credentials WHERE employee_id = ?', [$id]),
            'selfPunch' => Settings::bool('allow_self_punch'),
            'ipAllowed' => ip_allowed(App::clientIp(), (string) Settings::get('punch_allowed_ips')),
            'month' => AttendanceEngine::summarize($monthData[$id]['days']),
            'balances' => LeaveService::balances($id, (int) date('Y')),
        ]);
    }

    public function attendance(): void
    {
        $user = Auth::requireEmployee();
        $month = valid_month(input('month')) ? input('month') : date('Y-m');
        [$from, $to] = month_bounds($month);
        $id = (int) $user['employee_id'];
        $row = AttendanceEngine::compute($from, $to, ['employee_id' => $id])[$id];
        view('attendance/employee', [
            'title' => __('My attendance'),
            'month' => $month,
            'emp' => $row['employee'],
            'days' => $row['days'],
            'total' => AttendanceEngine::summarize($row['days']),
            'punches' => AttendanceController::punchesByDay($id, $from, $to),
            'backUrl' => null,
            'monthUrl' => '/me/attendance',
        ]);
    }

    public function leaves(): void
    {
        $user = Auth::requireEmployee();
        $id = (int) $user['employee_id'];
        view('me/leaves', [
            'title' => __('My leaves'),
            'balances' => LeaveService::balances($id, (int) date('Y')),
            'requests' => DB::all(
                'SELECT lr.*, lt.name AS type_name, lt.color FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id
                  WHERE lr.employee_id = ? ORDER BY lr.start_date DESC',
                [$id]
            ),
            'types' => DB::all('SELECT * FROM leave_types ORDER BY name'),
        ]);
    }

    public function requestLeave(): void
    {
        $user = Auth::requireEmployee();
        try {
            LeaveService::create(
                (int) $user['employee_id'],
                (int) input_int('leave_type_id'),
                (string) input('start_date'),
                (string) input('end_date'),
                (string) input('reason', '')
            );
            flash('success', __('Leave request sent for approval.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/me/leaves');
    }

    public function cancelLeave(string $id): void
    {
        $user = Auth::requireEmployee();
        $n = DB::update('leave_requests', ['status' => 'cancelled'], "id = ? AND employee_id = ? AND status = 'pending'", [(int) $id, $user['employee_id']]);
        flash($n ? 'success' : 'error', $n ? __('Request cancelled.') : __('Only pending requests can be cancelled.'));
        redirect('/me/leaves');
    }

    public function payslips(): void
    {
        $user = Auth::requireEmployee();
        view('me/payslips', [
            'title' => __('My payslips'),
            'slips' => DB::all(
                "SELECT p.*, r.period FROM payslips p JOIN payroll_runs r ON r.id = p.run_id
                  WHERE p.employee_id = ? AND r.status = 'finalized' ORDER BY r.period DESC",
                [$user['employee_id']]
            ),
        ]);
    }

    public function fingerprint(): void
    {
        $user = Auth::requireEmployee();
        view('me/fingerprint', [
            'title' => __('My fingerprint'),
            'passkeys' => DB::all('SELECT * FROM webauthn_credentials WHERE employee_id = ? ORDER BY created_at', [$user['employee_id']]),
            'secure' => App::isHttps() || App::rpId() === 'localhost',
        ]);
    }
}
