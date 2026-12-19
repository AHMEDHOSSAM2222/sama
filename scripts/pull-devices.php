<?php
declare(strict_types=1);

// Downloads punches from the fingerprint terminals added by IP address ("pull" mode, port 4370)
// and sends them the queued employee changes. Schedule it every 5 minutes:
//   Linux cron:        */5 * * * *  php /var/www/sama/scripts/pull-devices.php
//   Windows (XAMPP):   Task Scheduler → C:\xampp\php\php.exe C:\xampp\htdocs\sama\scripts\pull-devices.php
//                      or keep it running:  C:\xampp\php\php.exe C:\xampp\htdocs\sama\scripts\pull-devices.php --loop=300
// Options: --device=ID (only this terminal)  --loop=SECONDS (repeat forever)

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\DB;
use App\Core\Settings;
use App\Services\DevicePull;
use App\Services\Installer;

$o = getopt('', ['device::', 'loop::']);
$loop = max(0, (int) ($o['loop'] ?? 0));

// One run at a time (a slow terminal must not make runs pile up).
$lock = fopen(sys_get_temp_dir() . '/sama-pull-devices-' . md5(__DIR__) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Already running.\n";
    exit(0);
}

$failed = 0;
do {
    Settings::flush();
    Settings::applyTimezone();
    if (Installer::needsMigration()) {
        Installer::migrate();
    }
    $sql = "SELECT * FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL";
    $devices = isset($o['device']) ? DB::all($sql . ' AND id = ?', [(int) $o['device']]) : DB::all($sql . ' ORDER BY id');
    if (!$devices) {
        echo date('Y-m-d H:i:s') . " no IP terminals to read\n";
    }
    $failed = 0;
    if ($devices && !DevicePull::lock()) {   // the web server is downloading right now
        echo date('Y-m-d H:i:s') . " another download is running, skipped\n";
        $devices = [];
    }
    foreach ($devices as $d) {
        $label = date('Y-m-d H:i:s') . " {$d['name']} ({$d['ip_address']})";
        if (DevicePull::inProgress($d)) {
            echo "$label: already in use, skipped\n";
            continue;
        }
        try {
            $r = DevicePull::run($d);
            echo "$label: {$r['new']} new punches ({$r['read']} read, {$r['records']} on terminal), {$r['done']} commands done"
                . ($r['failed'] ? ", {$r['failed']} failed" : '') . ($r['clock'] ? ", clock fixed (was {$r['clock']})" : '') . "\n";
        } catch (Throwable $e) {
            $failed++;
            echo "$label: ERROR " . $e->getMessage() . "\n";
        }
    }
    if ($devices) {
        DevicePull::unlock();
    }
    if ($loop) {
        DB::setPdo(null);   // reconnect next time: MySQL drops idle connections
        sleep($loop);
    }
} while ($loop);
exit($failed ? 1 : 0);
