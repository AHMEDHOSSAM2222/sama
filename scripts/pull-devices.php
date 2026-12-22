<?php
declare(strict_types=1);

// Run once: downloads the new punches of every IP terminal.
// --loop=10 (at boot, or in a window with scripts\live-punches.bat): stays connected to the terminals, which then send
// every punch the moment it happens. Optional --device=ID selects a single terminal.
// --respawn: ends when the system was updated; the scheduled task starts it again with the new version.

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\DB;
use App\Core\Settings;
use App\Services\DeviceLive;
use App\Services\DevicePull;
use App\Services\Installer;

$o = getopt('', ['device::', 'loop::', 'respawn']);
$loop = max(0, (int) ($o['loop'] ?? 0));

// One run at a time (a slow terminal must not make runs pile up).
$lock = fopen(sys_get_temp_dir() . '/sama-pull-devices-' . md5(__DIR__) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Already running.\n";
    exit($loop ? 1 : 0);
}

/** @return list<array<string, mixed>> */
function terminals(?int $deviceId): array
{
    $sql = "SELECT * FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL";
    return $deviceId !== null ? DB::all($sql . ' AND id = ?', [$deviceId]) : DB::all($sql . ' ORDER BY id');
}

/** Stays connected to every terminal and saves each punch as it happens. Returns only when the system was updated (--respawn). */
function stayConnected(?int $deviceId, int $interval, bool $respawn): void
{
    $say = static function (string $line): void {
        echo date('Y-m-d H:i:s') . " $line\n";
        flush();
    };
    $version = app_version();
    /** @var array<int, DeviceLive> $live */
    $live = [];
    $none = false;
    while (true) {
        try {
            Settings::flush();
            Settings::applyTimezone();
            if (Installer::needsMigration()) {
                Installer::migrate();
            }
            $devices = array_column(terminals($deviceId), null, 'id');
            foreach (array_diff_key($live, $devices) as $id => $gone) {
                $gone->close();
                unset($live[$id]);
            }
            if (!$devices && !$none) {
                $say('no IP terminals to read');
            }
            $none = !$devices;
            foreach ($devices as $id => $d) {
                $live[$id] ??= new DeviceLive((int) $id, false, static fn (string $line) => $say("{$d['name']} ({$d['ip_address']}): $line"));
            }
            $until = microtime(true) + $interval;
            $beat = 0.0;
            do {
                foreach ($devices as $id => $d) {
                    if ($deviceId === null && microtime(true) - $beat > 5) {
                        Settings::set('terminal_worker_seen', (string) time());
                        $beat = microtime(true);
                    }
                    $live[$id]->tick($d);
                }
                DeviceLive::wait($live, 1.0);
            } while (microtime(true) < $until);
        } catch (Throwable $e) {
            // The database service and network can start later than the scheduled task.
            fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . $e->getMessage() . PHP_EOL);
            foreach ($live as $l) {
                try {
                    $l->close();
                } catch (Throwable) {
                }
            }
            $live = [];
            DB::setPdo(null);
            sleep(min(5, $interval));
        }
        if ($respawn && app_version(true) !== $version) {
            $say('the system was updated: starting again');
            foreach ($live as $l) {
                $l->close();
            }
            return;
        }
    }
}

function downloadCycle(?int $deviceId): int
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
        $devices = terminals($deviceId);
        if (!$devices) {
            echo date('Y-m-d H:i:s') . " no IP terminals to read\n";
        }
        $failed = 0;
        foreach ($devices as $d) {
            $label = date('Y-m-d H:i:s') . " {$d['name']} ({$d['ip_address']})";
            if (DevicePull::inProgress($d) || DeviceLive::active($d)) {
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

$device = isset($o['device']) ? (int) $o['device'] : null;
if ($loop) {
    stayConnected($device, $loop, isset($o['respawn']));
    exit(0);
}
try {
    $failed = downloadCycle($device);
} catch (Throwable $e) {
    $failed = 1;
    fwrite(STDERR, date('Y-m-d H:i:s') . ' download: ' . $e->getMessage() . PHP_EOL);
}
exit($failed ? 1 : 0);
