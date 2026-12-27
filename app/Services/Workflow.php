<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

/**
 * Approval chain for leaves, permissions and missions.
 * Collectors (employees in a team, and team leaders):
 *   1. the employee's team leader
 *   2. the head of collection of the employee's team; for a team with none, the administrative manager
 *      (department manager, or the company-wide one from Settings)
 *   3. HR
 * Core staff (no team: Legal, Accounts, HR, Head Collection, IT…) and heads of collection: HR, who decides; the CEO
 * is told and sees them on the Approvals page, but does not approve. A team leader set on the employee themself still
 * comes first.
 * Steps that don't apply (nobody set, the person left the company, approver is the requester, step disabled in
 * Settings) are left out, and nobody approves the same request twice. When the administrative manager in Settings
 * is "heads of collection", the manager step can be approved by any of them (whoever acts first).
 * Each request keeps its own steps, so everyone can see exactly where it is waiting.
 */
final class Workflow
{
    public const TABLES = ['leave' => 'leave_requests', 'permission' => 'permission_requests', 'mission' => 'missions'];
    public const ROLES = ['team_leader' => 'Team leader', 'head' => 'Head of collection', 'manager' => 'Administrative manager', 'hr' => 'HR', 'ceo' => 'CEO'];
    /** Value of the admin_manager_id setting meaning "any head of collection"; such a step is role head without an approver. */
    public const ANY_HEAD = 'heads';

    /** Creates the approval steps for a new pending request. */
    public static function start(string $type, int $requestId, int $employeeId): void
    {
        self::table($type);
        foreach (self::chain($employeeId) as $i => [$role, $approver]) {
            DB::insert('approval_steps', [
                'request_type' => $type,
                'request_id'   => $requestId,
                'employee_id'  => $employeeId,
                'step_order'   => $i + 1,
                'role'         => $role,
                'approver_id'  => $approver,
                'status'       => $i === 0 ? 'pending' : 'waiting',
            ]);
        }
        Notifier::stepPending($type, $requestId);
        if ($ceo = self::informedCeo($employeeId)) {
            Notifier::ceoInformed($type, $requestId, $ceo);
        }
    }

    /**
     * Who approves this employee's requests, in order.
     * @return list<array{0:string,1:?int}> [role, approver employee id (null for HR, and for "any head of collection")]
     */
    public static function chain(int $employeeId): array
    {
        $emp = DB::one(
            'SELECT e.id, e.team_id, e.team_leader_id AS own_leader, ' . Team::LEADER . ' AS team_leader_id, ' . Team::HEAD . ' AS head_id, d.manager_id,
                    EXISTS(SELECT 1 FROM teams lt WHERE lt.team_leader_id = e.id) AS leads
               FROM employees e ' . Team::JOINS . ' WHERE e.id = ?',
            [$employeeId]
        ); // the employee's own team leader, otherwise their team's (e.g. CIB "Active" or a team inside it), otherwise the department's
        // Only people still at the company approve: a team leader or head who left is skipped until a new one is chosen.
        $active = self::active([$emp['team_leader_id'] ?? 0, $emp['head_id'] ?? 0, $emp['manager_id'] ?? 0, $emp['own_leader'] ?? 0,
            Settings::get('admin_manager_id')]);
        $id = static fn ($v) => in_array((int) $v, $active, true) ? (int) $v : 0;
        $heads = Team::headIds();
        $top = static function (array $chain): array { // HR decides (core staff and heads of collection); the CEO is only told
            if (Settings::bool('approval_hr') || !$chain) {
                $chain[] = ['hr', null];
            }
            return $chain;
        };
        if (in_array($employeeId, $heads, true)) {
            return $top([]); // a head of collection's own requests: HR, never through the other head
        }
        if (!$emp['team_id'] && !$emp['leads']) { // core staff: straight to HR
            $own = $id($emp['own_leader']);
            return $top(Settings::bool('approval_team_leader') && $own && $own !== $employeeId ? [['team_leader', $own]] : []);
        }
        $chain = [];
        $teamLeader = $id($emp['team_leader_id']);
        if (Settings::bool('approval_team_leader') && $teamLeader && $teamLeader !== $employeeId) {
            $chain[] = ['team_leader', $teamLeader];
        }
        $head = $id($emp['head_id']);
        if (Settings::bool('approval_head') && $head && $head !== $employeeId) { // the team's head of collection takes the administrative manager's place
            if ($head !== $teamLeader) {
                $chain[] = ['head', $head];
            }
        } elseif (!$id($emp['manager_id']) && Settings::get('admin_manager_id') === self::ANY_HEAD) {
            // any head of collection approves (unless the team leader already is one: nobody approves twice)
            if (Settings::bool('approval_manager') && $heads && !in_array($teamLeader, $heads, true)) {
                $chain[] = ['head', null];
            }
        } else {
            $manager = $id($emp['manager_id']) ?: $id(Settings::get('admin_manager_id'));
            if (Settings::bool('approval_manager') && $manager && $manager !== $employeeId && $manager !== $teamLeader) {
                $chain[] = ['manager', $manager];
            }
        }
        if (Settings::bool('approval_hr') || !$chain) {
            $chain[] = ['hr', null];
        }
        return $chain;
    }

    /** @return list<int> which of these employees are still at the company */
    private static function active(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        return $ids ? array_map('intval', array_column(DB::all(
            "SELECT id FROM employees WHERE status = 'active' AND id IN (" . DB::in($ids) . ')', $ids
        ), 'id')) : [];
    }

    /** The CEO (the login made with the CEO role) when still at the company, else 0. */
    public static function ceo(): int
    {
        return self::active([Settings::get('ceo_id')])[0] ?? 0;
    }

    /** Core staff (no team, leading no team) and heads of collection: HR decides their requests and the CEO sees them. */
    private const CORE_OR_HEAD = "((e.team_id IS NULL AND NOT EXISTS(SELECT 1 FROM teams lt WHERE lt.team_leader_id = e.id))
                                   OR EXISTS(SELECT 1 FROM teams ht WHERE ht.head_id = e.id))";

    /** The CEO, when this employee's requests are shown to them (core staff and heads of collection), else 0. */
    public static function informedCeo(int $employeeId): int
    {
        $ceo = self::ceo();
        return $ceo && $ceo !== $employeeId && DB::val('SELECT 1 FROM employees e WHERE e.id = ? AND ' . self::CORE_OR_HEAD, [$employeeId]) ? $ceo : 0;
    }

    /**
     * What the CEO sees: the requests of core staff and heads of collection sent in the last :days days, newest first,
     * whatever HR decided. Each item looks like an inbox item, with the request's 'status'.
     * @return list<array>
     */
    public static function ceoFeed(int $ceo, int $days = 30): array
    {
        $out = [];
        foreach (self::TABLES as $type => $table) {
            $rows = DB::all(
                "SELECT r.id AS request_id, r.employee_id, r.status, r.created_at, e.code, e.first_name, e.last_name, d.name AS department
                   FROM `$table` r JOIN employees e ON e.id = r.employee_id LEFT JOIN departments d ON d.id = e.department_id
                  WHERE r.status <> 'cancelled' AND r.created_at >= NOW() - INTERVAL ? DAY AND r.employee_id <> ? AND " . self::CORE_OR_HEAD,
                [$days, $ceo]
            );
            $details = self::details($type, array_map(static fn ($r) => (int) $r['request_id'], $rows));
            foreach ($rows as $r) {
                if (isset($details[(int) $r['request_id']])) {
                    $out[] = ['request_type' => $type, 'request' => $details[(int) $r['request_id']]] + $r;
                }
            }
        }
        usort($out, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return $out;
    }

    /**
     * The same chain for showing to the employee: "Team leader — Omar Khaled", "Head of collection — …", "HR".
     * @return list<string>
     */
    public static function route(int $employeeId): array
    {
        $chain = self::chain($employeeId);
        $ids = array_values(array_filter(array_column($chain, 1)));
        $names = $ids ? array_column(DB::all('SELECT id, CONCAT(first_name, " ", last_name) AS name FROM employees WHERE id IN (' . DB::in($ids) . ')', $ids), 'name', 'id') : [];
        return array_map(static fn ($c) => self::stepLabel(['role' => $c[0], 'approver_id' => $c[1], 'approver_name' => $names[$c[1]] ?? null]), $chain);
    }

    /** Records a request that HR created as already approved. */
    public static function approveDirectly(string $type, int $requestId, int $employeeId, ?int $userId): void
    {
        DB::insert('approval_steps', [
            'request_type' => $type, 'request_id' => $requestId, 'employee_id' => $employeeId,
            'step_order' => 1, 'role' => 'hr', 'status' => 'approved', 'acted_by' => $userId, 'acted_at' => now(),
            'note' => __('Entered by HR'),
        ]);
        Notifier::decided($type, $requestId, 'approved');
    }

    /**
     * Approves or rejects the current step.
     *
     * @param array $user Auth::user()
     * @return string the request status afterwards: pending, approved or rejected
     * @throws \DomainException
     */
    public static function act(string $type, int $requestId, array $user, bool $approve, ?string $note = null): string
    {
        $table = self::table($type);
        return DB::tx(static function () use ($type, $table, $requestId, $user, $approve, $note): string {
            $request = DB::one("SELECT * FROM `$table` WHERE id = ? FOR UPDATE", [$requestId]);
            if (!$request) {
                throw new \DomainException(__('Request not found.'));
            }
            if ($request['status'] !== 'pending') {
                throw new \DomainException(__('This request was already reviewed.'));
            }
            $step = self::current($type, $requestId);
            if (!$step || !self::canAct($step, $user)) {
                throw new \DomainException(__('You cannot approve this request.'));
            }
            DB::update('approval_steps', [
                'status'   => $approve ? 'approved' : 'rejected',
                'acted_by' => $user['id'],
                'acted_at' => now(),
                'note'     => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
            ], 'id = ?', [$step['id']]);

            if ($approve) {
                $next = DB::one(
                    "SELECT id FROM approval_steps WHERE request_type = ? AND request_id = ? AND status = 'waiting' ORDER BY step_order LIMIT 1",
                    [$type, $requestId]
                );
                if ($next) {
                    DB::update('approval_steps', ['status' => 'pending'], 'id = ?', [$next['id']]);
                    Notifier::stepPending($type, $requestId);
                    return 'pending';
                }
            } else {
                DB::run("UPDATE approval_steps SET status = 'skipped' WHERE request_type = ? AND request_id = ? AND status = 'waiting'", [$type, $requestId]);
            }

            $status = $approve ? 'approved' : 'rejected';
            $data = ['status' => $status];
            if ($type === 'leave') {
                $data += ['reviewed_by' => $user['id'], 'reviewed_at' => now(), 'review_note' => $note !== '' ? $note : null];
            }
            DB::update($table, $data, 'id = ?', [$requestId]);
            Notifier::decided($type, $requestId, $status);
            return $status;
        });
    }

    /** Cancels a pending request (by the employee). */
    public static function cancel(string $type, int $requestId, int $employeeId): bool
    {
        $table = self::table($type);
        $n = DB::update($table, ['status' => 'cancelled'], "id = ? AND employee_id = ? AND status = 'pending'", [$requestId, $employeeId]);
        if ($n) {
            DB::run("UPDATE approval_steps SET status = 'skipped' WHERE request_type = ? AND request_id = ? AND status IN ('pending','waiting')", [$type, $requestId]);
        }
        return $n > 0;
    }

    public static function current(string $type, int $requestId): ?array
    {
        return DB::one(
            "SELECT * FROM approval_steps WHERE request_type = ? AND request_id = ? AND status = 'pending' ORDER BY step_order LIMIT 1",
            [$type, $requestId]
        );
    }

    /** Users with the requests page (HR) may act on any step (on behalf); others only on steps assigned to them. */
    public static function canAct(array $step, array $user): bool
    {
        if ($step['status'] !== 'pending') {
            return false;
        }
        $me = (int) ($user['employee_id'] ?? 0);
        if ($step['role'] === 'ceo') { // the CEO's decision is theirs (or the admin's), not HR's: HR approved just before
            return ($me && $me === (int) $step['approver_id']) || Auth::isAdmin($user);
        }
        if (Auth::can('requests', $user)) {
            return true;
        }
        if (self::anyHead($step)) {
            return $me && $me !== (int) $step['employee_id'] && Team::isHead($me);
        }
        return $step['role'] !== 'hr' && $me && $me === (int) $step['approver_id'];
    }

    /** A step any head of collection may approve. */
    public static function anyHead(array $step): bool
    {
        return $step['role'] === 'head' && empty($step['approver_id']);
    }

    /**
     * Steps of several requests, with approver and actor names.
     *
     * @param list<int> $ids
     * @return array<int,list<array>> request id => steps
     */
    public static function steps(string $type, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = DB::all(
            'SELECT s.*, CONCAT(a.first_name, " ", a.last_name) AS approver_name, u.username AS acted_by_name,
                    CONCAT(COALESCE(ue.first_name, u.username), " ", COALESCE(ue.last_name, "")) AS acted_by_full
               FROM approval_steps s
               LEFT JOIN employees a ON a.id = s.approver_id
               LEFT JOIN users u ON u.id = s.acted_by
               LEFT JOIN employees ue ON ue.id = u.employee_id
              WHERE s.request_type = ? AND s.request_id IN (' . DB::in($ids) . ')
              ORDER BY s.request_id, s.step_order',
            [$type, ...$ids]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['request_id']][] = $r;
        }
        return $out;
    }

    /** "Team leader — Omar Khaled" */
    public static function stepLabel(array $step): string
    {
        if (self::anyHead($step)) {
            return __('Head of collection (any of them)');
        }
        $role = __(self::ROLES[$step['role']] ?? $step['role']);
        return $step['role'] === 'hr' || empty($step['approver_name']) ? $role : $role . ' — ' . trim($step['approver_name']);
    }

    /**
     * Pending requests the user can act on.
     *
     * @return array{mine:list<array>,others:list<array>} others = waiting at team leaders / managers (visible to HR)
     */
    public static function inbox(array $user): array
    {
        $staff = Auth::can('requests', $user);
        $emp = (int) ($user['employee_id'] ?? 0);
        $mine = self::mine($user);
        $others = $staff ? self::pendingRequests("s.role <> 'hr' AND NOT (" . self::mineWhere(false, $emp) . ')', [$emp, $emp]) : [];
        return ['mine' => $mine, 'others' => $others];
    }

    /** The requests waiting for this person's decision, oldest first. */
    public static function mine(array $user): array
    {
        $emp = (int) ($user['employee_id'] ?? 0);
        return self::pendingRequests(self::mineWhere(Auth::can('requests', $user), $emp), [$emp, $emp]);
    }

    public static function inboxCount(array $user): int
    {
        $staff = Auth::can('requests', $user);
        $emp = (int) ($user['employee_id'] ?? 0);
        if (!$staff && !$emp) {
            return 0;
        }
        return (int) DB::val("SELECT COUNT(*) FROM approval_steps s WHERE s.status = 'pending' AND " . self::mineWhere($staff, $emp), [$emp, $emp]);
    }

    /** Steps waiting for this person (two ? = their employee id): assigned to them, any-head steps for a head, HR steps for HR. */
    private static function mineWhere(bool $staff, int $emp): string
    {
        $anyHead = $emp && Team::isHead($emp) ? "(s.role = 'head' AND s.approver_id IS NULL AND s.employee_id <> ?)" : '(0 AND ? IS NULL)';
        return '(' . ($staff ? "s.role = 'hr'" : '0') . " OR (s.role <> 'hr' AND s.approver_id <=> ?) OR $anyHead)";
    }

    private static function pendingRequests(string $where, array $params): array
    {
        $steps = DB::all(
            "SELECT s.*, e.code, e.first_name, e.last_name, d.name AS department,
                    CONCAT(a.first_name, ' ', a.last_name) AS approver_name
               FROM approval_steps s
               JOIN employees e ON e.id = s.employee_id
               LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN employees a ON a.id = s.approver_id
              WHERE s.status = 'pending' AND $where
              ORDER BY s.id",
            $params
        );
        $byType = [];
        foreach ($steps as $s) {
            $byType[$s['request_type']][] = (int) $s['request_id'];
        }
        $details = [];
        foreach ($byType as $type => $ids) {
            $details[$type] = self::details($type, $ids);
        }
        $out = [];
        foreach ($steps as $s) {
            if (isset($details[$s['request_type']][(int) $s['request_id']])) {
                $out[] = $s + ['request' => $details[$s['request_type']][(int) $s['request_id']]];
            }
        }
        return $out;
    }

    /** @return array<int,array> request rows keyed by id */
    public static function details(string $type, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = DB::in($ids);
        $rows = match ($type) {
            'leave' => DB::all("SELECT r.*, t.name AS type_name, t.color, t.paid FROM leave_requests r JOIN leave_types t ON t.id = r.leave_type_id WHERE r.id IN ($in)", $ids),
            'permission' => DB::all("SELECT * FROM permission_requests WHERE id IN ($in)", $ids),
            'mission' => DB::all("SELECT * FROM missions WHERE id IN ($in)", $ids),
        };
        return array_column($rows, null, 'id');
    }

    private static function table(string $type): string
    {
        if (!isset(self::TABLES[$type])) {
            throw new \InvalidArgumentException('Unknown request type');
        }
        return self::TABLES[$type];
    }
}
