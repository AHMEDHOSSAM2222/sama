<?php
declare(strict_types=1);

// Run once, or start at boot with --loop=10. Optional --device=ID selects a single terminal.
// The loop targets start-to-start intervals and never overlaps a slow download.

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
    exit($loop ? 1 : 0);
}

function downloadCycle(?int $deviceId, int $interval): int
{
    Settings::flush();
    Settings::applyTimezone();
    if (Installer::needsMigration()) {
        Installer::migrate();
    }
    if (!DevicePull::lock()) {
        echo date('Y-m-d H:i:s') . " another download is running, skipped\n";
        return 0;
    }
    try {
        if ($deviceId === null && $interval === 10) {
            Settings::set('terminal_worker_seen', (string) time());
        }
        $sql = "SELECT * FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL";
        $devices = $deviceId !== null ? DB::all($sql . ' AND id = ?', [$deviceId]) : DB::all($sql . ' ORDER BY id');
        if (!$devices) {
            echo date('Y-m-d H:i:s') . " no IP terminals to read\n";
        }
        $failed = 0;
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
        return $failed;
    } finally {
        DevicePull::unlock();
    }
}

do {
    $start = hrtime(true);
    try {
        $failed = downloadCycle(isset($o['device']) ? (int) $o['device'] : null, $loop);
    } catch (Throwable $e) {
        // The database service and network can start later than the scheduled task.
        $failed = 1;
        fwrite(STDERR, date('Y-m-d H:i:s') . ' download cycle: ' . $e->getMessage() . PHP_EOL);
    } finally {
        DB::setPdo(null);
    }
    if ($loop) {
        $elapsed = (hrtime(true) - $start) / 1e9;
        $wait = max(0.25, $loop - $elapsed);
        sleep((int) $wait);
        usleep((int) (($wait - (int) $wait) * 1e6));
    }
} while ($loop);
exit($failed ? 1 : 0);
