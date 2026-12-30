<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Lang;
use App\Core\Settings;

/**
 * Notifications for leave / permission / mission requests:
 *   - the approver of the current step (team leader, administrative manager, or HR) when a request reaches them;
 *   - the employee when the request is approved or rejected.
 * They always appear inside the system (the bell). Emails are sent too when email is switched on and set up
 * in Settings → Email notifications. Payslips, attendance and HR messages: see payslips(), AttendanceMail, HrMessage.
 */
final class Notifier
{
    /** A request is now waiting at its current step → tell the approver(s). */
    public static function stepPending(string $type, int $requestId): void
    {
        $step = Workflow::current($type, $requestId);
        $info = self::requestInfo($type, $requestId);
        if (!$step || !$info) {
            return;
        }
        $data = self::data($type, $info) + ['role' => $step['role']];
        foreach (self::approverUsers($step, (int) $info['request']['employee_id']) as $userId) {
            self::notify($userId, 'approval_needed', $type, $requestId, $data, '/approvals');
        }
        if (EmailTypes::sends('approval', 'approver')) {
            self::emailApprovers($type, $requestId, $step, $info);
        }
    }

    /** A core staff member's or a head of collection's request → the CEO sees it (HR decides it). */
    public static function ceoInformed(string $type, int $requestId, int $ceo): void
    {
        $info = self::requestInfo($type, $requestId);
        if (!$info) {
            return;
        }
        foreach (DB::all('SELECT id FROM users WHERE active = 1 AND employee_id = ?', [$ceo]) as $u) {
            self::notify((int) $u['id'], 'request_fyi', $type, $requestId, self::data($type, $info), '/approvals');
        }
    }

    /** The request was approved / rejected → tell the employee. */
    public static function decided(string $type, int $requestId, string $status): void
    {
        $info = self::requestInfo($type, $requestId);
        if (!$info) {
            return;
        }
        $myPage = ['leave' => '/me/leaves', 'permission' => '/me/permissions', 'mission' => '/me/missions'][$type];
        $note = DB::val(
            "SELECT note FROM approval_steps WHERE request_type = ? AND request_id = ? AND status IN ('approved','rejected') ORDER BY step_order DESC LIMIT 1",
            [$type, $requestId]
        );
        $userId = DB::val('SELECT id FROM users WHERE employee_id = ? AND active = 1', [$info['request']['employee_id']]);
        if ($userId) {
            self::notify((int) $userId, 'request_decided', $type, $requestId, self::data($type, $info) + ['status' => $status, 'note' => $note], $myPage);
        }
        if (EmailTypes::sends('decision', 'employee') && $info['employee']['email']) {
            self::emailDecision($type, $requestId, $status, $info, $myPage);
        }
    }

    /** An employee created their own account → tell HR (the employees page) and admins, so they know who has access. */
    public static function accountCreated(int $userId, array $employee, string $username): void
    {
        $data = ['name' => full_name($employee), 'code' => $employee['code'], 'username' => $username];
        foreach (Auth::usersWith('employees') as $row) {
            if ($row['id'] !== $userId) {
                self::notify($row['id'], 'account_created', null, null, $data, '/employees/' . (int) $employee['id']);
            }
        }
    }

    /**
     * Payroll between HR and Finance: 'submitted' tells the users who approve payroll (or the admins when nobody else does);
     * 'approved' and 'returned' tell the users who prepare it, and whoever sent it.
     */
    public static function payroll(string $event, array $run, array $actor, ?string $note = null): void
    {
        $person = !empty($actor['employee_id']) ? DB::one('SELECT first_name, last_name FROM employees WHERE id = ?', [(int) $actor['employee_id']]) : null;
        $data = ['period' => $run['period'], 'by' => $person ? full_name($person) : $actor['username'], 'note' => $note];
        $ids = match ($event) {
            'submitted' => array_column(Auth::usersWith('payroll_approve', false) ?: Auth::usersWith('payroll_approve'), 'id'),
            default => array_merge(array_column(Auth::usersWith('payroll'), 'id'), [(int) ($run['submitted_by'] ?? 0)]),
        };
        foreach (array_unique(array_filter($ids)) as $id) {
            if ($id !== (int) $actor['id']) {
                self::notify($id, 'payroll_' . $event, null, null, $data, '/payroll/' . (int) $run['id']);
            }
        }
    }

    /** Puts a notification in the bell of each of these employees' logins. */
    public static function employees(array $employeeIds, string $kind, array $data, string $url): void
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            foreach (DB::all('SELECT id FROM users WHERE active = 1 AND employee_id IN (' . DB::in($chunk) . ')', $chunk) as $u) {
                self::notify((int) $u['id'], $kind, null, null, $data, $url);
            }
        }
    }

    /** Puts a notification in these users' bells. Who has not opened the last one about the same page gets no second. */
    public static function users(array $userIds, string $kind, array $data, string $url): void
    {
        foreach (array_values(array_unique(array_map('intval', $userIds))) as $id) {
            if ($id > 0 && !DB::val('SELECT 1 FROM notifications WHERE user_id = ? AND url = ? AND read_at IS NULL LIMIT 1', [$id, $url])) {
                self::notify($id, $kind, null, null, $data, $url);
            }
        }
    }

    /**
     * A team's hours changed for a date or a few dates (special day): its people are told in the bell and,
     * when email is on, by email. $data: team, from, to, off, hours ("10:00–16:00" or null), note.
     */
    public static function teamDay(array $employeeIds, array $data): void
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$employeeIds) {
            return;
        }
        self::employees($employeeIds, 'team_day', $data, '/me');
        if (!EmailTypes::sends('team_day', 'employee')) {
            return;
        }
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            foreach (DB::all('SELECT first_name, last_name, code, email FROM employees WHERE id IN (' . DB::in($chunk) . ')', $chunk) as $emp) {
                if (!filter_var((string) $emp['email'], FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                Lang::using(self::language(), static function () use ($emp, $data): void {
                    $text = self::text(['kind' => 'team_day', 'data' => json_encode($data), 'request_type' => null]);
                    $rows = [__('Employee') => full_name($emp) . ' (' . $emp['code'] . ')', __('Team') => $data['team'],
                        __('Hours') => $data['off'] ? __('Day off') : $data['hours']];
                    if (!empty($data['note'])) {
                        $rows[__('Note')] = $data['note'];
                    }
                    Mailer::queue((string) $emp['email'], full_name($emp), self::prefix() . $text['title'],
                        Mailer::page($text['title'], Mailer::rows($rows), '/me', __('My day')), type: 'team_day');
                });
            }
        }
    }

    /** "Friday 11/12/2026", or "from … to …" for a few days. */
    private static function days(string $from, string $to): string
    {
        $one = static fn (string $d) => day_name((int) gmdate('w', wall_ts($d . ' 00:00:00')), false) . ' ' . fmt_date($d);
        return $from === $to ? $one($from) : __(':from to :to', [':from' => $one($from), ':to' => $one($to)]);
    }

    /**
     * Finance approved (or HR finalized) a payroll: each employee is told once that their payslip is ready,
     * in the bell and, when switched on, by email (days worked and days deducted, like the payslip they see; no amounts).
     */
    public static function payslips(int $runId): void
    {
        $slips = DB::all(
            "SELECT p.*, r.period, e.first_name, e.last_name, e.code, e.email FROM payslips p
               JOIN payroll_runs r ON r.id = p.run_id JOIN employees e ON e.id = p.employee_id
              WHERE p.run_id = ? AND r.status = 'finalized' AND p.emailed_at IS NULL",
            [$runId]
        );
        if (!$slips) {
            return;
        }
        $period = (string) $slips[0]['period'];
        self::employees(array_column($slips, 'employee_id'), 'payslip_ready', ['period' => $period], '/me/payslips');
        $email = EmailTypes::sends('payslip', 'employee');
        foreach ($slips as $s) {
            if ($email && filter_var((string) $s['email'], FILTER_VALIDATE_EMAIL)) {
                Lang::using(self::language(), static function () use ($s): void {
                    $title = __('Your payslip for :p is ready', [':p' => $s['period']]);
                    $rows = [
                        __('Employee') => full_name($s) . ' (' . $s['code'] . ')',
                        __('Working days') => (int) $s['working_days'],
                        __('Present') => (int) $s['present_days'],
                        __('Absent') => (float) $s['absent_days'],
                        __('Leave') => __('Paid') . ' ' . (float) $s['paid_leave_days'] . ' · ' . __('Unpaid') . ' ' . (float) $s['unpaid_leave_days'],
                        __('Late / early leave') => (fmt_minutes((int) $s['late_minutes']) ?: '0:00') . ' / ' . (fmt_minutes((int) $s['early_leave_minutes']) ?: '0:00'),
                        __('Overtime') => ($ot = fmt_ot($s['overtime_days'], $s['overtime_minutes'], true)) === '—' ? '0' : $ot,
                    ];
                    foreach (['absence_deduction' => 'Absence', 'late_deduction' => 'Lateness and violations', 'unpaid_leave_deduction' => 'Unpaid leave', 'other_deductions' => 'Other deductions', 'total_deductions' => 'Total deductions'] as $f => $label) {
                        $rows[__('Deductions (days)') . ': ' . __($label)] = fmt_days(deduction_days($s, $f));
                    }
                    foreach (MonthAdjustment::ofMonth((int) $s['employee_id'], (string) $s['period'], false) as $i => $a) {
                        $rows[__('HR change') . ($i ? ' (' . ($i + 1) . ')' : '')] = MonthAdjustment::text($a) . ' — ' . $a['reason'];
                    }
                    if ($s['note']) {
                        $rows[__('Note')] = $s['note'];
                    }
                    Mailer::queue((string) $s['email'], full_name($s), self::prefix() . $title,
                        Mailer::page($title, Mailer::rows($rows), '/payslips/' . (int) $s['id'], __('View payslip')), type: 'payslip');
                });
            }
        }
        DB::run('UPDATE payslips SET emailed_at = ? WHERE run_id = ? AND emailed_at IS NULL', [now(), $runId]);
        if (EmailTypes::sends('payslip', 'hr')) { // one list for HR: everyone's days, like the payslips
            Lang::using(self::language(), static function () use ($slips, $period, $runId): void {
                $title = __('Payslips for :p', [':p' => $period]);
                $rows = array_map(static fn ($s) => [
                    full_name($s) . ' (' . $s['code'] . ')', (int) $s['working_days'], (int) $s['present_days'], (float) $s['absent_days'],
                    (float) $s['paid_leave_days'] . ' / ' . (float) $s['unpaid_leave_days'], fmt_days(deduction_days($s, 'total_deductions')),
                ], $slips);
                $html = Mailer::page($title, Mailer::paragraph(__(':n employees got their payslip.', [':n' => count($slips)]))
                    . Mailer::table([__('Employee'), __('Working days'), __('Present'), __('Absent'), __('Leave') . ' (' . __('Paid') . ' / ' . __('Unpaid') . ')', __('Total deductions')], $rows),
                    '/payroll/' . $runId, __('Open payroll'));
                foreach (EmailTypes::hrEmails() as $email => $name) {
                    Mailer::queue($email, $name, self::prefix() . $title, $html, type: 'payslip');
                }
            });
        }
    }

    // ------------------------------------------------------------------ in-app notifications

    private static function notify(int $userId, string $kind, ?string $type, ?int $requestId, array $data, string $url): void
    {
        DB::insert('notifications', [
            'user_id' => $userId,
            'kind' => $kind,
            'request_type' => $type,
            'request_id' => $requestId,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'url' => $url,
            'created_at' => now(),
        ]);
    }

    /** @return list<int> users who may act on the step (never the requester) */
    private static function approverUsers(array $step, int $requesterEmployeeId): array
    {
        if ($step['role'] === 'hr') { // everyone with the requests page, except the requester
            return array_column(array_filter(Auth::usersWith('requests'), static fn ($u) => $u['employee_id'] !== $requesterEmployeeId), 'id');
        }
        $ids = Workflow::anyHead($step) ? array_diff(Team::headIds(), [$requesterEmployeeId]) : array_filter([(int) $step['approver_id']]);
        $rows = $ids ? DB::all('SELECT id FROM users WHERE active = 1 AND employee_id IN (' . DB::in($ids) . ')', array_values($ids)) : [];
        return array_map('intval', array_column($rows, 'id'));
    }

    /** Raw values kept with the notification; the text is built when it is shown, in the reader's language. */
    private static function data(string $type, array $info): array
    {
        $r = $info['request'];
        $base = ['name' => full_name($info['employee']), 'code' => $info['employee']['code']];
        return $base + match ($type) {
            'leave' => ['detail' => $r['type_name'], 'start' => $r['start_date'], 'end' => $r['end_date'], 'days' => (float) $r['days']],
            'permission' => ['detail' => $r['kind'], 'start' => $r['permission_date'], 'from' => substr($r['from_time'], 0, 5), 'to' => substr($r['to_time'], 0, 5)],
            'mission' => ['detail' => $r['destination'], 'start' => $r['start_date'], 'end' => $r['end_date'],
                'from' => $r['from_time'] ? substr($r['from_time'], 0, 5) : null, 'to' => $r['to_time'] ? substr($r['to_time'], 0, 5) : null],
        };
    }

    public static function unreadCount(int $userId): int
    {
        return (int) DB::val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }

    /** @return list<array> latest notifications with 'title', 'body' and 'ago' ready to show */
    public static function latest(int $userId, int $limit = 8): array
    {
        $rows = DB::all('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$userId]);
        return array_map(static fn ($n) => $n + self::text($n) + ['ago' => time_ago($n['created_at'])], $rows);
    }

    /** @return array{title:string,body:string} */
    public static function text(array $n): array
    {
        $d = json_decode((string) $n['data'], true) ?: [];
        if ($n['kind'] === 'account_created') {
            return [
                'title' => __('New account: :name', [':name' => $d['name'] ?? '']),
                'body' => __(':name (:code) created an account with the username :username.', [
                    ':name' => $d['name'] ?? '', ':code' => $d['code'] ?? '', ':username' => $d['username'] ?? '',
                ]),
            ];
        }
        $other = match ($n['kind']) {
            'backup_problem' => ['title' => __('The backup did not work'), 'body' => Backup::problem() ?? __('It works again.')],
            'emails_held' => ['title' => __('Emails wait for your approval: :type', [':type' => __(EmailTypes::TYPES[$d['type'] ?? ''][0] ?? '')]),
                'body' => __('Open Settings → Emails to send them or not.')],
            'complaint_new' => ['title' => ($d['kind'] ?? '') === 'request'
                    ? __('New private request from :name', [':name' => $d['name'] ?? ''])
                    : __('New complaint from :name', [':name' => $d['name'] ?? '']),
                'body' => '“' . ($d['subject'] ?? '') . '” · ' . __('Only HR, the admin and the CEO can see it.')],
            'complaint_message' => ['title' => __(':name wrote again about “:subject”', [':name' => $d['name'] ?? '', ':subject' => $d['subject'] ?? '']),
                'body' => __('Open it to answer.')],
            'complaint_reply' => ['title' => __('Answer to “:subject”', [':subject' => $d['subject'] ?? '']),
                'body' => ($d['side'] ?? '') === 'ceo' ? __('The CEO wrote to you.') : __('HR wrote to you.')],
            'complaint_closed' => ['title' => __('“:subject” was closed', [':subject' => $d['subject'] ?? '']),
                'body' => __('Write again if you need more.')],
            'hr_message' => ['title' => __('Message from HR: :subject', [':subject' => $d['subject'] ?? '']),
                'body' => __('From :name', [':name' => $d['by'] ?? 'HR']) . (!empty($d['attachment']) ? ' · ' . __('with an attachment') : '')],
            'team_day' => !empty($d['off'])
                ? ['title' => __('Your team is off on :date', [':date' => self::days($d['from'] ?? '', $d['to'] ?? $d['from'] ?? '')]),
                    'body' => __('A day off from the company for :team. It is not taken from your leave balance.', [':team' => $d['team'] ?? ''])
                        . (!empty($d['note']) ? ' ' . $d['note'] : '')]
                : ['title' => __('Your team works on :date', [':date' => self::days($d['from'] ?? '', $d['to'] ?? $d['from'] ?? '')]),
                    'body' => __(':team works :hours that day.', [':team' => $d['team'] ?? '', ':hours' => times12($d['hours'] ?? '')])
                        . (!empty($d['extra']) ? ' ' . __('The time beyond your usual hours is overtime.') : '')
                        . (!empty($d['note']) ? ' ' . $d['note'] : '')],
            'numbers_linked' => ['title' => __('Terminal numbers linked by employee code: :n', [':n' => (int) ($d['n'] ?? 0)]),
                'body' => __('Each one now belongs to the employee whose code is that number. Open the list to check the names.')],
            'payslip_ready' => ['title' => __('Your payslip for :p is ready', [':p' => $d['period'] ?? '']),
                'body' => __('Open My payslips to see it.')],
            'attendance_late' => ['title' => __('You were late on :date', [':date' => fmt_date($d['date'] ?? '')]),
                'body' => __(':m late; your shift starts at :t.', [':m' => fmt_minutes((int) ($d['late'] ?? 0)), ':t' => time12($d['start'] ?? '')])],
            'attendance_absent' => ['title' => __('You were absent on :date', [':date' => fmt_date($d['date'] ?? '')]),
                'body' => __('No punch was recorded and no leave or mission covers the day. If this is a mistake, tell HR.')],
            'attendance_adjusted' => ['title' => __('HR changed your attendance for :month', [':month' => $d['period'] ?? '']),
                'body' => (isset($d['cut_days']) || (float) ($d['penalty_days'] ?? 0) ? MonthAdjustment::text($d) . '.' : __('Taken off: :what.', [':what' => MonthAdjustment::text($d)])) . ' “' . ($d['reason'] ?? '') . '”'],
            'attendance_unadjusted' => ['title' => __('HR cancelled a change to your attendance for :month', [':month' => $d['period'] ?? '']),
                'body' => isset($d['cut_days']) || (float) ($d['penalty_days'] ?? 0) ? __('Cancelled: :what.', [':what' => MonthAdjustment::text($d)]) : __('It counts again: :what.', [':what' => MonthAdjustment::text($d)])],
            'attendance_month' => ['title' => __('Your attendance in :month', [':month' => $d['month'] ?? '']),
                'body' => __('Present :p of :s days · late :l days (:m) · absent :a', [
                    ':p' => $d['present'] ?? 0, ':s' => $d['scheduled'] ?? 0, ':l' => $d['late_days'] ?? 0,
                    ':m' => fmt_minutes((int) ($d['late'] ?? 0)) ?: '0:00', ':a' => $d['absent'] ?? 0])],
            default => null,
        };
        if ($other !== null) {
            return $other;
        }
        if (str_starts_with((string) $n['kind'], 'payroll_')) {
            $period = (string) ($d['period'] ?? '');
            $note = !empty($d['note']) ? ' — “' . $d['note'] . '”' : '';
            return match ($n['kind']) {
                'payroll_submitted' => ['title' => __('Payroll :p is waiting for your approval', [':p' => $period]),
                    'body' => __(':user sent the payroll to Finance.', [':user' => $d['by'] ?? ''])],
                'payroll_approved' => ['title' => __('Finance approved payroll :p', [':p' => $period]),
                    'body' => __('Approved by :user. Employees can now see their payslips.', [':user' => $d['by'] ?? '']) . $note],
                default => ['title' => __('Finance returned payroll :p', [':p' => $period]),
                    'body' => __('Returned by :user.', [':user' => $d['by'] ?? '']) . $note],
            };
        }
        $type = (string) $n['request_type'];
        $typeName = self::typeName($type);
        $summary = self::summary($type, $d);
        if ($n['kind'] === 'request_fyi') {
            return [
                'title' => __('New :type request from :name', [':type' => $typeName, ':name' => $d['name'] ?? '']),
                'body' => $summary . ' · ' . __('HR decides it; this is for your information.'),
            ];
        }
        if ($n['kind'] === 'approval_needed') {
            return [
                'title' => __('New :type request from :name', [':type' => $typeName, ':name' => $d['name'] ?? '']),
                'body' => $summary . ' · ' . __('Waiting for your approval as :role.', [':role' => __(Workflow::ROLES[$d['role'] ?? 'hr'] ?? '')]),
            ];
        }
        $approved = ($d['status'] ?? '') === 'approved';
        return [
            'title' => $approved ? __('Your :type request was approved', [':type' => $typeName]) : __('Your :type request was rejected', [':type' => $typeName]),
            'body' => $summary . (!empty($d['note']) ? ' — “' . $d['note'] . '”' : ''),
        ];
    }

    private static function summary(string $type, array $d): string
    {
        $dates = isset($d['start']) ? fmt_date($d['start']) . (!empty($d['end']) && $d['end'] !== $d['start'] ? ' → ' . fmt_date($d['end']) : '') : '';
        $times = !empty($d['from']) ? time_range($d['from'], $d['to']) : '';
        return implode(' · ', array_filter(match ($type) {
            'leave' => [$d['detail'] ?? '', $dates, isset($d['days']) ? days_label($d['days']) : ''],
            'permission' => [permission_kind((string) ($d['detail'] ?? '')), $dates, $times],
            default => [$d['detail'] ?? '', $dates, $times ?: __('Whole day')],
        }, static fn ($v) => $v !== ''));
    }

    // ------------------------------------------------------------------ email (hidden unless switched on in config)

    private static function emailApprovers(string $type, int $requestId, array $step, array $info): void
    {
        foreach (self::approverEmails($step) as $email => $name) {
            if (strcasecmp($email, (string) $info['employee']['email']) === 0) {
                continue; // never ask someone to approve their own request
            }
            Lang::using(self::language(), static function () use ($type, $requestId, $info, $step, $email, $name): void {
                $typeName = self::typeName($type);
                $who = full_name($info['employee']);
                $subject = __('New :type request from :name', [':type' => $typeName, ':name' => $who]);
                $intro = __(':name sent a :type request. It is waiting for your approval as :role.', [
                    ':name' => $who, ':type' => $typeName, ':role' => __(Workflow::ROLES[$step['role']]),
                ]);
                Mailer::queue($email, $name, self::prefix() . $subject, self::layout($subject, $intro, $info, $type, $requestId, url('/approvals'), __('Open approvals')), type: 'approval');
            });
        }
    }

    private static function emailDecision(string $type, int $requestId, string $status, array $info, string $myPage): void
    {
        Lang::using(self::language(), static function () use ($type, $requestId, $status, $info, $myPage): void {
            $typeName = self::typeName($type);
            $subject = $status === 'approved'
                ? __('Your :type request was approved', [':type' => $typeName])
                : __('Your :type request was rejected', [':type' => $typeName]);
            Mailer::queue($info['employee']['email'], full_name($info['employee']), self::prefix() . $subject,
                self::layout($subject, '', $info, $type, $requestId, url($myPage), __('View my requests')), type: 'decision');
        });
    }

    // ------------------------------------------------------------------ recipients

    /** @return array<string,string> email => name */
    private static function approverEmails(array $step): array
    {
        $out = [];
        if ($step['role'] !== 'hr') {
            $ids = Workflow::anyHead($step) ? array_diff(Team::headIds(), [(int) $step['employee_id']]) : array_filter([(int) $step['approver_id']]);
            foreach ($ids ? DB::all('SELECT first_name, last_name, email FROM employees WHERE id IN (' . DB::in($ids) . ')', array_values($ids)) : [] as $emp) {
                if (filter_var((string) $emp['email'], FILTER_VALIDATE_EMAIL)) {
                    $out[strtolower($emp['email'])] = full_name($emp);
                }
            }
            return $out;
        }
        return EmailTypes::hrEmails();
    }

    // ------------------------------------------------------------------ content

    private static function requestInfo(string $type, int $requestId): ?array
    {
        $request = Workflow::details($type, [$requestId])[$requestId] ?? null;
        if (!$request) {
            return null;
        }
        $employee = DB::one(
            'SELECT e.first_name, e.last_name, e.code, e.email, d.name AS department FROM employees e
               LEFT JOIN departments d ON d.id = e.department_id WHERE e.id = ?',
            [$request['employee_id']]
        );
        return $employee ? ['request' => $request, 'employee' => $employee] : null;
    }

    private static function details(string $type, array $r): array
    {
        $rows = [];
        if ($type === 'leave') {
            $rows[__('Leave type')] = $r['type_name'];
            $rows[__('Dates')] = fmt_date($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' → ' . fmt_date($r['end_date']) : '');
            $rows[__('Days')] = days_label($r['days']);
            $rows[__('Reason')] = $r['reason'];
        } elseif ($type === 'permission') {
            $rows[__('Type')] = permission_kind($r['kind']);
            $rows[__('Date')] = fmt_date($r['permission_date']);
            $rows[__('Time')] = time_range($r['from_time'], $r['to_time']) . ' (' . fmt_minutes((int) $r['minutes']) . ')';
            $rows[__('Reason')] = $r['reason'];
        } else {
            $rows[__('Destination')] = $r['destination'];
            $rows[__('Dates')] = fmt_date($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' → ' . fmt_date($r['end_date']) : '');
            $rows[__('Time')] = $r['from_time'] ? time_range($r['from_time'], $r['to_time']) : __('Whole day');
            $rows[__('Purpose')] = $r['purpose'];
        }
        return array_filter($rows, static fn ($v) => $v !== null && $v !== '');
    }

    private static function layout(string $title, string $intro, array $info, string $type, int $requestId, string $link, string $button): string
    {
        $emp = $info['employee'];
        $rows = [__('Employee') => full_name($emp) . ' (' . $emp['code'] . ')'];
        if ($emp['department']) {
            $rows[__('Department')] = $emp['department'];
        }
        $rows += self::details($type, $info['request']);
        $rows[__('Status')] = self::chainText($type, $requestId, $info['request']['status']);
        return Mailer::page($title, ($intro !== '' ? Mailer::paragraph($intro) : '') . Mailer::rows($rows), $link, $button);
    }

    /** "✓ Team leader — Omar › ⏳ Administrative manager — Mahmoud › HR" */
    private static function chainText(string $type, int $requestId, string $status): string
    {
        $icons = ['approved' => '✓ ', 'rejected' => '✗ ', 'pending' => '⏳ ', 'waiting' => '', 'skipped' => ''];
        $parts = [];
        foreach (Workflow::steps($type, [$requestId])[$requestId] ?? [] as $s) {
            $parts[] = $icons[$s['status']] . Workflow::stepLabel($s) . ($s['note'] ? ' (' . $s['note'] . ')' : '');
        }
        $label = __(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'][$status] ?? $status);
        return $label . ($parts ? ' — ' . implode(Lang::current() === 'ar' ? ' ‹ ' : ' › ', $parts) : '');
    }

    private static function typeName(string $type): string
    {
        return __(['leave' => 'leave', 'permission' => 'permission', 'mission' => 'mission'][$type]);
    }

    public static function prefix(): string
    {
        return '[' . Settings::get('company_name') . '] ';
    }

    public static function language(): string
    {
        return Settings::get('mail_language', 'ar') === 'en' ? 'en' : 'ar';
    }
}
