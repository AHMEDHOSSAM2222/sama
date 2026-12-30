<?php
declare(strict_types=1);

namespace App\Services;

use App\Controllers\FingerprintController;
use App\Core\Auth;
use App\Core\DB;

/**
 * The menu: a few sections, each with its pages. The layout draws the sections in the black rail (the bottom bar and the
 * "More" list on phones) and the pages of the open section as tabs on top of the page.
 * A page shows only for users who were given it (Users page); the admin sees everything.
 */
final class Nav
{
    /**
     * @return list<array{key:string, label:string, icon:string, badge:int, active:bool, href:string,
     *                    items:list<array{href:string, label:string, badge:int, active:bool}>}>
     */
    public static function sections(array $user, string $path): array
    {
        $can = static fn (string ...$p): bool => Auth::can($p, $user);
        $emp = (int) ($user['employee_id'] ?? 0);
        $staff = Auth::isStaff($user);
        $admin = Auth::isAdmin($user);
        $handles = Complaint::handles($user);
        $ceo = Complaint::isCeo($user);
        $waiting = Workflow::inboxCount($user);
        $approvals = $can('requests') || ($emp && ($waiting || self::approves($emp)));
        $fingerprint = FingerprintController::enabled();

        $sections = [];
        $add = static function (string $key, string $label, string $icon, array $items) use (&$sections): void {
            $items = array_values(array_filter($items));
            if ($items) {
                $sections[] = compact('key', 'label', 'icon', 'items');
            }
        };
        $item = static fn (bool $show, string $href, string $label, int $badge = 0): ?array => $show ? compact('href', 'label', 'badge') : null;

        $attendance = $can(...Auth::SEE_ATTENDANCE);
        $requests = $can(...Auth::SEE_REQUESTS);
        $add('home', 'Home', 'dashboard', [$item($attendance, '/', 'Home')]);
        $add('employees', 'Employees', 'users', [
            $item($can('employees'), '/employees', 'All employees'),
            $item($can('employees'), '/employees/core', 'Core staff'),
            $item($can('employees'), '/employees/collectors', 'Collectors'),
            $item($can('messages'), '/messages', 'Messages to employees'),
            $item($can('import'), '/import', 'Import from Excel'),
        ]);
        $add('attendance', 'Attendance', 'clock', [
            $item($attendance, '/attendance', 'Daily'),
            $item($attendance, '/attendance/monthly', 'Monthly'),
            $item($attendance, '/attendance/logs', 'Punch log'),
            $item($can('attendance', 'attendance_view', 'organization'), '/schedules', 'Team hours'),
            $item($can('devices'), '/devices', 'Fingerprint terminals'),
        ]);
        if ($staff) {
            $add('requests', 'Requests', 'check', [
                $item($approvals, '/approvals', 'Approvals', $waiting),
                $item($requests, '/leaves', 'Leaves'),
                $item($requests, '/leaves/balances', 'Leave balances'),
                $item($requests, '/permissions', 'Permissions'),
                $item($requests, '/missions', 'Missions'),
            ]);
        }
        $add('payroll', 'Payroll', 'money', [
            $item($can(...Auth::SEE_PAYROLL), '/payroll', 'Payroll', $can('payroll_approve')
                ? (int) DB::val("SELECT COUNT(*) FROM payroll_runs WHERE status = 'submitted'") : 0), // waiting for Finance
        ]);
        $add('reports', 'Reports', 'report', [$item($staff && Reports::forUser($user), '/reports', 'All reports')]);
        $add('complaints', 'Complaints', 'chat', [
            $item($handles || $ceo, '/complaints', 'Complaints and requests', $handles || $ceo ? Complaint::unreadForHr() : 0),
        ]);
        $add('company', 'Company', 'building', [
            $item($can('organization'), '/companies', 'Clients'),
            $item($can('organization'), '/teams', 'Teams'),
            $item($can('organization'), '/branches', 'Branches'),
            $item($can('organization'), '/departments', 'Departments'),
            $item($can('organization'), '/shifts', 'Shifts'),
            $item($can('organization'), '/holidays', 'Public holidays'),
            $item($can('requests'), '/leave-types', 'Leave types'),
        ]);
        $add('settings', 'Settings', 'settings', [
            $item($can('settings'), '/settings', 'General'),
            $item($can('settings'), '/settings/rules', 'Attendance and pay rules'),
            $item($can('settings'), '/settings/email', 'Email notifications'),
            $item($can('settings'), '/settings/emails', 'Emails: when and to whom', $can('settings')
                ? (int) DB::val("SELECT COUNT(*) FROM email_queue WHERE status = 'held'") : 0),
            $item($admin, '/settings/backup', 'Backup', $admin && Backup::problem() !== null ? 1 : 0),
            $item($admin, '/settings/texts', 'Names and texts'),
            $item($admin, '/users', 'Users and permissions'),
        ]);
        if ($emp) {
            $head = Team::isHead($emp);
            $day = $item(true, '/me', 'My day');
            $month = $item(true, '/me/attendance', 'My attendance');
            $asks = [$item(true, '/me/leaves', 'My leaves'), $item(true, '/me/permissions', 'My permissions'), $item(true, '/me/missions', 'My missions')];
            $slips = $item(true, '/me/payslips', 'My payslips');
            $mail = $item(true, '/me/messages', 'My messages', HrMessage::unread($emp));
            // HR, the admin and the CEO receive complaints, they don't send them
            $complaint = $item(!$handles && !$ceo, '/me/complaints', 'My complaints and requests', Complaint::unreadForEmployee($emp));
            $finger = $item($fingerprint, '/me/fingerprint', 'My fingerprint');
            if (!$staff) {
                $add('day', 'My day', 'fingerprint', [$day, $finger]);
            }
            if ($head || Team::size($emp)) {
                $add('team', $head ? 'My teams' : 'My team', 'users', [$item(true, '/team', $head ? 'My teams' : 'My team'), $item(!$staff && Reports::forUser($user), '/reports', 'Reports')]);
            }
            if ($staff) {
                $add('me', 'My page', 'user', [$day, $month, ...$asks, $slips, $mail, $complaint, $finger]);
            } else {
                $add('approvals', 'Approvals', 'check', [$item($approvals, '/approvals', 'Approvals', $waiting)]);
                $add('month', 'My attendance', 'calendar', [$month]);
                $add('asks', 'My requests', 'leave', $asks);
                $add('payslips', 'Payslips', 'money', [$slips]);
                $add('mail', 'Messages', 'mail', [$mail]);
                $add('complain', 'Complaints', 'chat', [$complaint]);
            }
        }

        $open = self::open($sections, $path);
        foreach ($sections as &$s) {
            foreach ($s['items'] as &$i) {
                $i['active'] = $i['href'] === $open;
            }
            unset($i);
            $s['active'] = in_array(true, array_column($s['items'], 'active'), true);
            $s['badge'] = array_sum(array_column($s['items'], 'badge'));
            $s['href'] = $s['items'][0]['href'];
        }
        unset($s);
        return $sections;
    }

    /** The menu page an address belongs to: the longest one it starts with (/payroll/7 is under /payroll). */
    private static function open(array $sections, string $path): ?string
    {
        $best = null;
        foreach ($sections as $s) {
            foreach (array_column($s['items'], 'href') as $href) {
                $match = $path === $href || ($href !== '/' && str_starts_with($path, $href . '/'));
                if ($match && strlen($href) > strlen((string) $best)) {
                    $best = $href;
                }
            }
        }
        return $best;
    }

    /** Someone's requests can come to this person: a leader, a manager, a head, or named in Settings. */
    private static function approves(int $emp): bool
    {
        return in_array((string) $emp, [(string) \App\Core\Settings::get('admin_manager_id'), (string) \App\Core\Settings::get('ceo_id')], true)
            || DB::val('SELECT 1 FROM employees WHERE team_leader_id = ? LIMIT 1', [$emp])
            || DB::val('SELECT 1 FROM departments WHERE manager_id = ? OR team_leader_id = ? LIMIT 1', [$emp, $emp])
            || DB::val('SELECT 1 FROM teams WHERE team_leader_id = ? OR head_id = ? LIMIT 1', [$emp, $emp]);
    }
}
