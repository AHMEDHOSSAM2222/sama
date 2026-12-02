<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Small SMTP client (no libraries): STARTTLS (port 587), implicit SSL (port 465) or plain,
 * AUTH PLAIN / LOGIN. One connection can send several messages.
 * Works with Gmail (App Password), Outlook / Office 365 and normal company mail servers.
 */
final class SmtpClient
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption = 'tls', // tls | ssl | none
        private readonly int $timeout = 15,
    ) {
    }

    public function open(string $username = '', string $password = '', string $heloDomain = 'localhost'): void
    {
        $remote = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host, 'SNI_enabled' => true,
        ]]);
        $socket = @stream_socket_client($remote, $errno, $error, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            throw new \RuntimeException("Cannot connect to the mail server {$this->host}:{$this->port} — " . ($error ?: 'connection failed'));
        }
        $this->socket = $socket;
        stream_set_timeout($this->socket, $this->timeout);
        $this->expect([220]);
        $ehlo = $this->command('EHLO ' . $heloDomain, [250]);

        if ($this->encryption === 'tls') {
            $this->command('STARTTLS', [220]);
            $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (!@stream_socket_enable_crypto($this->socket, true, $crypto)) {
                throw new \RuntimeException('The mail server refused the secure (TLS) connection.');
            }
            $ehlo = $this->command('EHLO ' . $heloDomain, [250]);
        }

        if ($username !== '') {
            if (preg_match('/^250[- ]AUTH\b[^\r\n]*\bPLAIN\b/mi', $ehlo)) {
                $this->command('AUTH PLAIN ' . base64_encode("\0$username\0$password"), [235], true);
            } else {
                $this->command('AUTH LOGIN', [334]);
                $this->command(base64_encode($username), [334], true);
                $this->command(base64_encode($password), [235], true);
            }
        }
    }

    /** @param list<string> $recipients */
    public function send(string $from, array $recipients, string $message): void
    {
        $this->command("MAIL FROM:<$from>", [250]);
        foreach ($recipients as $to) {
            $this->command("RCPT TO:<$to>", [250, 251]);
        }
        $this->command('DATA', [354]);
        $message = str_replace(["\r\n", "\r"], "\n", $message);
        $message = preg_replace('/^\./m', '..', $message); // dot-stuffing
        $this->write(str_replace("\n", "\r\n", rtrim($message, "\n")) . "\r\n.\r\n");
        $this->expect([250]);
    }

    /** Clears the current transaction after a failed message so the connection can be reused. */
    public function reset(): void
    {
        try {
            $this->command('RSET', [250]);
        } catch (\RuntimeException) {
            // ignore
        }
    }

    public function close(): void
    {
        if ($this->socket) {
            try {
                $this->command('QUIT', [221]);
            } catch (\RuntimeException) {
                // ignore
            }
            fclose($this->socket);
            $this->socket = null;
        }
    }

    public function __destruct()
    {
        if ($this->socket) {
            @fclose($this->socket);
        }
    }

    private function command(string $line, array $codes, bool $secret = false): string
    {
        $this->write($line . "\r\n");
        return $this->expect($codes, $secret ? preg_replace('/\s.*$/', ' ***', $line) : $line);
    }

    private function write(string $data): void
    {
        if (!$this->socket || @fwrite($this->socket, $data) === false) {
            throw new \RuntimeException('Lost the connection to the mail server.');
        }
    }

    private function expect(array $codes, string $after = ''): string
    {
        $response = '';
        while (true) {
            $line = $this->socket ? fgets($this->socket, 1024) : false;
            if ($line === false) {
                $meta = $this->socket ? stream_get_meta_data($this->socket) : [];
                throw new \RuntimeException(!empty($meta['timed_out']) ? 'The mail server did not answer in time.' : 'Lost the connection to the mail server.');
            }
            $response .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new \RuntimeException(trim('Mail server error' . ($after !== '' ? " after \"$after\"" : '') . ': ' . trim($response)));
        }
        return $response;
    }
}
