<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\HrMessage;
use App\Services\Mailer;
use App\Services\Reports;

/** HR writes messages (and emails) to employees. */
final class MessageController
{
    private const PERMISSION = 'messages';

    public function index(): void
    {
        Auth::requirePermission(self::PERMISSION);
        Reports::sendIfAsked('messages', []);
        [$rows, $pager] = paginate(DB::all(
            'SELECT m.*, u.username, CONCAT(e.first_name, " ", e.last_name) AS sender,
                    (SELECT COUNT(*) FROM hr_message_recipients r WHERE r.message_id = m.id AND r.read_at IS NOT NULL) AS read_count
               FROM hr_messages m LEFT JOIN users u ON u.id = m.created_by LEFT JOIN employees e ON e.id = u.employee_id
              ORDER BY m.id DESC'
        ));
        view('messages/index', ['title' => __('Messages to employees'), 'rows' => $rows, 'pager' => $pager]);
    }

    public function create(): void
    {
        Auth::requirePermission(self::PERMISSION);
        $employee = input_int('employee');
        $team = input_int('team');
        $department = input_int('department');
        view('messages/create', [
            'title' => __('New message'),
            'target' => $employee ? 'employees' : ($team ? 'team' : ($department ? 'department' : 'all')),
            'selected' => $employee ?: ($team ?: $department),
            'companies' => company_list(),
            'branches' => branch_list(),
            'departments' => DB::all('SELECT id, name FROM departments ORDER BY name'),
            'teams' => team_list(),
            'employees' => DB::all("SELECT id, code, first_name, last_name, email FROM employees WHERE status = 'active' ORDER BY first_name, last_name"),
            'emailOn' => Mailer::enabled(),
            'withoutEmail' => (int) DB::val("SELECT COUNT(*) FROM employees WHERE status = 'active' AND (email IS NULL OR email = '')"),
            'maxMb' => round(min(HrMessage::MAX_BYTES, \App\Services\DocumentService::maxBytes()) / 1048576, 1),
        ]);
    }

    /** How many employees a choice reaches, and how many of them have an email (for the form, as you choose). */
    public function count(): void
    {
        Auth::requirePermission(self::PERMISSION);
        try {
            [$rows] = HrMessage::recipients((string) input('target', 'all'), (array) ($_GET['ids'] ?? []));
        } catch (\DomainException) {
            $rows = [];
        }
        $withEmail = count(array_filter($rows, static fn ($e) => filter_var((string) $e['email'], FILTER_VALIDATE_EMAIL)));
        json_response(['count' => count($rows), 'email' => $withEmail]);
    }

    public function store(): void
    {
        $user = Auth::requirePermission(self::PERMISSION);
        $target = (string) input('target', 'all');
        $ids = (array) ($_POST[$target . '_ids'] ?? []);
        try {
            $r = HrMessage::send((int) $user['id'], (string) input('subject', ''), (string) ($_POST['body'] ?? ''), $target, $ids, $_FILES['attachment'] ?? null);
        } catch (\DomainException $e) {
            flash('error', $e->getMessage());
            $_SESSION['message_draft'] = ['subject' => (string) input('subject', ''), 'body' => (string) ($_POST['body'] ?? '')];
            redirect('/messages/new');
        }
        flash('success', Mailer::enabled()
            ? __('Message sent to :n employees (:m of them by email).', [':n' => $r['recipients'], ':m' => $r['emailed']])
            : __('Message sent to :n employees. They see it under My messages (email is off).', [':n' => $r['recipients']]));
        redirect('/messages/' . $r['id']);
    }

    public function show(string $id): void
    {
        Auth::requirePermission(self::PERMISSION);
        $message = $this->message((int) $id);
        $recipients = DB::all(
            'SELECT r.*, e.code, e.first_name, e.last_name FROM hr_message_recipients r JOIN employees e ON e.id = r.employee_id
              WHERE r.message_id = ? ORDER BY r.read_at IS NULL, e.first_name, e.last_name',
            [$message['id']]
        );
        view('messages/show', ['title' => $message['subject'], 'message' => $message, 'recipients' => $recipients]);
    }

    public function attachment(string $id): void
    {
        Auth::requirePermission(self::PERMISSION);
        self::sendAttachment($this->message((int) $id));
    }

    /** Streams a message's attached file (PDF and pictures open in the browser; Office files download). */
    public static function sendAttachment(array $message): never
    {
        $path = $message['attachment_path'] ? Mailer::storagePath($message['attachment_path']) : '';
        if ($path === '' || !is_file($path)) {
            abort(404, __('The file is missing from the storage folder.'));
        }
        $inline = in_array($message['attachment_type'], ['application/pdf', 'image/png', 'image/jpeg'], true);
        send_file($path, (string) $message['attachment_type'], (string) $message['attachment_name'], !$inline);
    }

    private function message(int $id): array
    {
        $m = DB::one(
            'SELECT m.*, u.username, CONCAT(e.first_name, " ", e.last_name) AS sender FROM hr_messages m
               LEFT JOIN users u ON u.id = m.created_by LEFT JOIN employees e ON e.id = u.employee_id WHERE m.id = ?',
            [$id]
        );
        if (!$m) {
            abort(404, __('Message not found.'));
        }
        return $m;
    }
}
