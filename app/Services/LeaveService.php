<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;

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

    /**
     * The leave year a date falls in. Each employee has their own: it starts on the day they were hired and on every
     * anniversary of it, and brings a new balance. Without a hire date it is the calendar year (number 0).
     * @return array{from:string,to:string,number:int} number 1 = the first year of service, which may have fewer days
     */
    public static function leaveYear(?string $hireDate, string $on): array
    {
        if (!$hireDate) {
            $year = substr($on, 0, 4);
            return ['from' => "$year-01-01", 'to' => "$year-12-31", 'number' => 0];
        }
        $hire = new \DateTimeImmutable($hireDate);
        $start = static fn (int $n): string => $hire->modify("+$n years")->format('Y-m-d');
        $n = max(0, (int) substr($on, 0, 4) - (int) $hire->format('Y'));
        if ($n > 0 && $start($n) > $on) {
            $n--;
        }
        return ['from' => $start($n), 'to' => add_days($start($n + 1), -1), 'number' => $n + 1];
    }

    /** The date that stands for a year in a report: today, or the last day of another year. */
    public static function yearDate(int $year): string
    {
        return $year === (int) substr(today(), 0, 4) ? today() : sprintf('%04d-12-31', $year);
    }

    /**
     * Why an employee has the leave of long service (30 days) on a date: 'service' = completed the years of service,
     * 'age' = reached the age, null = neither. HR sets both numbers (0 = not used).
     * @param array $year leaveYear() of that date
     */
    public static function senior(array $year, ?string $birthDate, string $on): ?string
    {
        $years = (int) Settings::get('leave_senior_years');
        if ($years > 0 && $year['number'] > $years) { // the 11th leave year starts when 10 years are completed
            return 'service';
        }
        $age = (int) Settings::get('leave_senior_age');
        return $age > 0 && $birthDate && (new \DateTimeImmutable($birthDate))->modify("+$age years")->format('Y-m-d') <= $on ? 'age' : null;
    }

    /** Days a leave type gives in a leave year (null = unlimited). @param array $type row of leave_types @param array $year 'year' of balances() */
    public static function entitlement(array $type, array $year): ?float
    {
        if ($type['days_per_year'] === null) {
            return null;
        }
        $special = $year['senior'] ? $type['senior_days'] : ($year['number'] === 1 ? $type['first_year_days'] : null);
        return (float) ($special ?? $type['days_per_year']);
    }

    /** Working days of a request in each leave year it touches. @return array<string,float> first day of the leave year => days */
    private static function daysByLeaveYear(int $employeeId, ?string $hireDate, string $start, string $end): array
    {
        $parts = [];
        for ($from = $start; $from <= $end; $from = add_days($year['to'], 1)) {
            $year = self::leaveYear($hireDate, $from);
            $parts[$year['from']] = self::workingDays($employeeId, $from, min($end, $year['to']));
        }
        return $parts;
    }

    /** Days of a stored request that belong to one leave year. */
    private static function daysWithin(array $request, array $year): float
    {
        if ($request['start_date'] >= $year['from'] && $request['end_date'] <= $year['to']) {
            return (float) $request['days'];
        }
        // It goes over into another leave year: what was saved with it, else worked out from the calendar. Requests from
        // before leave years started on the hire date were saved by calendar year.
        $saved = $request['days_by_year'] !== null ? json_decode($request['days_by_year'], true, 512, JSON_THROW_ON_ERROR) : [];
        $calendar = str_ends_with($year['from'], '-01-01') ? (int) substr($year['from'], 0, 4) : -1;
        return (float) ($saved[$year['from']] ?? $saved[$calendar]
            ?? self::workingDays((int) $request['employee_id'], max($request['start_date'], $year['from']), min($request['end_date'], $year['to'])));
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
     * The balances of the leave year that $on falls in: one row per leave type, each with its own days. Types that share a total balance (annual 14 + casual 7 = 21):
     * the part has 'counts_from' (the first type of the total), and that first type has 'pool': the total of all its
     * parts (ids, names, entitled, used, pending, remaining). 'year' is the leave year.
     * @return list<array{type:array,year:array,entitled:?float,used:float,pending:float,remaining:?float,available_from:?string,locked:bool,counts_from:?array,pool:?array}>
     */
    public static function balances(int $employeeId, string $on): array
    {
        $hire = DB::val('SELECT hire_date FROM employees WHERE id = ?', [$employeeId]);
        return self::balancesFor([$employeeId => $hire], $on)[$employeeId];
    }

    /**
     * Days each employee was absent in the year up to today: working days with no punch, no leave and no mission,
     * as the attendance reports count them (without the absences HR took off). Days before the first punch in the system are not counted: nobody
     * punched then because the system was not in use yet. @return array<int, int|float> employee id => days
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
            $months = [];
            foreach ($row['days'] as $date => $d) {
                $months[substr($date, 0, 7)][$date] = $d;
            }
            foreach (isset($out[$id]) ? $months : [] as $month => $days) { // HR's changes belong to one month each
                $out[$id] += AttendanceEngine::totals(['days' => $days, 'adjustments' => array_filter($row['adjustments'], static fn ($a) => $a['period'] === $month)])['absent'];
            }
        }
        return $out;
    }

    /**
     * Balances of many employees with three queries in all (the balances page lists everyone).
     * @param array<int, ?string> $hireDates employee id => hire date
     * @param string|array<int, string> $on one date for all, or employee id => date
     * @return array<int, list<array>> employee id => what balances() returns
     */
    public static function balancesFor(array $hireDates, string|array $on): array
    {
        $years = [];
        $people = $hireDates ? array_column(DB::all('SELECT id, birth_date, national_id FROM employees WHERE id IN (' . DB::in(array_keys($hireDates)) . ')', array_keys($hireDates)), null, 'id') : [];
        foreach ($hireDates as $id => $hire) {
            $date = is_array($on) ? $on[$id] : $on;
            $year = self::leaveYear($hire ?: null, $date);
            $years[$id] = $year + ['senior' => self::senior($year, isset($people[$id]) ? birth_date($people[$id]) : null, $date)];
        }
        $types = DB::all('SELECT * FROM leave_types ORDER BY name');
        $usage = [];
        if ($hireDates) {
            $ids = array_keys($hireDates);
            $rows = DB::all(
                "SELECT employee_id, leave_type_id, status, start_date, end_date, days, days_by_year FROM leave_requests
                  WHERE employee_id IN (" . DB::in($ids) . ") AND start_date <= ? AND end_date >= ? AND status IN ('approved','pending')",
                [...$ids, max(array_column($years, 'to')), min(array_column($years, 'from'))]
            );
            foreach ($rows as $r) {
                $id = (int) $r['employee_id'];
                if ($r['start_date'] > $years[$id]['to'] || $r['end_date'] < $years[$id]['from']) {
                    continue; // another leave year of this employee
                }
                $type = (int) $r['leave_type_id'];
                $status = $r['status'];
                $usage[$id][$type][$status] = ($usage[$id][$type][$status] ?? 0) + self::daysWithin($r, $years[$id]);
            }
        }
        $today = today();
        $parents = self::sharedBalances($types);
        $byId = array_column($types, null, 'id');
        $out = [];
        foreach ($hireDates as $employeeId => $hire) {
            $rows = [];
            foreach ($types as $t) {
                $id = (int) $t['id'];
                $entitled = self::entitlement($t, $years[$employeeId]);
                $used = $usage[$employeeId][$id]['approved'] ?? 0.0;
                $pending = $usage[$employeeId][$id]['pending'] ?? 0.0;
                $from = self::availableFrom($hire, (int) $t['waiting_months']);
                $rows[$id] = [
                    'type' => $t,
                    'year' => $years[$employeeId],
                    'entitled' => $entitled,
                    'used' => $used,
                    'pending' => $pending,
                    'remaining' => $entitled === null ? null : $entitled - $used - $pending,
                    'available_from' => $from,
                    'locked' => $from !== null && $from > $today,
                    'counts_from' => isset($parents[$id]) ? $byId[$parents[$id]] : null,
                    'pool' => null,
                ];
            }
            foreach (array_unique($parents) as $first) { // the total balance: annual 14 + casual 7 = 21
                $parts = [$first, ...array_keys($parents, $first, true)];
                $sum = static fn (string $key): float => (float) array_sum(array_map(static fn (int $i) => $rows[$i][$key], $parts));
                $rows[$first]['pool'] = [
                    'ids' => $parts,
                    'names' => array_map(static fn (int $i) => $byId[$i]['name'], $parts),
                    'entitled' => $sum('entitled'), 'used' => $sum('used'), 'pending' => $sum('pending'), 'remaining' => $sum('remaining'),
                ];
            }
            $out[$employeeId] = array_values($rows);
        }
        return $out;
    }

    /**
     * Leave types that are part of another type's total balance: type id => the id of that type (casual → annual).
     * Both need a yearly number of days, and the first type of a total is part of no other (one level only).
     * @param list<array> $types rows of leave_types
     * @return array<int, int>
     */
    public static function sharedBalances(array $types): array
    {
        $byId = array_column($types, null, 'id');
        $out = [];
        foreach ($types as $t) {
            $p = (int) ($t['counts_from_id'] ?? 0);
            if ($p && $p !== (int) $t['id'] && $t['days_per_year'] !== null && isset($byId[$p]) && $byId[$p]['days_per_year'] !== null
                && empty($byId[$p]['counts_from_id'])) {
                $out[(int) $t['id']] = $p;
            }
        }
        return $out;
    }

    /** @return list<array> the totals of shared balances in a list from balances() (e.g. annual 14 + casual 7 = 21) */
    public static function pools(array $balances): array
    {
        return array_values(array_filter(array_column($balances, 'pool')));
    }

    /**
     * A list from balances() in the order it is shown: each total balance first, then its parts, then the other types
     * (Total balance 21 · Annual 14 · Casual 7 · Sick · Unpaid).
     * @return list<array{pool:?array, balance:?array, part:bool}>
     */
    public static function display(array $balances): array
    {
        $byId = array_column(array_map(static fn ($b) => ['id' => (int) $b['type']['id'], 'b' => $b], $balances), 'b', 'id');
        $out = [];
        $shown = [];
        foreach (self::pools($balances) as $p) {
            $out[] = ['pool' => $p, 'balance' => null, 'part' => false];
            foreach ($p['ids'] as $id) {
                $out[] = ['pool' => null, 'balance' => $byId[$id], 'part' => true];
                $shown[$id] = true;
            }
        }
        foreach ($balances as $b) {
            if (!isset($shown[(int) $b['type']['id']])) {
                $out[] = ['pool' => null, 'balance' => $b, 'part' => false];
            }
        }
        return $out;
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
        return DB::tx(static function () use ($employeeId, $typeId, $start, $end, $reason, $status, $reviewer, $attachment, $requireAttachment): int {
            // Serialize validation and insertion for this employee, including workflow steps.
            DB::one('SELECT id FROM employees WHERE id = ? FOR UPDATE', [$employeeId]);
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
            $parts = self::daysByLeaveYear($employeeId, $hire ?: null, $start, $end);
            $days = array_sum($parts);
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
            foreach (array_filter($parts) as $yearStart => $charged) {
                foreach (self::balances($employeeId, max($yearStart, $start)) as $b) {
                    if ((int) $b['type']['id'] === $typeId && $b['remaining'] !== null && $charged > $b['remaining']) {
                        throw new \DomainException(__('Not enough :type balance (:left days left).', [
                            ':type' => $type['name'], ':left' => rtrim(rtrim(number_format(max(0, $b['remaining']), 1), '0'), '.'),
                        ]));
                    }
                }
            }
            $id = DB::insert('leave_requests', [
                'employee_id'   => $employeeId,
                'leave_type_id' => $typeId,
                'start_date'    => $start,
                'end_date'      => $end,
                'days'          => $days,
                'days_by_year'  => count($parts) > 1 ? json_encode($parts, JSON_THROW_ON_ERROR) : null,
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
            || \App\Core\Auth::can('leaves_view', $user) // the CEO sees the leaves and missions with their papers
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
