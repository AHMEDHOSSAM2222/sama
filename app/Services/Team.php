<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Who belongs to someone's team: the employees they lead as team leader (set on the employee, else on the employee's
 * team inside a company or bank, else on the team that team sits in, else on their department), everyone in the teams
 * inside a team they lead, plus everyone in the departments they manage as administrative manager and in the branches
 * they manage. Only active employees, never the person themself.
 */
final class Team
{
    /** Tables LEADER needs: e = the employee, t = their team, pt = the team it sits in, d = their department. */
    public const JOINS = 'LEFT JOIN teams t ON t.id = e.team_id LEFT JOIN teams pt ON pt.id = t.parent_id LEFT JOIN departments d ON d.id = e.department_id';

    /**
     * An employee's team leader (first approver): set on the employee, else their team's (the leader of a team inside
     * a team goes up to the outer team's leader for their own requests), else the outer team's, else the department's.
     */
    public const LEADER = 'COALESCE(e.team_leader_id, IF(t.team_leader_id = e.id AND pt.team_leader_id IS NOT NULL, pt.team_leader_id, t.team_leader_id), pt.team_leader_id, d.team_leader_id)';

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
                     OR d.manager_id = ?
                     OR e.branch_id IN (SELECT id FROM branches WHERE manager_id = ?))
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
        if (\App\Core\Auth::can(['employees', 'attendance'], $user)) {
            return true;
        }
        return in_array($employeeId, self::memberIds((int) ($user['employee_id'] ?? 0)), true);
    }
}
