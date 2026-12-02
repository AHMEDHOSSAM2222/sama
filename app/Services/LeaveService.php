<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

final class LeaveService
{
    /** Working days between two dates (inclusive), skipping the employee's weekend and the holidays of their department. */
    public static function workingDays(int $employeeId, string $start, string $end): float
    {
        $emp = AttendanceEngine::employees(['employee_id' => $employeeId])[$employeeId] ?? null;
        if (!$emp || $end < $start) {
            return 0;
        }
        $holidays = AttendanceEngine::holidays($start, $end);
        $days = 0;
        foreach (date_range($start, $end) as $d) {
            $dow = (int) gmdate('w', wall_ts($d . ' 00:00:00'));
            $holiday = isset($holidays[$d]) && AttendanceEngine::holidayApplies($holidays[$d], $emp['department_id']);
            if (!in_array($dow, $emp['shift']['weekend'], true) && !$holiday) {
                $days++;
            }
        }
        return $days;
    }

    /** First day the employee may use a leave type (hire date + waiting months), or null when there is no wait. */
    public static function availableFrom(?string $hireDate, int $waitingMonths): ?string
    {
        if (!$hireDate || $waitingMonths <= 0) {
            return null;
        }
        return (new \DateTimeImmutable($hireDate))->modify("+$waitingMonths months")->format('Y-m-d');
    }

    /** @return list<array{type:array,entitled:?float,used:float,pending:float,remaining:?float,available_from:?string,locked:bool}> */
    public static function balances(int $employeeId, int $year): array
    {
        $hire = DB::val('SELECT hire_date FROM employees WHERE id = ?', [$employeeId]);
        $types = DB::all('SELECT * FROM leave_types ORDER BY name');
        $usage = [];
        $rows = DB::all(
            "SELECT leave_type_id, status, SUM(days) AS days FROM leave_requests
              WHERE employee_id = ? AND YEAR(start_date) = ? AND status IN ('approved','pending')
              GROUP BY leave_type_id, status",
            [$employeeId, $year]
        );
        foreach ($rows as $r) {
            $usage[(int) $r['leave_type_id']][$r['status']] = (float) $r['days'];
        }
        $out = [];
        foreach ($types as $t) {
            $entitled = $t['days_per_year'] === null ? null : (float) $t['days_per_year'];
            $used = $usage[(int) $t['id']]['approved'] ?? 0.0;
            $pending = $usage[(int) $t['id']]['pending'] ?? 0.0;
            $from = self::availableFrom($hire, (int) $t['waiting_months']);
            $out[] = [
                'type' => $t,
                'entitled' => $entitled,
                'used' => $used,
                'pending' => $pending,
                'remaining' => $entitled === null ? null : $entitled - $used - $pending,
                'available_from' => $from,
                'locked' => $from !== null && $from > today(),
            ];
        }
        return $out;
    }

    /**
     * Validates and creates a leave request. Pending requests go through the approval chain.
     *
     * @throws \DomainException with a user-facing message
     */
    public static function create(int $employeeId, int $typeId, string $start, string $end, ?string $reason, string $status = 'pending', ?int $reviewer = null): int
    {
        if (!valid_date($start) || !valid_date($end)) {
            throw new \DomainException(__('Please enter valid dates.'));
        }
        if ($end < $start) {
            throw new \DomainException(__('End date must be on or after the start date.'));
        }
        $type = DB::one('SELECT * FROM leave_types WHERE id = ?', [$typeId]);
        if (!$type) {
            throw new \DomainException(__('Please choose a leave type.'));
        }
        $hire = DB::val('SELECT hire_date FROM employees WHERE id = ?', [$employeeId]);
        $availableFrom = self::availableFrom($hire, (int) $type['waiting_months']);
        if ($availableFrom !== null && $start < $availableFrom) {
            throw new \DomainException(__(':type is available after :n months of service (from :date).', [
                ':type' => $type['name'], ':n' => (int) $type['waiting_months'], ':date' => fmt_date($availableFrom),
            ]));
        }
        $days = self::workingDays($employeeId, $start, $end);
        if ($days <= 0) {
            throw new \DomainException(__('The selected period has no working days.'));
        }
        $overlap = DB::val(
            "SELECT COUNT(*) FROM leave_requests WHERE employee_id = ? AND status IN ('pending','approved')
                AND start_date <= ? AND end_date >= ?",
            [$employeeId, $end, $start]
        );
        if ($overlap) {
            throw new \DomainException(__('This period overlaps another leave request.'));
        }
        if ($type['days_per_year'] !== null) {
            foreach (self::balances($employeeId, (int) substr($start, 0, 4)) as $b) {
                if ((int) $b['type']['id'] === $typeId && $b['remaining'] !== null && $days > $b['remaining']) {
                    throw new \DomainException(__('Not enough :type balance (:left days left).', [
                        ':type' => $type['name'], ':left' => rtrim(rtrim(number_format(max(0, $b['remaining']), 1), '0'), '.'),
                    ]));
                }
            }
        }
        return DB::tx(static function () use ($employeeId, $typeId, $start, $end, $days, $reason, $status, $reviewer): int {
            $id = DB::insert('leave_requests', [
                'employee_id'   => $employeeId,
                'leave_type_id' => $typeId,
                'start_date'    => $start,
                'end_date'      => $end,
                'days'          => $days,
                'reason'        => $reason !== '' ? $reason : null,
                'status'        => $status,
                'reviewed_by'   => $status === 'approved' ? $reviewer : null,
                'reviewed_at'   => $status === 'approved' ? now() : null,
            ]);
            $status === 'approved'
                ? Workflow::approveDirectly('leave', $id, $employeeId, $reviewer)
                : Workflow::start('leave', $id, $employeeId);
            return $id;
        });
    }
}
