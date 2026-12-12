<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

/**
 * The kinds of email the system sends, and for each one (Settings → Emails: when and to whom):
 *   - how it goes out: automatically, after HR approves it, or not at all;
 *   - when: as soon as it happens, or at a time of day (attendance emails: the time they are worked out and sent);
 *   - to whom: the employee, their team leader (one list for the team), HR (one list for everyone).
 * Emails are stored in email_queue: an email waiting for HR is "held" until someone with the Settings page sends or
 * drops it; one with a time waits for it in send_after.
 */
final class EmailTypes
{
    public const MODES = ['auto', 'approve', 'off'];

    /**
     * type => [label, what it says, who can get it, daily (worked out at its time about the day / month before),
     * whether HR can be asked to approve it first, default time]
     */
    public const TYPES = [
        'payslip'  => ['Payslip ready', 'When payroll is approved: days worked and days deducted (no amounts).', ['employee', 'hr'], false, true, ''],
        'absent'   => ['Absence', 'Absent the day before (no punch, no leave or mission).', ['employee', 'team_leader', 'hr'], true, true, '08:00'],
        'late'     => ['Lateness', 'Late the day before: shift start, check-in and minutes late.', ['employee', 'team_leader', 'hr'], true, true, '08:00'],
        'monthly'  => ['Monthly attendance', 'Last month\'s attendance summary, on the 1st of the month.', ['employee', 'team_leader', 'hr'], true, true, '08:00'],
        'decision' => ['Request decided', 'Their leave, permission or mission was approved or rejected.', ['employee'], false, true, ''],
        'team_day' => ['Team hours changed', 'Their team works or is off on a special day.', ['employee'], false, true, ''],
        'approval' => ['Request waiting for approval', 'A request reached someone who approves it (team leader, head of collection, manager, HR, CEO).', ['approver'], false, false, ''],
    ];

    public const RECIPIENTS = [
        'employee' => 'The employee',
        'team_leader' => 'Their team leader (one list for the team)',
        'hr' => 'HR (one list for everyone)',
        'approver' => 'The person who approves it',
    ];

    /** auto | approve | off (off also when nobody is ticked to get it). */
    public static function mode(string $type): string
    {
        $mode = (string) Settings::get("mail_{$type}_mode", 'auto');
        if (!in_array($mode, self::MODES, true) || ($mode === 'approve' && !self::TYPES[$type][4])) {
            $mode = 'auto';
        }
        return self::to($type) ? $mode : 'off';
    }

    /** "HH:MM", or '' = as soon as it happens (daily types always have a time). */
    public static function time(string $type): string
    {
        $time = (string) Settings::get("mail_{$type}_time", self::TYPES[$type][5]);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $time = '';
        }
        return $time === '' && self::TYPES[$type][3] ? self::TYPES[$type][5] : $time;
    }

    /** @return list<string> who gets it */
    public static function to(string $type): array
    {
        $allowed = self::TYPES[$type][2];
        if ($allowed === ['approver']) {
            return $allowed;
        }
        $chosen = explode(',', (string) Settings::get("mail_{$type}_to", 'employee'));
        return array_values(array_intersect($allowed, $chosen));
    }

    /** Whether this type goes to this kind of recipient (and email is set up). */
    public static function sends(string $type, string $recipient): bool
    {
        return Mailer::enabled() && self::mode($type) !== 'off' && in_array($recipient, self::to($type), true);
    }

    /**
     * When an email of this type may leave: null = now. A type with a time waits for the next one (a daily type is
     * worked out at its time, so it leaves at once).
     */
    public static function sendAfter(string $type, ?int $now = null): ?string
    {
        $time = self::time($type);
        if ($time === '' || self::TYPES[$type][3]) {
            return null;
        }
        $now ??= time();
        $at = strtotime(date('Y-m-d', $now) . ' ' . $time . ':00');
        if ($at <= $now) {
            $at = strtotime(date('Y-m-d', $now) . ' ' . $time . ':00 +1 day');
        }
        return date('Y-m-d H:i:s', $at);
    }

    /** The time of a daily type has come today. */
    public static function timeHasCome(string $type, int $now): bool
    {
        return date('H:i', $now) >= self::time($type);
    }

    /** Saves the form of Settings → Emails: when and to whom. */
    public static function save(array $input): void
    {
        foreach (self::TYPES as $type => $t) {
            $mode = (string) ($input['mode'][$type] ?? 'auto');
            Settings::set("mail_{$type}_mode", in_array($mode, self::MODES, true) && ($mode !== 'approve' || $t[4]) ? $mode : 'auto');
            $time = (string) ($input['time'][$type] ?? '');
            Settings::set("mail_{$type}_time", preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : ($t[3] ? $t[5] : ''));
            if ($t[2] !== ['approver']) {
                $to = array_intersect($t[2], array_map('strval', (array) ($input['to'][$type] ?? [])));
                Settings::set("mail_{$type}_to", implode(',', $to));
            }
        }
    }

    /** HR's addresses (Settings → Email: HR notification emails, else the emails of the people with the Leaves page). @return array<string,string> email => name */
    public static function hrEmails(): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) Settings::get('hr_notify_emails')) as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[strtolower($email)] = 'HR';
            }
        }
        if ($out) {
            return $out;
        }
        $ids = array_values(array_filter(array_column(Auth::usersWith('requests'), 'employee_id')));
        $rows = $ids ? DB::all("SELECT first_name, last_name, email FROM employees WHERE id IN (" . DB::in($ids) . ") AND email IS NOT NULL AND email <> ''", $ids) : [];
        foreach ($rows as $r) {
            if (filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
                $out[strtolower($r['email'])] = full_name($r);
            }
        }
        return $out;
    }

    /**
     * Each employee's team leader who has an email (not themselves). @param list<int> $employeeIds
     * @return array<int, array{email:string,name:string,employees:list<int>}> by team leader id
     */
    public static function teamLeaders(array $employeeIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $employeeIds))), 500) as $chunk) {
            $rows = DB::all(
                'SELECT e.id, l.id AS leader_id, l.first_name, l.last_name, l.email
                   FROM employees e ' . Team::JOINS . '
                   JOIN employees l ON l.id = ' . Team::LEADER . "
                  WHERE e.id IN (" . DB::in($chunk) . ") AND l.id <> e.id AND l.status = 'active' AND l.email IS NOT NULL AND l.email <> ''",
                $chunk
            );
            foreach ($rows as $r) {
                if (filter_var((string) $r['email'], FILTER_VALIDATE_EMAIL)) {
                    $out[(int) $r['leader_id']] ??= ['email' => (string) $r['email'], 'name' => full_name($r), 'employees' => []];
                    $out[(int) $r['leader_id']]['employees'][] = (int) $r['id'];
                }
            }
        }
        return $out;
    }

    /**
     * Emails waiting for HR, by type and day. @return list<array{type:string,day:string,emails:list<array>}>
     */
    public static function held(): array
    {
        $groups = [];
        foreach (DB::all("SELECT id, kind, to_email, to_name, subject, created_at FROM email_queue WHERE status = 'held' ORDER BY kind, created_at, id") as $row) {
            $key = $row['kind'] . '|' . substr($row['created_at'], 0, 10);
            $groups[$key] ??= ['type' => (string) $row['kind'], 'day' => substr($row['created_at'], 0, 10), 'emails' => []];
            $groups[$key]['emails'][] = $row;
        }
        return array_values($groups);
    }

    /**
     * HR sends or drops emails that wait for approval. Sent ones leave at their type's time (now if none, or for the
     * attendance emails). @param list<int> $ids @return int how many
     */
    public static function decide(array $ids, bool $send, int $userId): int
    {
        $n = 0;
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
            foreach (DB::all("SELECT id, kind FROM email_queue WHERE status = 'held' AND id IN (" . DB::in($chunk) . ')', $chunk) as $row) {
                $type = isset(self::TYPES[$row['kind']]) ? (string) $row['kind'] : null;
                $n += DB::update('email_queue', [
                    'status' => $send ? 'pending' : 'discarded',
                    'send_after' => $send && $type ? self::sendAfter($type) : null,
                    'decided_by' => $userId,
                    'decided_at' => now(),
                ], "id = ? AND status = 'held'", [$row['id']]);
            }
        }
        if ($send && $n) {
            Mailer::scheduled();
        }
        return $n;
    }

    /** Tells the people with the Settings page that emails of this type wait for them (once a day per type, until read). */
    public static function announceHeld(string $type): void
    {
        foreach (Auth::usersWith('settings') as $u) {
            $already = DB::val(
                "SELECT 1 FROM notifications WHERE user_id = ? AND kind = 'emails_held' AND read_at IS NULL AND created_at >= ? AND data LIKE ? LIMIT 1",
                [$u['id'], date('Y-m-d 00:00:00'), '%"type":"' . $type . '"%']
            );
            if (!$already) {
                DB::insert('notifications', [
                    'user_id' => $u['id'], 'kind' => 'emails_held', 'request_type' => null, 'request_id' => null,
                    'data' => json_encode(['type' => $type], JSON_UNESCAPED_UNICODE), 'url' => '/settings/emails', 'created_at' => now(),
                ]);
            }
        }
    }
}
