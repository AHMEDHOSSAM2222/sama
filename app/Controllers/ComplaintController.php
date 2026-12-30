<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Complaint;
use App\Services\Reports;

/** Complaints and private requests: the employee's side (My complaints and requests) and the side of HR, the admin and the CEO. */
final class ComplaintController
{
    // ------------------------------------------------------------------ the employee

    public function mine(): void
    {
        $user = Auth::requireEmployee();
        if (Complaint::seesAll($user)) { // HR, the admin and the CEO receive them: their page is Complaints and requests
            redirect('/complaints');
        }
        $old = $_SESSION['old'] ?? []; // what they wrote, after an error
        unset($_SESSION['old']);
        view('me/complaints', ['title' => __('My complaints and requests'), 'rows' => Complaint::forEmployee((int) $user['employee_id']), 'old' => $old]);
    }

    public function create(): void
    {
        $user = Auth::requireEmployee();
        if (Complaint::seesAll($user)) {
            redirect('/complaints');
        }
        try {
            $id = Complaint::open($user, (string) input('kind', ''), (string) input('subject', ''), (string) input('body', ''));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
            $_SESSION['old'] = ['kind' => (string) input('kind', ''), 'subject' => (string) input('subject', ''), 'body' => (string) input('body', '')];
            redirect('/me/complaints');
        }
        flash('success', __('Sent to HR. Only HR, the admin and the CEO can read it; their answer comes here and in the bell.'));
        redirect('/me/complaints/' . $id);
    }

    public function showMine(string $id): void
    {
        $user = Auth::requireEmployee();
        $c = $this->mine404($user, (int) $id);
        Complaint::seen($c, $user, 'employee');
        $this->chat($c, 'employee');
    }

    public function replyMine(string $id): void
    {
        $user = Auth::requireEmployee();
        $c = $this->mine404($user, (int) $id);
        $this->write($c, $user, 'employee', '/me/complaints/' . (int) $c['id']);
    }

    // ------------------------------------------------------------------ HR and the CEO

    public function index(): void
    {
        $this->staff();
        $status = in_array(input('status'), ['open', 'closed', 'all'], true) ? (string) input('status') : 'open';
        Reports::sendIfAsked('complaints', ['status' => $status]);
        [$rows, $pager] = paginate(DB::all(
            "SELECT c.*, e.first_name, e.last_name, e.code, d.name AS department,
                    h.username AS handler_username, CONCAT(he.first_name, ' ', he.last_name) AS handler_name,
                    (SELECT COUNT(*) FROM complaint_messages m WHERE m.complaint_id = c.id) AS message_count
               FROM complaints c JOIN employees e ON e.id = c.employee_id LEFT JOIN departments d ON d.id = e.department_id
               LEFT JOIN users h ON h.id = c.handler_id LEFT JOIN employees he ON he.id = h.employee_id
              WHERE (? = 'all' OR c.status = ?)
              ORDER BY (c.hr_unread = 1 AND c.status = 'open') DESC, c.last_message_at DESC, c.id DESC",
            [$status, $status]
        ));
        $counts = ['open' => 0, 'closed' => 0];
        foreach (DB::all('SELECT status, COUNT(*) AS n FROM complaints GROUP BY status') as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $counts['all'] = $counts['open'] + $counts['closed'];
        view('complaints/index', ['title' => __('Complaints and requests'), 'rows' => $rows, 'pager' => $pager, 'status' => $status, 'counts' => $counts]);
    }

    public function show(string $id): void
    {
        $user = $this->staff();
        $c = $this->staff404($user, (int) $id);
        Complaint::seen($c, $user, Complaint::staffSide($user));
        $this->chat($c, Complaint::staffSide($user));
    }

    public function reply(string $id): void
    {
        $user = $this->staff();
        $c = $this->staff404($user, (int) $id);
        $this->write($c, $user, Complaint::staffSide($user), '/complaints/' . (int) $c['id']);
    }

    public function close(string $id): void
    {
        $user = $this->staff();
        $c = $this->staff404($user, (int) $id);
        Complaint::close($c, $user);
        flash('success', __('Closed. The employee can write again to reopen it.'));
        redirect('/complaints/' . (int) $c['id']);
    }

    public function reopen(string $id): void
    {
        $user = $this->staff();
        $c = $this->staff404($user, (int) $id);
        Complaint::reopen($c);
        flash('success', __('Reopened.'));
        redirect('/complaints/' . (int) $c['id']);
    }

    // ------------------------------------------------------------------ helpers

    private function staff(): array
    {
        $user = Auth::requireLogin();
        if (!Complaint::seesAll($user)) {
            abort(403, __('Only HR, the admin and the CEO can open complaints and private requests.'));
        }
        return $user;
    }

    private function mine404(array $user, int $id): array
    {
        $c = Complaint::find($id);
        if (!$c || (int) $c['employee_id'] !== (int) $user['employee_id']) {
            abort(404, __('Not found.'));
        }
        return $c;
    }

    private function staff404(array $user, int $id): array
    {
        $c = Complaint::find($id);
        if (!$c) {
            abort(404, __('Not found.'));
        }
        if ((int) $c['employee_id'] === (int) $user['employee_id']) {
            redirect('/me/complaints/' . $id); // your own: you write as the employee, not as HR
        }
        return $c;
    }

    private function chat(array $c, string $side): void
    {
        view('complaints/show', [
            'title' => $c['subject'],
            'c' => $c,
            'side' => $side,
            'messages' => Complaint::messages((int) $c['id']),
            'action' => ($side === 'employee' ? '/me/complaints/' : '/complaints/') . (int) $c['id'],
            'back' => $side === 'employee' ? '/me/complaints' : '/complaints',
        ]);
    }

    private function write(array $c, array $user, string $side, string $back): void
    {
        try {
            Complaint::reply($c, $user, $side, (string) input('body', ''));
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
        }
        redirect($back . '#reply');
    }
}
