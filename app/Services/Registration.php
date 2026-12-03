<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;

/**
 * Self-registration: an employee creates their own login by proving who they are with
 * the employee code and national ID that HR has on file. New accounts always get the
 * "employee" role; only admin / HR can make someone HR or admin from the Users page.
 * Team leaders and administrative managers need nothing extra: those roles come from
 * the department and employee settings.
 */
final class Registration
{
    private const MAX_PER_IP = 10;    // failed attempts from one address …
    private const MAX_PER_CODE = 5;   // … or for one employee code …
    private const LOCK_MINUTES = 15;  // … within this many minutes

    public static function enabled(): bool
    {
        return Settings::bool('allow_registration');
    }

    /**
     * @return array{ok:true,user_id:int,employee:array}|array{ok:false,error:string}
     */
    public static function register(string $code, string $nationalId, string $username, string $password, string $confirm): array
    {
        if (!self::enabled()) {
            return self::fail(__('Registration is closed. Ask HR to create your account.'));
        }
        $code = trim(Importer::latinDigits($code));
        $nationalId = self::digits($nationalId);
        $username = trim($username);

        $ip = App::clientIp();
        $since = date('Y-m-d H:i:s', time() - self::LOCK_MINUTES * 60);
        $byIp = (int) DB::val("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND username LIKE 'register:%' AND attempted_at > ?", [$ip, $since]);
        $byCode = (int) DB::val('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at > ?', [self::key($code), $since]);
        if ($byIp >= self::MAX_PER_IP || $byCode >= self::MAX_PER_CODE) {
            return self::fail(__('Too many failed attempts. Try again in :n minutes.', [':n' => self::LOCK_MINUTES]));
        }

        if ($code === '' || $nationalId === '') {
            return self::fail(__('Enter your employee code and national ID.'));
        }
        $emp = DB::one("SELECT * FROM employees WHERE code = ? AND status = 'active'", [$code]);
        if (!$emp || ($emp['national_id'] ?? '') === '' || !hash_equals(self::digits((string) $emp['national_id']), $nationalId)) {
            DB::insert('login_attempts', ['ip' => $ip, 'username' => self::key($code), 'attempted_at' => date('Y-m-d H:i:s')]);
            return self::fail(__('Employee code or national ID is incorrect. Ask HR to check your details.'));
        }
        if (DB::val('SELECT id FROM users WHERE employee_id = ?', [$emp['id']])) {
            return self::fail(__('You already have an account. Sign in, or ask HR to reset your password if you forgot it.'));
        }

        $error = match (true) {
            !preg_match('/^[A-Za-z0-9_.\-@]{3,60}$/', $username) => __('Username must be 3–60 characters (letters, numbers, . _ - @).'),
            (bool) DB::val('SELECT id FROM users WHERE username = ?', [$username]) => __('This username is taken.'),
            strlen($password) < 8 => __('Password must be at least 8 characters.'),
            $password !== $confirm => __('Passwords do not match.'),
            default => null,
        };
        if ($error) {
            return self::fail($error);
        }

        $userId = DB::insert('users', [
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'employee',
            'employee_id' => $emp['id'],
            'last_login_at' => date('Y-m-d H:i:s'),
        ]);
        DB::run('DELETE FROM login_attempts WHERE username = ?', [self::key($code)]);
        Notifier::accountCreated($userId, $emp, $username);
        return ['ok' => true, 'user_id' => $userId, 'employee' => $emp];
    }

    /** Employees who cannot register yet: no account and no national ID on file. */
    public static function missingNationalId(): int
    {
        return (int) DB::val(
            "SELECT COUNT(*) FROM employees e LEFT JOIN users u ON u.employee_id = e.id
              WHERE u.id IS NULL AND e.status = 'active' AND (e.national_id IS NULL OR e.national_id = '')"
        );
    }

    public static function withoutAccount(): int
    {
        return (int) DB::val("SELECT COUNT(*) FROM employees e LEFT JOIN users u ON u.employee_id = e.id WHERE u.id IS NULL AND e.status = 'active'");
    }

    /** National IDs are compared on their digits only, so "2900 1010 1000 15" and Arabic numerals match too. */
    private static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', Importer::latinDigits($s)) ?? '';
    }

    private static function key(string $code): string
    {
        return 'register:' . mb_substr($code, 0, 50);
    }

    private static function fail(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }
}
