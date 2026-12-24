<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\MonthAdjustment;
use App\Services\Notifier;
use App\Services\PayrollService;

final class PayrollController
{
    /** Who prepares payroll (HR) and who may approve it (Finance); the admin gives these on the Users page. */
    private const PREPARE = 'payroll';
    private const APPROVE = 'payroll_approve';
    private const VIEW = Auth::SEE_PAYROLL; // the CEO (See payroll) only looks

    public function index(): void
    {
        $user = Auth::requirePermission(...self::VIEW);
        view('payroll/index', [
            'title' => __('Payroll'),
            'runs' => DB::all(
                'SELECT r.*, u.username, COUNT(p.id) AS employees, COALESCE(SUM(p.net_pay), 0) AS total_net, COALESCE(SUM(p.gross_pay), 0) AS total_gross
                   FROM payroll_runs r LEFT JOIN payslips p ON p.run_id = r.id LEFT JOIN users u ON u.id = r.created_by
                  GROUP BY r.id ORDER BY r.status = \'submitted\' DESC, r.period DESC'
            ),
            'canPrepare' => Auth::can(self::PREPARE, $user),
            'financeApproval' => PayrollService::needsFinance(),
        ]);
    }

    public function generate(): void
    {
        $user = Auth::requirePermission(self::PREPARE);
        $period = (string) input('period', '');
        if (!valid_month($period)) {
            flash('error', __('Choose a month.'));
            redirect('/payroll');
        }
        try {
            $id = PayrollService::generate($period, (int) $user['id']);
            flash('success', __('Payroll for :p calculated.', [':p' => $period]));
            redirect('/payroll/' . $id);
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
            redirect('/payroll');
        }
    }

    public function show(string $id): void
    {
        $user = Auth::requirePermission(...self::VIEW);
        $run = $this->run((int) $id);
        $filter = org_filter();
        $slips = $this->slips((int) $run['id'], $filter);
        $totals = [];
        foreach (['earned_base', 'allowances', 'overtime_pay', 'bonus', 'absence_deduction', 'late_deduction', 'unpaid_leave_deduction', 'other_deductions', 'net_pay'] as $k) {
            $totals[$k] = array_sum(array_map('floatval', array_column($slips, $k)));
        }
        $count = count($slips);
        [$slips, $pager] = paginate($slips); // totals above are for everyone
        $adjusted = MonthAdjustment::active(array_map('intval', array_column($slips, 'employee_id')), $run['period'], $run['period']);
        $people = DB::one(
            // The person's name when the login belongs to an employee, else the username
            "SELECT COALESCE(TRIM(CONCAT(se.first_name, ' ', se.last_name)), s.username) AS submitted_by_name,
                    COALESCE(TRIM(CONCAT(ae.first_name, ' ', ae.last_name)), a.username) AS approved_by_name
               FROM payroll_runs r
               LEFT JOIN users s ON s.id = r.submitted_by LEFT JOIN employees se ON se.id = s.employee_id
               LEFT JOIN users a ON a.id = r.approved_by LEFT JOIN employees ae ON ae.id = a.employee_id
              WHERE r.id = ?",
            [$run['id']]
        );
        // Who in Finance approves it (users given "Approve payroll"); with nobody there, the admins do
        $finance = Auth::usersWith(self::APPROVE, false);
        $approvers = array_column($finance ?: Auth::usersWith(self::APPROVE), 'id');
        $approverNames = $approvers ? array_column(DB::all(
            "SELECT COALESCE(TRIM(CONCAT(e.first_name, ' ', e.last_name)), u.username) AS name
               FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id IN (" . DB::in($approvers) . ') ORDER BY name',
            $approvers
        ), 'name') : [];
        view('payroll/show', [
            'title' => __('Payroll') . ' ' . $run['period'], 'run' => $run + $people, 'slips' => $slips, 'totals' => $totals, 'pager' => $pager, 'count' => $count,
            'companies' => company_list(), 'branches' => branch_list(), 'filter' => $filter,
            'canPrepare' => Auth::can(self::PREPARE, $user),
            'canApprove' => Auth::can(self::APPROVE, $user),
            'financeApproval' => PayrollService::needsFinance(),
            'financeUsers' => count($finance),
            'approverNames' => $approverNames,
            'adjusted' => $adjusted,
            'seesAttendance' => Auth::can(Auth::SEE_ATTENDANCE, $user),
        ]);
    }

    public function recalculate(string $id): void
    {
        Auth::requirePermission(self::PREPARE);
        $run = $this->draft((int) $id);
        try {
            PayrollService::calculate((int) $run['id'], $run['period']);
        } catch (\DomainException $e) {
            abort(400, $e->getMessage());
        }
        flash('success', __('Payroll recalculated from the latest attendance.'));
        redirect('/payroll/' . $id);
    }

    /** Without Finance approval (turned off in Settings), HR finalizes directly. */
    public function finalize(string $id): void
    {
        $user = Auth::requirePermission(self::PREPARE);
        if (PayrollService::needsFinance() && !Auth::can(self::APPROVE, $user)) {
            abort(403, __('Finance approves the payroll. Send it to Finance instead.'));
        }
        if (!DB::update('payroll_runs', ['status' => 'finalized', 'finalized_at' => now(), 'approved_by' => $user['id']], "id = ? AND status IN ('draft','submitted')", [(int) $id])) {
            abort(400, __('Only a draft payroll can be changed.'));
        }
        Notifier::payslips((int) $id);
        flash('success', __('Payroll finalized. Employees can now see their payslips.'));
        redirect('/payroll/' . $id);
    }

    public function submit(string $id): void
    {
        $user = Auth::requirePermission(self::PREPARE);
        $run = $this->draft((int) $id);
        if (!DB::update('payroll_runs', ['status' => 'submitted', 'submitted_by' => $user['id'], 'submitted_at' => now(), 'finance_note' => null], "id = ? AND status = 'draft'", [$run['id']])) {
            abort(400, __('Only a draft payroll can be changed.'));
        }
        Notifier::payroll('submitted', $run, $user);
        flash('success', __('Payroll sent to Finance for approval.'));
        redirect('/payroll/' . $id);
    }

    /** HR takes a payroll back from Finance to change it. */
    public function withdraw(string $id): void
    {
        Auth::requirePermission(self::PREPARE);
        DB::update('payroll_runs', ['status' => 'draft'], "id = ? AND status = 'submitted'", [(int) $id]);
        flash('success', __('Payroll taken back from Finance. You can change it and send it again.'));
        redirect('/payroll/' . $id);
    }

    public function approve(string $id): void
    {
        $user = Auth::requirePermission(self::APPROVE);
        $run = $this->run((int) $id);
        $note = mb_substr(trim((string) input('note', '')), 0, 500) ?: null;
        $n = DB::update('payroll_runs', ['status' => 'finalized', 'finalized_at' => now(), 'approved_by' => $user['id'], 'finance_note' => $note],
            "id = ? AND status = 'submitted'", [$run['id']]);
        if (!$n) {
            flash('error', __('This payroll is not waiting for Finance approval.'));
            redirect('/payroll/' . $id);
        }
        Notifier::payroll('approved', $run, $user, $note);
        Notifier::payslips((int) $run['id']);
        flash('success', __('Payroll approved. Employees can now see their payslips.'));
        redirect('/payroll/' . $id);
    }

    public function sendBack(string $id): void
    {
        $user = Auth::requirePermission(self::APPROVE);
        $run = $this->run((int) $id);
        $note = mb_substr(trim((string) input('note', '')), 0, 500);
        if ($note === '') {
            flash('error', __('Write what HR should change.'));
            redirect('/payroll/' . $id);
        }
        $n = DB::update('payroll_runs', ['status' => 'draft', 'finance_note' => $note], "id = ? AND status = 'submitted'", [$run['id']]);
        if ($n) {
            Notifier::payroll('returned', $run, $user, $note);
            flash('success', __('Payroll returned to HR with your note.'));
        }
        redirect('/payroll/' . $id);
    }

    public function destroy(string $id): void
    {
        Auth::requirePermission(self::PREPARE);
        $n = DB::run("DELETE FROM payroll_runs WHERE id = ? AND status = 'draft'", [(int) $id])->rowCount();
        flash($n ? 'success' : 'error', $n ? __('Draft payroll deleted.') : __('Only a draft payroll can be deleted.'));
        redirect('/payroll');
    }

    public function export(string $id): void
    {
        Auth::requirePermission(...self::VIEW);
        $run = $this->run((int) $id);
        excel_download('payroll-' . $run['period'] . '.xlsx',
            ['Code', 'Employee', 'Department', 'Client', 'Team', 'Branch', 'Base salary', 'Earned base', 'Allowances', 'Working days', 'Present', 'Absent', 'Paid leave', 'Unpaid leave',
             'Late (min)', 'Early leave (min)', 'Overtime (days)', 'Overtime (hours)', 'Overtime pay', 'Bonus', 'Day rate', 'Absence (days deducted)', 'Absence deduction', 'Late deduction', 'Unpaid leave deduction',
             'Other deductions', 'Gross', 'Net pay', 'Note'],
            array_map(static fn ($s) => [
                $s['code'], full_name($s), $s['department'], $s['company'], $s['team'], $s['branch'], $s['base_salary'], $s['earned_base'], $s['allowances'], $s['working_days'], $s['present_days'],
                (float) $s['absent_days'], $s['paid_leave_days'], $s['unpaid_leave_days'], $s['late_minutes'], $s['early_leave_minutes'], (float) $s['overtime_days'], round((int) $s['overtime_minutes'] / 60, 2),
                $s['overtime_pay'], $s['bonus'], round((float) $s['daily_rate'], 2), deduction_days($s, 'absence_deduction') ?? 0, $s['absence_deduction'], $s['late_deduction'], $s['unpaid_leave_deduction'], $s['other_deductions'],
                $s['gross_pay'], $s['net_pay'], $s['note'],
            ], $this->slips((int) $run['id'], org_filter())));
    }

    public function payslip(string $id): void
    {
        $user = Auth::requireLogin();
        $slip = DB::one(
            'SELECT p.*, r.period, r.status AS run_status, e.code, e.first_name, e.last_name, e.job_title, e.hire_date, e.national_id,
                    d.name AS department
               FROM payslips p JOIN payroll_runs r ON r.id = p.run_id JOIN employees e ON e.id = p.employee_id
               LEFT JOIN departments d ON d.id = e.department_id WHERE p.id = ?',
            [(int) $id]
        );
        $own = $slip && (int) $slip['employee_id'] === Auth::employeeId() && $slip['run_status'] === 'finalized';
        if (!$slip || (!Auth::can(self::VIEW, $user) && !$own)) {
            abort(404, __('Payslip not found.'));
        }
        // An employee opening their own payslip sees the attendance and the deductions; the pay is for HR and Finance
        $seesPay = Auth::can(self::VIEW, $user);
        view('payroll/payslip', ['title' => __('Payslip') . ' ' . $slip['period'], 'slip' => $slip, 'seesPay' => $seesPay,
            'adjustments' => MonthAdjustment::ofMonth((int) $slip['employee_id'], (string) $slip['period'], false)], 'layout_print');
    }

    public function adjust(string $id): void
    {
        Auth::requirePermission(self::PREPARE);
        $slip = DB::one('SELECT p.*, r.status FROM payslips p JOIN payroll_runs r ON r.id = p.run_id WHERE p.id = ?', [(int) $id]);
        if (!$slip || $slip['status'] !== 'draft') {
            abort(400, __('Only a draft payroll can be changed.'));
        }
        $bonus = (string) input('bonus', '0');
        $other = (string) input('other_deductions', '0');
        if (!is_numeric($bonus ?: '0') || !is_numeric($other ?: '0') || (float) $bonus < 0 || (float) $other < 0) {
            flash('error', __('Enter positive amounts.'));
        } else {
            DB::tx(static function () use ($slip, $id, $bonus, $other): void {
                $status = DB::val('SELECT status FROM payroll_runs WHERE id = ? FOR UPDATE', [$slip['run_id']]);
                if ($status !== 'draft') {
                    abort(400, __('Only a draft payroll can be changed.'));
                }
                DB::update('payslips', [
                    'bonus' => (float) $bonus,
                    'other_deductions' => (float) $other,
                    'note' => mb_substr((string) input('note', ''), 0, 255) ?: null,
                ], 'id = ?', [(int) $id]);
                PayrollService::retotal((int) $id);
            });
            flash('success', __('Payslip updated.'));
        }
        redirect('/payroll/' . $slip['run_id']);
    }

    private function run(int $id): array
    {
        $run = DB::one('SELECT * FROM payroll_runs WHERE id = ?', [$id]);
        if (!$run) {
            abort(404, __('Payroll not found.'));
        }
        return $run;
    }

    /** A payroll HR can still change: not sent to Finance and not final. */
    private function draft(int $id): array
    {
        $run = $this->run($id);
        if ($run['status'] !== 'draft') {
            abort(400, $run['status'] === 'submitted'
                ? __('This payroll is waiting for Finance. Take it back first to change it.')
                : __('Finalized payroll cannot be changed.'));
        }
        return $run;
    }

    private function slips(int $runId, array $filter = ['company_id' => null, 'team_id' => null, 'branch_id' => null]): array
    {
        [$where, $params] = org_where($filter);
        return DB::all(
            'SELECT p.*, e.code, e.first_name, e.last_name, d.name AS department, c.name AS company, t.name AS team, b.name AS branch FROM payslips p
               JOIN employees e ON e.id = p.employee_id LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN companies c ON c.id = e.company_id
               LEFT JOIN teams t ON t.id = e.team_id
               LEFT JOIN branches b ON b.id = e.branch_id
              WHERE p.run_id = ?' . ($where ? ' AND ' . implode(' AND ', $where) : '') . ' ORDER BY e.first_name, e.last_name',
            [$runId, ...$params]
        );
    }
}
