<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * Monthly payroll from attendance:
 *   daily rate   = base salary / day divisor (30 by default)
 *   minute rate  = daily rate / shift length in minutes
 *   + overtime   = overtime days (days off or holidays worked) × daily rate × overtime rate
 *   − absence    = absent days × daily rate × absence rate
 *   − lateness   = (late + early-leave minutes) × minute rate × late rate
 *   − unpaid     = unpaid leave days × daily rate
 * Absent days, overtime days and late minutes are what is left after HR's adjustments of the month (MonthAdjustment).
 * Each payslip keeps its daily rate, so a deduction can also be shown in days (amount ÷ daily rate).
 * Base salary and allowances are pro-rated for employees hired during the month.
 */
final class PayrollService
{
    /** Payroll goes to Finance for approval before payslips are released (Settings → Payroll rules). */
    public static function needsFinance(): bool
    {
        return Settings::get('payroll_finance_approval', '1') === '1';
    }

    public static function generate(string $period, ?int $userId): int
    {
        return DB::tx(static function () use ($period, $userId): int {
            $run = DB::one('SELECT * FROM payroll_runs WHERE period = ? FOR UPDATE', [$period]);
            if ($run && $run['status'] === 'finalized') {
                throw new \DomainException(__('Payroll for :p is already finalized.', [':p' => $period]));
            }
            if ($run && $run['status'] === 'submitted') {
                throw new \DomainException(__('Payroll for :p is waiting for Finance. Take it back first to change it.', [':p' => $period]));
            }
            $runId = $run ? (int) $run['id'] : DB::insert('payroll_runs', ['period' => $period, 'created_by' => $userId]);
            self::calculate($runId, $period);
            return $runId;
        });
    }

    /** Works out a draft again: everyone, or one employee (whose attendance HR adjusted). */
    public static function calculate(int $runId, string $period, ?int $employeeId = null): void
    {
        DB::tx(static function () use ($runId, $period, $employeeId): void {
            $status = DB::val('SELECT status FROM payroll_runs WHERE id = ? AND period = ? FOR UPDATE', [$runId, $period]);
            if ($status !== 'draft') {
                throw new \DomainException(__('Only a draft payroll can be changed.'));
            }
            self::calculateDraft($runId, $period, $employeeId);
        });
    }

    private static function calculateDraft(int $runId, string $period, ?int $employeeId): void
    {
        [$from, $to] = month_bounds($period);
        $data = AttendanceEngine::computeChunked($from, $to, ['include_inactive' => true, 'employee_id' => $employeeId]);

        // Keep manual adjustments when recalculating.
        $adjust = [];
        foreach (DB::all('SELECT employee_id, bonus, other_deductions, note FROM payslips WHERE run_id = ?' . ($employeeId ? ' AND employee_id = ' . $employeeId : ''), [$runId]) as $p) {
            $adjust[(int) $p['employee_id']] = $p;
        }

        $divisor = max(1, Settings::float('day_divisor'));
        $otRate = Settings::float('overtime_rate');
        $lateRate = Settings::float('late_deduction_rate');
        $absRate = Settings::float('absence_deduction_rate');
        $daysInMonth = (int) gmdate('t', wall_ts($from . ' 00:00:00'));
        $keep = [];

        foreach ($data as $empId => $row) {
            $emp = $row['employee'];
            $t = AttendanceEngine::totals($row);
            $employedDays = count(array_filter($row['days'], static fn ($d) => $d['status'] !== 'not_hired'));
            // not employed this month (before the hire date / after the last working day), or marked
            // inactive with no last working day and no activity
            if ($employedDays === 0 || ($emp['status'] !== 'active' && !$emp['left_on'] && $t['present'] + $t['offday_worked'] === 0 && !isset($adjust[$empId]))) {
                continue;
            }
            $keep[] = $empId;

            $base = (float) $emp['base_salary'];
            $factor = min(1, $employedDays / $daysInMonth);
            $earned = round($base * $factor, 2);
            $allowances = round((float) $emp['allowances'] * $factor, 2);
            $daily = $base / $divisor;
            $minute = $daily / max(1, $emp['shift']['minutes']);

            $overtimePay = round($t['overtime'] * $daily * $otRate, 2);
            $absence = round($t['absent'] * $daily * $absRate, 2);
            $late = round(($t['late'] + $t['early']) * $minute * $lateRate, 2);
            $unpaid = round($t['unpaid_leave'] * $daily, 2);
            $bonus = (float) ($adjust[$empId]['bonus'] ?? 0);
            $other = (float) ($adjust[$empId]['other_deductions'] ?? 0);

            $gross = round($earned + $allowances + $overtimePay + $bonus, 2);
            $deductions = round($absence + $late + $unpaid + $other, 2);

            $values = [
                'base_salary' => $base, 'daily_rate' => round($daily, 4), 'earned_base' => $earned, 'allowances' => $allowances,
                'working_days' => $t['scheduled'], 'present_days' => $t['present'] + $t['mission'], 'absent_days' => $t['absent'],
                'paid_leave_days' => $t['paid_leave'], 'unpaid_leave_days' => $t['unpaid_leave'],
                'late_minutes' => $t['late'], 'early_leave_minutes' => $t['early'], 'overtime_minutes' => 0, 'overtime_days' => $t['overtime'],
                'overtime_pay' => $overtimePay, 'absence_deduction' => $absence, 'late_deduction' => $late,
                'unpaid_leave_deduction' => $unpaid, 'bonus' => $bonus, 'other_deductions' => $other,
                'gross_pay' => $gross, 'total_deductions' => $deductions, 'net_pay' => round($gross - $deductions, 2),
                'note' => $adjust[$empId]['note'] ?? null,
            ];
            if (isset($adjust[$empId])) {
                DB::update('payslips', $values, 'run_id = ? AND employee_id = ?', [$runId, $empId]);
            } else {
                DB::insert('payslips', ['run_id' => $runId, 'employee_id' => $empId] + $values);
            }
        }

        $stale = array_diff(array_keys($adjust), $keep);
        if ($stale) {
            DB::run('DELETE FROM payslips WHERE run_id = ? AND employee_id IN (' . DB::in($stale) . ')', [$runId, ...$stale]);
        }
    }

    /** Re-totals a payslip after bonus / other deductions are edited. */
    public static function retotal(int $payslipId): void
    {
        $p = DB::one('SELECT * FROM payslips WHERE id = ?', [$payslipId]);
        if (!$p) {
            return;
        }
        $gross = round((float) $p['earned_base'] + (float) $p['allowances'] + (float) $p['overtime_pay'] + (float) $p['bonus'], 2);
        $ded = round((float) $p['absence_deduction'] + (float) $p['late_deduction'] + (float) $p['unpaid_leave_deduction'] + (float) $p['other_deductions'], 2);
        DB::update('payslips', ['gross_pay' => $gross, 'total_deductions' => $ded, 'net_pay' => round($gross - $ded, 2)], 'id = ?', [$payslipId]);
    }
}
