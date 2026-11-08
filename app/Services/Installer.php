<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;
use PDO;

final class Installer
{
    /** True when the database exists and has the users table. */
    public static function isInstalled(): bool
    {
        try {
            DB::pdo()->query('SELECT 1 FROM users LIMIT 1');
            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    public static function hasUsers(): bool
    {
        return self::isInstalled() && (int) DB::val('SELECT COUNT(*) FROM users') > 0;
    }

    /** Creates the database (if the MySQL user may) and all tables. Safe to run again. */
    public static function createSchema(): void
    {
        try {
            DB::pdo();
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1049) { // 1049 = unknown database
                throw $e;
            }
            $c = App::config('db');
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $c['name']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            DB::setPdo(null);
        }
        $sql = (string) file_get_contents(BASE_PATH . '/database/schema.sql');
        $sql = preg_replace('/^--.*$/m', '', $sql);
        foreach (preg_split('/;\s*$/m', $sql) as $statement) {
            if (trim($statement) !== '') {
                DB::pdo()->exec($statement);
            }
        }
    }

    /** Default settings, a general shift and the usual leave types (only when missing). */
    public static function seedDefaults(string $companyName = 'Sama HR', string $weekend = '5,6'): void
    {
        Settings::flush();
        if (!DB::val("SELECT 1 FROM settings WHERE `key` = 'kiosk_key'")) {
            Settings::set('kiosk_key', bin2hex(random_bytes(16)));
        }
        if (!DB::val("SELECT 1 FROM settings WHERE `key` = 'company_name'")) {
            Settings::set('company_name', $companyName);
        }
        if (!DB::val('SELECT COUNT(*) FROM shifts')) {
            $id = DB::insert('shifts', [
                'name' => 'General', 'start_time' => '09:00:00', 'end_time' => '17:00:00',
                'grace_minutes' => 15, 'weekend_days' => $weekend,
            ]);
            Settings::set('default_shift_id', (string) $id);
        }
        if (!DB::val('SELECT COUNT(*) FROM leave_types')) {
            foreach ([
                ['Annual leave', 21, 1, '#2563eb'],
                ['Casual leave', 6, 1, '#7c3aed'],
                ['Sick leave', null, 1, '#dc2626'],
                ['Unpaid leave', null, 0, '#64748b'],
            ] as [$name, $days, $paid, $color]) {
                DB::insert('leave_types', ['name' => $name, 'days_per_year' => $days, 'paid' => $paid, 'color' => $color]);
            }
        }
    }

    public static function createAdmin(string $username, string $password): int
    {
        return DB::insert('users', [
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'admin',
        ]);
    }
}
