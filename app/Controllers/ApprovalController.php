<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\LeaveService;
use App\Services\Workflow;

/** Inbox of requests waiting for the signed-in user (team leader, manager, HR). */
final class ApprovalController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        $inbox = Workflow::inbox($user);
        $ceo = Workflow::ceo();
        $fyi = $ceo && $ceo === (int) ($user['employee_id'] ?? 0) ? Workflow::ceoFeed($ceo) : []; // the CEO sees what HR decides
        if (export_format()) {
            report_download('approvals-' . today(), __('Requests waiting for a decision'), self::waiting(array_merge($inbox['mine'], $inbox['others'])));
        }
        $all = array_merge($inbox['mine'], $inbox['others'], $fyi);
        $steps = [];
        foreach (array_keys(Workflow::TABLES) as $type) {
            $ids = array_values(array_unique(array_map(static fn ($r) => (int) $r['request_id'], array_filter($all, static fn ($r) => $r['request_type'] === $type))));
            $steps[$type] = Workflow::steps($type, $ids);
        }
        view('approvals/index', [
            'title' => __('Approvals'),
            'mine' => $inbox['mine'],
            'others' => $inbox['others'],
            'fyi' => $fyi,
            'isCeo' => $ceo && $ceo === (int) ($user['employee_id'] ?? 0),
            'steps' => $steps,
            'balances' => self::balances($all),
        ]);
    }

    /** The waiting requests as rows for a file. */
    private static function waiting(array $items): array
    {
        return ['headers' => ['Code', 'Employee', 'Department', 'Request', 'From', 'To', 'Time', 'Reason', 'Sent', 'Waiting for'], 'empty' => __('Nothing is waiting for you.'), 'rows' => array_map(static function (array $s): array {
            $r = $s['request'];
            $day = $r['permission_date'] ?? $r['start_date'];
            return [$s['code'], full_name($s), $s['department'], match ($s['request_type']) { 'leave' => $r['type_name'], 'permission' => permission_kind($r['kind']), default => __('Mission') . ' · ' . $r['destination'] },
                $day, $r['end_date'] ?? $day, !empty($r['from_time']) ? time_range($r['from_time'], $r['to_time']) : '', $r['reason'] ?? $r['purpose'] ?? '', substr((string) $r['created_at'], 0, 10), Workflow::stepLabel($s)];
        }, $items)];
    }

    /** Leave balances of the people asking for leave, for the leave year of their (first listed) leave. */
    public static function balances(array $items): array
    {
        $on = [];
        foreach ($items as $r) {
            if ($r['request_type'] === 'leave') {
                $on[(int) $r['employee_id']] ??= (string) $r['request']['start_date'];
            }
        }
        $hire = $on ? array_column(DB::all('SELECT id, hire_date FROM employees WHERE id IN (' . DB::in(array_keys($on)) . ')', array_keys($on)), 'hire_date', 'id') : [];
        return LeaveService::balancesFor($hire, $on);
    }

    public function approve(string $type, string $id): void
    {
        $this->act($type, (int) $id, true);
    }

    public function reject(string $type, string $id): void
    {
        $this->act($type, (int) $id, false);
    }

    private function act(string $type, int $id, bool $approve): never
    {
        $user = Auth::requireLogin();
        if (!isset(Workflow::TABLES[$type])) {
            abort(404);
        }
        try {
            $status = Workflow::act($type, $id, $user, $approve, (string) input('note', ''));
            flash('success', match ($status) {
                'approved' => __('Request approved.'),
                'rejected' => __('Request rejected.'),
                default => __('Approved — sent to the next step.'),
            });
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        back('/approvals');
    }
}
