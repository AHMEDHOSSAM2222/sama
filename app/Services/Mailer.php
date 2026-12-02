<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * Email queue. Messages are stored in email_queue and sent:
 *   - right after the web page has been sent to the browser (so saving a request stays fast), and
 *   - by `php scripts/send-emails.php` (cron / Windows Task Scheduler), which also retries failures.
 * Drivers: smtp (built-in client), mail (PHP mail()), log (writes to storage/logs/mail.log — for testing).
 */
final class Mailer
{
    public const MAX_ATTEMPTS = 3;

    private static bool $flushScheduled = false;

    /** Email can be hidden completely with 'email_notifications' => false in config. */
    public static function available(): bool
    {
        return (bool) \App\Core\App::config('email_notifications', false);
    }

    public static function enabled(): bool
    {
        if (!self::available() || !Settings::bool('mail_enabled')) {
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

    /** Adds a message to the queue (does nothing when email is not set up). */
    public static function queue(string $toEmail, ?string $toName, string $subject, string $html, ?string $text = null, bool $force = false): bool
    {
        $toEmail = trim($toEmail);
        if ((!$force && !self::enabled()) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        DB::insert('email_queue', [
            'to_email' => mb_substr($toEmail, 0, 190),
            'to_name' => $toName !== null && $toName !== '' ? mb_substr($toName, 0, 160) : null,
            'subject' => mb_substr($subject, 0, 255),
            'body_html' => $html,
            'body_text' => $text ?? self::htmlToText($html),
            'created_at' => now(),
        ]);
        self::scheduleFlush();
        return true;
    }

    /**
     * Sends pending messages (and retries failed ones).
     *
     * @return array{sent:int,failed:int}
     */
    public static function processQueue(int $limit = 20): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        // Messages left in "sending" by a crashed run become pending again after 10 minutes.
        DB::run("UPDATE email_queue SET status = 'pending' WHERE status = 'sending' AND last_attempt_at < ?", [date('Y-m-d H:i:s', time() - 600)]);
        $rows = DB::all(
            "SELECT * FROM email_queue
              WHERE status = 'pending' OR (status = 'failed' AND attempts < ? AND last_attempt_at < ?)
              ORDER BY id LIMIT " . max(1, $limit),
            [self::MAX_ATTEMPTS, date('Y-m-d H:i:s', time() - 300)]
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

    /** Builds a MIME message (multipart/alternative, UTF-8, base64 bodies). */
    public static function message(array $row, string $from, string $fromName, bool $withToAndSubject): string
    {
        $boundary = 'b' . bin2hex(random_bytes(12));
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
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'Auto-Submitted: auto-generated'
        );
        $part = static fn (string $type, string $content) => "--$boundary\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($content), 76, "\r\n")) . "\r\n";
        return implode("\r\n", $headers) . "\r\n\r\n"
            . $part('text/plain', $row['body_text'])
            . $part('text/html', $row['body_html'])
            . "--$boundary--\r\n";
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
        self::$flushScheduled = true;
        register_shutdown_function(static function (): void {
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
            set_time_limit(60);
            try {
                self::processQueue(10);
            } catch (\Throwable $e) {
                error_log('Email queue: ' . $e->getMessage());
            }
        });
    }
}
