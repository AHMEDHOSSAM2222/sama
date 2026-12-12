<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * Email queue. Messages are stored in email_queue and sent:
 *   - right after the web page has been sent to the browser (so saving a request stays fast), and
 *   - by `php scripts/send-emails.php` (cron / Windows Task Scheduler), which also retries failures.
 * An email of a type (see EmailTypes) can wait for HR's approval ("held") or for its time of day (send_after);
 * those waiting for a time go out with the first page opened after it, or with the script.
 * Drivers: smtp (built-in client), mail (PHP mail()), log (writes to storage/logs/mail.log — for testing).
 */
final class Mailer
{
    public const MAX_ATTEMPTS = 3;

    private static bool $flushScheduled = false;

    /** Email is on (Settings → Email) and has a mail server and sender address. */
    public static function enabled(): bool
    {
        if (!Settings::bool('mail_enabled')) {
            return false;
        }
        return match (Settings::get('mail_driver', 'smtp')) {
            'smtp' => Settings::get('smtp_host', '') !== '' && self::fromAddress() !== '',
            default => self::fromAddress() !== '',
        };
    }

    public static function fromAddress(): string
    {
        return (string) (Settings::get('mail_from_address') ?: Settings::get('smtp_username'));
    }

    /**
     * Adds a message to the queue (does nothing when email is not set up, or when its type is switched off).
     * $type (EmailTypes::TYPES): it waits for HR's approval and / or for its time of day as that type is set.
     * @param list<array{path:string,name:string,type:string}> $attachments files to attach (path relative to the storage folder)
     */
    public static function queue(string $toEmail, ?string $toName, string $subject, string $html, ?string $text = null, bool $force = false, array $attachments = [], ?string $type = null): bool
    {
        $toEmail = trim($toEmail);
        if ((!$force && !self::enabled()) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $type = $type !== null && isset(EmailTypes::TYPES[$type]) ? $type : null;
        $mode = $type ? EmailTypes::mode($type) : 'auto';
        if ($mode === 'off') {
            return false;
        }
        $sendAfter = $type && $mode === 'auto' ? EmailTypes::sendAfter($type) : null;
        DB::insert('email_queue', [
            'to_email' => mb_substr($toEmail, 0, 190),
            'to_name' => $toName !== null && $toName !== '' ? mb_substr($toName, 0, 160) : null,
            'subject' => mb_substr($subject, 0, 255),
            'body_html' => $html,
            'body_text' => $text ?? self::htmlToText($html),
            'attachments' => $attachments ? json_encode(array_values($attachments), JSON_UNESCAPED_UNICODE) : null,
            'kind' => $type,
            'status' => $mode === 'approve' ? 'held' : 'pending',
            'send_after' => $sendAfter,
            'created_at' => now(),
        ]);
        if ($mode === 'approve') {
            EmailTypes::announceHeld($type);
        } elseif ($sendAfter !== null) {
            $next = (string) Settings::get('mail_next_due', '');
            if ($next === '' || $sendAfter < $next) {
                Settings::set('mail_next_due', $sendAfter); // pages check this to send it on time
            }
        } else {
            self::scheduleFlush();
        }
        return true;
    }

    /** An email waiting for its time of day is due (cheap: one cached setting). */
    public static function isDue(): bool
    {
        $next = (string) Settings::get('mail_next_due', '');
        return $next !== '' && $next <= now();
    }

    /** Remembers when the next email waiting for its time is due, and sends what can go now. */
    public static function scheduled(): void
    {
        Settings::set('mail_next_due', (string) (DB::val("SELECT MIN(send_after) FROM email_queue WHERE status = 'pending' AND send_after IS NOT NULL") ?? ''));
        if (DB::val("SELECT 1 FROM email_queue WHERE status = 'pending' AND (send_after IS NULL OR send_after <= ?) LIMIT 1", [now()])) {
            self::scheduleFlush();
        }
    }

    /**
     * Sends pending messages (and retries failed ones).
     *
     * @return array{sent:int,failed:int}
     */
    public static function processQueue(int $limit = 20): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        if (self::isDue()) { // the ones due now are sent below; remember the next time
            Settings::set('mail_next_due', (string) (DB::val("SELECT MIN(send_after) FROM email_queue WHERE status = 'pending' AND send_after > ?", [now()]) ?? ''));
        }
        // Messages left in "sending" by a crashed run become pending again after 10 minutes.
        DB::run("UPDATE email_queue SET status = 'pending' WHERE status = 'sending' AND last_attempt_at < ?", [date('Y-m-d H:i:s', time() - 600)]);
        $rows = DB::all(
            "SELECT * FROM email_queue
              WHERE (status = 'pending' AND (send_after IS NULL OR send_after <= ?)) OR (status = 'failed' AND attempts < ? AND last_attempt_at < ?)
              ORDER BY id LIMIT " . max(1, $limit),
            [now(), self::MAX_ATTEMPTS, date('Y-m-d H:i:s', time() - 300)]
        );
        $claimed = [];
        foreach ($rows as $row) {
            $n = DB::update('email_queue', ['status' => 'sending', 'last_attempt_at' => now()], "id = ? AND status IN ('pending','failed')", [$row['id']]);
            if ($n) {
                $claimed[] = $row;
            }
        }
        if (!$claimed) {
            return $result;
        }

        $smtp = null;
        try {
            foreach ($claimed as $row) {
                try {
                    if (Settings::get('mail_driver', 'smtp') === 'smtp' && $smtp === null) {
                        $smtp = self::smtpClient();
                    }
                    self::deliver($row, $smtp);
                    DB::update('email_queue', ['status' => 'sent', 'sent_at' => now(), 'attempts' => $row['attempts'] + 1, 'last_error' => null], 'id = ?', [$row['id']]);
                    $result['sent']++;
                } catch (\Throwable $e) {
                    DB::update('email_queue', [
                        'status' => 'failed', 'attempts' => $row['attempts'] + 1, 'last_error' => mb_substr($e->getMessage(), 0, 500),
                    ], 'id = ?', [$row['id']]);
                    $result['failed']++;
                    if ($smtp !== null) {
                        $smtp->reset();
                    }
                    if (str_contains($e->getMessage(), 'connect') || str_contains($e->getMessage(), 'connection')) {
                        $smtp = null; // try a fresh connection for the next message
                    }
                }
            }
        } finally {
            $smtp?->close();
        }
        return $result;
    }

    /** Sends one message immediately (used by "Send test email"). @throws \RuntimeException */
    public static function sendNow(string $toEmail, string $subject, string $html): void
    {
        $row = ['to_email' => $toEmail, 'to_name' => null, 'subject' => $subject, 'body_html' => $html, 'body_text' => self::htmlToText($html)];
        $smtp = Settings::get('mail_driver', 'smtp') === 'smtp' ? self::smtpClient() : null;
        try {
            self::deliver($row, $smtp);
        } finally {
            $smtp?->close();
        }
    }

    // ------------------------------------------------------------------ internals

    private static function smtpClient(): SmtpClient
    {
        $client = new SmtpClient(
            (string) Settings::get('smtp_host'),
            (int) (Settings::get('smtp_port') ?: 587),
            (string) Settings::get('smtp_encryption', 'tls')
        );
        $domain = substr((string) strrchr(self::fromAddress(), '@'), 1) ?: 'localhost';
        $client->open((string) Settings::get('smtp_username', ''), (string) Settings::get('smtp_password', ''), $domain);
        return $client;
    }

    private static function deliver(array $row, ?SmtpClient $smtp): void
    {
        $from = self::fromAddress();
        $fromName = (string) (Settings::get('mail_from_name') ?: Settings::get('company_name'));
        switch (Settings::get('mail_driver', 'smtp')) {
            case 'smtp':
                $smtp->send($from, [$row['to_email']], self::message($row, $from, $fromName, true));
                break;
            case 'mail':
                $message = self::message($row, $from, $fromName, false);
                [$headers, $body] = explode("\r\n\r\n", $message, 2);
                if (!mail(self::address($row['to_email'], $row['to_name']), self::encodeHeader($row['subject']), $body, $headers, '-f' . $from)) {
                    throw new \RuntimeException('PHP mail() could not send the message. Check the server mail settings or use SMTP.');
                }
                break;
            case 'log':
                $dir = BASE_PATH . '/storage/logs';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                file_put_contents($dir . '/mail.log', '=== ' . now() . "\r\n" . self::message($row, $from, $fromName, true) . "\r\n\r\n", FILE_APPEND);
                break;
            default:
                throw new \RuntimeException('Unknown mail driver.');
        }
    }

    /** Builds a MIME message (multipart/alternative, UTF-8, base64 bodies; multipart/mixed around it when files are attached). */
    public static function message(array $row, string $from, string $fromName, bool $withToAndSubject): string
    {
        $boundary = 'b' . bin2hex(random_bytes(12));
        $files = json_decode((string) ($row['attachments'] ?? ''), true) ?: [];
        $domain = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . self::address($from, $fromName),
        ];
        if ($withToAndSubject) {
            $headers[] = 'To: ' . self::address($row['to_email'], $row['to_name']);
            $headers[] = 'Subject: ' . self::encodeHeader($row['subject']);
        }
        array_push(
            $headers,
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/' . ($files ? 'mixed' : 'alternative') . '; boundary="' . $boundary . '"',
            'Auto-Submitted: auto-generated'
        );
        $b64 = static fn (string $content) => rtrim(chunk_split(base64_encode($content), 76, "\r\n")) . "\r\n";
        $alt = $files ? 'a' . bin2hex(random_bytes(12)) : $boundary;
        $body = "--$alt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($row['body_text'])
            . "--$alt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64($row['body_html'])
            . "--$alt--\r\n";
        if (!$files) {
            return implode("\r\n", $headers) . "\r\n\r\n" . $body;
        }
        $out = implode("\r\n", $headers) . "\r\n\r\n--$boundary\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n" . $body;
        foreach ($files as $f) {
            $path = self::storagePath((string) $f['path']);
            $content = is_file($path) ? file_get_contents($path) : false;
            if ($content === false) {
                throw new \RuntimeException('Attachment not found: ' . $f['name']);
            }
            $name = self::encodeHeader((string) $f['name']);
            $type = preg_match('#^[a-z]+/[a-z0-9.+\-]+$#i', (string) $f['type']) ? $f['type'] : 'application/octet-stream';
            $out .= "--$boundary\r\nContent-Type: $type; name=\"$name\"\r\nContent-Disposition: attachment; filename=\"$name\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n" . $b64($content);
        }
        return $out . "--$boundary--\r\n";
    }

    /** Files kept outside the web root (storage/…). */
    public static function storagePath(string $relative): string
    {
        $root = rtrim((string) (\App\Core\App::config('storage_path') ?: BASE_PATH . '/storage'), '/\\');
        return $root . '/' . ltrim(str_replace('..', '', $relative), '/');
    }

    /**
     * The look of every email: company bar, title, content, optional button and footer, right-to-left in Arabic.
     * $content is HTML (escape it before); rows() builds a label → value table.
     */
    public static function page(string $title, string $content, ?string $link = null, ?string $button = null): string
    {
        $rtl = \App\Core\Lang::current() === 'ar';
        $dir = $rtl ? 'rtl' : 'ltr';
        $url = $link === null ? null : (str_starts_with($link, 'http') ? '' : \App\Core\App::origin()) . $link;
        $company = Settings::get('company_name');
        return '<!doctype html><html lang="' . \App\Core\Lang::current() . '" dir="' . $dir . '"><head><meta charset="utf-8"></head>'
            . '<body style="margin:0;padding:24px;background:#f4f6f8;font-family:Tahoma,Segoe UI,Arial,sans-serif">'
            . '<div dir="' . $dir . '" style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e2e7ec;border-radius:10px;overflow:hidden;text-align:' . ($rtl ? 'right' : 'left') . '">'
            . '<div style="background:#161512;color:#f0c010;padding:14px 20px;font-weight:bold;border-bottom:3px solid #d5c46c">' . e($company) . '</div>'
            . '<div style="padding:20px">'
            . '<h2 style="margin:0 0 10px;font-size:18px;color:#17212b">' . e($title) . '</h2>'
            . $content
            . ($url !== null ? '<a href="' . e($url) . '" style="display:inline-block;background:#f0c010;color:#1a1400;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:bold">' . e((string) $button) . '</a>' : '')
            . '</div><div style="padding:12px 20px;background:#f8fafb;color:#8a95a3;font-size:12px">'
            . e(__('Automatic message from :company HR system.', [':company' => $company])) . '</div></div></body></html>';
    }

    /** A paragraph for page(). */
    public static function paragraph(string $text): string
    {
        return '<p style="margin:0 0 16px;color:#334155;line-height:1.7">' . nl2br(e($text)) . '</p>';
    }

    /** A label → value table for page(). */
    public static function rows(array $rows): string
    {
        $html = '';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="padding:8px 12px;color:#5f6b7a;white-space:nowrap;border-bottom:1px solid #eef1f4;vertical-align:top">' . e((string) $label)
                . '</td><td style="padding:8px 12px;color:#17212b;border-bottom:1px solid #eef1f4">' . e((string) $value) . '</td></tr>';
        }
        return '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:18px">' . $html . '</table>';
    }

    /** A list with column titles for page() (the lists sent to team leaders and HR). @param list<list<string|int>> $rows */
    public static function table(array $headers, array $rows): string
    {
        $cell = 'padding:7px 10px;border-bottom:1px solid #eef1f4;vertical-align:top';
        $html = '<tr>' . implode('', array_map(static fn ($h) => '<th style="' . $cell . ';color:#5f6b7a;font-weight:bold;text-align:inherit;white-space:nowrap">' . e((string) $h) . '</th>', $headers)) . '</tr>';
        foreach ($rows as $row) {
            $html .= '<tr>' . implode('', array_map(static fn ($v) => '<td style="' . $cell . ';color:#17212b">' . e((string) $v) . '</td>', $row)) . '</tr>';
        }
        return '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:18px">' . $html . '</table>';
    }

    public static function encodeHeader(string $value): string
    {
        return preg_match('/[^\x20-\x7e]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }

    private static function address(string $email, ?string $name): string
    {
        if ($name === null || $name === '') {
            return $email;
        }
        $name = preg_match('/[^\x20-\x7e]/', $name) ? self::encodeHeader($name) : '"' . addcslashes($name, '"\\') . '"';
        return $name . ' <' . $email . '>';
    }

    public static function htmlToText(string $html): string
    {
        $text = preg_replace(['/<(br|\/p|\/div|\/tr|\/h\d)[^>]*>/i', '/<\/td>\s*<td[^>]*>/i', '/<a[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/is'], ["\n", ': ', '$2 ($1)'], $html);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace("/\n\s*\n+/", "\n\n", preg_replace('/[ \t]+/', ' ', $text)));
    }

    /** In the browser: send queued mail after the response is delivered. */
    private static function scheduleFlush(): void
    {
        if (self::$flushScheduled || PHP_SAPI === 'cli') {
            return;
        }
        self::afterResponse(null);
    }

    /**
     * After the page has reached the browser: runs $work (e.g. the attendance emails that are due), then sends
     * queued mail for up to a minute (a message to many employees queues many emails; the rest go with
     * scripts/send-emails.php or "Send waiting emails now").
     */
    public static function afterResponse(?\Closure $work): void
    {
        if (PHP_SAPI === 'cli') {
            if ($work !== null) {
                $work();
            }
            return;
        }
        if (self::$flushScheduled) { // the response is already being finished by an earlier call: just add the work
            if ($work !== null) {
                register_shutdown_function(static function () use ($work): void {
                    try {
                        $work();
                        self::processQueue(50);
                    } catch (\Throwable $e) {
                        error_log('Email queue: ' . $e->getMessage());
                    }
                });
            }
            return;
        }
        self::$flushScheduled = true;
        register_shutdown_function(static function () use ($work): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // don't block the next page while we talk to the mail server
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (!headers_sent() && ob_get_level() > 0) {
                header('Connection: close');
                header('Content-Length: ' . ob_get_length());
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
            }
            ignore_user_abort(true);
            set_time_limit(120);
            try {
                if ($work !== null) {
                    $work();
                }
                $until = microtime(true) + 60;
                do {
                    $r = self::processQueue(20);
                } while ($r['sent'] + $r['failed'] > 0 && microtime(true) < $until);
            } catch (\Throwable $e) {
                error_log('Email queue: ' . $e->getMessage());
            }
        });
    }
}
