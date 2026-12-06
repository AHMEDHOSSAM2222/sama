<?php
declare(strict_types=1);

/**
 * Checks the connection to a ZKTeco terminal by IP (port 4370) and shows every step and packet.
 * Needs only PHP. Run it on the machine the HR system runs on:
 *
 *   php scripts/zk-test.php --ip=10.10.10.29 [--port=4370] [--key=0] [--timeout=5]
 *   Windows (XAMPP): C:\xampp\php\php.exe C:\xampp\htdocs\sama\scripts\zk-test.php --ip=10.10.10.29 --key=0
 *
 * It tries TCP and then UDP and, when a connection works, reads the terminal's details, its users and all
 * its punches (nothing is changed on the terminal), like "Download punches now" does.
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

$o = getopt('', ['ip:', 'port::', 'key::', 'timeout::']);
if (empty($o['ip'])) {
    exit("Usage: php zk-test.php --ip=TERMINAL_IP [--port=4370] [--key=0]\n");
}
$port = (int) ($o['port'] ?? 4370);
$key = (int) ($o['key'] ?? 0);
$timeout = (float) ($o['timeout'] ?? 5);
$start = microtime(true);
$log = static function (string $line) use ($start): void {
    printf("%6.2fs %s\n", microtime(true) - $start, $line);
};

echo "PHP " . PHP_VERSION . ' on ' . PHP_OS_FAMILY . ", terminal {$o['ip']}:$port, Comm Key $key\n\n";
$ok = false;
foreach (['tcp', 'udp'] as $t) {
    try {
        $zk = (new ZkClient($o['ip'], $port, $key, $t, $timeout))->onLog($log)->connect();
        $log('-- connected and logged in; reading the terminal details');
        $info = $zk->info();
        $log('-- reading users');
        $users = $zk->users();
        $log('-- reading punches');
        $punches = $zk->attendance();
        $zk->disconnect();
        echo "\n" . strtoupper($t) . " WORKS\n";
        foreach ($info as $k => $v) {
            printf("  %-9s %s\n", $k, $v);
        }
        printf("  %-9s %d read\n  %-9s %d read\n", 'users', count($users), 'punches', count($punches));
        usort($punches, static fn ($a, $b) => strcmp($a['time'], $b['time']));
        foreach (array_slice($punches, -3) as $p) {
            echo "  last      PIN {$p['pin']}  {$p['time']}\n";
        }
        $ok = true;
    } catch (Throwable $e) {
        echo "\n" . strtoupper($t) . ' FAILED: ' . $e->getMessage() . "\n";
    }
    echo "\n";
}
echo $ok ? "OK: use the protocol that works in the terminal's settings.\n"
    : "Not connected. Copy everything above and send it to whoever supports the system.\n";
exit($ok ? 0 : 1);
