<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Lang;

/**
 * Messages HR writes to employees (one employee, a team, a department, a branch, a company or everyone).
 * Every recipient sees it under "My messages" and in the bell; those with an email address also get it by email
 * (with the attachment) when email is switched on in Settings.
 */
final class HrMessage
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const TARGETS = ['all', 'company', 'branch', 'department', 'team', 'employees'];

    /**
     * Active employees the message goes to, and a label for the list ("Department: Finance").
     *
     * @param list<int> $ids companies / branches / departments / teams / employees, depending on $target
     * @return array{0:list<array>,1:string}
     * @throws \DomainException
     */
    public static function recipients(string $target, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($v) => $v > 0)));
        if (!in_array($target, self::TARGETS, true)) {
            throw new \DomainException(__('Choose who gets the message.'));
        }
        if ($target !== 'all' && !$ids) {
            throw new \DomainException(__('Choose who gets the message.'));
        }
        $in = $ids ? DB::in($ids) : '';
        [$where, $names, $label] = match ($target) {
            'all' => ['1 = 1', [], __('All employees')],
            'company' => ["e.company_id IN ($in)", DB::all("SELECT name FROM companies WHERE id IN ($in) ORDER BY name", $ids), __('Company')],
            'branch' => ["e.branch_id IN ($in)", DB::all("SELECT name FROM branches WHERE id IN ($in) ORDER BY name", $ids), __('Branch')],
            'department' => ["e.department_id IN ($in)", DB::all("SELECT name FROM departments WHERE id IN ($in) ORDER BY name", $ids), __('Department')],
            // a team includes the teams inside it
            'team' => ["(e.team_id IN ($in) OR t.parent_id IN ($in))", DB::all("SELECT name FROM teams WHERE id IN ($in) ORDER BY name", $ids), __('Team')],
            'employees' => ["e.id IN ($in)", [], __('Employees')],
        };
        $params = match ($target) {
            'all' => [],
            'team' => [...$ids, ...$ids],
            default => $ids,
        };
        $rows = DB::all(
            "SELECT e.id, e.code, e.first_name, e.last_name, e.email FROM employees e LEFT JOIN teams t ON t.id = e.team_id
              WHERE e.status = 'active' AND $where ORDER BY e.first_name, e.last_name",
            $params
        );
        $sep = Lang::current() === 'ar' ? '، ' : ', ';
        if ($target === 'employees') {
            $shown = array_map('full_name', array_slice($rows, 0, 3));
            $label .= ': ' . implode($sep, $shown) . (count($rows) > 3 ? ' +' . (count($rows) - 3) : '');
        } elseif ($target !== 'all') {
            $label .= ': ' . implode($sep, array_column($names, 'name'));
        }
        return [$rows, mb_substr($label, 0, 255)];
    }

    /**
     * Saves and delivers a message.
     *
     * @param array|null $upload one entry of $_FILES, or null
     * @return array{id:int, recipients:int, emailed:int}
     * @throws \DomainException
     */
    public static function send(int $userId, string $subject, string $body, string $target, array $ids, ?array $upload): array
    {
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($subject === '' || mb_strlen($subject) > 200) {
            throw new \DomainException(__('Write a subject (up to 200 characters).'));
        }
        if ($body === '' || mb_strlen($body) > 20000) {
            throw new \DomainException(__('Write the message.'));
        }
        [$employees, $audience] = self::recipients($target, $ids);
        if (!$employees) {
            throw new \DomainException(__('No active employees match. Choose others.'));
        }
        $file = $upload !== null && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? self::checkUpload($upload) : null;
        $email = Mailer::enabled();
        $sender = DB::one('SELECT u.username, e.first_name, e.last_name FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?', [$userId]);
        $by = $sender ? ($sender['first_name'] ? full_name($sender) : (string) $sender['username']) : 'HR';

        $id = DB::tx(static function () use ($userId, $subject, $body, $audience, $employees, $file, $email): int {
            $id = DB::insert('hr_messages', [
                'subject' => $subject, 'body' => $body, 'audience' => $audience,
                'recipients' => count($employees), 'created_by' => $userId ?: null, 'created_at' => now(),
            ]);
            if ($file !== null) {
                $dir = Mailer::storagePath("messages/$id");
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \DomainException(__('Cannot save the file: the storage folder is not writable.'));
                }
                $stored = bin2hex(random_bytes(16)) . '.' . $file['ext'];
                if (!(is_uploaded_file($file['tmp']) ? move_uploaded_file($file['tmp'], "$dir/$stored") : copy($file['tmp'], "$dir/$stored"))) {
                    throw new \DomainException(__('Cannot save the file: the storage folder is not writable.'));
                }
                DB::update('hr_messages', ['attachment_path' => "messages/$id/$stored", 'attachment_name' => $file['name'], 'attachment_type' => $file['mime']], 'id = ?', [$id]);
            }
            $emailed = 0;
            foreach ($employees as $e) {
                $address = $email && filter_var((string) $e['email'], FILTER_VALIDATE_EMAIL) ? (string) $e['email'] : null;
                $emailed += $address !== null ? 1 : 0;
                DB::insert('hr_message_recipients', ['message_id' => $id, 'employee_id' => $e['id'], 'email' => $address]);
            }
            DB::update('hr_messages', ['emailed' => $emailed], 'id = ?', [$id]);
            return $id;
        });

        $message = DB::one('SELECT * FROM hr_messages WHERE id = ?', [$id]);
        Notifier::employees(array_column($employees, 'id'), 'hr_message',
            ['subject' => $subject, 'by' => $by, 'attachment' => $message['attachment_name'] !== null], '/me/messages/' . $id);
        if ($email) {
            $files = $message['attachment_path'] ? [['path' => $message['attachment_path'], 'name' => $message['attachment_name'], 'type' => $message['attachment_type']]] : [];
            foreach ($employees as $e) {
                if (filter_var((string) $e['email'], FILTER_VALIDATE_EMAIL)) {
                    Lang::using(Notifier::language(), static function () use ($e, $message, $files): void {
                        $text = self::personal($message['body'], $e);
                        Mailer::queue((string) $e['email'], full_name($e), Notifier::prefix() . $message['subject'],
                            Mailer::page($message['subject'], Mailer::paragraph($text), '/me/messages/' . (int) $message['id'], __('Open in the HR system')),
                            null, false, $files);
                    });
                }
            }
        }
        return ['id' => $id, 'recipients' => count($employees), 'emailed' => (int) $message['emailed']];
    }

    /** "{name}" in the message becomes the employee's name. */
    public static function personal(string $body, array $employee): string
    {
        return str_replace(['{name}', '{الاسم}'], full_name($employee), $body);
    }

    /** @return list<array> messages of one employee, newest first, with read_at */
    public static function forEmployee(int $employeeId): array
    {
        return DB::all(
            'SELECT m.id, m.subject, m.created_at, m.attachment_name, r.read_at FROM hr_message_recipients r
               JOIN hr_messages m ON m.id = r.message_id WHERE r.employee_id = ? ORDER BY m.id DESC',
            [$employeeId]
        );
    }

    public static function unread(int $employeeId): int
    {
        return $employeeId > 0 ? (int) DB::val('SELECT COUNT(*) FROM hr_message_recipients WHERE employee_id = ? AND read_at IS NULL', [$employeeId]) : 0;
    }

    /** @return array{tmp:string, name:string, ext:string, mime:string} @throws \DomainException */
    private static function checkUpload(array $upload): array
    {
        if ($error = DocumentService::uploadError((int) $upload['error'])) {
            throw new \DomainException($error);
        }
        $size = (int) ($upload['size'] ?? @filesize($upload['tmp_name']));
        if ($size <= 0) {
            throw new \DomainException(__('Please choose a file.'));
        }
        if ($size > self::MAX_BYTES) {
            throw new \DomainException(__('The file is too large (maximum :n MB).', [':n' => self::MAX_BYTES / 1048576]));
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) $upload['name'])), 0, 190) ?: 'file';
        [$ext, $mime] = DocumentService::detect((string) $upload['tmp_name']);
        if ($ext === null) {
            // Word / Excel / PowerPoint files are ZIP files: trust the extension only then
            $head = (string) file_get_contents((string) $upload['tmp_name'], false, null, 0, 4);
            $office = ['docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'];
            $byName = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($head === "PK\x03\x04" && isset($office[$byName])) {
                [$ext, $mime] = [$byName, $office[$byName]];
            }
        }
        if ($ext === null) {
            throw new \DomainException(__('Attach a PDF, a picture (JPG, PNG) or a Word, Excel or PowerPoint file.'));
        }
        return ['tmp' => (string) $upload['tmp_name'], 'name' => $name, 'ext' => $ext, 'mime' => $mime];
    }
}
