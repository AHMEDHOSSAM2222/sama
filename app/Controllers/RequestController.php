<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\LeaveService;
use App\Services\RequestService;
use App\Services\Workflow;

/** HR pages for permissions (إذن) and missions (مأمورية). */
final class RequestController
{
    public function permissions(): void
    {
        Auth::requirePermission(...Auth::SEE_REQUESTS);
        [$status, $month, $where, $params] = $this->filters('r.permission_date');
        $pager = input('export') ? null : page_info((int) DB::val("SELECT COUNT(*) FROM permission_requests r WHERE $where", $params));
        $rows = DB::all(
            "SELECT r.*, e.code, e.first_name, e.last_name, d.name AS department
               FROM permission_requests r JOIN employees e ON e.id = r.employee_id LEFT JOIN departments d ON d.id = e.department_id
              WHERE $where ORDER BY r.permission_date DESC, r.from_time DESC, r.id DESC " . ($pager ? "LIMIT {$pager['per']} OFFSET {$pager['offset']}" : 'LIMIT 100000'),
            $params
        );
        if (input('export')) {
            excel_download("permissions-$month.xlsx", ['Code', 'Employee', 'Department', 'Date', 'From', 'To', 'Minutes', 'Type', 'Reason', 'Status'],
                array_map(static fn ($r) => [$r['code'], full_name($r), $r['department'], $r['permission_date'], substr($r['from_time'], 0, 5), substr($r['to_time'], 0, 5),
                    (int) $r['minutes'], __(RequestService::PERMISSION_KINDS[$r['kind']]), $r['reason'], __(ucfirst($r['status']))], $rows));
        }
        view('requests/permissions', [
            'title' => __('Permissions'),
            'rows' => $rows,
            'pager' => $pager,
            'steps' => Workflow::steps('permission', array_map('intval', array_column($rows, 'id'))),
            'filters' => ['status' => $status, 'month' => $month],
            'employees' => $this->employees(),
        ]);
    }

    public function storePermission(): void
    {
        $user = Auth::requirePermission('requests');
        try {
            RequestService::createPermission(
                (int) input_int('employee_id'), (string) input('date'), (string) input('from_time'), (string) input('to_time'),
                (string) input('kind', 'during_day'), (string) input('reason', ''), (bool) input('approve'), (int) $user['id']
            );
            flash('success', __('Permission saved.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/permissions');
    }

    public function missions(): void
    {
        Auth::requirePermission(...Auth::SEE_REQUESTS);
        [$status, $month, $where, $params] = $this->filters('r.start_date');
        $pager = input('export') ? null : page_info((int) DB::val("SELECT COUNT(*) FROM missions r WHERE $where", $params));
        $rows = DB::all(
            "SELECT r.*, e.code, e.first_name, e.last_name, d.name AS department
               FROM missions r JOIN employees e ON e.id = r.employee_id LEFT JOIN departments d ON d.id = e.department_id
              WHERE $where ORDER BY r.start_date DESC, r.id DESC " . ($pager ? "LIMIT {$pager['per']} OFFSET {$pager['offset']}" : 'LIMIT 100000'),
            $params
        );
        if (input('export')) {
            excel_download("missions-$month.xlsx", ['Code', 'Employee', 'Department', 'From date', 'To date', 'From', 'To', 'Destination', 'Purpose', 'Status'],
                array_map(static fn ($r) => [$r['code'], full_name($r), $r['department'], $r['start_date'], $r['end_date'],
                    $r['from_time'] ? substr($r['from_time'], 0, 5) : '', $r['to_time'] ? substr($r['to_time'], 0, 5) : '',
                    $r['destination'], $r['purpose'], __(ucfirst($r['status']))], $rows));
        }
        view('requests/missions', [
            'title' => __('Missions'),
            'rows' => $rows,
            'pager' => $pager,
            'steps' => Workflow::steps('mission', array_map('intval', array_column($rows, 'id'))),
            'filters' => ['status' => $status, 'month' => $month],
            'employees' => $this->employees(),
        ]);
    }

    public function storeMission(): void
    {
        $user = Auth::requirePermission('requests');
        try {
            RequestService::createMission(
                (int) input_int('employee_id'), (string) input('start_date'), (string) input('end_date'),
                (string) input('from_time', ''), (string) input('to_time', ''), (string) input('destination', ''),
                (string) input('purpose', ''), (bool) input('approve'), (int) $user['id'],
                uploaded_file('attachment') // optional here: HR may already have the paper
            );
            flash('success', __('Mission saved.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/missions');
    }

    /** The photo / PDF sent with a mission. */
    public function missionAttachment(string $id): void
    {
        $user = Auth::requireLogin();
        $m = DB::one('SELECT * FROM missions WHERE id = ?', [(int) $id]);
        if (!$m || !$m['attachment'] || !LeaveService::canViewAttachment($user, $m, 'mission')) {
            abort(404, __('Attachment not found.'));
        }
        $path = (string) LeaveService::attachmentPath($m, 'mission');
        if (!is_file($path)) {
            abort(404, __('The file is missing from the storage folder.'));
        }
        send_file($path, (string) $m['attachment_mime'], (string) $m['attachment_name'], (bool) input('download'));
    }

    /** @return array{0:string,1:string,2:string,3:array} */
    private function filters(string $dateColumn): array
    {
        $status = (string) input('status', 'all');
        $month = valid_month(input('month')) ? (string) input('month') : '';
        $where = ['1=1'];
        $params = [];
        if (in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($month !== '') {
            $where[] = "DATE_FORMAT($dateColumn, '%Y-%m') = ?";
            $params[] = $month;
        }
        return [$status, $month, implode(' AND ', $where), $params];
    }

    private function employees(): array
    {
        return DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name");
    }
}
