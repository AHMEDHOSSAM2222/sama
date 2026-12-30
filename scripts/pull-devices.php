<?php
declare(strict_types=1);

// Run once: downloads the new punches of every IP terminal.
// --loop=10 (at boot, or started by the first page on Windows): stays connected to all the terminals at the same time, and
// each sends every punch the moment it happens. Optional --device=ID selects a single terminal.
// --respawn: ends when the system was updated; the scheduled task (or the next page) starts it again with the new version.
// --show (scripts\live-punches.bat): when it runs already in the background, shows what that one receives.

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\DB;
use App\Core\Settings;
use App\Core\Tasks;
use App\Services\Backup;
use App\Services\DeviceLive;
use App\Services\DevicePull;
use App\Services\Installer;

$o = getopt('', ['device::', 'loop::', 'respawn', 'show']);
$loop = max(0, (int) ($o['loop'] ?? 0));

/** @return list<array<string, mixed>> */
function terminals(?int $deviceId): array
{
    $sql = "SELECT * FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL";
    return $deviceId !== null ? DB::all($sql . ' AND id = ?', [$deviceId]) : DB::all($sql . ' ORDER BY id');
}

function say(string $line): void
{
    echo date('Y-m-d H:i:s') . " $line\n";
    flush();
}

/**
 * One background task at a time, for as long as it runs. It holds the lock of the automatic download, so a page or an older
 * version of this program that still runs downloads nothing meanwhile. False: this version runs already.
 */
function myTurn(): bool
{
    $next = 'sama_next_' . md5((string) DB::val('SELECT DATABASE()'));
    for ($waiting = false; !DevicePull::lock(); sleep(2)) {
        Settings::flush();
        if (DevicePull::workerActive() || (!$waiting && !DB::lock($next))) {
            return false;   // it runs, or another one waits already
        }
        if (!$waiting) {
            say('waiting for a download that is running');
            $waiting = true;
        }
    }
    if ($waiting) {
        DB::unlock($next);
    }
    return true;
}

/** Shows what the background task receives, until it stops. */
function show(?int $deviceId): void
{
    say('The background task receives the punches. They are shown here as they arrive.');
    $last = (int) DB::val('SELECT MAX(id) FROM attendance_logs');
    $told = [];
    do {
        foreach (terminals($deviceId) as $d) {
            $state = DeviceLive::active($d) ? 'connected, waiting for punches'
                : ($d['last_error'] !== null ? 'NOT CONNECTED: ' . $d['last_error'] : 'connecting');
            if (($told[$d['id']] ?? '') !== $state) {
                $told[$d['id']] = $state;
                say("{$d['name']} ({$d['ip_address']}): $state");
            }
        }
        foreach (DB::all('SELECT a.id, a.device_pin, a.punch_time, a.employee_id, e.first_name, e.last_name, d.name FROM attendance_logs a JOIN devices d ON d.id = a.device_id
                           LEFT JOIN employees e ON e.id = a.employee_id WHERE a.id > ? AND (? IS NULL OR a.device_id = ?) ORDER BY a.id', [$last, $deviceId, $deviceId]) as $p) {
            $last = (int) $p['id'];
            say("{$p['name']}: PUNCH  {$p['device_pin']}  " . ($p['employee_id'] ? full_name($p) : '(number not linked to an employee)') . "  {$p['punch_time']}  saved");
        }
        sleep(1);
        Settings::flush();
    } while (DevicePull::workerActive());
    say('The background task stopped.');
}

/**
 * Stays connected to every terminal and saves each punch as it happens; each terminal has its own task, so one that is
 * switched off or slow does not hold up the others. Returns when the system was updated (--respawn).
 */
function stayConnected(?int $deviceId, int $interval, bool $respawn): void
{
    [$code, $version] = [code_version(), DevicePull::workerVersion()];
    $tasks = new Tasks();
    /** @var array<int, DeviceLive> $live */
    $live = $devices = [];
    $none = false;
    while (true) {
        try {
            while (Backup::restoring()) {
                sleep(2);
            }
            if ($deviceId === null && !DevicePull::lock()) {   // asked again: the database may have restarted
                throw new RuntimeException('another background task has taken over');
            }
            Settings::flush();
            App\Core\Lang::reset();
            Settings::applyTimezone();
            if (Installer::needsMigration()) {
                Installer::migrate();
            }
            $devices = array_column(terminals($deviceId), null, 'id');
            foreach (array_diff_key($live, $devices) as $id => $gone) {
                $tasks->stop($id);
                $gone->close();
                unset($live[$id]);
            }
            if (!$devices && !$none) {
                say('no IP terminals to read');
            }
            $none = !$devices;
            foreach (array_keys(array_diff_key($devices, $live)) as $id) {
                $one = $live[$id] = new DeviceLive($id, false, static function (string $line) use (&$devices, $id): void {
                    say("{$devices[$id]['name']} ({$devices[$id]['ip_address']}): $line");
                });
                $tasks->start($id, static function () use ($one, &$devices, $id): void {
                    while (true) {
                        $one->tick($devices[$id]);
                        $one->rest(1.0);
                    }
                });
            }
            $until = microtime(true) + $interval;
            $beat = 0.0;
            do {
                if ($deviceId === null && microtime(true) - $beat > 5) {
                    DevicePull::workerBeat($version);
                    $beat = microtime(true);
                }
                $tasks->step(1.0);
                if (Backup::restoring()) {   // lets go of the terminals and the database until it is done
                    throw new RuntimeException('a backup is being restored');
                }
            } while (microtime(true) < $until);
        } catch (Throwable $e) {
            // The database service and network can start later than the scheduled task.
            fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . $e->getMessage() . PHP_EOL);
            $tasks = new Tasks();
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
        if ($respawn && code_version() !== $code) {
            say('the system was updated: starting again');
            $tasks = new Tasks();
            foreach ($live as $l) {
                $l->close();
            }
            return;
        }
    }
}

function downloadCycle(?int $deviceId): int
{
    if (Backup::restoring()) {
        return 0;
    }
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
    while ($device === null && !myTurn()) {
        if (!isset($o['show'])) {
            echo "Already running.\n";
            exit(0);
        }
        show($device);
    }
    stayConnected($device, $loop, isset($o['respawn']));
    exit(0);
}
// One run at a time (a slow terminal must not make runs pile up).
$lock = fopen(sys_get_temp_dir() . '/sama-pull-devices-' . md5(__DIR__) . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Already running.\n";
    exit(0);
}
try {
    $failed = downloadCycle($device);
} catch (Throwable $e) {
    $failed = 1;
    fwrite(STDERR, date('Y-m-d H:i:s') . ' download: ' . $e->getMessage() . PHP_EOL);
}
exit($failed ? 1 : 0);
