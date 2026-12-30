<?php
declare(strict_types=1);

namespace App\Core;

final class Settings
{
    public const DEFAULTS = [
        'company_name'           => 'Sama Alwasl',
        'timezone'               => 'Africa/Cairo',
        'currency'               => 'EGP',
        'default_shift_id'       => '',
        'allow_registration'     => '1',    // employees create their own login (employee code + national ID)
        'absence_streak_days'    => '3',    // working days absent in a row that count as انقطاع on the dashboard
        // Payroll
        'day_divisor'            => '30',   // daily rate = monthly pay / divisor
        'day_rate_allowances'    => '1',    // the monthly pay of a day is the salary and the allowances (0 = the salary only)
        'pay_day_hours'          => '8',    // hours in a day's pay (minute rate = daily rate / them); 0 = the hours of the employee's shift
        'overtime_mode'          => 'hours', // days (a day off worked = a day) | hours (after the shift and on days off) | both (days off in days, after the shift in hours) | off
        'overtime_rate'          => '1',    // work on a day off or a holiday: daily (or minute) rate × this
        'overtime_hour_rate'     => '1',    // time after the shift: minute rate × this
        'overtime_min_minutes'   => '30',   // less work than this on a day off is not overtime
        'overtime_after_minutes' => '30',   // staying less than this after the shift is not overtime
        'overtime_half_day_hours' => '0',   // a day off worked for less than this counts half a day; 0 = always a whole day
        'overtime_round_minutes' => '60',   // overtime hours of a day are rounded to 1 / 15 / 30 / 60 minutes …
        'overtime_round_way'     => 'near', // … near (2:30 = 3 hours) | down (2:30 = 2 hours)
        // Attendance policy: deductions in days of pay (AttendancePolicy); the table of lateness is on each shift
        'late_mode'              => 'table', // table (each shift's table, in days) | minutes (every late minute, with the rates below)
        'late_show_free'         => '1',    // whoever comes after the start is late, also while it costs nothing (the grace period)
        'late_after_grace'       => '0',    // by the minute: lateness counted from the end of the grace period instead of the shift start
        'late_deduction_rate'    => '1',    // by the minute: late minute deduction multiplier
        'early_deduction_rate'   => '1',    // by the minute: early-leave minute deduction multiplier
        'early_leave_days'       => '0.5',  // leaving before the end without permission
        'early_leave_grace'      => '15',   // leaving up to so many minutes early costs nothing
        'missing_punch_days'     => '0.5',  // one punch only that day
        'absence_deduction_rate' => '1',    // an absence without permission or leave: the day itself
        'absence_repeat_from'    => '2',    // from which absence of the month it is repeated; 0 = never
        'absence_repeat_days'    => '3',    // a repeated absence: the day and two more
        'tampering_days'         => '1',    // tampering with the attendance: what the form starts with when HR records it
        'payroll_finance_approval' => '1',  // HR sends the month's payroll to Finance, which approves it before payslips are released
        // Phone / laptop fingerprint (WebAuthn) and the kiosk: an extra the admin turns on. Off = attendance comes from the fingerprint terminals only
        'browser_fingerprint'    => '0',
        'allow_self_punch'       => '1',    // with it on: employees punch from their own phone / laptop (the kiosk works either way)
        'punch_allowed_ips'      => '',     // e.g. "192.168.1.0/24, 10.0.0.5" — empty = anywhere
        'min_punch_interval'     => '1',    // minutes between two punches of the same employee
        'webauthn_attachment'    => 'platform', // platform = built-in sensor only, any = also USB keys / phones
        'kiosk_key'              => '',
        // Fingerprint terminals
        'auto_register_devices'  => '1',    // unknown terminals appear as "pending approval"
        'auto_sync_devices'      => '1',    // push employee changes to terminals automatically
        'sync_fingerprints'      => '1',    // copy fingerprints enrolled on one terminal to the others
        'device_sync_clock'      => '1',    // set the clock of IP terminals to the server time when it is off by > 1 min
        'device_use_punch_state' => '0',    // trust the in/out key pressed on the terminal
        'device_auto_pull'       => '1',    // receive punches from IP terminals by itself
        // Approval chain for leaves, permissions and missions: team leader → head of collection (else administrative manager) → HR
        'approval_team_leader'   => '1',
        'approval_head'          => '1',    // head of collection (set on each team)
        'approval_manager'       => '1',
        'approval_hr'            => '1',
        'admin_manager_id'       => '',     // company-wide administrative manager (employee id) when a department has none
        'ceo_id'                 => '',     // the CEO: the employee whose login has the CEO role (set from the login, not the Settings page)
        // Permissions (إذن)
        'permission_max_per_month'   => '2', // 0 = no limit; what is not used is not carried to the next month
        'permission_max_hours_each'  => '2', // longest permission, 0 = no limit
        'permission_max_hours_month' => '4', // 0 = no limit
        // Missions (مأمورية)
        'mission_max_hours_month'    => '0', // 0 = no limit; a whole day counts the employee's hours that day
        'mission_requires_attachment' => '1', // employees send a photo of the mission with the request
        // Leave of long service (30 days): from which completed years of service, or which age; 0 = not used
        'leave_senior_years'         => '10',
        'leave_senior_age'           => '50',
        // Backup (Settings → Backup)
        'backup_auto'                => '1',    // every day by itself
        'backup_time'                => '02:00', // … by the first page opened after this time
        'backup_keep_days'           => '30',
        'backup_folder'              => '',     // empty = Backup::defaultFolder()
        'backup_copy_to'             => '',     // a second place outside this computer
        // Email notifications
        'mail_enabled'               => '0',
        'mail_driver'                => 'smtp', // smtp | mail | log
        'smtp_host'                  => '',
        'smtp_port'                  => '587',
        'smtp_encryption'            => 'tls',  // tls (587) | ssl (465) | none
        'smtp_username'              => '',
        'smtp_password'              => '',
        'mail_from_address'          => '',
        'mail_from_name'             => '',
        'mail_language'              => 'ar',
        'hr_notify_emails'           => '',     // comma separated; empty = emails of HR users' employee records
        // each type of email (EmailTypes::TYPES): mail_<type>_mode (auto | approve | off), mail_<type>_time (HH:MM or empty),
        // mail_<type>_to (employee,team_leader,hr) — Settings → Emails: when and to whom
        'mail_day_late'              => '',     // last day whose lateness emails went out
        'mail_day_absent'            => '',     // last day whose absence emails went out
        'mail_next_due'              => '',     // when the next email waiting for its time of day is due
        'attendance_mail_month'      => '',     // last month whose summary went out
    ];

    /** @var array<string,string>|null */
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            try {
                $rows = DB::all('SELECT `key`, `value` FROM settings');
            } catch (\PDOException) {
                return self::DEFAULTS; // not installed yet
            }
            self::$cache = self::DEFAULTS;
            foreach ($rows as $row) {
                self::$cache[$row['key']] = $row['value'];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::all()[$key] ?? $default;
    }

    public static function int(string $key): int
    {
        return (int) self::get($key, '0');
    }

    public static function float(string $key): float
    {
        return (float) self::get($key, '0');
    }

    public static function bool(string $key): bool
    {
        return self::get($key, '0') === '1';
    }

    public static function set(string $key, string $value): void
    {
        DB::run('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [$key, $value]);
        if (self::$cache !== null) {
            self::$cache[$key] = $value;
        }
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function applyTimezone(): void
    {
        $tz = self::get('timezone', 'Africa/Cairo');
        if (!@date_default_timezone_set($tz)) {
            date_default_timezone_set('UTC');
        }
    }
}
