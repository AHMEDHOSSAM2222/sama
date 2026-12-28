<?php
declare(strict_types=1);

/**
 * Checks the connection to a ZKTeco terminal by IP (port 4370) and reads it the way "Download punches now" does.
 * Needs only PHP. Run it on the machine the HR system runs on:
 *
 *   php scripts/zk-test.php --ip=10.10.10.29 [--port=4370] [--key=0] [--timeout=5] [--transport=tcp|udp] [--verbose]
 *   Windows (XAMPP): double-click scripts\zk-test.bat, or
 *                    C:\xampp\php\php.exe C:\xampp\htdocs\sama\scripts\zk-test.php --ip=10.10.10.29 --key=0
 * --save=FILE also writes everything it prints to FILE (added to the end).
 *
 * It tries TCP and then UDP (or only --transport) and, when a connection works, reads the terminal's details, its
 * users and all its punches. Nothing is changed on the terminal. It prints each step and, when something fails, the
 * last packets before it (--verbose prints every packet). Copy all of it and send it to whoever supports the system.
 * On the machine the system runs on it first says what the system knows about this terminal, and asks the system's own
 * connection to let go of it meanwhile (a terminal talks to one program at a time).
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

use App\Services\ZkClient;

$o = getopt('', ['ip:', 'port::', 'key::', 'timeout::', 'transport::', 'verbose', 'save::']);
if (empty($o['ip'])) {
    exit("Usage: php zk-test.php --ip=TERMINAL_IP [--port=4370] [--key=0] [--transport=tcp|udp] [--verbose] [--save=FILE]\n");
}
if (!empty($o['save']) && ($copy = @fopen((string) $o['save'], 'ab'))) {
    ob_start(static function (string $out) use ($copy): string {
        fwrite($copy, $out);
        return $out;
    }, 1);   // every line goes to the screen and the file as it is printed
}
$port = (int) ($o['port'] ?? 4370);
$key = (int) ($o['key'] ?? 0);
$timeout = (float) ($o['timeout'] ?? 5);
$verbose = isset($o['verbose']);
$transports = in_array($o['transport'] ?? '', ['tcp', 'udp'], true) ? [$o['transport']] : ['tcp', 'udp'];
$start = microtime(true);
$recent = [];   // the last packets, shown when something fails
$log = static function (string $line) use ($start, $verbose, &$recent): void {
    $line = sprintf('%7.2fs %s', microtime(true) - $start, $line);
    if (!$verbose && preg_match('/^\s*\S+s\s+[<>] /', $line)) {
        $recent[] = $line;
        if (count($recent) > 25) {
            array_shift($recent);
        }
        return;
    }
    echo $line, "\n";
};

echo 'PHP ' . PHP_VERSION . ' on ' . PHP_OS_FAMILY . ", terminal {$o['ip']}:$port, Comm Key $key"
    . (function_exists('socket_import_stream') ? '' : ' (PHP sockets extension off: UDP receive buffer stays small)') . "\n\n";
$borrowed = null;
try {
    if (is_file(dirname(__DIR__) . '/app/bootstrap.php')) {   // not when the script was copied to another PC
        require_once dirname(__DIR__) . '/app/bootstrap.php';
        App\Core\Settings::applyTimezone();
        $d = App\Core\DB::one("SELECT * FROM devices WHERE mode = 'pull' AND ip_address = ? AND port = ?", [$o['ip'], $port]);
        if ($d) {
            $live = App\Services\DeviceLive::active($d);
            echo "In the system: {$d['name']}\n"
                . '  now       ' . ($live ? 'CONNECTED: the system receives its punches live, so the terminal works' : 'not connected') . "\n"
                . '  last try  ' . ($d['last_pull_at'] ?? 'never') . '  ' . ($d['last_pull_at'] === null ? '' : ($d['last_error'] ?? 'OK')) . "\n"
                . '  answered  ' . ($d['last_contact_at'] ?? 'never') . "\n"
                . '  Comm Key  ' . ((int) $d['comm_key'] === $key ? 'the same as here' : 'ANOTHER ONE than here: type the one that works on its page and click Save') . "\n";
            if (App\Services\DevicePull::borrow($d)) {
                $borrowed = $d;
                echo $live ? "  The system let go of the terminal for this check and connects again afterwards.\n" : '';
            } else {
                echo "  The system is talking to the terminal right now, so this check may fail: then try again in a minute.\n";
            }
            echo "\n";
        }
    }
} catch (Throwable $e) {
    echo "(The system's database was not reached, so its own connection may be using the terminal: {$e->getMessage()})\n\n";
}
$ok = false;
foreach ($transports as $t) {
    $recent = [];
    $read = 0;
    $total = 0;
    try {
        $zk = (new ZkClient($o['ip'], $port, $key, $t, $timeout))->onLog($log)->connect();
        $log('-- connected and logged in; reading the terminal details');
        $info = $zk->info();
        $total = (int) $info['records'];
        $log("-- {$info['users']} users, {$info['fingers']} fingerprints, $total punches on the terminal");
        $log('-- reading users');
        $users = $zk->users();
        $log('-- reading punches');
        $last = [];
        $step = max(1, intdiv($total, 20));
        $shown = 0;
        $zk->punches(0, null, static function (array $rows, int $next) use (&$read, &$last, &$shown, $step, $total, $log): void {
            $read = $next;
            if ($rows) {
                $last = array_slice(array_merge($last, $rows), -3);
            }
            if ($next - $shown >= $step || $next >= $total) {
                $shown = $next;
                $log(sprintf('   punches %d / %d', $next, $total));
            }
        });
        $zk->disconnect();
        echo "\n" . strtoupper($t) . " WORKS\n";
        foreach ($info as $k => $v) {
            printf("  %-9s %s\n", $k, $v);
        }
        printf("  %-9s %d read\n  %-9s %d of %d read\n", 'users', count($users), 'punches', $read, $total);
        foreach ($last as $p) {
            echo "  last      PIN {$p['pin']}  {$p['time']}\n";
        }
        $ok = true;
    } catch (Throwable $e) {
        if (!$verbose && $recent) {
            echo "  ... the last packets before it stopped:\n  " . implode("\n  ", $recent) . "\n";
        }
        echo "\n" . strtoupper($t) . ' FAILED: ' . $e->getMessage() . ($total ? " (punches read: $read of $total)" : '') . "\n";
        if ($key === 0 && str_contains($e->getMessage(), 'wrong Comm Key')) {
            echo "  What answered at {$o['ip']} has a Comm Key other than 0. If the terminal's screen shows 0, restart it and try\n"
                . "  again; then unplug its network cable and try once more: the same answer means another terminal has this address.\n";
        } elseif (preg_match('/did not answer within|closed it without answering|went silent/', $e->getMessage())) {
            echo "  The address, the network and the port are right, but the terminal is busy: another program is connected to it, or it\n"
                . "  is starting. Close other attendance programs (also in the branch), restart the terminal and try again in 2 minutes.\n";
        }
    }
    echo "\n";
}
if ($borrowed) {
    try {
        App\Services\DevicePull::giveBack($borrowed);
    } catch (Throwable) {   // the database closed the connection meanwhile, and the lock with it
    }
}
echo $ok ? "OK: use the protocol that works in the terminal's settings.\n"
    : "Not done. Copy everything above and send it to whoever supports the system.\n";
exit($ok ? 0 : 1);
