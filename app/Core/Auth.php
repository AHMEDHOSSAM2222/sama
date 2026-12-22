<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    /**
     * Pages a user can be given, in menu order. Admins open everything and are the only ones who manage
     * users and their permissions. Approving as team leader or manager comes from where someone is assigned, not from here.
     */
    public const PERMISSIONS = [
        'employees'       => ['Employees', 'add and edit employees, their documents, logins and fingerprints'],
        'attendance'      => ['Attendance', 'dashboard, daily and monthly reports, punch log, manual punches, changes to a month before payroll'],
        'attendance_view' => ['See attendance', 'dashboard, daily and monthly reports and the punch log, without changing anything'],
        'requests'        => ['Leaves, permissions and missions', 'everyone\'s requests and the HR approval step'],
        'leaves_view'     => ['See leaves, permissions and missions', 'everyone\'s leaves, permissions and missions and the leave balances, without deciding or adding them'],
        'complaints'      => ['Complaints and private requests', 'read and answer employees\' complaints and private requests (the CEO reads them too)'],
        'payroll'         => ['Payroll', 'prepare the monthly payroll and send it to Finance'],
        'payroll_approve' => ['Approve payroll', 'Finance: approve the payroll or return it to HR'],
        'payroll_view'    => ['See payroll', 'the monthly payroll and payslips, without preparing or approving them'],
        'messages'        => ['Messages to employees', 'write messages and emails to employees, a team, a department or everyone'],
        'devices'         => ['Fingerprint terminals', 'add terminals and send them commands'],
        'import'          => ['Import from Excel', 'import employees and attendance'],
        'organization'    => ['Organization', 'clients, teams, branches, departments, shifts, holidays, leave types'],
        'settings'        => ['Settings', 'company settings, attendance and pay rules, approval chain, kiosk'],
    ];

    /** Any of these opens the attendance reports / the payroll / the leaves, permissions and missions; only 'attendance', 'payroll', 'payroll_approve' and 'requests' change them. */
    public const SEE_ATTENDANCE = ['attendance', 'attendance_view'];
    public const SEE_PAYROLL = ['payroll', 'payroll_approve', 'payroll_view'];
    public const SEE_REQUESTS = ['requests', 'leaves_view']; // leaves_view: the leaves, permissions and missions pages

    /** What each role gets until the admin chooses this user's pages. */
    public const ROLE_DEFAULTS = [
        'hr'       => ['employees', 'attendance', 'requests', 'complaints', 'payroll', 'messages', 'devices', 'import', 'organization', 'settings'],
        'finance'  => ['payroll_approve'],
        'ceo'      => ['attendance_view', 'leaves_view', 'payroll_view'], // and, by being the CEO, core staff's requests (Approvals) and the complaints
        'employee' => [],
    ];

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
                    "SELECT u.id, u.username, u.role, u.permissions, u.employee_id, u.active,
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

    /** The pages a user row may open (admin: all of them). @return list<string> */
    public static function permissions(?array $user = null): array
    {
        $user ??= self::user();
        if (!$user) {
            return [];
        }
        if ($user['role'] === 'admin') {
            return array_keys(self::PERMISSIONS);
        }
        if (($user['permissions'] ?? null) === null) {
            return self::ROLE_DEFAULTS[$user['role']] ?? [];
        }
        return array_values(array_intersect(array_keys(self::PERMISSIONS), explode(',', (string) $user['permissions'])));
    }

    /** True when the user (default: the signed-in one) may open any of these pages. */
    public static function can(string|array $permission, ?array $user = null): bool
    {
        return (bool) array_intersect((array) $permission, self::permissions($user));
    }

    public static function isAdmin(?array $user = null): bool
    {
        $user ??= self::user();
        return $user !== null && $user['role'] === 'admin';
    }

    /** Someone who opens office pages (not only self-service). */
    public static function isStaff(?array $user = null): bool
    {
        return self::permissions($user) !== [];
    }

    /**
     * Active users who may open a page (admins included unless $adminsToo is false).
     * @return list<array{id:int,employee_id:?int}>
     */
    public static function usersWith(string $permission, bool $adminsToo = true): array
    {
        $out = [];
        foreach (DB::all('SELECT id, role, permissions, employee_id FROM users WHERE active = 1 ORDER BY id') as $u) {
            if (($adminsToo || $u['role'] !== 'admin') && self::can($permission, $u)) {
                $out[] = ['id' => (int) $u['id'], 'employee_id' => $u['employee_id'] !== null ? (int) $u['employee_id'] : null];
            }
        }
        return $out;
    }

    /** Signed-in user who may open any of these pages, else 403. */
    public static function requirePermission(string ...$permissions): array
    {
        $u = self::requireLogin();
        if (!self::can($permissions, $u)) {
            throw new HttpException(403, 'You do not have permission to open this page.');
        }
        return $u;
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
