<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;

/**
 * What HR (or the admin) takes off an employee's month before payroll is closed:
 *   - off the month: absent days and / or overtime (days or hours, as Settings count it), each number written on its own
 *     (no fixed rate between them);
 *   - one day: its absence, or some or all of its lateness / early leave (minutes);
 *   - or the deduction of one day in days of pay, instead of what the rules take (0 = none; an absence HR knew about = a day);
 * and a violation HR adds to a day (tampering with the attendance), which is deducted.
 * The punches stay as they are: AttendanceEngine::totals() takes these off the month's totals, so the reports, the
 * employee's page and the payroll agree. The employee is told and sees each change with its reason. Once the month's
 * payroll is with Finance or approved, nothing can be changed; while it is a draft the payslip is worked out again.
 */
final class MonthAdjustment
{
    /**
     * Adjustments that count, for the months between two dates.
     * @return array<int, list<array>> employee id => adjustments
     */
    public static function active(array $employeeIds, string $from, string $to): array
    {
        $out = [];
        if ($employeeIds) {
            $rows = DB::all(
                'SELECT * FROM attendance_adjustments WHERE period BETWEEN ? AND ? AND cancelled_at IS NULL
                    AND employee_id IN (' . DB::in($employeeIds) . ') ORDER BY id',
                [substr($from, 0, 7), substr($to, 0, 7), ...array_values($employeeIds)]
            );
            foreach ($rows as $r) {
                $out[(int) $r['employee_id']][] = $r;
            }
        }
        return $out;
    }

    /** One employee's month, newest first, with who made and who cancelled each one. @return list<array> */
    public static function ofMonth(int $employeeId, string $month, bool $cancelledToo = true): array
    {
        return DB::all(
            "SELECT a.*, COALESCE(TRIM(CONCAT(ce.first_name, ' ', ce.last_name)), c.username) AS created_by_name,
                    COALESCE(TRIM(CONCAT(xe.first_name, ' ', xe.last_name)), x.username) AS cancelled_by_name
               FROM attendance_adjustments a
               LEFT JOIN users c ON c.id = a.created_by LEFT JOIN employees ce ON ce.id = c.employee_id
               LEFT JOIN users x ON x.id = a.cancelled_by LEFT JOIN employees xe ON xe.id = x.employee_id
              WHERE a.employee_id = ? AND a.period = ?" . ($cancelledToo ? '' : ' AND a.cancelled_at IS NULL') . '
              ORDER BY a.id DESC',
            [$employeeId, $month]
        );
    }

    /** What HR changed in a month for several employees (without what was taken back). @return array<int, list<array>> employee id => changes */
    public static function ofMonths(array $employeeIds, string $month): array
    {
        $out = [];
        foreach ($employeeIds ? DB::all('SELECT * FROM attendance_adjustments WHERE cancelled_at IS NULL AND period = ? AND employee_id IN (' . DB::in($employeeIds) . ') ORDER BY id DESC', [$month, ...$employeeIds]) : [] as $a) {
            $out[(int) $a['employee_id']][] = $a;
        }
        return $out;
    }

    /**
     * What the month page needs: the list, whether the signed-in user may change it, and if not because the month
     * is locked, why. @return array{list:list<array>, can:bool, locked:?string}
     */
    public static function page(int $employeeId, string $month): array
    {
        $may = Auth::can('attendance') && self::mayAdjust(Auth::user(), $employeeId);
        $locked = $may ? self::locked($month) : null;
        return ['list' => self::ofMonth($employeeId, $month), 'can' => $may && $locked === null, 'locked' => $locked];
    }

    /** HR staff do not adjust their own month (someone else in HR or the admin does). */
    private static function mayAdjust(array $user, int $employeeId): bool
    {
        return Auth::isAdmin($user) || (int) ($user['employee_id'] ?? 0) !== $employeeId;
    }

    /** Why the month cannot be changed any more; null when it can. */
    public static function locked(string $month, bool $lock = false): ?string
    {
        return match (DB::val('SELECT status FROM payroll_runs WHERE period = ?' . ($lock ? ' FOR UPDATE' : ''), [$month])) {
            'submitted' => __('Payroll for :p is waiting for Finance. Take it back first to change it.', [':p' => $month]),
            'finalized' => __('Payroll for :p is closed, so its attendance cannot be adjusted.', [':p' => $month]),
            default => null,
        };
    }

    /**
     * @param array{date?:?string, absent_days?:mixed, overtime_days?:mixed, overtime_off?:mixed, overtime_after?:mixed, late_minutes?:mixed, early_minutes?:mixed} $change
     *        with a date: that day's lateness / early leave (minutes) or its absence (absent_days = 1), or its deduction
     *        (cut_days, in days of pay), or a violation to deduct (penalty_days, penalty_kind);
     *        without: days off the month's totals; overtime_off / overtime_after are hours ("1:30" or 1.5)
     */
    public static function add(int $employeeId, string $month, array $change, string $reason, array $user): int
    {
        $reason = mb_substr(trim($reason), 0, 255);
        if (!self::mayAdjust($user, $employeeId)) {
            throw new \DomainException(__('You cannot adjust your own attendance. Someone else in HR or the admin does it.'));
        }
        if ($reason === '') {
            throw new \DomainException(__('Write the reason. The employee sees it.'));
        }
        $date = ($change['date'] ?? '') ?: null;
        $penalty = trim((string) ($change['penalty_days'] ?? ''));
        $cut = trim((string) ($change['cut_days'] ?? ''));
        if ($penalty !== '' || ($cut !== '' && $date !== null)) {
            return self::deduct($employeeId, $month, (string) $date, $cut, $penalty, (string) ($change['penalty_kind'] ?? ''), $reason, $user);
        }
        $values = $date === null
            ? ['absent_days' => self::days($change['absent_days'] ?? 0), 'overtime_days' => self::days($change['overtime_days'] ?? 0),
                'overtime_off_minutes' => self::hours($change['overtime_off'] ?? 0), 'overtime_after_minutes' => self::hours($change['overtime_after'] ?? 0)]
            : ['absent_days' => !empty($change['absent_days']) ? 1.0 : 0.0, 'late_minutes' => self::minutes($change['late_minutes'] ?? 0), 'early_minutes' => self::minutes($change['early_minutes'] ?? 0)];
        if (!array_filter($values)) {
            throw new \DomainException(__('Write how much to take off.'));
        }

        $id = DB::tx(static function () use ($employeeId, $month, $date, $values, $reason, $user): int {
            $run = self::lock($employeeId, $month);
            [$from, $to] = month_bounds($month);
            $row = AttendanceEngine::compute($from, $to, ['employee_id' => $employeeId])[$employeeId];
            $now = AttendanceEngine::totals($row);
            // never more than there is left, so what the employee reads is what was really taken off
            if ($date === null) {
                $left = ['absent_days' => $now['absent'], 'overtime_days' => $now['overtime'],
                    'overtime_off_minutes' => $now['overtime_off'], 'overtime_after_minutes' => $now['overtime_after']];
            } else {
                $day = $row['days'][$date] ?? throw new \DomainException(__('Choose a day of this month.'));
                $off = $now['day_removed'][$date] ?? ['absent' => 0, 'late' => 0, 'early' => 0];
                $left = [
                    'absent_days' => $day['status'] === 'absent' ? min(1 - $off['absent'], $now['absent']) : 0,
                    'late_minutes' => $day['late'] - $off['late'], 'early_minutes' => $day['early'] - $off['early'],
                ];
            }
            foreach ($values as $field => $value) {
                if ($value > $left[$field]) {
                    $n = str_ends_with($field, '_minutes') ? ($left[$field] > 0 ? fmt_minutes((int) $left[$field]) : '0:00') : (string) $left[$field];
                    throw new \DomainException(match ($field) {
                        'absent_days' => __('Only :n absent days are left to take off.', [':n' => $n]),
                        'overtime_days' => __('Only :n overtime days are left to take off.', [':n' => $n]),
                        'overtime_off_minutes' => __('Only :n overtime hours on days off are left to take off.', [':n' => $n]),
                        'overtime_after_minutes' => __('Only :n overtime hours after the shift are left to take off.', [':n' => $n]),
                        'late_minutes' => __('Only :n of lateness is left to take off that day.', [':n' => $n]),
                        default => __('Only :n of early leave is left to take off that day.', [':n' => $n]),
                    });
                }
            }
            return self::save($employeeId, $month, $date, $values, $reason, $user, $run);
        });
        self::tell($id, 'attendance_adjusted', $user);
        return $id;
    }

    /** The deduction of one day as HR decides it, or a violation HR adds to a day; both in days of pay. */
    private static function deduct(int $employeeId, string $month, string $date, string $cut, string $penalty, string $kind, string $reason, array $user): int
    {
        $days = $penalty !== '' ? $penalty : $cut;
        if (!is_numeric($days) || (float) $days < 0 || (float) $days > 31) {
            throw new \DomainException(__('Choose how many days to deduct.'));
        }
        $days = round((float) $days, 2);
        if (!valid_date($date) || substr($date, 0, 7) !== $month || $date > today()) {
            throw new \DomainException(__('Choose a day of this month.'));
        }
        if ($penalty !== '' && ($days <= 0 || !isset(AttendancePolicy::VIOLATIONS[$kind]))) {
            throw new \DomainException(__('Choose the violation and how many days to deduct.'));
        }
        $id = DB::tx(static function () use ($employeeId, $month, $date, $penalty, $kind, $days, $reason, $user): int {
            $run = self::lock($employeeId, $month);
            [$from, $to] = month_bounds($month);
            $row = AttendanceEngine::compute($from, $to, ['employee_id' => $employeeId])[$employeeId];
            $day = $row['days'][$date];
            if ($day['status'] === 'not_hired') {
                throw new \DomainException(__('Choose a day of this month.'));
            }
            if ($penalty !== '') {
                return self::save($employeeId, $month, $date, ['penalty_days' => $days, 'penalty_kind' => $kind], $reason, $user, $run);
            }
            $now = AttendanceEngine::totals($row);
            $was = $now['day_removed'][$date] ?? ['absent' => 0, 'late' => 0, 'early' => 0, 'set' => null, 'penalty' => 0.0];
            $absent = $day['status'] === 'absent' && !$was['absent'];
            $current = $was['set'] ?? ($now['day_cuts'][$date] ?? 0) - $was['penalty'];
            if (!$absent && $was['set'] === null && $current <= 0 && !AttendancePolicy::minutes($day, AttendancePolicy::rules())) {
                throw new \DomainException(__('Nothing is deducted for that day.'));
            }
            if (($current > 0 || $was['set'] !== null) && abs($current - $days) < 0.005) {
                throw new \DomainException(__('That is already the deduction of this day: :days.', [':days' => day_part($days)]));
            }
            // an absence with nothing deducted is no absence: it leaves the month's count too
            return self::save($employeeId, $month, $date, $absent && $days == 0 ? ['absent_days' => 1] : ['cut_days' => $days], $reason, $user, $run);
        });
        self::tell($id, 'attendance_adjusted', $user);
        return $id;
    }

    private static function save(int $employeeId, string $month, ?string $date, array $values, string $reason, array $user, ?int $run): int
    {
        $id = DB::insert('attendance_adjustments', ['employee_id' => $employeeId, 'period' => $month, 'work_date' => $date] + $values
            + ['reason' => $reason, 'created_by' => $user['id'], 'created_at' => now()]);
        self::payslip($run, $month, $employeeId);
        return $id;
    }

    public static function cancel(int $id, array $user): void
    {
        $a = DB::one('SELECT * FROM attendance_adjustments WHERE id = ?', [$id]);
        if (!$a) {
            throw new \DomainException(__('This change was not found.'));
        }
        if (!self::mayAdjust($user, (int) $a['employee_id'])) {
            throw new \DomainException(__('You cannot adjust your own attendance. Someone else in HR or the admin does it.'));
        }
        $done = DB::tx(static function () use ($a, $user): bool {
            $run = self::lock((int) $a['employee_id'], $a['period']);
            $n = DB::update('attendance_adjustments', ['cancelled_by' => $user['id'], 'cancelled_at' => now()], 'id = ? AND cancelled_at IS NULL', [$a['id']]);
            if ($n) {
                self::payslip($run, $a['period'], (int) $a['employee_id']);
            }
            return (bool) $n;
        });
        if ($done) {
            self::tell($id, 'attendance_unadjusted', $user);
        }
    }

    /** One change in words: "2 days of absence · 2 days of overtime", "12 Dec 2026: 0:30 of lateness". */
    public static function text(array $a): string
    {
        $parts = array_filter([
            (float) $a['absent_days'] && !$a['work_date'] ? __('Absence: :days', [':days' => days_label((float) $a['absent_days'])]) : '',
            (float) $a['absent_days'] && $a['work_date'] ? __('The absence of :date', [':date' => fmt_date($a['work_date'])]) : '',
            (float) $a['overtime_days'] ? __('Overtime: :days', [':days' => days_label((float) $a['overtime_days'])]) : '',
            (int) ($a['overtime_off_minutes'] ?? 0) ? __('Overtime on days off: :time hours', [':time' => fmt_minutes((int) $a['overtime_off_minutes'])]) : '',
            (int) ($a['overtime_after_minutes'] ?? 0) ? __('Overtime after the shift: :time hours', [':time' => fmt_minutes((int) $a['overtime_after_minutes'])]) : '',
            (int) $a['late_minutes'] ? __('Lateness on :date: :time', [':date' => fmt_date($a['work_date']), ':time' => fmt_minutes((int) $a['late_minutes'])]) : '',
            (int) $a['early_minutes'] ? __('Early leave on :date: :time', [':date' => fmt_date($a['work_date']), ':time' => fmt_minutes((int) $a['early_minutes'])]) : '',
            ($a['cut_days'] ?? null) !== null ? __('The deduction of :date is now: :days', [':date' => fmt_date($a['work_date']), ':days' => day_part((float) $a['cut_days'])]) : '',
            (float) ($a['penalty_days'] ?? 0) ? __(':violation on :date: :days deducted', [':violation' => __(AttendancePolicy::VIOLATIONS[$a['penalty_kind']] ?? 'Other violation'),
                ':date' => fmt_date($a['work_date']), ':days' => day_part((float) $a['penalty_days'])]) : '',
        ]);
        return implode(' · ', $parts);
    }

    /** Two people changing the same month wait for each other; a month whose payroll left HR is refused. @return ?int its draft payroll */
    private static function lock(int $employeeId, string $month): ?int
    {
        if ($why = self::locked($month, true)) {
            throw new \DomainException($why);
        }
        if (!DB::val('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$employeeId])) {
            throw new \DomainException(__('Employee not found.'));
        }
        $run = DB::val('SELECT id FROM payroll_runs WHERE period = ?', [$month]);
        return $run ? (int) $run : null;
    }

    private static function payslip(?int $run, string $month, int $employeeId): void
    {
        if ($run !== null) {
            PayrollService::calculate($run, $month, $employeeId);
        }
    }

    private static function tell(int $id, string $kind, array $user): void
    {
        $a = DB::one('SELECT * FROM attendance_adjustments WHERE id = ?', [$id]);
        $data = array_intersect_key($a, array_flip(['period', 'work_date', 'absent_days', 'overtime_days', 'overtime_off_minutes', 'overtime_after_minutes', 'late_minutes', 'early_minutes', 'cut_days', 'penalty_days', 'penalty_kind', 'reason']));
        Notifier::employees([(int) $a['employee_id']], $kind, $data, '/me/attendance?month=' . $a['period']);
    }

    /** Days to take off, in whole or half days. */
    private static function days(mixed $value): float
    {
        $value = trim((string) $value) ?: '0';
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 31 || fmod((float) $value * 2, 1.0) !== 0.0) {
            throw new \DomainException(__('Write the days as a whole or half number, like 2 or 1.5.'));
        }
        return (float) $value;
    }

    /** Hours as "1:30" or 1.5. @return int minutes */
    private static function hours(mixed $value): int
    {
        $value = trim((string) $value) ?: '0';
        if (preg_match('/^(\d{1,3}):([0-5]\d)$/', $value, $m)) {
            return (int) $m[1] * 60 + (int) $m[2];
        }
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 744) {
            throw new \DomainException(__('Write the hours like 1:30 or 1.5.'));
        }
        return (int) round((float) $value * 60);
    }

    private static function minutes(mixed $value): int
    {
        $value = trim((string) $value) ?: '0';
        if (!ctype_digit($value) || (int) $value > 1440) {
            throw new \DomainException(__('Write the minutes as a whole number.'));
        }
        return (int) $value;
    }
}
