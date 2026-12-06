<?php
declare(strict_types=1);

/**
 * Bridge for a terminal the server cannot reach (the server is online, the terminal is on a branch LAN
 * and has no Cloud server option). Run it on any always-on PC in that branch: it reads the terminal
 * over the LAN (port 4370) and forwards punches to the server over the internet, exactly like a
 * terminal with Cloud server (push) would — no port forwarding or VPN needed.
 *
 *   php zk-bridge.php --server=https://hr.example.com --device=192.168.1.201 [--key=0] [--port=4370]
 *                     [--transport=auto|tcp|udp] [--sn=SERIAL] [--loop=60] [--state=FILE]
 *
 * It only needs PHP (no database): copy this file and app/Services/ZkClient.php into one folder on the PC.
 * Windows: C:\php\php.exe zk-bridge.php --server=… --device=… --loop=60   (or a Task Scheduler task at log-on)
 * The terminal appears on the server's "Fingerprint terminals" page as pending: approve it there once.
 * Employees added or changed on the server are sent to the terminal through the bridge as well.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
foreach ([__DIR__ . '/ZkClient.php', dirname(__DIR__) . '/app/Services/ZkClient.php'] as $f) {
    if (is_file($f)) {
        require_once $f;
        break;
    }
}
if (!class_exists(App\Services\ZkClient::class)) {
    exit("ZkClient.php not found: put it in the same folder as this script.\n");
}

use App\Services\ZkClient;

$o = getopt('', ['server:', 'device:', 'key::', 'port::', 'transport::', 'sn::', 'loop::', 'state::']);
if (empty($o['server']) || empty($o['device'])) {
    exit("Usage: php zk-bridge.php --server=https://your-server --device=TERMINAL_IP [--key=0] [--loop=60]\n");
}
$server = rtrim((string) $o['server'], '/');
$ip = (string) $o['device'];
$loop = max(0, (int) ($o['loop'] ?? 0));
$stateFile = $o['state'] ?? __DIR__ . '/zk-bridge-' . preg_replace('/[^A-Za-z0-9]+/', '-', $ip) . '.json';

function say(string $msg): void
{
    echo date('Y-m-d H:i:s') . ' ' . $msg . "\n";
}

/** @return array{0:int, 1:string} */
function http_call(string $method, string $url, string $body = ''): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'content' => $body, 'timeout' => 30, 'ignore_errors' => true,
        'header' => "Content-Type: text/plain\r\nUser-Agent: zk-bridge/1.0\r\n",
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), (string) $res];
}

function bridge_once(string $server, string $ip, array $o, string $stateFile): bool
{
    $state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
    $zk = (new ZkClient($ip, (int) ($o['port'] ?? 4370), (int) ($o['key'] ?? 0), (string) ($o['transport'] ?? 'auto')))->connect();
    try {
        $info = $zk->info();
        $sn = (string) ($o['sn'] ?? '') ?: ($info['serial'] ?: 'IP-' . preg_replace('/[^A-Za-z0-9]+/', '-', $ip));
        $q = '?SN=' . rawurlencode($sn);

        [$code, $body] = http_call('GET', "$server/iclock/cdata$q&options=all&pushver=zk-bridge");
        if ($code !== 200) {
            say("server answered $code: " . trim($body));
            return false;
        }

        // 1. Commands queued on the server (new / changed / removed employees …).
        $infoLine = rawurlencode(implode(',', [$info['firmware'], $info['users'], $info['fingers'], $info['records'], $ip]));
        [, $body] = http_call('GET', "$server/iclock/getrequest$q&INFO=$infoLine");
        $results = [];
        $reboot = [];
        foreach (preg_split('/\r\n|\n/', trim($body)) as $line) {
            if (!preg_match('/^C:(\d+):(.*)$/s', $line, $m)) {
                continue;
            }
            [$id, $command] = [$m[1], $m[2]];
            if (trim($command) === 'REBOOT') {
                $reboot[] = $id;
                continue;
            }
            if (preg_match('/^DATA QUERY ATTLOG.*StartTime=(\d{4}-\d{2}-\d{2})/', $command, $d)) {
                $state['last'] = $d[1] . ' 00:00:00';   // re-send punches since that day below
                $rc = 0;
            } else {
                try {
                    $rc = $zk->runAdmsCommand($command);
                } catch (RuntimeException $e) {
                    $rc = $e->getCode() === ZkClient::REFUSED ? -1 : -2;
                    say("command $id failed: " . $e->getMessage());
                }
            }
            $results[] = "ID=$id&Return=$rc&CMD=" . strtok($command, ' ');
            if ($command === 'INFO') {
                $results[] = "FWVersion={$info['firmware']}\nUserCount={$info['users']}\nFPCount={$info['fingers']}\nTransactionCount={$info['records']}";
            }
        }
        $zk->refresh();

        // 2. Punches newer than the last ones sent (the server ignores duplicates).
        $last = (string) ($state['last'] ?? '2000-01-01 00:00:00');
        $rows = array_filter($zk->attendance(), static fn ($r) => $r['time'] >= $last);
        usort($rows, static fn ($a, $b) => strcmp($a['time'], $b['time']));
        foreach (array_chunk($rows, 500) as $chunk) {
            $lines = '';
            foreach ($chunk as $r) {
                $lines .= "{$r['pin']}\t{$r['time']}\t{$r['state']}\t{$r['verify']}\t0\t0\t0\n";
            }
            [$code, $body] = http_call('POST', "$server/iclock/cdata$q&table=ATTLOG&Stamp=" . time(), $lines);
            if ($code !== 200) {
                say("upload refused ($code): " . trim($body) . ($code === 403 ? " — terminal $sn is waiting for approval on the server's \"Fingerprint terminals\" page" : ''));
                $rows = [];
                break;
            }
            $state['last'] = end($chunk)['time'];
            file_put_contents($stateFile, json_encode($state));
        }
        file_put_contents($stateFile, json_encode($state));
        say(sprintf('%s: %d punches sent, %d commands run', $sn, count($rows), count(preg_grep('/^ID=/', $results))));

        foreach ($reboot as $id) {
            $results[] = "ID=$id&Return=" . ($zk->restart() ? 0 : -1) . '&CMD=REBOOT';
        }
        if ($results) {
            http_call('POST', "$server/iclock/devicecmd$q", implode("\n", $results) . "\n");
        }
        return true;
    } finally {
        $zk->disconnect();
    }
}

do {
    try {
        bridge_once($server, $ip, $o, $stateFile);
    } catch (Throwable $e) {
        say('ERROR ' . $e->getMessage());
    }
    if ($loop) {
        sleep($loop);
    }
} while ($loop);
