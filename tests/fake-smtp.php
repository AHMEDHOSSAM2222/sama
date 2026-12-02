<?php
declare(strict_types=1);

/**
 * Tiny fake SMTP server for tests: accepts connections, speaks enough SMTP (EHLO, AUTH PLAIN/LOGIN,
 * MAIL, RCPT, DATA, RSET, QUIT) and appends each received message plus the transcript to a file.
 *
 *   php tests/fake-smtp.php <port> <output-file> [auth-mechanisms, default "PLAIN LOGIN"]
 */

[$script, $port, $out] = $argv + [null, '2525', 'php://stdout'];
$mechanisms = $argv[3] ?? 'PLAIN LOGIN';
$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Cannot listen: $errstr\n");
    exit(1);
}
while ($conn = @stream_socket_accept($server, 60)) {
    $say = static function (string $line) use ($conn, $out): void {
        fwrite($conn, $line . "\r\n");
        file_put_contents($out, "S: $line\n", FILE_APPEND);
    };
    $say('220 fake.smtp ESMTP ready');
    $data = null;
    $authStep = null;
    while (($line = fgets($conn)) !== false) {
        if ($data !== null) {
            if ($line === ".\r\n") {
                file_put_contents($out, "--- MESSAGE ---\n$data--- END ---\n", FILE_APPEND);
                $data = null;
                $say('250 2.0.0 queued');
            } else {
                $data .= $line;
            }
            continue;
        }
        file_put_contents($out, 'C: ' . rtrim($line) . "\n", FILE_APPEND);
        $cmd = strtoupper(strtok(trim($line), ' ') ?: '');
        if ($authStep === 'user') {
            $authStep = 'pass';
            $say('334 UGFzc3dvcmQ6');
            continue;
        }
        if ($authStep === 'pass') {
            $authStep = null;
            $say('235 2.7.0 Authentication successful');
            continue;
        }
        switch ($cmd) {
            case 'EHLO':
                fwrite($conn, "250-fake.smtp\r\n250-AUTH $mechanisms\r\n250 8BITMIME\r\n");
                break;
            case 'AUTH':
                if (stripos($line, 'AUTH LOGIN') === 0) {
                    $authStep = 'user';
                    $say('334 VXNlcm5hbWU6');
                } else {
                    $say('235 2.7.0 Authentication successful');
                }
                break;
            case 'MAIL':
            case 'RCPT':
            case 'RSET':
                $say(str_contains($line, 'reject@') ? '550 5.1.1 No such user' : '250 OK');
                break;
            case 'DATA':
                $data = '';
                $say('354 End data with <CR><LF>.<CR><LF>');
                break;
            case 'QUIT':
                $say('221 Bye');
                break 2;
            default:
                $say('500 Unknown command');
        }
    }
    fclose($conn);
}
