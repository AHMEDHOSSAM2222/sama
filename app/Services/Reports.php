<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;

/**
 * Every report of the system in one list: its name, who may open it, and the filters it takes. ReportData makes the rows,
 * ReportFile the Excel and PDF files. Other pages offer the same reports with export_buttons().
 *
 * Who sees what: staff with the page of a report see everyone in it; a team leader or a head of collection gets the
 * attendance and request reports, with only their own people in them; other employees have the buttons on their own pages.
 */
final class Reports
{
    /** @return array<string, array{0:string, 1:string}> topic => [name, icon] */
    public static function topics(): array
    {
        return [
            'absence' => [__('Absence'), 'x'], 'attendance' => [__('Attendance'), 'clock'], 'overtime' => [__('Overtime'), 'plus'], 'requests' => [__('Requests'), 'check'],
            'payroll' => [__('Payroll'), 'money'], 'employees' => [__('Employees'), 'users'], 'company' => [__('Company'), 'building'],
        ];
    }

    /**
     * key => topic, title, about, for (pages that open it, or 'admin' / 'complaints'), filters (period, month, year, people, status), rows (ReportData),
     *        max (days in one report), leader (team leaders have it too)
     */
    private static function all(): array
    {
        $period = ['period', 'people'];
        $attendance = static fn (string $topic, string $rows, string $title, string $about, array $filters = ['period', 'people'], int $max = 366): array
            => ['topic' => $topic, 'rows' => $rows, 'title' => $title, 'about' => $about, 'filters' => $filters, 'for' => Auth::SEE_ATTENDANCE, 'leader' => true, 'max' => $max];
        $requests = static fn (string $rows, string $title, string $about, array $filters = ['period', 'people', 'status']): array
            => ['topic' => 'requests', 'rows' => $rows, 'title' => $title, 'about' => $about, 'filters' => $filters, 'for' => Auth::SEE_REQUESTS, 'leader' => true];
        $payroll = static fn (string $rows, string $title, string $about, array $filters = ['month', 'people']): array
            => ['topic' => 'payroll', 'rows' => $rows, 'title' => $title, 'about' => $about, 'filters' => $filters, 'for' => Auth::SEE_PAYROLL];
        $employees = static fn (string $rows, string $title, string $about, array $filters = ['people']): array
            => ['topic' => 'employees', 'rows' => $rows, 'title' => $title, 'about' => $about, 'filters' => $filters, 'for' => ['employees']];
        $company = static fn (string $rows, string $title, string $about, array $filters = [], array|string $for = ['organization']): array
            => ['topic' => 'company', 'rows' => $rows, 'title' => $title, 'about' => $about, 'filters' => $filters, 'for' => $for];

        return [
            'absence-days' => $attendance('absence', 'absenceDays', __('Absence by day'), __('Every day somebody was absent, and what it takes off their month.')),
            'absence-months' => $attendance('absence', 'absenceMonths', __('Absence by month'), __('Absent days of each month of the year, side by side.'), ['year', 'people']),
            'absence-employees' => $attendance('absence', 'absenceEmployees', __('Absence by employee'), __('How many days each one was absent, on which dates, and the deduction.')),
            'absence-runs' => $attendance('absence', 'absenceRuns', __('Absence in a row'), __('Who was absent two working days or more one after another.')),
            'absence-teams' => $attendance('absence', 'absenceTeams', __('Absence by team'), __('Each team and department: how many were absent and the rate.')),

            'attendance-days' => $attendance('attendance', 'attendanceDays', __('Daily attendance'), __('Check in, check out, hours, lateness and status of everyone, day by day.'), ['period', 'people', 'day-status'], 93),
            'attendance-months' => $attendance('attendance', 'attendanceMonths', __('Monthly attendance'), __('The month of each employee in one line: present, late, absent, leave, overtime, deductions.'), ['month', 'people']),
            'attendance-sheet' => $attendance('attendance', 'attendanceSheet', __('Attendance sheet'), __('The whole month on one sheet, a letter for every day.'), ['month', 'people']),
            'attendance-teams' => $attendance('attendance', 'attendanceTeams', __('Attendance by team'), __('Each team and department: attendance, lateness, absence, hours.')),
            'late-days' => $attendance('attendance', 'late', __('Lateness by day'), __('Every time somebody came late, by how much, and the deduction.')),
            'late-employees' => $attendance('attendance', 'lateEmployees', __('Lateness by employee'), __('How often and how long each one was late or left early, and the missing punches.')),
            'early-leave' => $attendance('attendance', 'early', __('Early leave'), __('Who left before the end of the shift.')),
            'missing-punch' => $attendance('attendance', 'missingPunch', __('Missing punch'), __('Days with one punch only: no check-in or no check-out.')),
            'punches' => $attendance('attendance', 'punches', __('Punch log'), __('Every punch as the terminals sent it.'), $period, 93),
            'adjustments' => ['leader' => false] + $attendance('attendance', 'adjustments', __('Changes made by HR'), __('What HR took off or added to people\'s months, why and who did it.')),

            'overtime-days' => $attendance('overtime', 'overtimeDays', __('Overtime by day'), __('Every overtime: the day, the times and how much it counts.')),
            'overtime-employees' => $attendance('overtime', 'overtimeEmployees', __('Overtime by employee'), __('The overtime of each employee in the period.')),
            'overtime-teams' => $attendance('overtime', 'overtimeTeams', __('Overtime by team'), __('The overtime of each team and department.')),
            'special-days' => ['leader' => false] + $attendance('overtime', 'specialDays', __('Special days of the teams'), __('Overtime asked from a team, changed hours and company days off.'), ['period', 'team']),

            'leaves' => $requests('leaves', __('Leaves'), __('Leave requests with their type, days, status and who decided.')),
            'leave-balances' => $requests('leaveBalances', __('Leave balances'), __('What each employee is entitled to, used and has left.'), ['year', 'people']),
            'permissions' => $requests('permissions', __('Permissions'), __('Permissions with their times and minutes.')),
            'missions' => $requests('missions', __('Missions'), __('Missions with their place, purpose and times.')),

            'payroll' => $payroll('payroll', __('Payroll of the month'), __('The pay sheet: base, allowances, overtime, deductions and net pay.')),
            'payroll-deductions' => $payroll('payrollDeductions', __('Deductions'), __('What was taken off each one and why.')),
            'payroll-branches' => $payroll('payrollBranches', __('Payroll by branch'), __('What each branch costs in the month.')),
            'payroll-teams' => $payroll('payrollTeams', __('Payroll by team'), __('What each team and department costs in the month.')),
            'payroll-months' => $payroll('payrollMonths', __('Payroll by month'), __('The totals of each month of the year.'), ['year']),

            'employees' => $employees('employees', __('Employee list'), __('Everyone with their job, team, branch and contact details.'), ['people', 'employee-status']),
            'employees-new' => $employees('newEmployees', __('New employees'), __('Who joined in the period.'), $period),
            'employees-left' => $employees('leftEmployees', __('Employees who left'), __('Who left in the period, when and why.'), $period),
            'employees-missing' => $employees('missingData', __('Missing employee data'), __('What is still to be filled in for each employee.')),
            'documents' => $employees('documents', __('Employee documents'), __('Uploaded documents and when they expire.')),

            'branches' => $company('branches', __('Branches'), __('Each branch with its teams, employees and terminals.')),
            'teams' => $company('teams', __('Teams'), __('Each team with its client, team leader and head of collection.')),
            'team-members' => $company('teamMembers', __('Members of the teams'), __('Who is in each team.'), ['people']),
            'clients' => $company('clients', __('Clients'), __('Each client with its teams and employees.')),
            'departments' => $company('departments', __('Departments'), __('Each department with its manager and employees.')),
            'shifts' => $company('shifts', __('Shifts'), __('The shifts, their days off and who is on them.')),
            'holidays' => $company('holidays', __('Public holidays'), __('The holidays of the year.'), ['year']),
            'leave-types' => $company('leaveTypes', __('Leave types'), __('The leave types and their days.'), [], ['requests']),
            'terminals' => $company('terminals', __('Fingerprint terminals'), __('The terminals, their users and last contact.'), [], ['devices']),
            'messages' => $company('messages', __('Messages to employees'), __('What HR sent and how many read it.'), ['period'], ['messages']),
            'complaints' => $company('complaints', __('Complaints and requests'), __('Their subjects and status, without what was written.'), $period, 'complaints'),
            'users' => $company('users', __('Users and permissions'), __('Every login, its role and pages.'), [], 'admin'),
        ];
    }

    // ================================================================== who sees what

    /** The people of a team leader who has no attendance or requests page; null for everyone else. */
    private static function team(array $user): ?array
    {
        static $of = [];
        $id = (int) ($user['employee_id'] ?? 0);
        return $of[$id] ??= $id ? Team::memberIds($id) : [];
    }

    /** null: not theirs; [] : everyone; otherwise the only people they see in it. */
    private static function scope(array $report, array $user): ?array
    {
        $opens = match ($report['for']) {
            'admin' => Auth::isAdmin($user),
            'complaints' => Complaint::seesAll($user),
            default => Auth::can($report['for'], $user),
        };
        if ($opens) {
            return [];
        }
        return !empty($report['leader']) && ($team = self::team($user)) ? $team : null;
    }

    /** The reports this user may open. @return array<string, array> */
    public static function forUser(array $user): array
    {
        return array_filter(self::all(), static fn (array $r): bool => self::scope($r, $user) !== null);
    }

    /** One report for this user, with 'only': the people they see in it (null: everyone); null when it is not theirs. */
    public static function find(string $key, array $user): ?array
    {
        $report = self::all()[$key] ?? null;
        $scope = $report ? self::scope($report, $user) : null;
        return $scope === null ? null : $report + ['key' => $key, 'only' => $scope ?: null];
    }

    // ================================================================== filters

    /** What the visitor chose, with sensible values for what they did not. 'cut': the period was longer than the report takes. */
    public static function filters(array $report): array
    {
        $has = static fn (string $f): bool => in_array($f, $report['filters'], true);
        $f = [];
        if ($has('period')) {
            $f['from'] = valid_date(input('from')) ? (string) input('from') : date('Y-m-01');
            $f['to'] = valid_date(input('to')) ? (string) input('to') : (valid_date(input('from')) ? max(today(), $f['from']) : today());
            if ($f['to'] < $f['from']) {
                [$f['from'], $f['to']] = [$f['to'], $f['from']];
            }
            $last = add_days($f['from'], ($report['max'] ?? 366) - 1);
            $f['cut'] = $f['to'] > $last;
            $f['to'] = min($f['to'], $last);
        }
        if ($has('month')) {
            $f['month'] = valid_month(input('month')) ? (string) input('month')
                : ($report['topic'] === 'payroll' ? (string) (DB::val('SELECT MAX(period) FROM payroll_runs') ?: date('Y-m')) : date('Y-m'));
            [$f['from'], $f['to']] = month_bounds($f['month']);
        }
        if ($has('year')) {
            $year = (int) (input_int('year') ?? date('Y'));
            $f['year'] = $year >= 2000 && $year <= (int) date('Y') + 1 ? $year : (int) date('Y');
        }
        if ($has('people')) {
            $f += ['department_id' => input_int('department_id'), 'employee_id' => input_int('employee_id')] + org_filter();
        } elseif ($has('team')) {
            $f['team_id'] = input_int('team_id');
        }
        foreach (self::statuses($report) as $value => $label) {
            $f['status'] ??= (string) $value;
            if ($value !== '' && input('status') === (string) $value) {
                $f['status'] = (string) $value;
            }
        }
        return $f;
    }

    /** The choices of the status filter, the first one is what it starts with; [] without this filter. @return array<string, string> */
    public static function statuses(array $report): array
    {
        return match (true) {
            in_array('status', $report['filters'], true) => ['' => __('All statuses'), 'approved' => __('Approved'), 'pending' => __('Pending'), 'rejected' => __('Rejected'), 'cancelled' => __('Cancelled')],
            in_array('employee-status', $report['filters'], true) => ['active' => __('Active'), 'inactive' => __('Left'), 'all' => __('All')],
            in_array('day-status', $report['filters'], true) => ['' => __('All statuses')] + array_combine($s = ['present', 'late', 'absent', 'leave', 'mission', 'weekend', 'company_off', 'holiday'], array_map([ReportData::class, 'dayStatus'], $s)),
            default => [],
        };
    }

    /** "1 Dec 2026 – 30 Dec 2026", or the one day. */
    public static function periodLabel(string $from, string $to): string
    {
        return $from === $to ? self::day($from) : fmt_date($from) . ' – ' . fmt_date($to);
    }

    private static function day(string $date): string
    {
        return day_name((int) gmdate('w', wall_ts($date . ' 00:00:00')), false) . ' ' . fmt_date($date);
    }

    /** The branch chosen in the filter, '' for all of them. */
    private static function branch(array $f): string
    {
        $id = $f['branch_id'] ?? null;
        return $id === 'none' ? __('No branch') : ($id ? (string) DB::val('SELECT name FROM branches WHERE id = ?', [$id]) : '');
    }

    /** "-Cairo" at the end of a file's name, so that the files of two branches are told apart. */
    public static function fileBranch(array $f): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', self::branch($f)), '-');
        return $name === '' ? '' : '-' . $name;
    }

    /** What the report is for, under its title: the period and the names behind the filters. @return array<string, string> */
    private static function info(array $f, array $report): array
    {
        $name = static fn (string $table, mixed $id): string => $id ? (string) DB::val("SELECT name FROM $table WHERE id = ?", [$id]) : '';
        return array_filter([
            'Month' => isset($f['month']) ? fmt_month($f['month']) : '',
            'Year' => (string) ($f['year'] ?? ''),
            'Period' => !isset($f['month']) && !empty($f['from']) ? self::periodLabel($f['from'], $f['to']) : '',
            'Department' => $name('departments', $f['department_id'] ?? null),
            'Client' => $name('companies', $f['company_id'] ?? null),
            'Team' => $name('teams', $f['team_id'] ?? null),
            'Branch' => self::branch($f),
            'Employee' => !empty($f['employee_id']) ? self::employee((int) $f['employee_id'])['Employee'] : '',
            'Status' => match (true) {
                in_array($f['status'] ?? '', ['', 'all'], true) => '',
                in_array('day-status', $report['filters'], true) => ReportData::dayStatus($f['status']),
                default => self::statuses($report)[$f['status']] ?? __(['open' => 'Ongoing'][$f['status']] ?? ucfirst($f['status'])),
            },
        ], static fn ($v) => $v !== '');
    }

    // ================================================================== the report

    /** The report ready for the page or a file (ReportFile). */
    public static function build(array $report, array $f): array
    {
        if ($report['only'] ?? null) {
            $f['employee_ids'] = $report['only'];
        }
        $data = [ReportData::class, $report['rows']]($f);
        if (!empty($f['employee_id'])) { // one person: named at the top, not again in every line
            $data = self::withoutWho($data);
        }
        $when = $f['month'] ?? $f['year'] ?? (!empty($f['from']) ? $f['from'] . ($f['to'] !== $f['from'] ? '-' . $f['to'] : '') : today());
        $when .= self::fileBranch($f);
        return [
            'title' => $report['title'], 'file' => $report['key'] . '-' . $when, 'info' => self::info($f, $report) + (isset($data['legend']) ? ['Letters' => $data['legend']] : []),
            'sheets' => [['name' => $report['title']] + $data],
        ];
    }

    /** Who a file about one employee is about. */
    public static function employee(int $id): array
    {
        return ['Employee' => implode(' · ', (array) DB::one("SELECT TRIM(CONCAT(first_name, ' ', last_name)) AS name, code FROM employees WHERE id = ?", [$id]))];
    }

    /** One employee's lines of a report, for a file with more in it. */
    public static function own(string $key, int $employeeId): array
    {
        return self::withoutWho([ReportData::class, self::all()[$key]['rows']](['employee_id' => $employeeId]));
    }

    private static function withoutWho(array $data): array
    {
        $data['excel_only'] = array_values(array_unique([...($data['excel_only'] ?? []), 'Code', 'Employee', 'Department', 'Client', 'Team', 'Branch']));
        if (isset($data['totals'][0]) && in_array($data['headers'][0], $data['excel_only'], true)) { // the word Total goes to the first column left
            foreach ($data['headers'] as $c => $header) {
                if (!in_array($header, $data['excel_only'], true)) {
                    $data['totals'] += [$c => $data['totals'][0]];
                    break;
                }
            }
        }
        return $data;
    }

    /** From another page that already checked who may see it: when ?export= asks for a file, sends this report and stops. */
    public static function sendIfAsked(string $key, array $f, ?string $title = null, array $info = []): void
    {
        if ($format = export_format()) {
            self::sendAs($format, $key, $f, $title, $info);
        }
    }

    public static function sendAs(string $format, string $key, array $f, ?string $title = null, array $info = []): never
    {
        $report = ['key' => $key] + self::all()[$key];
        $report['title'] = $title ?? $report['title'];
        $file = self::build($report, $f);
        $file['info'] = array_filter($info, static fn ($v) => $v !== '') + $file['info'];
        ReportFile::send($file, $format);
    }
}
