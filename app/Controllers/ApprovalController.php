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
        // leave balance of each requester, for the year of their (first listed) leave, in two queries per year
        $years = [];
        foreach ($all as $r) {
            if ($r['request_type'] === 'leave' && !isset($years[$r['employee_id']])) {
                $years[(int) $r['employee_id']] = (int) substr($r['request']['start_date'], 0, 4);
            }
        }
        $hire = $years ? array_column(DB::all('SELECT id, hire_date FROM employees WHERE id IN (' . DB::in(array_keys($years)) . ')', array_keys($years)), 'hire_date', 'id') : [];
        $balances = [];
        foreach (array_unique($years) as $year) {
            $ids = array_keys(array_filter($years, static fn ($y) => $y === $year));
            $balances += LeaveService::balancesFor(array_intersect_key($hire, array_flip($ids)), $year);
        }
        view('approvals/index', [
            'title' => __('Approvals'),
            'mine' => $inbox['mine'],
            'others' => $inbox['others'],
            'fyi' => $fyi,
            'isCeo' => $ceo && $ceo === (int) ($user['employee_id'] ?? 0),
            'steps' => $steps,
            'balances' => $balances,
        ]);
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
