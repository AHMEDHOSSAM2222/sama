<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Services\LeaveService;
use App\Services\Workflow;

/** Inbox of requests waiting for the signed-in user (team leader, manager, HR). */
final class ApprovalController
{
    public function index(): void
    {
        $user = Auth::requireLogin();
        $inbox = Workflow::inbox($user);
        $all = array_merge($inbox['mine'], $inbox['others']);
        $steps = [];
        foreach (array_keys(Workflow::TABLES) as $type) {
            $ids = array_values(array_unique(array_map(static fn ($r) => (int) $r['request_id'], array_filter($all, static fn ($r) => $r['request_type'] === $type))));
            $steps[$type] = Workflow::steps($type, $ids);
        }
        $balances = [];
        foreach ($all as $r) {
            if ($r['request_type'] === 'leave' && !isset($balances[$r['employee_id']])) {
                $balances[$r['employee_id']] = LeaveService::balances((int) $r['employee_id'], (int) substr($r['request']['start_date'], 0, 4));
            }
        }
        view('approvals/index', [
            'title' => __('Approvals'),
            'mine' => $inbox['mine'],
            'others' => $inbox['others'],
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
