<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

/**
 * Complaints and private requests: a conversation between an employee and HR. Only the employee, the HR people with
 * the Complaints page, the system admin and the CEO can open one. Team leaders and managers cannot.
 */
final class Complaint
{
    public const KINDS = ['complaint' => 'Complaint', 'request' => 'Private request'];
    public const MAX_SUBJECT = 150;
    public const MAX_BODY = 5000;

    /** Who answers: HR logins with the Complaints page, and the system admin. */
    public static function handles(?array $user): bool
    {
        return $user !== null && in_array('complaints', Auth::permissions($user), true);
    }

    public static function isCeo(?array $user): bool
    {
        $ceo = (string) Settings::get('ceo_id');
        return $user !== null && $ceo !== '' && (string) ($user['employee_id'] ?? '') === $ceo;
    }

    /** Opens everyone's complaints: the HR people who answer them, and the CEO. */
    public static function seesAll(?array $user): bool
    {
        return self::handles($user) || self::isCeo($user);
    }

    /** The side a staff member writes for: the CEO, or HR. */
    public static function staffSide(array $user): string
    {
        return self::isCeo($user) ? 'ceo' : 'hr';
    }

    public static function find(int $id): ?array
    {
        return DB::one(
            'SELECT c.*, e.first_name, e.last_name, e.code, e.job_title, d.name AS department,
                    h.username AS handler_username, CONCAT(he.first_name, " ", he.last_name) AS handler_name
               FROM complaints c JOIN employees e ON e.id = c.employee_id LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN users h ON h.id = c.handler_id LEFT JOIN employees he ON he.id = h.employee_id
              WHERE c.id = ?',
            [$id]
        );
    }

    /** @return list<array> the conversation, oldest first, with the writer's name */
    public static function messages(int $complaintId): array
    {
        return DB::all(
            'SELECT m.*, u.username, CONCAT(e.first_name, " ", e.last_name) AS name FROM complaint_messages m
               LEFT JOIN users u ON u.id = m.user_id LEFT JOIN employees e ON e.id = u.employee_id
              WHERE m.complaint_id = ? ORDER BY m.id',
            [$complaintId]
        );
    }

    /** @return list<array> one employee's complaints, latest first */
    public static function forEmployee(int $employeeId): array
    {
        return DB::all('SELECT * FROM complaints WHERE employee_id = ? ORDER BY last_message_at DESC, id DESC', [$employeeId]);
    }

    /**
     * Starts a complaint or private request and tells HR, the admin and the CEO in the bell.
     * @throws \DomainException with a message for the employee
     */
    public static function open(array $user, string $kind, string $subject, string $body): int
    {
        if (self::seesAll($user)) {
            throw new \DomainException(__('HR, the admin and the CEO receive complaints and private requests; they do not send them.'));
        }
        if (!isset(self::KINDS[$kind])) {
            throw new \DomainException(__('Choose complaint or private request.'));
        }
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT) {
            throw new \DomainException(__('Write a subject (up to :n characters).', [':n' => self::MAX_SUBJECT]));
        }
        $body = self::body($body);
        $now = now();
        $employeeId = (int) $user['employee_id'];
        $id = DB::tx(static function () use ($employeeId, $kind, $subject, $body, $user, $now): int {
            $id = DB::insert('complaints', [
                'employee_id' => $employeeId, 'kind' => $kind, 'subject' => $subject, 'status' => 'open',
                'hr_unread' => 1, 'employee_unread' => 0, 'last_message_at' => $now, 'created_at' => $now,
            ]);
            DB::insert('complaint_messages', ['complaint_id' => $id, 'user_id' => $user['id'], 'side' => 'employee', 'body' => $body, 'created_at' => $now]);
            return $id;
        });
        $emp = DB::one('SELECT first_name, last_name FROM employees WHERE id = ?', [$employeeId]) ?? [];
        Notifier::users(self::staff($employeeId, true), 'complaint_new',
            ['kind' => $kind, 'subject' => $subject, 'name' => full_name($emp)], '/complaints/' . $id);
        return $id;
    }

    /**
     * Adds a message. $side is 'employee' (My complaints) or 'hr' / 'ceo'. The employee writing again reopens a closed one.
     * @throws \DomainException
     */
    public static function reply(array $complaint, array $user, string $side, string $body): void
    {
        $body = self::body($body);
        $now = now();
        $id = (int) $complaint['id'];
        DB::insert('complaint_messages', ['complaint_id' => $id, 'user_id' => $user['id'], 'side' => $side, 'body' => $body, 'created_at' => $now]);
        if ($side === 'employee') {
            DB::update('complaints', ['hr_unread' => 1, 'last_message_at' => $now, 'status' => 'open', 'closed_at' => null, 'closed_by' => null], 'id = ?', [$id]);
            // the HR person who answers it, or everyone in HR until someone does
            $to = $complaint['handler_id'] && DB::val('SELECT active FROM users WHERE id = ?', [$complaint['handler_id']])
                ? [(int) $complaint['handler_id']] : self::staff((int) $complaint['employee_id'], false);
            Notifier::users($to, 'complaint_message',
                ['subject' => $complaint['subject'], 'name' => full_name($complaint)], '/complaints/' . $id);
            return;
        }
        $set = ['employee_unread' => 1, 'last_message_at' => $now];
        if ($side === 'hr' && !$complaint['handler_id']) {
            $set['handler_id'] = $user['id'];
        }
        DB::update('complaints', $set, 'id = ?', [$id]);
        Notifier::users(self::logins((int) $complaint['employee_id']), 'complaint_reply',
            ['subject' => $complaint['subject'], 'side' => $side], '/me/complaints/' . $id);
    }

    public static function close(array $complaint, array $user): void
    {
        if ($complaint['status'] === 'closed') {
            return;
        }
        DB::update('complaints', ['status' => 'closed', 'closed_at' => now(), 'closed_by' => $user['id'], 'employee_unread' => 1, 'hr_unread' => 0], 'id = ?', [$complaint['id']]);
        Notifier::users(self::logins((int) $complaint['employee_id']), 'complaint_closed', ['subject' => $complaint['subject']], '/me/complaints/' . (int) $complaint['id']);
    }

    public static function reopen(array $complaint): void
    {
        DB::update('complaints', ['status' => 'open', 'closed_at' => null, 'closed_by' => null], 'id = ?', [$complaint['id']]);
    }

    /** The viewer has read the conversation: its "new" mark and its bell notices go. */
    public static function seen(array $complaint, array $user, string $side): void
    {
        $id = (int) $complaint['id'];
        if ($side === 'employee' && $complaint['employee_unread']) {
            DB::update('complaints', ['employee_unread' => 0], 'id = ?', [$id]);
        } elseif ($side !== 'employee' && $complaint['hr_unread'] && self::handles($user)) { // the CEO reading it leaves it new for HR
            DB::update('complaints', ['hr_unread' => 0], 'id = ?', [$id]);
        }
        DB::run('UPDATE notifications SET read_at = ? WHERE user_id = ? AND url = ? AND read_at IS NULL',
            [now(), $user['id'], ($side === 'employee' ? '/me/complaints/' : '/complaints/') . $id]);
    }

    /** Open complaints with something new from the employee (the HR menu badge). */
    public static function unreadForHr(): int
    {
        return (int) DB::val("SELECT COUNT(*) FROM complaints WHERE hr_unread = 1 AND status = 'open'");
    }

    public static function unreadForEmployee(int $employeeId): int
    {
        return (int) DB::val('SELECT COUNT(*) FROM complaints WHERE employee_id = ? AND employee_unread = 1', [$employeeId]);
    }

    /** @return list<int> logins of the HR people and admins who answer complaints (and the CEO's), never the employee's own */
    private static function staff(int $employeeId, bool $withCeo): array
    {
        $ids = [];
        $rows = DB::all("SELECT * FROM users WHERE active = 1 AND (employee_id IS NULL OR employee_id <> ?)
                          AND (role = 'admin' OR (role = 'hr' AND permissions IS NULL) OR permissions LIKE '%complaints%' OR employee_id = ?)",
            [$employeeId, (int) Settings::get('ceo_id')]);
        foreach ($rows as $u) {
            if (self::handles($u) || ($withCeo && self::isCeo($u))) {
                $ids[] = (int) $u['id'];
            }
        }
        return $ids;
    }

    /** @return list<int> the employee's login */
    private static function logins(int $employeeId): array
    {
        return array_map('intval', array_column(DB::all('SELECT id FROM users WHERE active = 1 AND employee_id = ?', [$employeeId]), 'id'));
    }

    private static function body(string $body): string
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new \DomainException(__('Write a message (up to :n characters).', [':n' => self::MAX_BODY]));
        }
        return $body;
    }
}
