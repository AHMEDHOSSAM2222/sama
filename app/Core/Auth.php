<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    private static ?array $user = null;
    private static bool $loaded = false;

    /** Current user joined with their employee record (if any). */
    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = $_SESSION['user_id'] ?? null;
            if ($id) {
                self::$user = DB::one(
                    "SELECT u.id, u.username, u.role, u.employee_id, u.active,
                            e.first_name, e.last_name, e.code AS employee_code, e.status AS employee_status
                       FROM users u LEFT JOIN employees e ON e.id = u.employee_id
                      WHERE u.id = ? AND u.active = 1",
                    [$id]
                );
                if (!self::$user) {
                    unset($_SESSION['user_id']);
                }
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return self::user() ? (int) self::user()['id'] : null;
    }

    public static function employeeId(): ?int
    {
        $u = self::user();
        return $u && $u['employee_id'] ? (int) $u['employee_id'] : null;
    }

    public static function is(string ...$roles): bool
    {
        $u = self::user();
        return $u !== null && in_array($u['role'], $roles, true);
    }

    public static function isStaff(): bool
    {
        return self::is('admin', 'hr');
    }

    public static function requireLogin(): array
    {
        $u = self::user();
        if (!$u) {
            if (is_json_request()) {
                throw new HttpException(401, 'Please sign in.');
            }
            $_SESSION['intended'] = $_SERVER['REQUEST_URI'] ?? null;
            redirect('/login');
        }
        return $u;
    }

    public static function requireRole(string ...$roles): array
    {
        $u = self::requireLogin();
        if (!in_array($u['role'], $roles, true)) {
            throw new HttpException(403, 'You do not have permission to open this page.');
        }
        return $u;
    }

    public static function requireEmployee(): array
    {
        $u = self::requireLogin();
        if (!$u['employee_id']) {
            throw new HttpException(403, 'Your account is not linked to an employee record.');
        }
        return $u;
    }

    /** @return true|string true on success, error message otherwise */
    public static function attempt(string $username, string $password): bool|string
    {
        $ip = App::clientIp();
        $since = date('Y-m-d H:i:s', time() - self::LOCK_MINUTES * 60);
        $failures = (int) DB::val(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND username = ? AND attempted_at > ?',
            [$ip, $username, $since]
        );
        if ($failures >= self::MAX_ATTEMPTS) {
            return __('Too many failed attempts. Try again in :n minutes.', [':n' => self::LOCK_MINUTES]);
        }

        $user = DB::one('SELECT * FROM users WHERE username = ?', [$username]);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            DB::insert('login_attempts', ['ip' => $ip, 'username' => $username, 'attempted_at' => date('Y-m-d H:i:s')]);
            return __('Invalid username or password.');
        }
        if (!$user['active']) {
            return __('This account is disabled.');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            DB::update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$user['id']]);
        }
        DB::run('DELETE FROM login_attempts WHERE ip = ? AND username = ?', [$ip, $username]);
        DB::update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$user['id']]);
        self::login((int) $user['id']);
        return true;
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        self::$loaded = false;
        self::$user = null;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
        self::$loaded = true;
        self::$user = null;
    }
}
