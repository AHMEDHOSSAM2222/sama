<?php
declare(strict_types=1);

/**
 * Pretends to be a ZKTeco fingerprint terminal talking the ADMS (iclock) push protocol.
 * Useful to try the system without hardware.
 *
 *   php scripts/simulate-device.php --url=http://localhost:8000 --sn=SIM0001
 *        [--punch=PIN[,PIN…]]   upload a fingerprint punch "now" for these device PINs
 *        [--time="Y-m-d H:i:s"] use this time for the punches instead of now
 *        [--loop]               keep polling for commands every 5 s (Ctrl+C to stop)
 *
 * Commands received from the server are acknowledged. ENROLL_FP commands are answered with a
 * fake fingerprint template, like a real terminal does after the employee enrols their finger.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}

$o = getopt('', ['url:', 'sn::', 'punch::', 'time::', 'loop']);
$url = rtrim($o['url'] ?? 'http://localhost:8000', '/');
$sn = $o['sn'] ?? 'SIM0001';

function http(string $method, string $url, string $body = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: text/plain\r\nUser-Agent: iClock Proxy/1.09\r\n",
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, $res === false ? '' : $res];
}

function say(string $label, int $status, string $body): void
{
    echo str_pad("[$label]", 12) . " HTTP $status  " . str_replace(["\r\n", "\n"], ' | ', trim($body)) . "\n";
}

$q = static fn (array $p) => '?' . http_build_query(['SN' => $GLOBALS['sn']] + $p);

[$s, $b] = http('GET', "$url/iclock/cdata" . $q(['options' => 'all', 'pushver' => '2.4.1', 'language' => '69']));
say('handshake', $s, $b);

if (!empty($o['punch'])) {
    $time = $o['time'] ?? date('Y-m-d H:i:s');
    $lines = array_map(static fn ($pin) => trim($pin) . "\t$time\t0\t1\t0\t0\t0", explode(',', $o['punch']));
    [$s, $b] = http('POST', "$url/iclock/cdata" . $q(['table' => 'ATTLOG', 'Stamp' => (string) time()]), implode("\n", $lines) . "\n");
    say('ATTLOG', $s, $b);
    if ($s === 403) {
        echo "  → Approve terminal $sn on the Fingerprint terminals page, then run again.\n";
    }
}

do {
    [$s, $b] = http('GET', "$url/iclock/getrequest" . $q(['INFO' => 'Ver 6.60 Simulator,3,2,10,127.0.0.1,10,7,0,0,111']));
    say('getrequest', $s, strlen($b) > 300 ? substr($b, 0, 300) . '…' : $b);
    $acks = [];
    foreach (preg_split('/\r?\n/', trim($b)) as $line) {
        if (!preg_match('/^C:(\d+):(.*)$/', $line, $m)) {
            continue;
        }
        [$all, $id, $cmd] = $m;
        $verb = strtok($cmd, ' ');
        $acks[] = "ID=$id&Return=0&CMD=" . ($verb === 'DATA' ? 'DATA' : $verb);
        if (preg_match('/^ENROLL_FP PIN=([^\t]+)\tFID=(\d+)/', $cmd, $e)) {
            $tmp = base64_encode(random_bytes(512));
            [$s2, $b2] = http('POST', "$url/iclock/cdata" . $q(['table' => 'OPERLOG', 'Stamp' => (string) time()]),
                "FP PIN={$e[1]}\tFID={$e[2]}\tSize=" . strlen($tmp) . "\tValid=1\tTMP=$tmp\n");
            say('OPERLOG FP', $s2, $b2);
        }
    }
    if ($acks) {
        [$s, $b] = http('POST', "$url/iclock/devicecmd" . $q([]), implode("\n", $acks) . "\n");
        say('devicecmd', $s, $b . ' (' . count($acks) . ' acknowledged)');
    }
    if (isset($o['loop'])) {
        sleep(5);
    }
} while (isset($o['loop']));
