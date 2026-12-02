<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Lang;
use App\Core\Settings;

/**
 * Email notifications for leave / permission / mission requests:
 *   - the approver of the current step (team leader, administrative manager, or HR) when a request reaches them;
 *   - the employee when the request is approved or rejected (optional).
 */
final class Notifier
{
    /** A request is now waiting at its current step → tell the approver(s). */
    public static function stepPending(string $type, int $requestId): void
    {
        if (!Mailer::enabled()) {
            return;
        }
        $step = Workflow::current($type, $requestId);
        $info = self::requestInfo($type, $requestId);
        if (!$step || !$info) {
            return;
        }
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
                Mailer::queue($email, $name, self::prefix() . $subject, self::layout($subject, $intro, $info, $type, $requestId, url('/approvals'), __('Open approvals')));
            });
        }
    }

    /** The request was approved / rejected → tell the employee. */
    public static function decided(string $type, int $requestId, string $status): void
    {
        if (!Mailer::enabled() || !Settings::bool('notify_employee_decisions')) {
            return;
        }
        $info = self::requestInfo($type, $requestId);
        if (!$info || !$info['employee']['email']) {
            return;
        }
        Lang::using(self::language(), static function () use ($type, $requestId, $status, $info): void {
            $typeName = self::typeName($type);
            $subject = $status === 'approved'
                ? __('Your :type request was approved', [':type' => $typeName])
                : __('Your :type request was rejected', [':type' => $typeName]);
            $myPage = ['leave' => '/me/leaves', 'permission' => '/me/permissions', 'mission' => '/me/missions'][$type];
            Mailer::queue($info['employee']['email'], full_name($info['employee']), self::prefix() . $subject,
                self::layout($subject, '', $info, $type, $requestId, url($myPage), __('View my requests')));
        });
    }

    // ------------------------------------------------------------------ recipients

    /** @return array<string,string> email => name */
    private static function approverEmails(array $step): array
    {
        $out = [];
        if ($step['role'] !== 'hr') {
            $emp = $step['approver_id'] ? DB::one('SELECT first_name, last_name, email FROM employees WHERE id = ?', [$step['approver_id']]) : null;
            if ($emp && filter_var((string) $emp['email'], FILTER_VALIDATE_EMAIL)) {
                $out[strtolower($emp['email'])] = full_name($emp);
            }
            return $out;
        }
        foreach (preg_split('/[\s,;]+/', (string) Settings::get('hr_notify_emails')) as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[strtolower($email)] = 'HR';
            }
        }
        if (!$out) {
            // Fallback: HR / admin users who are linked to an employee with an email.
            $rows = DB::all("SELECT e.first_name, e.last_name, e.email FROM users u JOIN employees e ON e.id = u.employee_id
                              WHERE u.active = 1 AND u.role IN ('hr','admin') AND e.email IS NOT NULL AND e.email <> ''");
            foreach ($rows as $r) {
                if (filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
                    $out[strtolower($r['email'])] = full_name($r);
                }
            }
        }
        return $out;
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
            $rows[__('Time')] = substr($r['from_time'], 0, 5) . ' → ' . substr($r['to_time'], 0, 5) . ' (' . fmt_minutes((int) $r['minutes']) . ')';
            $rows[__('Reason')] = $r['reason'];
        } else {
            $rows[__('Destination')] = $r['destination'];
            $rows[__('Dates')] = fmt_date($r['start_date']) . ($r['end_date'] !== $r['start_date'] ? ' → ' . fmt_date($r['end_date']) : '');
            $rows[__('Time')] = $r['from_time'] ? substr($r['from_time'], 0, 5) . ' → ' . substr($r['to_time'], 0, 5) : __('Whole day');
            $rows[__('Purpose')] = $r['purpose'];
        }
        return array_filter($rows, static fn ($v) => $v !== null && $v !== '');
    }

    private static function layout(string $title, string $intro, array $info, string $type, int $requestId, string $link, string $button): string
    {
        $rtl = Lang::current() === 'ar';
        $align = $rtl ? 'right' : 'left';
        $emp = $info['employee'];
        $rows = [__('Employee') => full_name($emp) . ' (' . $emp['code'] . ')'];
        if ($emp['department']) {
            $rows[__('Department')] = $emp['department'];
        }
        $rows += self::details($type, $info['request']);
        $rows[__('Status')] = self::chainText($type, $requestId, $info['request']['status']);

        $table = '';
        foreach ($rows as $label => $value) {
            $table .= '<tr><td style="padding:8px 12px;color:#5f6b7a;white-space:nowrap;border-bottom:1px solid #eef1f4;vertical-align:top">' . e($label)
                . '</td><td style="padding:8px 12px;color:#17212b;border-bottom:1px solid #eef1f4">' . e($value) . '</td></tr>';
        }
        $url = (str_starts_with($link, 'http') ? '' : App::origin()) . $link;
        $company = e(Settings::get('company_name'));
        return '<!doctype html><html lang="' . Lang::current() . '" dir="' . ($rtl ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"></head>'
            . '<body style="margin:0;padding:24px;background:#f4f6f8;font-family:Tahoma,Segoe UI,Arial,sans-serif">'
            . '<div dir="' . ($rtl ? 'rtl' : 'ltr') . '" style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e2e7ec;border-radius:10px;overflow:hidden;text-align:' . $align . '">'
            . '<div style="background:#0f766e;color:#fff;padding:14px 20px;font-weight:bold">' . $company . '</div>'
            . '<div style="padding:20px">'
            . '<h2 style="margin:0 0 10px;font-size:18px;color:#17212b">' . e($title) . '</h2>'
            . ($intro !== '' ? '<p style="margin:0 0 16px;color:#334155;line-height:1.6">' . e($intro) . '</p>' : '')
            . '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:18px">' . $table . '</table>'
            . '<a href="' . e($url) . '" style="display:inline-block;background:#0d9488;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:bold">' . e($button) . '</a>'
            . '</div><div style="padding:12px 20px;background:#f8fafb;color:#8a95a3;font-size:12px">'
            . e(__('Automatic message from :company HR system.', [':company' => Settings::get('company_name')])) . '</div></div></body></html>';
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

    private static function prefix(): string
    {
        return '[' . Settings::get('company_name') . '] ';
    }

    private static function language(): string
    {
        return Settings::get('mail_language', 'ar') === 'en' ? 'en' : 'ar';
    }
}
