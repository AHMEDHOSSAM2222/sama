<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

/**
 * The role and pages that come with a department (Departments page, set by the admin): Finance approves payroll,
 * HR opens the HR pages, IT the terminals… A login made for someone in that department gets them, and moving someone
 * to another department moves their pages with them. Admin logins never change. A department with no setting leaves
 * its staff's logins as the admin set them on the Users page.
 */
final class LoginRole
{
    public const ROLES = ['employee', 'finance', 'hr'];
    /** Every role a login can have, as the role lists show them. */
    public const ALL = ['employee', 'finance', 'hr', 'ceo', 'admin'];

    /**
     * The roles the signed-in user can give a login on the employee pages: the admin any of them, HR any but admin,
     * and CEO only while there is none (making another CEO changes an office login, which is the admin's). Empty for
     * anyone else with the Employees page: the login follows its department. $current: the role the login has now.
     * @return list<string>
     */
    public static function choices(?string $current = null): array
    {
        if (Auth::isAdmin()) {
            return self::ALL;
        }
        if (!Auth::is('hr')) {
            return [];
        }
        $hasCeo = (bool) DB::val("SELECT 1 FROM users WHERE role = 'ceo' LIMIT 1");
        return array_values(array_filter(self::ALL, static fn ($r) => $r === $current || ($r !== 'admin' && ($r !== 'ceo' || !$hasCeo))));
    }

    /** The pages of an HR login that HR makes: the usual ones (null), without any the admin took away from its maker. */
    public static function hrPages(): ?string
    {
        $pages = array_values(array_intersect(Auth::ROLE_DEFAULTS['hr'], Auth::permissions()));
        return $pages === Auth::ROLE_DEFAULTS['hr'] ? null : implode(',', $pages);
    }

    /**
     * The CEO is the employee whose login has the CEO role, one at a time (the ceo_id setting keeps who). Call after a
     * login is saved: giving the role to someone takes it from the CEO before them (their login becomes an employee
     * login), and taking it away leaves no CEO. @return ?string the name of the CEO before, when someone else took it
     */
    public static function ceoSaved(?int $employeeId, string $role, ?string $oldRole): ?string
    {
        $current = (int) Settings::get('ceo_id');
        if ($role === 'ceo' && $employeeId) {
            DB::run("UPDATE users SET role = 'employee', permissions = NULL WHERE role = 'ceo' AND (employee_id IS NULL OR employee_id <> ?)", [$employeeId]);
            Settings::set('ceo_id', (string) $employeeId);
            $before = $current && $current !== $employeeId ? DB::one('SELECT first_name, last_name FROM employees WHERE id = ?', [$current]) : null;
            return $before ? full_name($before) : null;
        }
        if ($oldRole === 'ceo' && $employeeId && $current === $employeeId) {
            Settings::set('ceo_id', '');
        }
        return null;
    }

    /** Flash message after a login took the CEO role from someone else. */
    public static function ceoReplaced(?string $before): void
    {
        if ($before !== null) {
            flash('info', __(':name is no longer the CEO; their login is now an employee login.', [':name' => $before]));
        }
    }

    /** @return ?array{role:string,permissions:string} the department's setting, null when it has none */
    public static function ofDepartment(int|string|null $departmentId): ?array
    {
        return self::fromRow($departmentId ? DB::one('SELECT login_role, login_permissions FROM departments WHERE id = ?', [(int) $departmentId]) : null);
    }

    /** @return ?array{role:string,permissions:string} the setting of a departments row */
    public static function fromRow(?array $department): ?array
    {
        return $department && in_array($department['login_role'] ?? null, self::ROLES, true)
            ? ['role' => $department['login_role'], 'permissions' => (string) $department['login_permissions']]
            : null;
    }

    /** Whether a login already has exactly this role and these pages. */
    public static function matches(array $user, array $setting): bool
    {
        $now = Auth::permissions($user);
        $then = self::pages($setting);
        sort($now);
        sort($then);
        return $user['role'] === $setting['role'] && $now === $then;
    }

    /** "Finance — Approve payroll", "Employee — only their own pages". Also takes a users row. */
    public static function label(array $setting): string
    {
        $pages = self::pages($setting);
        if (self::matches(['role' => $setting['role'], 'permissions' => null], $setting)) {
            return role_label($setting['role'], true); // its usual pages: "HR — HR pages"
        }
        return role_label($setting['role']) . ' — ' . ($pages
            ? implode(\App\Core\Lang::current() === 'ar' ? '، ' : ', ', array_map(static fn ($p) => __(Auth::PERMISSIONS[$p][0]), $pages))
            : __('only their own pages'));
    }

    /** @return list<string> the pages a setting opens */
    public static function pages(array $setting): array
    {
        return Auth::permissions(['role' => $setting['role'], 'permissions' => $setting['permissions']]);
    }

    /**
     * Gives an employee's login the role and pages of their department.
     * $oldDepartment: the department they just left; leaving a department that set the pages, for one that sets none,
     * takes those pages away (back to an employee login). $actor: who does it; someone who is not the admin cannot
     * change their own login this way.
     * @return string changed | unchanged | refused
     */
    public static function follow(int $employeeId, int|string|null $oldDepartment = null, ?array $actor = null): string
    {
        $user = DB::one('SELECT * FROM users WHERE employee_id = ?', [$employeeId]);
        if (!$user || in_array($user['role'], ['admin', 'ceo'], true)) { // the admin and the CEO keep their role
            return 'unchanged';
        }
        $dept = DB::val('SELECT department_id FROM employees WHERE id = ?', [$employeeId]);
        $set = self::ofDepartment($dept);
        if (!$set) {
            if ($oldDepartment === null || (int) $oldDepartment === (int) $dept || !self::ofDepartment($oldDepartment)) {
                return 'unchanged';
            }
            $set = ['role' => 'employee', 'permissions' => ''];
        }
        if (self::matches($user, $set)) {
            return 'unchanged';
        }
        if ($actor && !Auth::isAdmin($actor) && (int) ($actor['employee_id'] ?? 0) === $employeeId) {
            return 'refused'; // nobody gives themselves pages; the admin does
        }
        DB::update('users', ['role' => $set['role'], 'permissions' => $set['permissions']], 'id = ?', [$user['id']]);
        return 'changed';
    }

    /** Applies a department's setting to the logins of everyone in it. @return int logins changed */
    public static function applyToDepartment(int $departmentId): int
    {
        $n = 0;
        foreach (DB::all('SELECT id FROM employees WHERE department_id = ?', [$departmentId]) as $e) {
            $n += self::follow((int) $e['id']) === 'changed' ? 1 : 0;
        }
        return $n;
    }
}
