<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\LeaveService;
use App\Services\MonthAdjustment;
use App\Services\ReportData;
use App\Services\Reports;
use App\Services\RequestService;
use App\Services\Team;
use App\Services\Workflow;

/** Employee self-service. */
final class MeController
{
    public function today(): void
    {
        $user = Auth::requireEmployee();
        $id = (int) $user['employee_id'];
        $emp = AttendanceEngine::employees(['employee_id' => $id])[$id];
        $date = AttendanceEngine::attendanceDate($emp, now());
        $data = AttendanceEngine::compute($date, $date, ['employee_id' => $id]);
        $day = $data[$id]['days'][$date];
        $winStart = wall_date(AttendanceEngine::windowStart($emp, $date));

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
            'browserPunch' => FingerprintController::enabled(),
            'selfPunch' => Settings::bool('allow_self_punch'),
            'ipAllowed' => ip_allowed(App::clientIp(), (string) Settings::get('punch_allowed_ips')),
            'month' => AttendanceEngine::totals($monthData[$id]),
            'balances' => LeaveService::balances($id, today()),
            'absent' => LeaveService::absences([$id], (int) date('Y'))[$id],
            'usage' => RequestService::monthUsage($id, $month),
            'pending' => $this->pending($id),
            'team' => $this->teamToday($id),
            'org' => $this->org($id),
        ]);
    }

    /** The employee's company, team, team leader, head of collection, the teams they lead or head, and who approves their requests. */
    private function org(int $employeeId): array
    {
        $org = DB::one(
            'SELECT c.name AS company, t.name AS team, pt.name AS parent_team, d.name AS department,
                    CONCAT(tl.first_name, " ", tl.last_name) AS team_leader, CONCAT(h.first_name, " ", h.last_name) AS head
               FROM employees e ' . Team::JOINS . '
               LEFT JOIN companies c ON c.id = e.company_id
               LEFT JOIN employees tl ON tl.id = ' . Team::LEADER . ' AND tl.id <> e.id
               LEFT JOIN employees h ON h.id = ' . Team::HEAD . ' AND h.id <> e.id
              WHERE e.id = ?',
            [$employeeId]
        ) ?? [];
        $teams = static fn (string $column) => array_map(
            static fn ($r) => ($r['parent'] ? $r['parent'] . ' / ' : '') . $r['name'] . ($r['company'] ? ' (' . $r['company'] . ')' : ''),
            DB::all("SELECT t.name, pt.name AS parent, c.name AS company FROM teams t LEFT JOIN teams pt ON pt.id = t.parent_id
                      LEFT JOIN companies c ON c.id = t.company_id WHERE t.$column = ? ORDER BY c.name, pt.name, t.name", [$employeeId])
        );
        return $org + ['leads' => $teams('team_leader_id'), 'heads' => $teams('head_id'), 'route' => Workflow::route($employeeId)];
    }

    /** Their requests nobody has decided yet, and whose turn it is. */
    private function pending(int $employeeId): array
    {
        $steps = DB::all(
            "SELECT s.*, CONCAT(a.first_name, ' ', a.last_name) AS approver_name FROM approval_steps s
               LEFT JOIN employees a ON a.id = s.approver_id WHERE s.employee_id = ? AND s.status = 'pending' ORDER BY s.id",
            [$employeeId]
        );
        $out = [];
        foreach ($steps as $s) {
            $r = Workflow::details($s['request_type'], [(int) $s['request_id']])[(int) $s['request_id']] ?? null;
            if ($r) {
                $out[] = [
                    'label' => match ($s['request_type']) { 'leave' => $r['type_name'], 'permission' => permission_kind($r['kind']), default => __('Mission') },
                    'date' => $r['permission_date'] ?? $r['start_date'],
                    'href' => ['leave' => '/me/leaves', 'permission' => '/me/permissions', 'mission' => '/me/missions'][$s['request_type']],
                    'at' => Workflow::stepLabel($s),
                ];
            }
        }
        return $out;
    }

    /** Today's status counts for a team leader's team (null when they lead nobody). */
    private function teamToday(int $employeeId): ?array
    {
        $ids = Team::memberIds($employeeId);
        if (!$ids) {
            return null;
        }
        $today = today();
        $counts = ['size' => count($ids), 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'mission' => 0, 'pending' => 0, 'atWork' => 0];
        foreach (AttendanceEngine::compute($today, $today, ['employee_ids' => $ids]) as $row) {
            $d = $row['days'][$today];
            if (isset($counts[$d['status']])) {
                $counts[$d['status']]++;
            }
            $counts['atWork'] += $d['open'] ? 1 : 0;
        }
        return $counts;
    }

    public function attendance(): void
    {
        $user = Auth::requireEmployee();
        $month = valid_month(input('month')) ? input('month') : date('Y-m');
        [$from, $to] = month_bounds($month);
        $id = (int) $user['employee_id'];
        Reports::sendIfAsked('attendance-days', ['month' => $month, 'from' => $from, 'to' => $to, 'employee_id' => $id]);
        $row = AttendanceEngine::compute($from, $to, ['employee_id' => $id])[$id];
        view('attendance/employee', [
            'title' => __('My attendance'),
            'month' => $month,
            'emp' => $row['employee'],
            'days' => $row['days'],
            'total' => AttendanceEngine::totals($row),
            'punches' => AttendanceController::punchesByDay($id, $from, $to),
            'adjust' => ['can' => false, 'locked' => null] + MonthAdjustment::page($id, $month), // here they only read it
            'backUrl' => null,
            'monthUrl' => '/me/attendance',
        ]);
    }

    public function leaves(): void
    {
        $user = Auth::requireEmployee();
        $id = (int) $user['employee_id'];
        if (export_format()) {
            report_download('leaves-' . today(), __('Leaves'), [ReportData::balance(LeaveService::balances($id, today())), ['name' => 'Leaves'] + Reports::own('leaves', $id)], Reports::employee($id));
        }
        $requests = DB::all(
            'SELECT lr.*, lt.name AS type_name, lt.color FROM leave_requests lr JOIN leave_types lt ON lt.id = lr.leave_type_id
              WHERE lr.employee_id = ? ORDER BY lr.start_date DESC',
            [$id]
        );
        view('me/leaves', [
            'route' => Workflow::route($id),
            'title' => __('My leaves'),
            'balances' => LeaveService::balances($id, today()),
            'absent' => LeaveService::absences([$id], (int) date('Y'))[$id],
            'requests' => $requests,
            'steps' => Workflow::steps('leave', array_map('intval', array_column($requests, 'id'))),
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
                (string) input('reason', ''),
                attachment: uploaded_file('attachment'),
            );
            flash('success', __('Leave request sent for approval.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/me/leaves');
    }

    public function cancelLeave(string $id): void
    {
        $this->cancel('leave', (int) $id, '/me/leaves');
    }

    public function permissions(): void
    {
        $user = Auth::requireEmployee();
        $id = (int) $user['employee_id'];
        Reports::sendIfAsked('permissions', ['employee_id' => $id]);
        $rows = DB::all('SELECT * FROM permission_requests WHERE employee_id = ? ORDER BY permission_date DESC, from_time DESC', [$id]);
        view('me/permissions', [
            'route' => Workflow::route($id),
            'title' => __('My permissions'),
            'rows' => $rows,
            'steps' => Workflow::steps('permission', array_map('intval', array_column($rows, 'id'))),
            'usage' => RequestService::monthUsage($id, date('Y-m')),
        ]);
    }

    public function requestPermission(): void
    {
        $user = Auth::requireEmployee();
        try {
            RequestService::createPermission(
                (int) $user['employee_id'], (string) input('date'), (string) input('from_time'), (string) input('to_time'),
                (string) input('kind', 'during_day'), (string) input('reason', ''), false, (int) $user['id']
            );
            flash('success', __('Permission request sent for approval.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/me/permissions');
    }

    public function cancelPermission(string $id): void
    {
        $this->cancel('permission', (int) $id, '/me/permissions');
    }

    public function missions(): void
    {
        $user = Auth::requireEmployee();
        Reports::sendIfAsked('missions', ['employee_id' => (int) $user['employee_id']]);
        $rows = DB::all('SELECT * FROM missions WHERE employee_id = ? ORDER BY start_date DESC', [$user['employee_id']]);
        view('me/missions', [
            'route' => Workflow::route((int) $user['employee_id']),
            'title' => __('My missions'),
            'limit' => RequestService::missionLimit(),
            'used' => RequestService::missionLimit() ? RequestService::missionMinutes((int) $user['employee_id'], date('Y-m')) : 0,
            'rows' => $rows,
            'steps' => Workflow::steps('mission', array_map('intval', array_column($rows, 'id'))),
        ]);
    }

    public function requestMission(): void
    {
        $user = Auth::requireEmployee();
        try {
            RequestService::createMission(
                (int) $user['employee_id'], (string) input('start_date'), (string) input('end_date'),
                (string) input('from_time', ''), (string) input('to_time', ''), (string) input('destination', ''),
                (string) input('purpose', ''), false, (int) $user['id'],
                uploaded_file('attachment'), requireAttachment: true
            );
            flash('success', __('Mission request sent for approval.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/me/missions');
    }

    public function cancelMission(string $id): void
    {
        $this->cancel('mission', (int) $id, '/me/missions');
    }

    private function cancel(string $type, int $id, string $back): never
    {
        $user = Auth::requireEmployee();
        $ok = Workflow::cancel($type, $id, (int) $user['employee_id']);
        flash($ok ? 'success' : 'error', $ok ? __('Request cancelled.') : __('Only pending requests can be cancelled.'));
        redirect($back);
    }

    public function payslips(): void
    {
        $user = Auth::requireEmployee();
        if (export_format()) {
            $id = (int) $user['employee_id'];
            report_download('payslips-' . today(), __('Payslips'), ReportData::payslips(['employee_id' => $id, 'sees_pay' => Auth::can(Auth::SEE_PAYROLL)]), Reports::employee($id));
        }
        view('me/payslips', [
            'title' => __('My payslips'),
            'seesPay' => Auth::can(Auth::SEE_PAYROLL), // employees see their deductions, not their pay
            'slips' => DB::all(
                "SELECT p.*, r.period FROM payslips p JOIN payroll_runs r ON r.id = p.run_id
                  WHERE p.employee_id = ? AND r.status = 'finalized' ORDER BY r.period DESC",
                [$user['employee_id']]
            ),
        ]);
    }

    public function messages(): void
    {
        $user = Auth::requireEmployee();
        view('me/messages', ['title' => __('My messages'), 'rows' => \App\Services\HrMessage::forEmployee((int) $user['employee_id'])]);
    }

    public function message(string $id): void
    {
        $user = Auth::requireEmployee();
        $message = $this->myMessage((int) $user['employee_id'], (int) $id);
        if ($message['read_at'] === null) {
            DB::run('UPDATE hr_message_recipients SET read_at = ? WHERE message_id = ? AND employee_id = ?', [now(), $message['id'], $user['employee_id']]);
        }
        DB::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND url = ? AND read_at IS NULL', [now(), $user['id'], '/me/messages/' . (int) $message['id']]);
        $emp = DB::one('SELECT first_name, last_name FROM employees WHERE id = ?', [$user['employee_id']]);
        view('me/message', ['title' => $message['subject'], 'message' => $message, 'body' => \App\Services\HrMessage::personal($message['body'], $emp ?? [])]);
    }

    public function messageAttachment(string $id): void
    {
        $user = Auth::requireEmployee();
        MessageController::sendAttachment($this->myMessage((int) $user['employee_id'], (int) $id));
    }

    private function myMessage(int $employeeId, int $id): array
    {
        $m = DB::one(
            'SELECT m.*, r.read_at, CONCAT(e.first_name, " ", e.last_name) AS sender, u.username FROM hr_message_recipients r
               JOIN hr_messages m ON m.id = r.message_id LEFT JOIN users u ON u.id = m.created_by LEFT JOIN employees e ON e.id = u.employee_id
              WHERE r.employee_id = ? AND r.message_id = ?',
            [$employeeId, $id]
        );
        if (!$m) {
            abort(404, __('Message not found.'));
        }
        return $m;
    }

    public function fingerprint(): void
    {
        $user = Auth::requireEmployee();
        if (!FingerprintController::enabled()) {
            abort(404);
        }
        view('me/fingerprint', [
            'title' => __('My fingerprint'),
            'passkeys' => DB::all('SELECT * FROM webauthn_credentials WHERE employee_id = ? ORDER BY created_at', [$user['employee_id']]),
            'secure' => App::isHttps() || App::rpId() === 'localhost',
        ]);
    }
}
