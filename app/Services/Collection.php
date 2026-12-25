<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * The Collection department(s), ticked on the Departments page: its collectors work in teams, and each team has a head
 * of collection (two heads side by side, each with their own teams). A collector in no team is taken for core staff and
 * their requests skip the team leader and the head, so HR is told who is missing one.
 */
final class Collection
{
    /** A department named like this is Collection without ticking it ("Head Collection", the heads' own department, is not). */
    public static function isName(string $name): bool
    {
        $name = preg_replace('/\s+/u', ' ', trim(mb_strtolower($name)));
        return (bool) preg_match('/^(the )?(collections?|collectors?)( (department|dept\.?|team))?$/u', $name)
            || (bool) preg_match('/^(قسم |إدارة |ادارة )?(ال)?(كوليكشن|كولكشن|كوليكشين|تحصيل|محصلين|محصّلين|كوليكتورز)$/u', $name);
    }

    /** Active employees of a Collection department in no team, leading none and head of none. @return list<array> */
    public static function withoutTeam(): array
    {
        return DB::all(
            "SELECT e.id, e.code, e.first_name, e.last_name, d.name AS department FROM employees e JOIN departments d ON d.id = e.department_id AND d.is_collection = 1
              WHERE e.status = 'active' AND " . Team::CORE . ' AND NOT EXISTS (SELECT 1 FROM teams ht WHERE ht.head_id = e.id)
              ORDER BY e.first_name, e.last_name'
        );
    }

    /** Is this employee one of them? */
    public static function needsTeam(int $employeeId): bool
    {
        return in_array($employeeId, array_map('intval', array_column(self::withoutTeam(), 'id')), true);
    }

    /** Each head of collection with their teams (Team::teamsOf) and how many people are in them. @return list<array> */
    public static function heads(): array
    {
        $heads = [];
        foreach (Team::headIds() as $id) {
            $teams = Team::teamsOf($id)['teams'];
            $heads[] = DB::one('SELECT id, code, first_name, last_name, job_title FROM employees WHERE id = ?', [$id])
                + ['teams' => $teams, 'people' => array_sum(array_map(static fn ($t) => count($t['members']), $teams))];
        }
        return $heads;
    }

    /** Teams with no head of collection of their own or from the team they sit in (or whose head left). @return list<array> */
    public static function teamsWithoutHead(): array
    {
        return DB::all(
            "SELECT t.id, t.name, p.name AS parent, c.name AS company FROM teams t LEFT JOIN teams p ON p.id = t.parent_id LEFT JOIN companies c ON c.id = t.company_id
               LEFT JOIN employees h ON h.id = COALESCE(t.head_id, p.head_id) AND h.status = 'active'
              WHERE h.id IS NULL ORDER BY c.name IS NULL, c.name, COALESCE(p.name, t.name), t.parent_id IS NOT NULL, t.name"
        );
    }
}
