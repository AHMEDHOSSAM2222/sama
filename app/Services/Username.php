<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Usernames of logins. A new login of an employee is named after their fingerprint number (Device PIN), the number
 * they already know from the terminal; when another login has that name, after their employee code.
 */
final class Username
{
    /** A typed username: 3–60 of these characters. */
    public const PATTERN = '/^[A-Za-z0-9_.\-@]{3,60}$/';

    /** 3–60 allowed characters, or the employee's own fingerprint number, which can be shorter (1, 15…). */
    public static function valid(string $username, ?array $employee = null): bool
    {
        if (preg_match(self::PATTERN, $username)) {
            return true;
        }
        $pin = (string) ($employee['device_pin'] ?? '');
        return $pin !== '' && $username === $pin && (bool) preg_match('/^[A-Za-z0-9]{1,24}$/', $pin);
    }

    public static function taken(string $username, int $exceptUserId = 0): bool
    {
        return (bool) DB::val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $exceptUserId]);
    }

    /** The username a new login of this employee gets: the fingerprint number, else the employee code, else both. */
    public static function forEmployee(array $employee, int $exceptUserId = 0): string
    {
        $pin = (string) ($employee['device_pin'] ?? '');
        $code = (string) ($employee['code'] ?? '');
        foreach ([$pin, $code, $code !== '' && $pin !== '' ? $code . '-' . $pin : '', 'emp' . (int) ($employee['id'] ?? 0)] as $name) {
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
}
