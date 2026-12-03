<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Who belongs to someone's team: the employees they lead as team leader (set on the employee, or on
 * their department), plus everyone in the departments they manage as administrative manager and in the branches they manage. Only active employees, never the person themself.
 */
final class Team
{
    /** @return list<int> */
    public static function memberIds(int $employeeId): array
    {
        if ($employeeId <= 0) {
            return [];
        }
        $rows = DB::all(
            "SELECT e.id FROM employees e
              WHERE e.status = 'active' AND e.id <> ?
                AND (e.team_leader_id = ?
                     OR (e.team_leader_id IS NULL AND e.department_id IN (SELECT id FROM departments WHERE team_leader_id = ?))
                     OR e.department_id IN (SELECT id FROM departments WHERE manager_id = ?)
                     OR e.branch_id IN (SELECT id FROM branches WHERE manager_id = ?))
              ORDER BY e.first_name, e.last_name",
            [$employeeId, $employeeId, $employeeId, $employeeId, $employeeId]
        );
        return array_map('intval', array_column($rows, 'id'));
    }

    public static function size(int $employeeId): int
    {
        return count(self::memberIds($employeeId));
    }

    /** HR / admin see everyone; others only their team. */
    public static function canView(array $user, int $employeeId): bool
    {
        if (in_array($user['role'], ['admin', 'hr'], true)) {
            return true;
        }
        return in_array($employeeId, self::memberIds((int) ($user['employee_id'] ?? 0)), true);
    }
}
