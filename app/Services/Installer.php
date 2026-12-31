<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;
use PDO;

final class Installer
{
    /** Bump when the database changes and add a step to migrate(). */
    public const SCHEMA_VERSION = 45;
    /** The rules of the company's attendance policy: an upgrade to it puts these at their values in Settings::DEFAULTS. */
    public const POLICY_SETTINGS = ['late_mode', 'late_show_free', 'late_after_grace', 'early_leave_days', 'early_leave_grace', 'missing_punch_days', 'absence_deduction_rate', 'absence_repeat_from',
        'absence_repeat_days', 'tampering_days', 'day_divisor', 'day_rate_allowances', 'pay_day_hours', 'overtime_mode', 'overtime_rate', 'overtime_hour_rate',
        'overtime_round_minutes', 'overtime_round_way', 'permission_max_per_month', 'permission_max_hours_each', 'permission_max_hours_month'];
    /** Leave in the first year of service, annual and casual together. */
    private const FIRST_YEAR_DAYS = 15;
    /** … and after 10 years of service or over age 50. */
    private const SENIOR_DAYS = 30;
    /** The policy's second shift, 8:00 – 4:00. */
    public const INTERNATIONAL_SHIFT = 'التحصيل الدولي والتتبع';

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

    /** Creates the database when it is missing (if the MySQL user may). */
    public static function createDatabase(): void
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
    }

    /** Creates the database and all tables. Safe to run again. */
    public static function createSchema(): void
    {
        self::createDatabase();
        $sql = (string) file_get_contents(BASE_PATH . '/database/schema.sql');
        $sql = preg_replace('/^--.*$/m', '', $sql);
        foreach (preg_split('/;\s*$/m', $sql) as $statement) {
            if (trim($statement) !== '') {
                DB::pdo()->exec($statement);
            }
        }
    }

    /** Default settings, a general shift and the usual leave types (only when missing). */
    public static function seedDefaults(string $companyName = 'Sama Alwasl', string $weekend = '5,6'): void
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
            self::internationalShift();
        }
        if (!DB::val('SELECT COUNT(*) FROM leave_types')) {
            foreach ([
                ['Annual leave', 14, 1, '#2563eb', 0], // annual 14 + casual 7 = a total balance of 21 days
                ['Casual leave', 7, 1, '#7c3aed', 0],
                ['Sick leave', null, 1, '#dc2626', 1], // needs a photo of the medical report
                ['Unpaid leave', null, 0, '#64748b', 0],
            ] as [$name, $days, $paid, $color, $attachment]) {
                DB::insert('leave_types', [
                    'name' => $name, 'days_per_year' => $days, 'paid' => $paid, 'color' => $color, 'requires_attachment' => $attachment,
                    'waiting_months' => $days === null ? 0 : 3, // annual / casual leave after 3 months of service
                ]);
            }
            self::casualFromAnnual();
            self::specialDays('first_year_days');
            self::specialDays('senior_days');
        }
    }

    /** The policy's 8:00 – 4:00 shift, with the days off of the default one, unless there already is one with these hours. */
    private static function internationalShift(): void
    {
        if (!DB::val("SELECT 1 FROM shifts WHERE start_time = '08:00:00' AND end_time = '16:00:00' LIMIT 1")) {
            DB::insert('shifts', ['name' => self::INTERNATIONAL_SHIFT, 'start_time' => '08:00:00', 'end_time' => '16:00:00', 'grace_minutes' => 15,
                'weekend_days' => AttendanceEngine::defaultShift()['weekend_days']]);
        }
    }

    /**
     * The first year of service has 15 days in all and long service 30, casual leave included: the annual leave gets
     * what is left of them, when that is less (first year) or more (long service) than its days of the other years.
     * @param string $column first_year_days | senior_days
     */
    private static function specialDays(string $column): void
    {
        $annual = DB::all("SELECT a.id, a.days_per_year, (SELECT COALESCE(SUM(c.days_per_year), 0) FROM leave_types c WHERE c.counts_from_id = a.id) AS parts
                             FROM leave_types a WHERE a.days_per_year IS NOT NULL AND a.counts_from_id IS NULL AND a.`$column` IS NULL
                              AND (a.name LIKE '%annual%' OR a.name LIKE '%اعتياد%' OR a.name LIKE '%سنوي%')");
        foreach (count($annual) === 1 ? $annual : [] as $t) {
            $days = ($column === 'first_year_days' ? self::FIRST_YEAR_DAYS : self::SENIOR_DAYS) - (float) $t['parts'];
            if ($days >= 0 && ($column === 'first_year_days' ? $days < (float) $t['days_per_year'] : $days > (float) $t['days_per_year'])) {
                DB::update('leave_types', [$column => $days], 'id = ?', [$t['id']]);
            }
        }
    }

    /** Makes casual leave part of the annual leave's total balance, when there is exactly one of each (English or Arabic names). */
    private static function casualFromAnnual(): void
    {
        $casual = DB::all("SELECT id FROM leave_types WHERE counts_from_id IS NULL AND (name LIKE '%casual%' OR name LIKE '%عارض%')");
        $annual = DB::all("SELECT id FROM leave_types WHERE days_per_year IS NOT NULL AND counts_from_id IS NULL
                             AND (name LIKE '%annual%' OR name LIKE '%اعتياد%' OR name LIKE '%سنوي%' OR name LIKE '%سنويه%')");
        if (count($casual) === 1 && count($annual) === 1 && $casual[0]['id'] !== $annual[0]['id']) {
            DB::update('leave_types', ['counts_from_id' => $annual[0]['id']], 'id = ?', [$casual[0]['id']]);
        }
    }

    /**
     * HR now decides the requests of core staff and heads of collection; the CEO only sees them. A request still waiting
     * for the CEO's step: with no HR step before it, HR takes the step over; HR not decided yet: HR's decision is the
     * last; HR already approved: the request is approved.
     */
    private static function hrDecidesForCeo(): void
    {
        foreach (DB::all("SELECT * FROM approval_steps WHERE role = 'ceo' AND status IN ('pending','waiting') ORDER BY id") as $s) {
            $key = [$s['request_type'], $s['request_id'], $s['step_order']];
            $hr = DB::one("SELECT * FROM approval_steps WHERE request_type = ? AND request_id = ? AND step_order < ? AND role = 'hr' ORDER BY step_order DESC LIMIT 1", $key);
            if (!$hr) {
                DB::update('approval_steps', ['role' => 'hr', 'approver_id' => null], 'id = ?', [$s['id']]);
            } elseif ($s['status'] === 'waiting') {
                DB::run('DELETE FROM approval_steps WHERE id = ?', [$s['id']]);
            } else {
                DB::update('approval_steps', ['status' => 'skipped'], 'id = ?', [$s['id']]);
                $table = Workflow::TABLES[$s['request_type']] ?? null;
                $data = ['status' => 'approved'] + ($s['request_type'] === 'leave' ? ['reviewed_by' => $hr['acted_by'], 'reviewed_at' => $hr['acted_at'] ?? now()] : []);
                if ($table && DB::update($table, $data, "id = ? AND status = 'pending'", [$s['request_id']])) {
                    Notifier::decided($s['request_type'], (int) $s['request_id'], 'approved');
                }
            }
        }
    }

    /** True when the database is older than this code and needs migrate(). */
    public static function needsMigration(): bool
    {
        return Settings::get('schema_version', '1') !== (string) self::SCHEMA_VERSION && self::isInstalled();
    }

    /**
     * Brings an existing database up to date. Every step checks before it changes anything,
     * so running it twice (or on a fresh install) is harmless.
     */
    public static function migrate(): void
    {
        self::createSchema(); // creates tables added in newer versions
        $version = (int) Settings::get('schema_version', '1');

        if ($version < 2) {
            self::addColumn('employees', 'team_leader_id', 'INT UNSIGNED NULL AFTER shift_id');
            self::addForeignKey('employees', 'fk_emp_team_leader', 'team_leader_id', 'employees(id) ON DELETE SET NULL');
            self::addColumn('departments', 'manager_id', 'INT UNSIGNED NULL AFTER name');
            self::addForeignKey('departments', 'fk_dept_manager', 'manager_id', 'employees(id) ON DELETE SET NULL');
            if (self::addColumn('leave_types', 'waiting_months', 'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER paid')) {
                DB::run('UPDATE leave_types SET waiting_months = 3 WHERE days_per_year IS NOT NULL');
            }
            DB::pdo()->exec("ALTER TABLE attendance_logs MODIFY source ENUM('device','webauthn','kiosk','manual','import') NOT NULL");
            // Leave requests that were pending before the approval chain existed wait for HR.
            DB::run(
                "INSERT INTO approval_steps (request_type, request_id, employee_id, step_order, role, status)
                 SELECT 'leave', lr.id, lr.employee_id, 1, 'hr', 'pending' FROM leave_requests lr
                  WHERE lr.status = 'pending'
                    AND NOT EXISTS (SELECT 1 FROM approval_steps s WHERE s.request_type = 'leave' AND s.request_id = lr.id)"
            );
        }

        // Versions 3 and 4 only add tables (email_queue, notifications), which createSchema() above creates.

        if ($version < 5) {
            self::addColumn('departments', 'team_leader_id', 'INT UNSIGNED NULL AFTER name');
            self::addForeignKey('departments', 'fk_dept_team_leader', 'team_leader_id', 'employees(id) ON DELETE SET NULL');
        }

        if ($version < 6) { // branches (table created above), sick-leave attachments
            self::addColumn('employees', 'branch_id', 'INT UNSIGNED NULL AFTER department_id');
            self::addForeignKey('employees', 'fk_emp_branch', 'branch_id', 'branches(id) ON DELETE SET NULL');
            self::addColumn('devices', 'branch_id', 'INT UNSIGNED NULL AFTER location');
            self::addForeignKey('devices', 'fk_device_branch', 'branch_id', 'branches(id) ON DELETE SET NULL');
            if (self::addColumn('leave_types', 'requires_attachment', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER waiting_months')) {
                DB::run("UPDATE leave_types SET requires_attachment = 1 WHERE name LIKE '%sick%' OR name LIKE '%مرض%'");
            }
            self::addColumn('leave_requests', 'attachment', 'VARCHAR(80) NULL AFTER reason');
            self::addColumn('leave_requests', 'attachment_name', 'VARCHAR(255) NULL AFTER attachment');
            self::addColumn('leave_requests', 'attachment_mime', 'VARCHAR(60) NULL AFTER attachment_name');
        }

        if ($version < 7) { // companies & banks above branches (table created above), Finance approval of payroll
            self::addColumn('branches', 'company_id', 'INT UNSIGNED NULL AFTER id');
            if (self::hasIndex('branches', 'name')) { // branch names are now unique per company
                DB::pdo()->exec('ALTER TABLE branches DROP INDEX `name`');
            }
            if (!self::hasIndex('branches', 'uq_branch_name')) {
                DB::pdo()->exec('ALTER TABLE branches ADD UNIQUE KEY uq_branch_name (company_id, name)');
            }
            self::addForeignKey('branches', 'fk_branch_company', 'company_id', 'companies(id) ON DELETE CASCADE');
            self::addColumn('employees', 'company_id', 'INT UNSIGNED NULL AFTER department_id');
            self::addForeignKey('employees', 'fk_emp_company', 'company_id', 'companies(id) ON DELETE SET NULL');
            DB::pdo()->exec("ALTER TABLE users MODIFY role ENUM('admin','hr','finance','employee') NOT NULL DEFAULT 'employee'");
            DB::pdo()->exec("ALTER TABLE payroll_runs MODIFY status ENUM('draft','submitted','finalized') NOT NULL DEFAULT 'draft'");
            self::addColumn('payroll_runs', 'submitted_by', 'INT UNSIGNED NULL AFTER created_at');
            self::addColumn('payroll_runs', 'submitted_at', 'DATETIME NULL AFTER submitted_by');
            self::addColumn('payroll_runs', 'approved_by', 'INT UNSIGNED NULL AFTER submitted_at');
            self::addColumn('payroll_runs', 'finance_note', 'VARCHAR(500) NULL AFTER approved_by');
            self::addForeignKey('payroll_runs', 'fk_run_submitter', 'submitted_by', 'users(id) ON DELETE SET NULL');
            self::addForeignKey('payroll_runs', 'fk_run_approver', 'approved_by', 'users(id) ON DELETE SET NULL');
        }
        if ($version < 8) { // per-user permissions; teams inside companies and banks (the teams table comes from schema.sql)
            self::addColumn('users', 'permissions', 'VARCHAR(500) NULL AFTER role');
            self::addColumn('employees', 'team_id', 'INT UNSIGNED NULL AFTER company_id');
            self::addForeignKey('employees', 'fk_emp_team', 'team_id', 'teams(id) ON DELETE SET NULL');
        }
        if ($version < 9) { // teams inside a team (e.g. "PIL Active" inside CIB "Active")
            self::addColumn('teams', 'parent_id', 'INT UNSIGNED NULL AFTER company_id');
            self::addForeignKey('teams', 'fk_team_parent', 'parent_id', 'teams(id) ON DELETE SET NULL');
        }
        if ($version < 10) { // payslip deductions shown in days: keep each payslip's daily rate
            if (self::addColumn('payslips', 'daily_rate', 'DECIMAL(12,4) NOT NULL DEFAULT 0 AFTER base_salary')) {
                DB::run('UPDATE payslips SET daily_rate = base_salary / ?', [max(1, Settings::float('day_divisor'))]);
            }
        }
        if ($version < 11) { // a head of collection on each team approves after the team leader, before HR
            self::addColumn('teams', 'head_id', 'INT UNSIGNED NULL AFTER team_leader_id');
            self::addForeignKey('teams', 'fk_team_head', 'head_id', 'employees(id) ON DELETE SET NULL');
            DB::pdo()->exec("ALTER TABLE approval_steps MODIFY role ENUM('team_leader','head','manager','hr') NOT NULL");
        }
        // Version 12 only adds a table (holiday_teams: teams that work on a holiday), which createSchema() above creates.
        if ($version < 13) { // terminals the server downloads from by IP (port 4370) instead of terminals that push
            self::addColumn('devices', 'mode', "ENUM('push','pull') NOT NULL DEFAULT 'push' AFTER branch_id");
            self::addColumn('devices', 'ip_address', 'VARCHAR(255) NULL AFTER mode');
            self::addColumn('devices', 'port', 'INT UNSIGNED NULL AFTER ip_address');
            self::addColumn('devices', 'comm_key', 'INT UNSIGNED NULL AFTER port');
            self::addColumn('devices', 'transport', "ENUM('auto','tcp','udp') NOT NULL DEFAULT 'auto' AFTER comm_key");
            self::addColumn('devices', 'last_pull_at', 'DATETIME NULL AFTER transport');
            self::addColumn('devices', 'last_error', 'VARCHAR(255) NULL AFTER last_pull_at');
        }
        if ($version < 14) { // emails with attachments (messages from HR) and payslip emails; the message tables come from createSchema()
            self::addColumn('email_queue', 'attachments', 'TEXT NULL AFTER body_text');
            if (self::addColumn('payslips', 'emailed_at', 'DATETIME NULL AFTER note')) {
                DB::run("UPDATE payslips p JOIN payroll_runs r ON r.id = p.run_id SET p.emailed_at = r.finalized_at WHERE r.status = 'finalized'"); // don't announce old payslips
            }
        }
        if ($version < 15) { // each team's own weekly hours; its special days (team_days) come from createSchema()
            self::addColumn('teams', 'schedule', 'VARCHAR(400) NULL AFTER head_id');
            self::addColumn('teams', 'schedule_grace', 'SMALLINT UNSIGNED NULL AFTER schedule');
        }
        if ($version < 16) { // the people on each terminal, to link terminal numbers to employees; device_users comes from createSchema()
            self::addColumn('devices', 'users_read_at', 'DATETIME NULL AFTER operlog_stamp');
        }
        if ($version < 17) { // the CEO approves core staff's requests after HR; employees who left the company
            DB::pdo()->exec("ALTER TABLE approval_steps MODIFY role ENUM('team_leader','head','manager','hr','ceo') NOT NULL");
            self::addColumn('employees', 'left_on', 'DATE NULL AFTER status');
            self::addColumn('employees', 'left_reason', "VARCHAR(20) NULL AFTER left_on");
            self::addColumn('employees', 'left_note', 'VARCHAR(255) NULL AFTER left_reason');
        }
        if ($version < 18) { // the role and pages the logins of a department's staff get
            self::addColumn('departments', 'login_role', 'VARCHAR(10) NULL AFTER manager_id');
            self::addColumn('departments', 'login_permissions', 'VARCHAR(255) NULL AFTER login_role');
        }
        if ($version < 19) { // each type of email: automatic / after HR approves / off, its time of day, who gets it
            DB::pdo()->exec("ALTER TABLE email_queue MODIFY status ENUM('pending','sending','sent','failed','held','discarded') NOT NULL DEFAULT 'pending'");
            self::addColumn('email_queue', 'kind', 'VARCHAR(20) NULL AFTER attachments');
            self::addColumn('email_queue', 'send_after', 'DATETIME NULL AFTER status');
            self::addColumn('email_queue', 'decided_by', 'INT UNSIGNED NULL AFTER send_after');
            self::addColumn('email_queue', 'decided_at', 'DATETIME NULL AFTER decided_by');
            // the old on / off switches become the new types' modes
            foreach (['notify_employee_decisions' => 'decision', 'email_payslips' => 'payslip', 'email_late' => 'late', 'email_absent' => 'absent', 'email_monthly' => 'monthly'] as $old => $type) {
                if (DB::val('SELECT `value` FROM settings WHERE `key` = ?', [$old]) === '0') {
                    Settings::set("mail_{$type}_mode", 'off');
                }
            }
            $day = (string) DB::val("SELECT `value` FROM settings WHERE `key` = 'attendance_mail_day'");
            if ($day !== '') { // lateness and absence now each have their own time, so each remembers its last day
                Settings::set('mail_day_late', $day);
                Settings::set('mail_day_absent', $day);
            }
        }
        if ($version < 20) { // complaints and private requests (tables from createSchema): HR who handle requests answer them
            foreach (DB::all("SELECT id, permissions FROM users WHERE role = 'hr' AND permissions IS NOT NULL") as $u) {
                $pages = explode(',', (string) $u['permissions']);
                if (in_array('requests', $pages, true) && !in_array('complaints', $pages, true)) {
                    DB::update('users', ['permissions' => implode(',', [...$pages, 'complaints'])], 'id = ?', [$u['id']]);
                }
            }
            foreach (DB::all("SELECT id, login_permissions FROM departments WHERE login_role = 'hr' AND login_permissions IS NOT NULL") as $d) {
                $pages = explode(',', (string) $d['login_permissions']);
                if (in_array('requests', $pages, true) && !in_array('complaints', $pages, true)) {
                    DB::update('departments', ['login_permissions' => implode(',', [...$pages, 'complaints'])], 'id = ?', [$d['id']]);
                }
            }
        }
        if ($version < 21) { // a photo of each mission
            self::addColumn('missions', 'attachment', 'VARCHAR(80) NULL AFTER purpose');
            self::addColumn('missions', 'attachment_name', 'VARCHAR(255) NULL AFTER attachment');
            self::addColumn('missions', 'attachment_mime', 'VARCHAR(60) NULL AFTER attachment_name');
        }
        if ($version < 22) { // casual leave is part of the annual leave's total balance
            if (self::addColumn('leave_types', 'counts_from_id', 'INT UNSIGNED NULL AFTER days_per_year')) {
                self::casualFromAnnual();
            }
        }
        if ($version < 23) { // the total balance of 21 days is annual 14 + casual 7 (it was annual 21 + casual 6)
            foreach (DB::all('SELECT c.id AS casual, a.id AS annual FROM leave_types c JOIN leave_types a ON a.id = c.counts_from_id
                               WHERE a.days_per_year = 21 AND c.days_per_year = 6') as $r) {
                DB::update('leave_types', ['days_per_year' => 14], 'id = ?', [$r['annual']]);
                DB::update('leave_types', ['days_per_year' => 7], 'id = ?', [$r['casual']]);
            }
        }

        if ($version < 24) { // the employee's address and reference number; overtime in days (days off and holidays worked)
            self::addColumn('employees', 'reference_number', 'VARCHAR(60) NULL AFTER national_id');
            self::addColumn('employees', 'address', 'VARCHAR(255) NULL AFTER reference_number');
            self::addColumn('payslips', 'overtime_days', 'DECIMAL(5,1) NOT NULL DEFAULT 0 AFTER overtime_minutes');
            self::hrDecidesForCeo();
            // the CEO is now a login role: the CEO chosen in Settings gets it when theirs is an employee login
            DB::pdo()->exec("ALTER TABLE users MODIFY role ENUM('admin','hr','finance','employee','ceo') NOT NULL DEFAULT 'employee'");
            if ($ceo = (int) Settings::get('ceo_id')) {
                DB::run("UPDATE users SET role = 'ceo', permissions = NULL WHERE employee_id = ? AND role = 'employee'", [$ceo]);
            }
        }

        if ($version < 25) { // the CEO sees attendance and payroll: CEO logins with no pages chosen take the role's pages
            DB::run("UPDATE users SET permissions = NULL WHERE role = 'ceo' AND permissions = ''");
        }

        if ($version < 26) { // the CEO sees the leaves too: CEO logins whose pages were chosen get it added
            DB::run("UPDATE users SET permissions = NULL WHERE role = 'ceo' AND permissions = ''");
            DB::run("UPDATE users SET permissions = CONCAT(permissions, ',leaves_view') WHERE role = 'ceo' AND permissions IS NOT NULL AND FIND_IN_SET('leaves_view', permissions) = 0");
        }

        if ($version < 27) { // phone / laptop fingerprint is now an extra the admin turns on: it stays on only where it was used this past month
            if (DB::val("SELECT 1 FROM attendance_logs WHERE source IN ('webauthn','kiosk') AND punch_time >= ? LIMIT 1", [date('Y-m-d H:i:s', strtotime('-30 days'))])) {
                Settings::set('browser_fingerprint', '1');
            }
        }

        if ($version < 28) { // IP terminals: where the last download stopped, so the next one reads only the punches after it
            self::addColumn('devices', 'att_next', 'INT UNSIGNED NULL AFTER log_count');
            self::addColumn('devices', 'att_mark', 'VARCHAR(80) NULL AFTER att_next');
        }

        if ($version < 29) { // IP terminals: when the terminal last answered, even if the download then stopped
            self::addColumn('devices', 'last_contact_at', 'DATETIME NULL AFTER last_seen_at');
        }

        if ($version < 30) {
            self::addColumn('leave_requests', 'days_by_year', 'TEXT NULL AFTER days');
        }
        if ($version < 31) {
            self::addColumn('devices', 'attendance_only', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER transport');
        }
        if ($version < 32) { // IP terminals: the latest punches first, the older ones after them; the list of people before the punches
            self::addColumn('devices', 'att_gap_from', 'INT UNSIGNED NULL AFTER att_mark');
            self::addColumn('devices', 'att_gap_to', 'INT UNSIGNED NULL AFTER att_gap_from');
            self::addColumn('devices', 'users_try_at', 'DATETIME NULL AFTER users_read_at');
            self::addColumn('devices', 'diagnosis', 'TEXT NULL AFTER users_try_at');
        }
        if ($version < 33) { // IP terminals: punches as they happen; old punches stay on the terminal unless asked for
            self::addColumn('devices', 'att_since', 'DATE NULL AFTER att_gap_to');
            self::addColumn('devices', 'live_at', 'DATETIME NULL AFTER last_contact_at');
            self::addColumn('devices', 'live_info', 'VARCHAR(255) NULL AFTER live_at');
            DB::run("UPDATE devices SET att_since = ?, att_gap_from = NULL, att_gap_to = NULL WHERE mode = 'pull' AND att_since IS NULL", [today()]);
        }
        if ($version < 34) { // from today on, also where older punches were asked for by mistake ("Re-download" said a month ago)
            DB::run("UPDATE devices SET att_since = ?, att_gap_from = NULL, att_gap_to = NULL WHERE mode = 'pull'", [today()]);
            DB::run("UPDATE devices SET last_error = NULL WHERE mode = 'pull' AND last_error LIKE '%while reading punches%'");   // tried again at once
        }
        if ($version < 35) { // HR can take half a day off someone's absences
            DB::run('ALTER TABLE payslips MODIFY absent_days DECIMAL(5,1) NOT NULL DEFAULT 0');
            Settings::set('early_deduction_rate', (string) Settings::get('late_deduction_rate')); // one rate for both until now
            if (Settings::float('permission_max_hours_month') <= 0) {
                Settings::set('permission_max_hours_month', '2'); // the company's rule; missions have no limit
            }
        }
        if ($version < 36) { // the number on the terminals is the employee code (code 30 = number 30), linked by itself; pin_choices comes from createSchema()
            PinLink::keepOldLinks();
            PinLink::autoQuietly();
        }
        if ($version < 37) { // the company's attendance policy: a table of lateness on each shift, violations in days, overtime to the nearest hour
            self::addColumn('shifts', 'late_rules', 'VARCHAR(500) NULL AFTER weekend_days');
            self::addColumn('payslips', 'cuts', 'VARCHAR(255) NULL AFTER late_deduction');
            self::addColumn('attendance_adjustments', 'cut_days', 'DECIMAL(5,2) NULL AFTER early_minutes');
            self::addColumn('attendance_adjustments', 'penalty_days', 'DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER cut_days');
            self::addColumn('attendance_adjustments', 'penalty_kind', 'VARCHAR(20) NULL AFTER penalty_days');
            foreach (self::POLICY_SETTINGS as $key) {
                Settings::set($key, Settings::DEFAULTS[$key]);
            }
            if (DB::val('SELECT 1 FROM shifts LIMIT 1')) { // else seedDefaults() makes both
                self::internationalShift();
            }
        }
        if ($version < 38) { // the policy above, and lateness inside the grace period is counted (without a deduction)
            PayrollService::recalculateDrafts();
        }
        if ($version < 39) { // leave years start on the hire date; 15 days in the first one, 21 from the second
            if (self::addColumn('leave_types', 'first_year_days', 'DECIMAL(5,1) NULL AFTER days_per_year')) {
                self::specialDays('first_year_days');
            }
        }
        if ($version < 40) { // 30 days after 10 years of service or over age 50
            self::addColumn('employees', 'birth_date', 'DATE NULL AFTER national_id');
            if (self::addColumn('leave_types', 'senior_days', 'DECIMAL(5,1) NULL AFTER first_year_days')) {
                self::specialDays('senior_days');
            }
        }
        if ($version < 41) { // the first absence of a month costs the day itself, not a day and a quarter
            if (Settings::float('absence_deduction_rate') === 1.25) {
                Settings::set('absence_deduction_rate', '1');
                PayrollService::recalculateDrafts();
            }
        }
        if ($version < 42 && self::addColumn('departments', 'is_collection', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER manager_id')) { // whose staff must be in a team
            foreach (DB::all('SELECT id, name FROM departments') as $d) {
                if (Collection::isName($d['name'])) {
                    DB::update('departments', ['is_collection' => 1], 'id = ?', [$d['id']]);
                }
            }
        }
        if ($version < 44 && self::addColumn('team_days', 'extra', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER end_time')) {
            DB::run('UPDATE team_days SET extra = 0 WHERE work_date < ?', [today()]); // days already worked keep the way they were counted
        }
        if ($version < 45 && self::addColumn('payslips', 'branch_id', 'INT UNSIGNED NULL AFTER net_pay')) {
            self::addColumn('payslips', 'branch_name', 'VARCHAR(150) NULL AFTER branch_id');
            self::addForeignKey('payslips', 'fk_slip_branch', 'branch_id', 'branches(id) ON DELETE SET NULL');
            // Months closed before keep the branch their employees are in now: where they were then is not known
            DB::run("UPDATE payslips p JOIN payroll_runs r ON r.id = p.run_id JOIN employees e ON e.id = p.employee_id JOIN branches b ON b.id = e.branch_id
                        SET p.branch_id = b.id, p.branch_name = b.name WHERE r.status <> 'draft'");
        }
        Settings::set('schema_version', (string) self::SCHEMA_VERSION);
    }

    private static function hasIndex(string $table, string $index): bool
    {
        return (bool) DB::val(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        );
    }

    private static function hasColumn(string $table, string $column): bool
    {
        return (bool) DB::val(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
    }

    /** @return bool true when the column was added */
    private static function addColumn(string $table, string $column, string $definition): bool
    {
        if (self::hasColumn($table, $column)) {
            return false;
        }
        DB::pdo()->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        return true;
    }

    private static function addForeignKey(string $table, string $name, string $column, string $references): void
    {
        $exists = DB::val(
            "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
              WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
            [$table, $name]
        );
        if (!$exists) {
            DB::pdo()->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` FOREIGN KEY (`$column`) REFERENCES $references");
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
