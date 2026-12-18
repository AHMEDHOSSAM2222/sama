<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;

final class LeaveService
{
    /** Working days between two dates (inclusive), skipping the employee's days off (their team's or shift's) and the holidays they get off. */
    public static function workingDays(int $employeeId, string $start, string $end): float
    {
        $emp = AttendanceEngine::employees(['employee_id' => $employeeId])[$employeeId] ?? null;
        if (!$emp || $end < $start) {
            return 0;
        }
        $holidays = AttendanceEngine::holidays($start, $end);
        $teamDays = AttendanceEngine::teamDays($start, $end);
        $days = 0;
        foreach (date_range($start, $end) as $d) {
            $plan = AttendanceEngine::dayPlan($emp, $d, $teamDays);
            if (!$plan['off'] && AttendanceEngine::holidayFor($holidays, $emp, $d, $plan) === null) {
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

    /**
     * One row per leave type. A type that counts from another one's balance (casual leave from the 21 days of annual
     * leave) has 'counts_from' set, and its remaining days are also capped by that balance; the type it counts from
     * has 'pool': the total of both (entitled, used, pending, remaining, the types' names).
     * @return list<array{type:array,entitled:?float,used:float,pending:float,remaining:?float,available_from:?string,locked:bool,counts_from:?array,pool:?array}>
     */
    public static function balances(int $employeeId, int $year): array
    {
        $hire = DB::val('SELECT hire_date FROM employees WHERE id = ?', [$employeeId]);
        return self::balancesFor([$employeeId => $hire], $year)[$employeeId];
    }

    /**
     * Days each employee was absent in the year up to today: working days with no punch, no leave and no mission,
     * as the attendance reports count them. Days before the first punch in the system are not counted: nobody
     * punched then because the system was not in use yet. @return array<int, int> employee id => days
     */
    public static function absences(array $employeeIds, int $year): array
    {
        $out = array_fill_keys(array_map('intval', $employeeIds), 0);
        $first = (string) DB::val('SELECT MIN(punch_time) FROM attendance_logs');
        if ($first === '') {
            return $out;
        }
        $from = max("$year-01-01", substr($first, 0, 10));
        $to = min(today(), "$year-12-31");
        if (!$out || $to < $from) {
            return $out;
        }
        foreach (AttendanceEngine::computeChunked($from, $to, ['employee_ids' => array_keys($out)], 100) as $row) {
            $id = (int) $row['employee']['id'];
            foreach ($row['days'] as $d) {
                if ($d['status'] === 'absent' && isset($out[$id])) {
                    $out[$id]++;
                }
            }
        }
        return $out;
    }

    /**
     * Balances of many employees with two queries in all (the balances page lists everyone).
     * @param array<int, ?string> $hireDates employee id => hire date
     * @return array<int, list<array>> employee id => what balances() returns
     */
    public static function balancesFor(array $hireDates, int $year): array
    {
        $types = DB::all('SELECT * FROM leave_types ORDER BY name');
        $usage = [];
        if ($hireDates) {
            $ids = array_keys($hireDates);
            $rows = DB::all(
                "SELECT employee_id, leave_type_id, status, SUM(days) AS days FROM leave_requests
                  WHERE employee_id IN (" . DB::in($ids) . ") AND start_date BETWEEN ? AND ? AND status IN ('approved','pending')
                  GROUP BY employee_id, leave_type_id, status",
                [...$ids, "$year-01-01", "$year-12-31"]
            );
            foreach ($rows as $r) {
                $usage[(int) $r['employee_id']][(int) $r['leave_type_id']][$r['status']] = (float) $r['days'];
            }
        }
        $today = today();
        $parents = self::sharedBalances($types);
        $byId = array_column($types, null, 'id');
        $out = [];
        foreach ($hireDates as $employeeId => $hire) {
            $pool = []; // type id => [used, pending] of that type and the types counting from it
            foreach ($types as $t) {
                $root = $parents[(int) $t['id']] ?? (int) $t['id'];
                $pool[$root][0] = ($pool[$root][0] ?? 0.0) + ($usage[$employeeId][(int) $t['id']]['approved'] ?? 0.0);
                $pool[$root][1] = ($pool[$root][1] ?? 0.0) + ($usage[$employeeId][(int) $t['id']]['pending'] ?? 0.0);
            }
            foreach ($types as $t) {
                $id = (int) $t['id'];
                $entitled = $t['days_per_year'] === null ? null : (float) $t['days_per_year'];
                $used = $usage[$employeeId][$id]['approved'] ?? 0.0;
                $pending = $usage[$employeeId][$id]['pending'] ?? 0.0;
                $from = self::availableFrom($hire, (int) $t['waiting_months']);
                $parent = $parents[$id] ?? null;
                $children = array_keys($parents, $id, true);
                if ($parent !== null) { // e.g. casual leave: its own days, and no more than the annual balance has left
                    $left = (float) $byId[$parent]['days_per_year'] - $pool[$parent][0] - $pool[$parent][1];
                    $remaining = $entitled === null ? $left : min($entitled - $used - $pending, $left);
                } elseif ($children) { // e.g. annual leave: the casual days come off it too
                    $remaining = $entitled - $pool[$id][0] - $pool[$id][1];
                } else {
                    $remaining = $entitled === null ? null : $entitled - $used - $pending;
                }
                $out[$employeeId][] = [
                    'type' => $t,
                    'entitled' => $entitled,
                    'used' => $used,
                    'pending' => $pending,
                    'remaining' => $remaining,
                    'available_from' => $from,
                    'locked' => $from !== null && $from > $today,
                    'counts_from' => $parent !== null ? $byId[$parent] : null,
                    'pool' => $children ? [
                        'names' => [$t['name'], ...array_map(static fn ($c) => $byId[$c]['name'], $children)],
                        'entitled' => $entitled, 'used' => $pool[$id][0], 'pending' => $pool[$id][1], 'remaining' => $remaining,
                    ] : null,
                ];
            }
        }
        return $out;
    }

    /**
     * Leave types that count from another type's balance: type id => the id of the type it counts from. Only a type
     * with a yearly number of days that counts from no other type can be counted from (casual → annual).
     * @param list<array> $types rows of leave_types
     * @return array<int, int>
     */
    public static function sharedBalances(array $types): array
    {
        $byId = array_column($types, null, 'id');
        $out = [];
        foreach ($types as $t) {
            $p = (int) ($t['counts_from_id'] ?? 0);
            if ($p && $p !== (int) $t['id'] && isset($byId[$p]) && $byId[$p]['days_per_year'] !== null && empty($byId[$p]['counts_from_id'])) {
                $out[(int) $t['id']] = $p;
            }
        }
        return $out;
    }

    /** @return list<array> the totals of shared balances in a list from balances() (e.g. annual + casual = 21) */
    public static function pools(array $balances): array
    {
        return array_values(array_filter(array_column($balances, 'pool')));
    }

    /**
     * Validates and creates a leave request. Pending requests go through the approval chain.
     *
     * @throws \DomainException with a user-facing message
     */
    /**
     * @param array{tmp:string,name:string,upload?:bool}|null $attachment photo / PDF sent with the request (e.g. a medical report)
     * @param bool $requireAttachment false when HR records a leave and may have the paper already
     */
    public static function create(int $employeeId, int $typeId, string $start, string $end, ?string $reason, string $status = 'pending', ?int $reviewer = null,
        ?array $attachment = null, bool $requireAttachment = true): int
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
        $file = $attachment !== null ? self::checkAttachment($attachment['tmp']) : null;
        if ($file === null && $type['requires_attachment'] && $requireAttachment) {
            throw new \DomainException(__(':type needs an attachment, such as a photo of the medical report.', [':type' => $type['name']]));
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
        foreach (self::balances($employeeId, (int) substr($start, 0, 4)) as $b) { // casual leave also checks the annual balance it counts from
            if ((int) $b['type']['id'] === $typeId && $b['remaining'] !== null && $days > $b['remaining']) {
                throw new \DomainException(__('Not enough :type balance (:left days left).', [
                    ':type' => $type['name'], ':left' => rtrim(rtrim(number_format(max(0, $b['remaining']), 1), '0'), '.'),
                ]));
            }
        }
        return DB::tx(static function () use ($employeeId, $typeId, $start, $end, $days, $reason, $status, $reviewer, $attachment, $file): int {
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
            if ($file !== null) {
                self::storeAttachment('leave', $id, $employeeId, $attachment, $file);
            }
            $status === 'approved'
                ? Workflow::approveDirectly('leave', $id, $employeeId, $reviewer)
                : Workflow::start('leave', $id, $employeeId);
            return $id;
        });
    }

    // ------------------------------------------------------------------ attachments of leaves (medical reports …) and missions

    /** @param string $type 'leave' or 'mission' */
    public static function attachmentDir(string $type = 'leave'): string
    {
        return rtrim((string) (App::config('storage_path') ?: BASE_PATH . '/storage'), '/\\') . ($type === 'mission' ? '/mission-attachments' : '/leave-attachments');
    }

    /** @param array $row a leave request or a mission */
    public static function attachmentPath(array $row, string $type = 'leave'): ?string
    {
        return $row['attachment'] ? self::attachmentDir($type) . '/' . (int) $row['employee_id'] . '/' . basename($row['attachment']) : null;
    }

    /** Who may open the attachment of a leave or mission: HR (the requests page), the employee, the request's approvers and the employee's managers. */
    public static function canViewAttachment(array $user, array $row, string $type = 'leave'): bool
    {
        $me = (int) ($user['employee_id'] ?? 0);
        return \App\Core\Auth::can('requests', $user)
            || ($me && $me === (int) $row['employee_id'])
            || ($me && DB::val('SELECT 1 FROM approval_steps WHERE request_type = ? AND request_id = ? AND approver_id = ?', [$type, $row['id'], $me]))
            || ($me && Team::isHead($me) && DB::val("SELECT 1 FROM approval_steps WHERE request_type = ? AND request_id = ? AND role = 'head' AND approver_id IS NULL", [$type, $row['id']]))
            || Team::canView($user, (int) $row['employee_id']);
    }

    public static function deleteAttachmentsFor(int $employeeId): void
    {
        foreach (['leave', 'mission'] as $type) {
            $dir = self::attachmentDir($type) . '/' . $employeeId;
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    /** @return array{0:string,1:string} extension and MIME type; throws when the file is empty, too large or not a PDF / JPG / PNG */
    public static function checkAttachment(string $tmp): array
    {
        $size = (int) @filesize($tmp);
        if ($size <= 0) {
            throw new \DomainException(__('Please choose a file.'));
        }
        if ($size > DocumentService::MAX_BYTES) {
            throw new \DomainException(__('The file is too large (maximum :n MB).', [':n' => DocumentService::MAX_BYTES / 1048576]));
        }
        [$ext, $mime] = DocumentService::detect($tmp);
        if ($ext === null) {
            throw new \DomainException(__('Only PDF, JPG and PNG files are allowed.'));
        }
        return [$ext, $mime];
    }

    /** Saves the checked file of a leave request or mission (inside the transaction that made it). */
    public static function storeAttachment(string $type, int $id, int $employeeId, array $attachment, array $file): void
    {
        [$ext, $mime] = $file;
        $dir = self::attachmentDir($type) . '/' . $employeeId;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \DomainException(__('Cannot save the file: the storage folder is not writable.'));
        }
        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        $ok = ($attachment['upload'] ?? true) ? move_uploaded_file($attachment['tmp'], "$dir/$stored") : copy($attachment['tmp'], "$dir/$stored");
        if (!$ok) {
            throw new \DomainException(__('Cannot save the file: the storage folder is not writable.'));
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) $attachment['name'])), 0, 255) ?: "attachment.$ext";
        DB::update($type === 'mission' ? 'missions' : 'leave_requests', ['attachment' => $stored, 'attachment_name' => $name, 'attachment_mime' => $mime], 'id = ?', [$id]);
    }
}
