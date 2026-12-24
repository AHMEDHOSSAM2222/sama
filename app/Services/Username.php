<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;

/**
 * Usernames of logins. A new login of an employee is their employee code, which is also their number on the terminals
 * (code 30: signs in with 30, punches with 30).
 */
final class Username
{
    /** A typed username: 3–60 of these characters. */
    public const PATTERN = '/^[A-Za-z0-9_.\-@]{3,60}$/';

    /** 3–60 allowed characters, or the employee's own code or fingerprint number, which can be shorter (1, 15…). */
    public static function valid(string $username, ?array $employee = null): bool
    {
        if (preg_match(self::PATTERN, $username)) {
            return true;
        }
        return in_array($username, [(string) ($employee['code'] ?? ''), (string) ($employee['device_pin'] ?? '')], true)
            && preg_match('/^[A-Za-z0-9]{1,24}$/', $username);
    }

    public static function taken(string $username, int $exceptUserId = 0): bool
    {
        return (bool) DB::val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $exceptUserId]);
    }

    /** The username a new login of this employee gets: the employee code, else the fingerprint number, else both. */
    public static function forEmployee(array $employee, int $exceptUserId = 0): string
    {
        $pin = (string) ($employee['device_pin'] ?? '');
        $code = (string) ($employee['code'] ?? '');
        foreach ([$code, $pin, $code !== '' && $pin !== '' ? $code . '-' . $pin : '', 'emp' . (int) ($employee['id'] ?? 0)] as $name) {
            if ($name !== '' && self::valid($name, $employee) && !self::taken($name, $exceptUserId)) {
                return $name;
            }
        }
        for ($i = 2; ; $i++) {
            $name = 'emp' . (int) ($employee['id'] ?? 0) . '-' . $i;
            if (!self::taken($name, $exceptUserId)) {
                return $name;
            }
        }
    }

    /**
     * The employee's code changed: a login that was the old code becomes the new one. Office logins only when the
     * admin does it. @return string|null the new username, null when nothing changed
     */
    public static function follow(int $employeeId, string $oldCode, string $newCode): ?string
    {
        $user = $oldCode === $newCode ? null : DB::one('SELECT * FROM users WHERE employee_id = ? AND username = ?', [$employeeId, $oldCode]);
        if (!$user || (Auth::isStaff($user) && !Auth::is('admin')) || !self::valid($newCode, ['code' => $newCode]) || self::taken($newCode, (int) $user['id'])) {
            return null;
        }
        DB::update('users', ['username' => $newCode], 'id = ?', [$user['id']]);
        return $newCode;
    }

    /**
     * Logins the system named after a number that is not the employee's code (before usernames were codes), whose code
     * is a name nobody else will keep. Names someone typed ("ahmed") are not in the list.
     * @return array<int, string> login id => employee code
     */
    public static function notCodes(): array
    {
        $out = [];
        foreach (DB::all("SELECT u.id, e.id AS employee_id, e.code FROM users u JOIN employees e ON e.id = u.employee_id
                           WHERE u.username <> e.code AND (u.username REGEXP '^[0-9]+$' OR u.username REGEXP CONCAT('^emp', e.id, '(-[0-9]+)?$')) ORDER BY u.id") as $u) {
            if (self::valid((string) $u['code'], $u)) {
                $out[(int) $u['id']] = (string) $u['code'];
            }
        }
        do {   // a code that is the name of a login that stays (or stopped being in the list) is taken
            $before = count($out);
            foreach ($out as $id => $code) {
                $owner = DB::val('SELECT id FROM users WHERE username = ?', [$code]);
                if ($owner && !isset($out[(int) $owner])) {
                    unset($out[$id]);
                }
            }
        } while (count($out) < $before);
        return $out;
    }

    /** Renames those logins to the employee codes. Passwords stay. @return int logins renamed */
    public static function useCodes(): int
    {
        return DB::tx(static function (): int {
            $names = self::notCodes();
            foreach (array_keys($names) as $id) {   // two logins may be swapping names
                DB::update('users', ['username' => "~$id"], 'id = ?', [$id]);
            }
            foreach ($names as $id => $code) {
                DB::update('users', ['username' => $code], 'id = ?', [$id]);
            }
            return count($names);
        });
    }
}
