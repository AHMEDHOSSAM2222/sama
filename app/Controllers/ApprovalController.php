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
