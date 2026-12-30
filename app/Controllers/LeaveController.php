<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\LeaveService;
use App\Services\Reports;
use App\Services\Workflow;

final class LeaveController
{
    public function index(): void
    {
        Auth::requirePermission(...Auth::SEE_REQUESTS);
        $status = (string) input('status', 'pending');
        Reports::sendIfAsked('leaves', ['status' => $status]);
        $where = '1=1';
        $params = [];
        if (in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $where = 'lr.status = ?';
            $params[] = $status;
        }
        $pager = page_info((int) DB::val("SELECT COUNT(*) FROM leave_requests lr WHERE $where", $params));
        $requests = DB::all(
                "SELECT lr.*, e.code, e.first_name, e.last_name, lt.name AS type_name, lt.color, lt.paid, u.username AS reviewer
                   FROM leave_requests lr
                   JOIN employees e ON e.id = lr.employee_id
                   JOIN leave_types lt ON lt.id = lr.leave_type_id
                   LEFT JOIN users u ON u.id = lr.reviewed_by
                  WHERE $where ORDER BY lr.start_date DESC, lr.id DESC LIMIT {$pager['per']} OFFSET {$pager['offset']}",
            $params
        );
        view('leaves/index', [
            'title' => __('Leave requests'),
            'status' => $status,
            'requests' => $requests,
            'pager' => $pager,
            'steps' => Workflow::steps('leave', array_map('intval', array_column($requests, 'id'))),
            'counts' => array_column(DB::all('SELECT status, COUNT(*) AS n FROM leave_requests GROUP BY status'), 'n', 'status'),
            'employees' => DB::all("SELECT id, code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name"),
            'types' => DB::all('SELECT * FROM leave_types ORDER BY name'),
        ]);
    }

    public function store(): void
    {
        $user = Auth::requirePermission('requests');
        try {
            LeaveService::create(
                (int) input_int('employee_id'),
                (int) input_int('leave_type_id'),
                (string) input('start_date'),
                (string) input('end_date'),
                (string) input('reason', ''),
                input('approve') ? 'approved' : 'pending',
                (int) $user['id'],
                uploaded_file('attachment'),
                requireAttachment: false, // HR may already have the paper
            );
            flash('success', __('Leave request saved.'));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/leaves');
    }

    /** The photo / PDF sent with a leave request (e.g. the medical report of a sick leave). */
    public function attachment(string $id): void
    {
        $user = Auth::requireLogin();
        $leave = DB::one('SELECT * FROM leave_requests WHERE id = ?', [(int) $id]);
        if (!$leave || !$leave['attachment'] || !LeaveService::canViewAttachment($user, $leave)) {
            abort(404, __('Attachment not found.'));
        }
        $path = (string) LeaveService::attachmentPath($leave);
        if (!is_file($path)) {
            abort(404, __('The file is missing from the storage folder.'));
        }
        send_file($path, (string) $leave['attachment_mime'], (string) $leave['attachment_name'], (bool) input('download'));
    }

    public function approve(string $id): void
    {
        $this->review((int) $id, 'approved');
    }

    public function reject(string $id): void
    {
        $this->review((int) $id, 'rejected');
    }

    private function review(int $id, string $status): never
    {
        $user = Auth::requirePermission('requests');
        try {
            $result = Workflow::act('leave', $id, $user, $status === 'approved', (string) input('note', ''));
            flash('success', $result === 'pending' ? __('Approved — sent to the next step.') : __('Request :status.', [':status' => __($result)]));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/leaves');
    }

    public function balances(): void
    {
        Auth::requirePermission(...Auth::SEE_REQUESTS);
        $year = (int) (input_int('year') ?? date('Y'));
        Reports::sendIfAsked('leave-balances', ['year' => $year]);
        $types = DB::all('SELECT * FROM leave_types ORDER BY name');
        $all = DB::all("SELECT id, code, first_name, last_name, hire_date, birth_date, national_id FROM employees WHERE status = 'active' ORDER BY first_name, last_name");
        // whose age is not known, while it could give them the leave of long service
        $noAge = (int) Settings::get('leave_senior_age') > 0 ? array_values(array_filter($all, static fn ($e) => birth_date($e) === null
            && LeaveService::senior(LeaveService::leaveYear($e['hire_date'], today()), null, today()) === null)) : [];
        [$employees, $pager] = paginate($all);
        $balances = LeaveService::balancesFor(array_column($employees, 'hire_date', 'id'), LeaveService::yearDate($year));
        $absent = LeaveService::absences(array_column($employees, 'id'), $year);
        $rows = [];
        foreach ($employees as $e) {
            $rows[] = ['employee' => $e, 'balances' => $balances[(int) $e['id']], 'absent' => $absent[(int) $e['id']] ?? 0];
        }
        view('leaves/balances', [
            'title' => __('Leave balances'), 'year' => $year, 'types' => $types, 'rows' => $rows, 'pager' => $pager,
            'noHireDate' => count(array_filter($all, static fn ($e) => $e['hire_date'] === null)), 'noAge' => $noAge,
        ]);
    }

    public function types(): void
    {
        Auth::requirePermission('requests');
        view('leaves/types', [
            'title' => __('Leave types'),
            'types' => DB::all('SELECT lt.*, (SELECT COUNT(*) FROM leave_requests r WHERE r.leave_type_id = lt.id) AS used
                                  FROM leave_types lt ORDER BY lt.name'),
        ]);
    }

    public function saveType(?string $id = null): void
    {
        Auth::requirePermission('requests');
        $name = (string) input('name', '');
        $days = (string) input('days_per_year', '');
        $first = $days === '' ? '' : (string) input('first_year_days', ''); // empty = the same as the other years
        $senior = $days === '' ? '' : (string) input('senior_days', '');
        $color = (string) input('color', '#2563eb');
        if ($name === '' || array_filter([$days, $first, $senior], static fn ($n) => $n !== '' && (!is_numeric($n) || (float) $n < 0 || (float) $n > 366))) {
            flash('error', __('Enter a name and a valid number of days (or leave days empty for unlimited).'));
            redirect('/leave-types');
        }
        // "part of the total balance of": another type with days per year that is part of no other (casual → annual)
        $from = (int) input_int('counts_from_id');
        if ($from) {
            $parent = DB::one('SELECT * FROM leave_types WHERE id = ?', [$from]);
            $hasParts = $id && DB::val('SELECT 1 FROM leave_types WHERE counts_from_id = ?', [(int) $id]);
            if (!$parent || (int) $from === (int) $id || $days === '' || $parent['days_per_year'] === null || $parent['counts_from_id'] || $hasParts) {
                flash('error', __('A total balance adds up leave types with days per year: pick a type that is not part of another total, and give this one days per year too.'));
                redirect('/leave-types');
            }
        }
        $data = [
            'name' => mb_substr($name, 0, 80),
            'days_per_year' => $days === '' ? null : $days,
            'first_year_days' => $first === '' ? null : $first,
            'senior_days' => $senior === '' ? null : $senior,
            'counts_from_id' => $from ?: null,
            'paid' => input('paid') ? 1 : 0,
            'waiting_months' => max(0, min(24, (int) input_int('waiting_months'))),
            'requires_attachment' => input('requires_attachment') ? 1 : 0,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#2563eb',
        ];
        try {
            $id ? DB::update('leave_types', $data, 'id = ?', [(int) $id]) : DB::insert('leave_types', $data);
            flash('success', __('Leave type saved.'));
        } catch (\PDOException) {
            flash('error', __('A leave type with this name already exists.'));
        }
        redirect('/leave-types');
    }

    public function deleteType(string $id): void
    {
        Auth::requirePermission('requests');
        if (DB::val('SELECT COUNT(*) FROM leave_requests WHERE leave_type_id = ?', [(int) $id])) {
            flash('error', __('This leave type is used by leave requests and cannot be deleted.'));
        } else {
            DB::run('DELETE FROM leave_types WHERE id = ?', [(int) $id]);
            flash('success', __('Leave type deleted.'));
        }
        redirect('/leave-types');
    }
}
