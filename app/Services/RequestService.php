<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/** Permissions (إذن) and missions (مأمورية). */
final class RequestService
{
    public const PERMISSION_KINDS = [
        'late_arrival' => 'Late arrival',
        'early_leave'  => 'Early leave',
        'during_day'   => 'Out during the day',
    ];

    /**
     * @throws \DomainException
     */
    public static function createPermission(int $employeeId, string $date, string $from, string $to, string $kind, ?string $reason, bool $approved = false, ?int $userId = null): int
    {
        return DB::tx(static function () use ($employeeId, $date, $from, $to, $kind, $reason, $approved, $userId): int {
            // Serialize validation and insertion for this employee, including workflow steps.
            DB::one('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$employeeId]);
            if (!valid_date($date)) {
                throw new \DomainException(__('Please enter a valid date.'));
            }
            if (!self::validTime($from) || !self::validTime($to) || $to <= $from) {
                throw new \DomainException(__('Enter a start and an end time; the end must be after the start.'));
            }
            if (!isset(self::PERMISSION_KINDS[$kind])) {
                $kind = 'during_day';
            }
            $minutes = intdiv(wall_ts("$date $to:00") - wall_ts("$date $from:00"), 60);

            $each = Settings::float('permission_max_hours_each');
            if ($each > 0 && $minutes > $each * 60) {
                throw new \DomainException(__('A permission is :h hours at most.', [':h' => Settings::get('permission_max_hours_each')]));
            }

            $overlap = DB::val(
                "SELECT COUNT(*) FROM permission_requests WHERE employee_id = ? AND permission_date = ? AND status IN ('pending','approved')
                    AND from_time < ? AND to_time > ?",
                [$employeeId, $date, "$to:00", "$from:00"]
            );
            if ($overlap) {
                throw new \DomainException(__('This time overlaps another permission.'));
            }

            $month = substr($date, 0, 7);
            $used = DB::one(
                "SELECT COUNT(*) AS n, COALESCE(SUM(minutes), 0) AS minutes FROM permission_requests
                  WHERE employee_id = ? AND DATE_FORMAT(permission_date, '%Y-%m') = ? AND status IN ('pending','approved')",
                [$employeeId, $month]
            );
            $maxCount = Settings::int('permission_max_per_month');
            if ($maxCount > 0 && (int) $used['n'] + 1 > $maxCount) {
                throw new \DomainException(__('Monthly limit reached: :n permissions per month.', [':n' => $maxCount]));
            }
            $maxMinutes = (int) round(Settings::float('permission_max_hours_month') * 60);
            if ($maxMinutes > 0 && (int) $used['minutes'] + $minutes > $maxMinutes) {
                throw new \DomainException(__('Monthly limit reached: :h hours of permissions per month (:left left).', [
                    ':h' => Settings::get('permission_max_hours_month'), ':left' => fmt_used(max(0, $maxMinutes - (int) $used['minutes'])),
                ]));
            }

            $id = DB::insert('permission_requests', [
                'employee_id' => $employeeId,
                'permission_date' => $date,
                'from_time' => "$from:00",
                'to_time' => "$to:00",
                'minutes' => $minutes,
                'kind' => $kind,
                'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 500) : null,
                'status' => $approved ? 'approved' : 'pending',
                'created_by' => $userId,
            ]);
            $approved ? Workflow::approveDirectly('permission', $id, $employeeId, $userId) : Workflow::start('permission', $id, $employeeId);
            return $id;
        });
    }

    /**
     * Whole-day missions leave the times empty; a mission with times must be on one day.
     * $attachment is the photo / PDF of the mission; the employee's own request passes $requireAttachment (Settings → missions need an attachment).
     *
     * @param array{tmp:string,name:string,upload?:bool}|null $attachment
     * @throws \DomainException
     */
    public static function createMission(int $employeeId, string $start, string $end, ?string $from, ?string $to, string $destination, ?string $purpose, bool $approved = false, ?int $userId = null,
        ?array $attachment = null, bool $requireAttachment = false): int
    {
        return DB::tx(static function () use ($employeeId, $start, $end, $from, $to, $destination, $purpose, $approved, $userId, $attachment, $requireAttachment): int {
            // Serialize validation and insertion for this employee, including workflow steps.
            DB::one('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$employeeId]);
            if (!valid_date($start) || !valid_date($end) || $end < $start) {
                throw new \DomainException(__('Please enter valid dates (end on or after start).'));
            }
            $from = $from ?: null;
            $to = $to ?: null;
            if ($from !== null || $to !== null) {
                if (!self::validTime((string) $from) || !self::validTime((string) $to) || $to <= $from) {
                    throw new \DomainException(__('Enter a start and an end time; the end must be after the start.'));
                }
                if ($start !== $end) {
                    throw new \DomainException(__('A mission with times must be on a single day. Leave the times empty for whole days.'));
                }
            }
            if (trim($destination) === '') {
                throw new \DomainException(__('Please enter the destination.'));
            }
            if (count(date_range($start, $end)) > 60) {
                throw new \DomainException(__('A mission can be at most 60 days.'));
            }
            $overlap = DB::val(
                "SELECT COUNT(*) FROM missions WHERE employee_id = ? AND status IN ('pending','approved') AND start_date <= ? AND end_date >= ?",
                [$employeeId, $end, $start]
            );
            if ($overlap) {
                throw new \DomainException(__('This period overlaps another mission.'));
            }
            $max = self::missionLimit();
            for ($m = substr($start, 0, 7); $max > 0 && $m <= substr($end, 0, 7); $m = substr(add_days(month_bounds($m)[1], 1), 0, 7)) {
                $used = self::missionMinutes($employeeId, $m);
                if ($used + self::missionTime($employeeId, $m, $start, $end, $from, $to) > $max) {
                    throw new \DomainException(__('Monthly limit reached: :h hours of missions per month (:left left).', [
                        ':h' => Settings::get('mission_max_hours_month'), ':left' => fmt_used(max(0, $max - $used)),
                    ]));
                }
            }
            $file = $attachment !== null ? LeaveService::checkAttachment($attachment['tmp']) : null;
            if ($file === null && $requireAttachment && Settings::get('mission_requires_attachment') === '1') {
                throw new \DomainException(__('A mission needs an attachment: a photo of the mission (JPG, PNG or PDF).'));
            }
            $id = DB::insert('missions', [
                'employee_id' => $employeeId,
                'start_date' => $start,
                'end_date' => $end,
                'from_time' => $from !== null ? "$from:00" : null,
                'to_time' => $to !== null ? "$to:00" : null,
                'destination' => mb_substr(trim($destination), 0, 160),
                'purpose' => $purpose !== null && $purpose !== '' ? mb_substr($purpose, 0, 500) : null,
                'status' => $approved ? 'approved' : 'pending',
                'created_by' => $userId,
            ]);
            if ($file !== null) {
                LeaveService::storeAttachment('mission', $id, $employeeId, $attachment, $file);
            }
            $approved ? Workflow::approveDirectly('mission', $id, $employeeId, $userId) : Workflow::start('mission', $id, $employeeId);
            return $id;
        });
    }

    /** Minutes of missions an employee may have in a month (Settings); 0 = no limit. */
    public static function missionLimit(): int
    {
        return (int) round(Settings::float('mission_max_hours_month') * 60);
    }

    /** Minutes of an employee's missions in a month, waiting or approved. */
    public static function missionMinutes(int $employeeId, string $month): int
    {
        [$first, $last] = month_bounds($month);
        $total = 0;
        foreach (DB::all("SELECT * FROM missions WHERE employee_id = ? AND status IN ('pending','approved') AND start_date <= ? AND end_date >= ?", [$employeeId, $last, $first]) as $m) {
            $total += self::missionTime($employeeId, $month, $m['start_date'], $m['end_date'], $m['from_time'], $m['to_time']);
        }
        return $total;
    }

    /** The minutes of one mission that fall in a month: its times, or the employee's usual hours for each working day. */
    private static function missionTime(int $employeeId, string $month, string $start, string $end, ?string $from, ?string $to): int
    {
        if ($from !== null) {
            return intdiv(wall_ts("$start $to") - wall_ts("$start $from"), 60);
        }
        [$first, $last] = month_bounds($month);
        $days = LeaveService::workingDays($employeeId, max($start, $first), min($end, $last));
        return (int) round($days * (AttendanceEngine::employees(['employee_id' => $employeeId])[$employeeId]['shift']['minutes'] ?? 480));
    }

    /** Permission usage this month (for the request form). */
    public static function monthUsage(int $employeeId, string $month): array
    {
        $row = DB::one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(minutes), 0) AS minutes FROM permission_requests
              WHERE employee_id = ? AND DATE_FORMAT(permission_date, '%Y-%m') = ? AND status IN ('pending','approved')",
            [$employeeId, $month]
        );
        return [
            'count' => (int) $row['n'],
            'minutes' => (int) $row['minutes'],
            'max_count' => Settings::int('permission_max_per_month'),
            'max_minutes' => (int) round(Settings::float('permission_max_hours_month') * 60),
            'max_each' => (int) round(Settings::float('permission_max_hours_each') * 60),
        ];
    }

    private static function validTime(string $t): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
    }
}
