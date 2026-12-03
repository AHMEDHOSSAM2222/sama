<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\PayrollService;

final class PayrollController
{
    public function index(): void
    {
        Auth::requireRole('admin', 'hr');
        view('payroll/index', [
            'title' => __('Payroll'),
            'runs' => DB::all(
                'SELECT r.*, u.username, COUNT(p.id) AS employees, COALESCE(SUM(p.net_pay), 0) AS total_net, COALESCE(SUM(p.gross_pay), 0) AS total_gross
                   FROM payroll_runs r LEFT JOIN payslips p ON p.run_id = r.id LEFT JOIN users u ON u.id = r.created_by
                  GROUP BY r.id ORDER BY r.period DESC'
            ),
        ]);
    }

    public function generate(): void
    {
        $user = Auth::requireRole('admin', 'hr');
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
        Auth::requireRole('admin', 'hr');
        $run = $this->run((int) $id);
        $branch = input_int('branch_id');
        $slips = $this->slips((int) $run['id'], $branch);
        $totals = [];
        foreach (['earned_base', 'allowances', 'overtime_pay', 'bonus', 'gross_pay', 'total_deductions', 'net_pay'] as $k) {
            $totals[$k] = array_sum(array_map('floatval', array_column($slips, $k)));
        }
        view('payroll/show', [
            'title' => __('Payroll') . ' ' . $run['period'], 'run' => $run, 'slips' => $slips, 'totals' => $totals,
            'branches' => DB::all('SELECT * FROM branches ORDER BY name'), 'branch' => $branch,
        ]);
    }

    public function recalculate(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $run = $this->run((int) $id);
        if ($run['status'] !== 'draft') {
            abort(400, __('Finalized payroll cannot be changed.'));
        }
        DB::tx(static fn () => PayrollService::calculate((int) $run['id'], $run['period']));
        flash('success', __('Payroll recalculated from the latest attendance.'));
        redirect('/payroll/' . $id);
    }

    public function finalize(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        DB::update('payroll_runs', ['status' => 'finalized', 'finalized_at' => now()], "id = ? AND status = 'draft'", [(int) $id]);
        flash('success', __('Payroll finalized. Employees can now see their payslips.'));
        redirect('/payroll/' . $id);
    }

    public function destroy(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $n = DB::run("DELETE FROM payroll_runs WHERE id = ? AND status = 'draft'", [(int) $id])->rowCount();
        flash($n ? 'success' : 'error', $n ? __('Draft payroll deleted.') : __('Finalized payroll cannot be deleted.'));
        redirect('/payroll');
    }

    public function export(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $run = $this->run((int) $id);
        excel_download('payroll-' . $run['period'] . '.xlsx',
            ['Code', 'Employee', 'Department', 'Branch', 'Base salary', 'Earned base', 'Allowances', 'Working days', 'Present', 'Absent', 'Paid leave', 'Unpaid leave',
             'Late (min)', 'Early leave (min)', 'Overtime (min)', 'Overtime pay', 'Bonus', 'Absence deduction', 'Late deduction', 'Unpaid leave deduction',
             'Other deductions', 'Gross', 'Total deductions', 'Net pay', 'Note'],
            array_map(static fn ($s) => [
                $s['code'], full_name($s), $s['department'], $s['branch'], $s['base_salary'], $s['earned_base'], $s['allowances'], $s['working_days'], $s['present_days'],
                $s['absent_days'], $s['paid_leave_days'], $s['unpaid_leave_days'], $s['late_minutes'], $s['early_leave_minutes'], $s['overtime_minutes'],
                $s['overtime_pay'], $s['bonus'], $s['absence_deduction'], $s['late_deduction'], $s['unpaid_leave_deduction'], $s['other_deductions'],
                $s['gross_pay'], $s['total_deductions'], $s['net_pay'], $s['note'],
            ], $this->slips((int) $run['id'], input_int('branch_id'))));
    }

    public function payslip(string $id): void
    {
        Auth::requireLogin();
        $slip = DB::one(
            'SELECT p.*, r.period, r.status AS run_status, e.code, e.first_name, e.last_name, e.job_title, e.hire_date, e.national_id,
                    d.name AS department
               FROM payslips p JOIN payroll_runs r ON r.id = p.run_id JOIN employees e ON e.id = p.employee_id
               LEFT JOIN departments d ON d.id = e.department_id WHERE p.id = ?',
            [(int) $id]
        );
        $own = $slip && (int) $slip['employee_id'] === Auth::employeeId() && $slip['run_status'] === 'finalized';
        if (!$slip || (!Auth::isStaff() && !$own)) {
            abort(404, __('Payslip not found.'));
        }
        view('payroll/payslip', ['title' => __('Payslip') . ' ' . $slip['period'], 'slip' => $slip], 'layout_print');
    }

    public function adjust(string $id): void
    {
        Auth::requireRole('admin', 'hr');
        $slip = DB::one('SELECT p.*, r.status FROM payslips p JOIN payroll_runs r ON r.id = p.run_id WHERE p.id = ?', [(int) $id]);
        if (!$slip || $slip['status'] !== 'draft') {
            abort(400, __('Finalized payroll cannot be changed.'));
        }
        $bonus = (string) input('bonus', '0');
        $other = (string) input('other_deductions', '0');
        if (!is_numeric($bonus ?: '0') || !is_numeric($other ?: '0') || (float) $bonus < 0 || (float) $other < 0) {
            flash('error', __('Enter positive amounts.'));
        } else {
            DB::update('payslips', [
                'bonus' => (float) $bonus,
                'other_deductions' => (float) $other,
                'note' => mb_substr((string) input('note', ''), 0, 255) ?: null,
            ], 'id = ?', [(int) $id]);
            PayrollService::retotal((int) $id);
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

    private function slips(int $runId, ?int $branchId = null): array
    {
        return DB::all(
            'SELECT p.*, e.code, e.first_name, e.last_name, d.name AS department, b.name AS branch FROM payslips p
               JOIN employees e ON e.id = p.employee_id LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN branches b ON b.id = e.branch_id
              WHERE p.run_id = ?' . ($branchId ? ' AND e.branch_id = ' . (int) $branchId : '') . ' ORDER BY e.first_name, e.last_name',
            [$runId]
        );
    }
}
