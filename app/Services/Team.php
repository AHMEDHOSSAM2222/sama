<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Who belongs to someone's team: the employees they lead as team leader (set on the employee, else on the employee's
 * team inside a company or bank, else on the team that team sits in, else on their department), everyone in the teams
 * inside a team they lead, everyone in the teams they are head of collection for (and the teams inside those), plus
 * everyone in the departments they manage as administrative manager. Only active employees, never the person themself.
 */
final class Team
{
    /**
     * Core staff (e = the employee): no team and leading none — Legal, Accounts, HR, Head Collection, IT…
     * Everyone else is a collector (in a team, or the leader of one). HR decides core staff's requests; the CEO is told.
     */
    public const CORE = '(e.team_id IS NULL AND NOT EXISTS (SELECT 1 FROM teams lt WHERE lt.team_leader_id = e.id))';

    /** Tables LEADER needs: e = the employee, t = their team, pt = the team it sits in, d = their department. */
    public const JOINS = 'LEFT JOIN teams t ON t.id = e.team_id LEFT JOIN teams pt ON pt.id = t.parent_id LEFT JOIN departments d ON d.id = e.department_id';

    /**
     * An employee's team leader (first approver): set on the employee, else their team's (the leader of a team inside
     * a team goes up to the outer team's leader for their own requests), else the outer team's, else the department's.
     */
    public const LEADER = 'COALESCE(e.team_leader_id, IF(t.team_leader_id = e.id AND pt.team_leader_id IS NOT NULL, pt.team_leader_id, t.team_leader_id), pt.team_leader_id, d.team_leader_id)';

    /**
     * An employee's head of collection (second approver): their team's, else the head of the team it sits in, else
     * (a team leader not added to the team they lead) the head of a team they lead.
     */
    public const HEAD = 'COALESCE(t.head_id, pt.head_id, (SELECT lt.head_id FROM teams lt WHERE lt.team_leader_id = e.id AND lt.head_id IS NOT NULL ORDER BY lt.id LIMIT 1))';

    /** @return list<int> active employees who are head of collection of at least one team */
    public static function headIds(): array
    {
        return array_map('intval', array_column(DB::all(
            "SELECT DISTINCT e.id FROM teams t JOIN employees e ON e.id = t.head_id WHERE e.status = 'active' ORDER BY e.id"
        ), 'id'));
    }

    public static function isHead(int $employeeId): bool
    {
        return $employeeId > 0 && (bool) DB::val(
            "SELECT 1 FROM teams t JOIN employees e ON e.id = t.head_id WHERE t.head_id = ? AND e.status = 'active' LIMIT 1", [$employeeId]
        );
    }

    /** @return list<int> */
    public static function memberIds(int $employeeId): array
    {
        if ($employeeId <= 0) {
            return [];
        }
        $rows = DB::all(
            'SELECT e.id FROM employees e ' . self::JOINS . "
              WHERE e.status = 'active' AND e.id <> ?
                AND (" . self::LEADER . ' = ?
                     OR pt.team_leader_id = ?
                     OR ' . self::HEAD . ' = ?
                     OR d.manager_id = ?)
              ORDER BY e.first_name, e.last_name',
            [$employeeId, $employeeId, $employeeId, $employeeId, $employeeId]
        );
        return array_map('intval', array_column($rows, 'id'));
    }

    public static function size(int $employeeId): int
    {
        return count(self::memberIds($employeeId));
    }

    /** Users with the employees or attendance page see everyone; others only their team. */
    public static function canView(array $user, int $employeeId): bool
    {
        if (\App\Core\Auth::can(['employees', 'attendance', 'attendance_view'], $user)) {
            return true;
        }
        return in_array($employeeId, self::memberIds((int) ($user['employee_id'] ?? 0)), true);
    }
}
