<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;

/**
 * "Pull" terminals: the server connects to the terminal's IP on port 4370, runs the queued commands
 * (add / remove employees …) and downloads new punches. Used by the background task (scripts/pull-devices.php --loop, see
 * DeviceLive), by the "Download now" buttons, and every few minutes after a page where that task does not run.
 */
final class DevicePull
{
    /** Minutes between automatic downloads from IP terminals. */
    public const EVERY = 5;

    /** The background task (scripts/pull-devices.php --loop) runs, and with this version of the system. */
    public static function workerActive(): bool
    {
        [$seen, $version] = explode(' ', Settings::get('terminal_worker', '') . ' ');
        $age = time() - (int) $seen;
        return $age >= 0 && $age < 35 && $version === self::workerVersion();
    }

    public static function workerVersion(): string
    {
        return code_version() . '/' . Installer::SCHEMA_VERSION;
    }

    /** The background task says that it runs. $version: the one it was started with. */
    public static function workerBeat(?string $version = null): void
    {
        Settings::set('terminal_worker', time() . ' ' . ($version ?? self::workerVersion()));
    }

    /** On Windows (XAMPP) a page starts the background task when it does not run: checked on every page, so it only reads settings. */
    public static function mayStart(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && Settings::bool('device_auto_pull') && !self::workerActive()
            && abs(time() - Settings::int('terminal_worker_try')) >= 60;
    }

    /**
     * Starts the background task, which stays connected to the IP terminals after the page is done, until the computer is
     * switched off. A second one ends by itself, so nothing happens where Windows' Task Scheduler runs it already.
     * @param (\Closure(string $command): bool)|null $run for the tests
     */
    public static function startWorker(?\Closure $run = null): bool
    {
        Settings::set('terminal_worker_try', (string) time());
        if (!DB::val("SELECT 1 FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL LIMIT 1")) {
            return false;
        }
        return self::background('pull-devices.php', '--loop=10 --respawn', $run);
    }

    /**
     * On Windows: starts scripts\$script beside this page, which does not wait for it. False when it could not.
     * @param (\Closure(string $command): bool)|null $run for the tests
     */
    public static function background(string $script, string $options = '', ?\Closure $run = null): bool
    {
        // Under Apache PHP_BINARY is Apache: php.exe is next to php.ini
        foreach ([dirname((string) php_ini_loaded_file()), dirname(BASE_PATH, 2) . '\\php', 'C:\\xampp\\php', PHP_BINDIR] as $dir) {
            if ($run || is_file("$dir\\php.exe")) {
                $command = 'start "" /B "' . $dir . '\\php.exe" "' . BASE_PATH . '\\scripts\\' . $script . '"' . ($options === '' ? '' : ' ' . $options) . ' > NUL 2>&1';
                $run ??= static fn (string $c): bool => function_exists('popen') && ($h = @popen($c, 'r')) && pclose($h) !== -1;
                return $run($command);
            }
        }
        return false;
    }

    /** True when the automatic download is due (checked on every page load, so it only reads a setting). */
    public static function isDue(?int $now = null): bool
    {
        return !self::workerActive() && Settings::bool('device_auto_pull') && (int) Settings::get('device_pull_next', '0') <= ($now ?? time());
    }

    /**
     * Downloads from the IP terminals nobody visited in the last few minutes. Runs after a page is sent, so punches
     * arrive even where scripts/pull-devices.php is not scheduled; where it is, the terminals are never due here.
     * @return array<int, array|string> per terminal id: the result of run(), or the error
     */
    public static function runDue(?int $now = null): array
    {
        $now ??= time();
        Settings::set('device_pull_next', (string) ($now + self::EVERY * 60));
        if (!self::lock()) {
            return [];   // a download is running right now
        }
        $out = [];
        try {
            $before = date('Y-m-d H:i:s', $now - self::EVERY * 60 - 60);
            foreach (DB::all("SELECT * FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL
                               AND (last_pull_at IS NULL OR last_pull_at < ?) ORDER BY id", [$before]) as $d) {
                if (self::inProgress($d) || DeviceLive::active($d)) {
                    continue;
                }
                if (PHP_SAPI !== 'cli') {
                    @set_time_limit(300);   // per terminal: one with many punches can take a few minutes
                }
                try {
                    $out[(int) $d['id']] = self::run($d);
                } catch (\Throwable $e) {
                    $out[(int) $d['id']] = $e->getMessage();   // kept on the terminal (devices.last_error) too
                }
            }
        } finally {
            self::unlock();
        }
        return $out;
    }

    /** One download at a time across the web server and the scheduled script (a lock in the database). */
    public static function lock(): bool
    {
        return DB::lock(self::lockName());
    }

    public static function unlock(): void
    {
        DB::unlock(self::lockName());
    }

    private static function lockName(): string
    {
        return 'sama_pull_' . substr(md5((string) (App::config('db')['name'] ?? '')), 0, 12);
    }

    /** Seconds to wait for a terminal to prepare its punches or people (many punches take a while). */
    public static float $dataTimeout = 60.0;

    /** Seconds to wait for another download from the same terminal to finish (terminals talk to one program at a time). */
    public static int $busyWait = 2;

    /** A download or another operation is using the terminal (listening for live punches is not: it lets go when asked). */
    public static function inProgress(array $device): bool
    {
        return ($device['mode'] ?? '') === 'pull'
            && DB::val('SELECT IS_USED_LOCK(?)', [self::deviceLock($device)]) !== null
            && !DeviceLive::active($device);
    }

    /** Somebody waits for this terminal: whoever listens for its live punches lets go of it. */
    public static function wanted(array $device): bool
    {
        return DB::val('SELECT IS_USED_LOCK(?)', [self::deviceLock($device) . '_w']) !== null;
    }

    /** Takes the terminal for this program. $polite: does not make a program that listens for live punches let go of it. */
    private static function take(array $device, bool $polite): bool
    {
        $lock = self::deviceLock($device);
        if (DB::lock($lock)) {
            return true;
        }
        if ($polite) {
            return false;
        }
        $asked = DB::lock($lock . '_w');
        try {
            $live = DeviceLive::active(['live_at' => DB::val('SELECT live_at FROM devices WHERE id = ?', [$device['id']])]);
            return DB::lock($lock, $live ? max(self::$busyWait, 10) : self::$busyWait);
        } finally {
            if ($asked) {
                DB::unlock($lock . '_w');
            }
        }
    }

    /** For scripts/zk-test.php: whoever listens for this terminal's live punches lets go of it until giveBack(). False: it is in use. */
    public static function borrow(array $device): bool
    {
        return self::take($device, false);
    }

    public static function giveBack(array $device): void
    {
        DB::unlock(self::deviceLock($device));
    }

    public static function client(array $device, float $timeout = 5.0): ZkClient
    {
        return (new ZkClient(
            (string) $device['ip_address'],
            (int) ($device['port'] ?: 4370),
            (int) ($device['comm_key'] ?? 0),
            (string) ($device['transport'] ?: 'auto'),
            $timeout,
            self::$dataTimeout
        ))->prefer(str_starts_with((string) ($device['push_version'] ?? ''), 'UDP') ? 'udp' : 'tcp');
    }

    /** Connects and reads the terminal's details (the "Test connection" button). */
    public static function test(array $device): array
    {
        $zk = self::open($device);
        try {
            $info = $zk->info() + ['transport' => $zk->transport()];
            self::saved($device, $info, null);
            return $info;
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }
            $error = 'connected, but the terminal stopped answering while reading its details: ' . $e->getMessage();
            self::saved($device, null, $error);
            throw new \RuntimeException($error, (int) $e->getCode(), $e);
        } finally {
            self::close($zk, $device);
        }
    }

    /**
     * Runs the queued commands and stores new punches.
     * @param string|null $from re-read punches since this date (Y-m-d) instead of only the latest ones
     * @param ZkClient|null $open the connection of DeviceLive, which stays open and reads the punches itself (missed())
     * @return array{read:int, new:int, records:int, done:int, failed:int, clock:?string}
     *         read = punches downloaded this time (the ones after those read before), records = punches on the terminal
     */
    public static function run(array $device, ?string $from = null, bool $forceReadOnly = false, ?ZkClient $open = null): array
    {
        $zk = $open ?? self::open($device);
        $id = (int) $device['id'];
        $result = ['read' => 0, 'new' => 0, 'records' => 0, 'done' => 0, 'failed' => 0, 'clock' => null, 'people' => null, 'uploaded' => null, 'held' => 0, 'older' => 0];
        $step = 'reading its details';
        try {
            // Refresh after taking the terminal lock: a scheduled worker may have an old snapshot.
            $current = DB::one('SELECT attendance_only, att_next, att_mark, att_gap_from, att_gap_to, att_since FROM devices WHERE id = ?', [$id]);
            $readOnly = $forceReadOnly || !empty($current['attendance_only']);
            $device = $current + $device;
            $info = $zk->info() + ['transport' => $zk->transport()];
            DB::update('devices', ['log_count' => $info['records']], 'id = ?', [$id]);   // shown with how many were downloaded so far
            $step = 'setting its clock';
            if (!$readOnly && Settings::bool('device_sync_clock') && $info['time'] && abs(strtotime($info['time']) - time()) > 60 && $zk->setTime(now())) {
                $result['clock'] = $info['time'];
            }

            // The people on the terminal, for linking its numbers to employees: before the punches, so their names are
            // there even when a long download stops. Read again when their number changed and once an hour.
            // Some terminals say 0 people although people punch on them: the list itself is asked for, and while it
            // does not come nobody is written to that terminal (it would replace real people and their fingerprints).
            $first = empty($device['users_read_at']);
            $odd = (int) $info['users'] === 0 && (int) $info['records'] > 0;
            $known = !$odd;
            $people = null;
            if (empty($device['users_try_at']) || strtotime((string) $device['users_try_at']) < time() - 3600
                || (string) $info['users'] !== (string) ($device['user_count'] ?? '')) {
                $step = 'reading the people on it';
                DB::update('devices', ['users_try_at' => now(), 'user_count' => $info['users']], 'id = ?', [$id]);
                try {
                    $people = $zk->users(true);
                    if ($people || !$odd) {
                        self::storeUsers($id, $people);
                        $known = true;
                    } else {
                        $people = null;
                    }
                } catch (\RuntimeException $e) {
                    if ($e instanceof \PDOException) {
                        throw $e;
                    }
                    $zk->reconnect(); // the terminal may still be sending the list: start a clean session
                }
            } elseif ($odd) {
                $known = (bool) DB::val('SELECT 1 FROM device_users WHERE device_id = ? LIMIT 1', [$id]);
            }

            // First contact with a terminal just added: the employees are uploaded only if nobody is on it yet.
            // A terminal that already has people keeps them as they are, so their numbers can be linked first.
            if (!$readOnly && $first && $people !== null && !DB::val('SELECT 1 FROM device_commands WHERE device_id = ? LIMIT 1', [$id])) {
                $n = count(array_filter($people, static fn ($u) => (int) $u['privilege'] === 0));
                if ($n > 0) {
                    $result['people'] = $n;
                } elseif ((int) $info['records'] === 0) {
                    $result['uploaded'] = DeviceService::syncAll($id);
                }
            }

            $reboot = $commands = [];
            foreach ($readOnly ? [] : DB::all("SELECT id, command FROM device_commands WHERE device_id = ? AND status = 'pending' ORDER BY id LIMIT 1000", [$id]) as $c) {
                $command = (string) $c['command'];
                if (str_starts_with($command, 'DATA QUERY ATTLOG')) {   // "Re-download punches since …"
                    preg_match('/StartTime=(\d{4}-\d{2}-\d{2})/', $command, $m);
                    $from = min($from ?? '9999', $m[1] ?? '2000-01-01');
                    self::finish((int) $c['id'], 0);
                    $result['done']++;
                } elseif (trim($command) === 'REBOOT') {
                    $reboot[] = (int) $c['id'];
                } elseif ($known || !preg_match('/^DATA (UPDATE|DELETE) USERINFO /', $command)) {
                    $commands[] = $c;
                } else {
                    $result['held']++;   // stays queued until the terminal's list of people is known
                }
            }

            // Punches before the queued changes: they matter most, and are saved even if sending employees fails afterwards.
            $step = 'reading punches';
            if ($open === null || $from !== null) {
                self::readPunches($zk, $device, $info, $from, $result);
            }

            $step = 'sending employees';
            foreach ($commands as $c) {
                $code = self::exec($zk, (string) $c['command']);
                self::finish((int) $c['id'], $code);
                $result[$code >= 0 ? 'done' : 'failed']++;
            }

            $step = 'reading its details';
            $sizes = $zk->sizes(true);
            $info = ['users' => $sizes['users'], 'fingers' => $sizes['fingers'], 'records' => $sizes['records']] + $info;

            if ($commands) {   // people were added, changed or removed
                try {
                    self::storeUsers($id, $zk->users(true));
                } catch (\RuntimeException $e) {
                    if ($e instanceof \PDOException) {
                        throw $e;
                    }
                    // Punches and commands are done; the list is read again next time.
                    if ($reboot) {
                        $zk->reconnect();
                    }
                }
            }
            foreach ($reboot as $cid) {
                self::finish($cid, $zk->restart() ? 0 : -1);
                $result['done']++;
            }
            $unread = $open !== null ? (string) DB::val('SELECT last_error FROM devices WHERE id = ?', [$id]) : '';
            self::saved($device, $info, null);
            if (str_contains($unread, self::UNREAD)) {
                DB::update('devices', ['last_error' => $unread], 'id = ?', [$id]);   // still true: they were not read here
            }
        } catch (TerminalWantedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($e instanceof \RuntimeException && !$e instanceof \PDOException) {
                // Say which step stopped: connecting and the Comm Key worked.
                $e = new \RuntimeException('connected, but the terminal stopped answering while ' . $step . ': ' . $e->getMessage(), (int) $e->getCode(), $e);
            }
            self::saved($device, null, $e->getMessage());
            throw $e;
        } finally {
            if ($open === null) {
                self::close($zk, $device);
            }
        }
        return $result;
    }

    /** In last_error: the punches stored on the terminal could not be read. */
    public const UNREAD = 'while reading punches';

    /**
     * Only the punches made while nobody was connected, over the connection that receives the live ones: the latest first,
     * and no further back than the day the terminal started here. One try: what cannot be read must not hold up the live punches.
     * @return array{read:int, new:int, records:int, older:int}
     */
    public static function missed(array $device, ZkClient $zk): array
    {
        $id = (int) $device['id'];
        $device = DB::one('SELECT att_next, att_mark, att_gap_from, att_gap_to, att_since FROM devices WHERE id = ?', [$id]) + $device;
        $result = ['read' => 0, 'new' => 0, 'records' => 0, 'older' => 0];
        try {
            self::readPunches($zk, $device, ['records' => $zk->sizes()['records']], null, $result, 1);
            DB::update('devices', ['last_pull_at' => now(), 'last_seen_at' => now(), 'last_error' => null], 'id = ?', [$id]);
            return $result;
        } catch (\RuntimeException $e) {
            if (!$e instanceof \PDOException) {
                $e = new \RuntimeException('connected, but the terminal stopped answering ' . self::UNREAD . ': ' . $e->getMessage(), (int) $e->getCode(), $e);
                self::saved($device, null, $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Files a terminal writes to a USB drive: attlog.dat (punches, text) or user.dat (people), told apart by what is in them.
     * @return array{kind:string, read:int, new:int}
     */
    public static function importUsb(int $deviceId, string $data): array
    {
        $rows = [];
        $lines = 0;
        foreach (preg_split('/\r\n|\n|\r/', $data) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $lines++;
            // number, time, then the way of checking and the key pressed (their order differs, so only the usual one is used)
            if (preg_match('/^\s*(\w{1,24})\s+(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}:\d{2})(?:\s+(\d+))?(?:\s+(\d+))?(?:\s+(\d+))?/', $line, $m) && strtotime("$m[2] $m[3]")) {
                $rows[] = [$m[1], "$m[2] $m[3]", (int) ($m[5] ?? 0), (int) ($m[6] ?? 1)];
            } elseif ($lines > 20 && !$rows) {
                break;
            }
        }
        if ($rows) {
            $new = 0;
            foreach (array_chunk($rows, 2000) as $part) {
                $new += DeviceService::storePunches($deviceId, $part);
            }
            return ['kind' => 'punches', 'read' => count($rows), 'new' => $new];
        }
        $people = $data === '' ? [] : ZkClient::parseUsers($data, ZkClient::userRecordSize($data));
        $good = array_values(array_filter($people, static fn ($u) => $u['uid'] > 0 && $u['privilege'] <= 15 && preg_match('/^[A-Za-z0-9]{1,24}$/', $u['user_id'])));
        if (!$good || count($good) < 0.8 * count($people)) {
            throw new \RuntimeException(__('This is not a file from the terminal. Choose attlog.dat (the punches) or user.dat (the people).'));
        }
        self::storeUsers($deviceId, $good);
        return ['kind' => 'people', 'read' => count($good), 'new' => count($good)];
    }

    /**
     * Deletes the terminal's punches that belong to no employee and starts with today's punches. Punches already linked
     * to employees stay, and all of them stay on the terminal.
     */
    public static function startOver(int $deviceId): int
    {
        return DB::tx(static function () use ($deviceId): int {
            $n = DB::run("DELETE FROM attendance_logs WHERE device_id = ? AND employee_id IS NULL AND source = 'device'", [$deviceId])->rowCount();
            DB::update('devices', ['att_next' => null, 'att_mark' => null, 'att_gap_from' => null, 'att_gap_to' => null, 'att_since' => today(), 'users_try_at' => null], 'id = ?', [$deviceId]);
            return $n;
        });
    }

    /** Punches of the terminal downloaded so far. */
    public static function downloaded(array $device): int
    {
        return max(0, (int) $device['att_next'] - (int) $device['att_gap_to'] + (int) $device['att_gap_from']);
    }

    /** A terminal with more new punches than this sends the latest ones first, then the older ones. */
    public const LATEST = 3000;

    /** Seconds per download for older punches still missing (null: less when somebody is waiting for the page). */
    public static ?float $olderSeconds = null;

    /** @var array<int, int> when a terminal whose memory is full was last looked at (worker) */
    private static array $fullSeen = [];

    /**
     * Downloads the punches not read yet and saves them block by block, so a download that stops keeps what it got.
     *
     * A terminal numbers its punches from the oldest on. devices.att_next is the number after the last one read, att_mark
     * that last punch as the terminal stores it (to see that the log is still the same), and att_gap_from … att_gap_to are
     * the older ones still missing: when there are many new punches, the latest are read first, so today's attendance is
     * there within a minute, and the older ones follow, newest first, a part in every download. With devices.att_since
     * (the day the terminal was added) that ends at the first punch of that day: the ones before are not downloaded, nor
     * looked at, unless somebody asks for them.
     */
    private static function readPunches(ZkClient $zk, array $device, array $info, ?string $from, array &$result, int $tries = 3): void
    {
        $id = (int) $device['id'];
        $s = [
            'att_next' => (int) ($device['att_next'] ?? 0), 'att_mark' => $device['att_mark'] ?? null,
            'att_gap_from' => isset($device['att_gap_from']) ? (int) $device['att_gap_from'] : null,
            'att_gap_to' => isset($device['att_gap_to']) ? (int) $device['att_gap_to'] : null,
        ];
        $since = $device['att_since'] ?? null;
        if ($since !== null && $from !== null && $from < $since) {
            // Older ones are wanted now: kept, so that the next download goes on with them when this one stops half way.
            $since = $from;
            DB::update('devices', ['att_since' => $since], 'id = ?', [$id]);
        }
        // "Re-download since …" goes back to that day; when older ones were on their way, to where those go back.
        $stop = $since !== null && $from !== null && $s['att_gap_from'] === null ? $from : $since;
        $store = static function (array $rows, array $state) use ($id, $zk, $stop, &$result, &$s): void {
            if ($stop !== null && $rows) {
                $all = count($rows);
                $rows = array_filter($rows, static fn ($r) => $r['time'] >= "$stop 00:00:00");
                if ($all >= 16 && count($rows) * 2 < $all) {   // mostly from before that day: the ones before them are older still
                    $state['att_gap_from'] = $state['att_gap_to'] = null;
                }
            }
            $result['read'] += count($rows);
            $result['new'] += DeviceService::storePunches($id, array_map(static fn ($r) => [$r['pin'], $r['time'], $r['state'], $r['verify']], $rows));
            if ($state['att_gap_from'] !== null && $state['att_gap_from'] >= $state['att_gap_to']) {
                $state['att_gap_from'] = $state['att_gap_to'] = null;
            }
            $s = $state;
            DB::update('devices', $s, 'id = ?', [$id]);
            if (PHP_SAPI !== 'cli') {
                @set_time_limit(300);   // each block saved gives it more time (on Windows the limit counts the waiting too)
            }
            if ($zk->beat) {
                ($zk->beat)(INF);   // a good moment to let go of the terminal when somebody waits for it
            }
        };
        $done = static function () use (&$s): int {
            return $s['att_next'] - ($s['att_gap_to'] ?? 0) + ($s['att_gap_from'] ?? 0);
        };
        $latestFailed = false;
        for ($try = 1; ; $try++) {
            $before = $done();
            try {
                $result['records'] = self::readNew($zk, $id, $s, $from, $since !== null, $latestFailed, $store);
                break;
            } catch (\RuntimeException $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                // Once more on a new session, from the last punch saved: a terminal that stalled half way usually
                // carries on. Again while each try gets further, up to three tries.
                $moved = $done() !== $before;
                if ($moved) {
                    $from = null;
                }
                if ($try >= $tries || ($try > 1 && !$moved)) {
                    if (!$moved && !$latestFailed && $from === null && $since === null && (int) $info['records'] - $s['att_next'] > self::LATEST) {
                        // The latest punches do not come at all: get at least the next ones after those read before.
                        $latestFailed = true;
                        $try = 1;
                        $first = $e;
                        $zk->reconnect();
                        continue;
                    }
                    $e = $first ?? $e;
                    throw new \RuntimeException(sprintf('%s (punches read so far: %d of %d; the next download carries on from there)',
                        $e->getMessage(), $done(), max($done(), (int) ($info['records'] ?? 0))), (int) $e->getCode(), $e);
                }
                $zk->reconnect();
            }
        }
        if ($s['att_gap_from'] !== null) {
            try {
                self::readOlder($zk, $s, $store, $since !== null);
            } catch (\RuntimeException $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                $zk->reconnect();   // the new punches are saved; the next download goes on with the older ones
            }
        }
        $zk->closePunches();
        $result['older'] = $s['att_gap_from'] === null ? 0 : $s['att_gap_to'] - $s['att_gap_from'];
    }

    /**
     * The punches after the last one read (the latest ones first when there are many). Returns how many the terminal has.
     * @param bool $back back to a day ($store knows which): only the last block here, readOlder() goes on from there
     */
    private static function readNew(ZkClient $zk, int $id, array $s, ?string $from, bool $back, bool $inOrder, \Closure $store): int
    {
        $sizes = $zk->sizes(true);
        $count = $sizes['records'];
        if ($count === 0) {   // cleared
            $store([], ['att_next' => 0, 'att_mark' => null, 'att_gap_from' => null, 'att_gap_to' => null]);
            return 0;
        }
        if ($count === $s['att_next'] && $s['att_gap_from'] === null && $from === null) {
            // A full memory keeps the same count while new punches replace the oldest: look inside, now and then.
            if ($sizes['rec_cap'] <= 0 || $count < $sizes['rec_cap'] || (self::$fullSeen[$id] ?? 0) > time() - 300) {
                return $count;
            }
        }
        self::$fullSeen[$id] = time();
        $n = $zk->openPunches($s['att_mark']);
        DB::update('devices', ['diagnosis' => $zk->describe()], 'id = ?', [$id]);
        if ($s['att_next'] > 0 && ($s['att_mark'] === null || $s['att_next'] > $n || $zk->punchHex($s['att_next'] - 1) !== $s['att_mark'])) {
            $at = $s['att_mark'] === null ? null : $zk->findPunch($s['att_mark']);
            if ($at === null) {   // a cleared log: everything on it is new
                $s = ['att_next' => 0, 'att_mark' => null, 'att_gap_from' => null, 'att_gap_to' => null];
            } else {              // the oldest punches were deleted: the others moved down
                $moved = $s['att_next'] - 1 - $at;
                $s['att_next'] = $at + 1;
                if ($s['att_gap_from'] !== null) {
                    $s['att_gap_from'] = max(0, $s['att_gap_from'] - $moved);
                    $s['att_gap_to'] = max(0, $s['att_gap_to'] - $moved);
                }
            }
            $store([], $s);
        }
        $have = min($n, $count);   // some terminals announce a bigger table than they have
        $wanted = $s['att_next'];
        $latest = $back ? $zk->punchesPerBlock() : self::LATEST;
        if ($from !== null && $back) {
            $wanted = 0;
        } elseif ($from !== null) {      // "Re-download punches since …"
            $wanted = $have > self::LATEST ? max(0, $zk->firstSince($from . ' 00:00:00') - 200) : 0;
        }
        $start = !$inOrder && $have - $wanted > $latest ? $have - $latest : $wanted;
        // The older punches still missing once everything from $start on is read
        $gapFrom = min($s['att_gap_from'] ?? $s['att_next'], $wanted);
        $gapTo = $s['att_gap_to'] === null || $start > $wanted || $s['att_next'] < $start ? $start : min($s['att_gap_to'], $start);
        if ($gapFrom >= $gapTo) {
            $gapFrom = $gapTo = null;
        }
        if ($start < $n) {
            $zk->readPunches($start, $n, static function (array $rows, int $next, string $mark) use ($store, $gapFrom, $gapTo): void {
                $store($rows, ['att_next' => $next, 'att_mark' => $mark, 'att_gap_from' => $gapFrom, 'att_gap_to' => $gapTo]);
            });
        }
        return max($n, $count);
    }

    /**
     * Part of the older punches still missing, newest first. The new ones are saved, so a problem here does not fail the
     * download: once more on a new session from the other end (a damaged place in the terminal's memory then is the last
     * thing missing), else the next download goes on.
     */
    private static function readOlder(ZkClient $zk, array &$s, \Closure $store, bool $back): void
    {
        $until = microtime(true) + (self::$olderSeconds ?? (PHP_SAPI === 'cli' ? 25 : 15));
        for ($up = false; $s['att_gap_from'] !== null && microtime(true) < $until;) {
            [$a, $b] = [$s['att_gap_from'], $s['att_gap_to']];
            $size = $zk->punchesPerBlock();
            [$x, $y] = $up ? [$a, min($b, $a + $size)] : [max($a, $b - $size), $b];
            try {
                $rows = [];
                $next = $zk->readPunches($x, $y, static function (array $r) use (&$rows): void {
                    array_push($rows, ...$r);
                });
                if ($next !== $y) {
                    throw new \RuntimeException("punches $x to $y did not come complete");
                }
                $store($rows, ($up ? ['att_gap_from' => $y] : ['att_gap_to' => $x]) + $s);
            } catch (\RuntimeException $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                $zk->reconnect();
                if ($up || $back) {
                    return;   // (going back to a day, the other end has only older ones that nobody wants)
                }
                $up = true;
                $zk->openPunches($s['att_mark']);
                if ($zk->punchHex($s['att_next'] - 1) !== $s['att_mark']) {
                    return;   // the log changed meanwhile: the next download sorts it out
                }
            }
        }
    }

    /** Reads the people stored on the terminal (the "Read names from the terminals" button). Returns how many. */
    public static function readUsers(array $device): int
    {
        $zk = self::open($device);
        try {
            $users = $zk->users(true);
            $info = $zk->info() + ['transport' => $zk->transport()];
            if (!$users && (int) $info['records'] > 0) {
                throw new \RuntimeException(self::NO_LIST);
            }
            self::storeUsers((int) $device['id'], $users);
            self::saved($device, $info, null);
        } catch (\Throwable $e) {
            self::saved($device, null, $e->getMessage());
            throw $e;
        } finally {
            self::close($zk, $device);
        }
        return count($users);
    }

    /**
     * Replaces the stored list of people on a terminal.
     * @param list<array{user_id:string, name:string, privilege:int}> $users
     */
    public static function storeUsers(int $deviceId, array $users): void
    {
        DB::tx(static function () use ($deviceId, $users): void {
            DB::run('DELETE FROM device_users WHERE device_id = ?', [$deviceId]);
            $stmt = DB::pdo()->prepare('INSERT IGNORE INTO device_users (device_id, pin, name, privilege, updated_at) VALUES (?, ?, ?, ?, ?)');
            $now = now();
            foreach ($users as $u) {
                $pin = trim((string) $u['user_id']);
                if ($pin !== '' && strlen($pin) <= 24) {
                    $stmt->execute([$deviceId, $pin, DeviceService::text((string) $u['name'], 40) ?: null, min(255, max(0, (int) $u['privilege'])), $now]);
                }
            }
            DB::update('devices', ['users_read_at' => $now], 'id = ?', [$deviceId]);
        });
        PinLink::autoQuietly();   // numbers that are employee codes
    }

    private const NO_LIST = 'the terminal has punches but sent an empty list of people';

    /** Turns a connection error into advice for HR (the technical text stays in devices.last_error). */
    public static function explain(string $error, array $device): string
    {
        if (str_contains($error, self::NO_LIST)) {
            return __('The terminal has punches but says that nobody is on it, so the names could not be read. Copy the names with a USB drive instead: on the terminal choose Download → User data, then upload the file user.dat on this page.');
        }
        if (str_contains($error, 'SQLSTATE') || str_contains($error, 'server has gone away')) {
            return __('This is not the terminal: the database (MySQL) closed its connection while the download was running. The system now opens it again by itself, so click "Download punches now" again: what was downloaded is kept. If it happens again, check that MySQL is running (on XAMPP: XAMPP Control Panel → MySQL) and look at its error log. Technical detail: :e', [':e' => $error]);
        }
        if (str_contains($error, 'Comm Key')) {
            return __('The terminal has a Comm Key (communication password) and :key is not it. On the terminal open Menu → Comm. → PC Connection (older models: Menu → Options → Comm Opt) to see the Comm Key, type the same number in "Comm Key" on this page, click Save, then "Test connection". The address and port are right: the terminal answered.', [':key' => (int) ($device['comm_key'] ?? 0)])
                . ((int) ($device['comm_key'] ?? 0) === 0 ? ' ' . __('If the terminal itself shows 0: switch it off and on and test again (a changed key may count only after that), and compare its whole address (Menu → Comm. → Ethernet) with :ip. If the test still gets this answer while its network cable is unplugged, another terminal has this address.', [':ip' => $device['ip_address']]) : '');
        }
        if (str_contains($error, 'another download from this terminal is still running')) {
            return __('A download from this terminal is still running (the automatic one or another user). The terminal talks to one program at a time; wait a minute and try again.');
        }
        if (preg_match('/stopped answering while reading punches.*punches read so far: (\d+) of (\d+)/', $error, $m)) {
            return __('Connected to the terminal (the Comm Key is right), but it stopped answering while reading punches. The punches read so far are saved (:done of :total) and the next download carries on from where this one stopped, by itself or when you click "Download punches now". If it stops again and again, change Protocol on this page (TCP or UDP), save and try again. Technical detail: :e', [
                ':done' => $m[1], ':total' => $m[2], ':e' => $error,
            ]);
        }
        if (preg_match('/stopped answering while (reading its details|reading the people on it|setting its clock|reading punches|sending employees)/', $error, $m)) {
            return __('Connected to the terminal (the Comm Key is right), but it stopped answering while :step. Click "Download punches now" again: punches already saved are kept and duplicates are ignored. If it keeps stopping at the same step, change Protocol on this page (TCP or UDP), save and try again, and run scripts/zk-test.php on this computer to see where it stops. Technical detail: :e', [
                ':step' => __($m[1]), ':e' => $error,
            ]);
        }
        $where = [':ip' => $device['ip_address'], ':port' => (int) ($device['port'] ?: 4370), ':e' => $error];
        $only = ($device['transport'] ?? 'auto') !== 'auto' && !str_contains($error, ' / TCP:')
            ? ' ' . __('Protocol on this page is set to :p only: set it to "Automatic (TCP, then UDP)", save and try again.', [':p' => strtoupper((string) $device['transport'])])
            : '';
        if (str_contains($error, 'then went silent when it got one')) {
            return __('The terminal at :ip answered and asked for its Comm Key, then went silent when the system sent :key. Wait a minute and click "Test connection" again. If it happens again, restart the terminal, and make sure that no other device in the branch has the address :ip: two devices with one address cut each other off. Technical detail: :e', $where + [':key' => (int) ($device['comm_key'] ?? 0)]);
        }
        if (str_contains($error, 'closed it without answering') || str_contains($error, 'connected, but the terminal did not answer')) {
            return __('The terminal at :ip accepted the connection but did not answer. That usually means another program is connected to it right now: ZKTeco software on a PC (ZKTime, ZKBio Time, Attendance Management…) or another attendance system. ZKTeco terminals talk to one program at a time, so close that program or turn off its automatic download / real-time monitoring, then try again. It also happens for a minute after the terminal restarts. Technical detail: :e', $where) . $only;
        }
        if (str_contains($error, 'port closed') && !str_contains($error, 'cannot reach')) {
            return __('Something at :ip answered, but port :port is closed. Check the port on the terminal (Menu → Comm. → PC Connection, usually 4370) and that :ip is the terminal\'s address (Menu → Comm. → Ethernet). Technical detail: :e', $where);
        }
        if (preg_match('/cannot reach|no answer|timeout|timed out|port closed/', $error)) {
            $wrong = self::strangeAddress($device);
            return ($wrong !== null ? $wrong . ' ' : '') . __('The terminal did not answer at :ip port :port. Check that it is switched on and connected, the IP address (Menu → Comm. → Ethernet) and that this server can reach that network (same office network, VPN or port forwarding). If "ping :ip" on this computer gets a reply, the address and the network are right: check the port on the terminal (Menu → Comm. → PC Connection) and that nothing between the branches blocks port :port (TCP and UDP). Technical detail: :e', $where) . $only;
        }
        return __('Cannot connect to the terminal: :e', [':e' => $error]);
    }

    /** An address on the internet instead of the company's network is often a typing mistake, but some offices do number their network like that. */
    public static function strangeAddress(array $device): ?string
    {
        $ip = (string) $device['ip_address'];
        return ($device['last_contact_at'] ?? null) === null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            ? __(':ip is normally an address on the internet, not inside a company. If the terminal shows exactly this address (Menu → Comm. → Ethernet) and the computers of that branch have one like it, it is right; otherwise correct it.', [':ip' => $ip])
            : null;
    }

    /**
     * Connects to the terminal. Only one connection per terminal at a time across the web server, the automatic
     * download and the scheduled script: a second session makes the terminal stop sending the first one its table.
     */
    public static function open(array $device, bool $polite = false): ZkClient
    {
        if (empty($device['ip_address'])) {
            throw new \RuntimeException(__('This terminal has no IP address.'));
        }
        if (!self::take($device, $polite)) {
            throw new TerminalBusyException('another download from this terminal is still running');   // not saved as the terminal's error
        }
        $zk = null;
        try {
            try {
                $zk = self::client($device)->connect();
            } catch (\RuntimeException $udp) {
                // Only retry a silent UDP handshake. Never retry authentication or replay commands.
                if ($device['transport'] !== 'udp' || $udp->getMessage() !== 'UDP: no answer (timeout)') {
                    throw $udp;
                }
                try {
                    $zk = self::client(['transport' => 'tcp'] + $device)->connect();
                } catch (\RuntimeException $tcp) {
                    throw new \RuntimeException($udp->getMessage() . ' / ' . $tcp->getMessage(), 0, $tcp);
                }
            }
            DB::update('devices', ['last_contact_at' => now()], 'id = ?', [$device['id']]);   // it answers: address and Comm Key are right
            return $zk;
        } catch (\RuntimeException $e) {
            $zk = null;
            self::saved($device, null, $e->getMessage());
            throw $e;
        } finally {
            if ($zk === null) {
                DB::unlock(self::deviceLock($device));   // also when this task was ended meanwhile
            }
        }
    }

    public static function close(ZkClient $zk, array $device): void
    {
        try {
            $zk->disconnect();
        } finally {
            DB::unlock(self::deviceLock($device));
        }
    }

    private static function deviceLock(array $device): string
    {
        return self::lockName() . '_' . (int) $device['id'];
    }

    /** Return code of an employee upload skipped because the terminal has the number under someone else's name. */
    public const SOMEONE_ELSE = -1003;

    private static function exec(ZkClient $zk, string $command): int
    {
        try {
            if (str_starts_with($command, 'DATA UPDATE USERINFO ') && self::someoneElse($zk, $command)) {
                return self::SOMEONE_ELSE;   // never rename another person on the terminal (their fingerprints are on that number)
            }
            return $zk->runAdmsCommand($command);
        } catch (\RuntimeException $e) {
            if ($e->getCode() === ZkClient::REFUSED) {
                return -1;   // e.g. a PIN this terminal cannot store: mark the command failed, carry on
            }
            throw $e;        // connection problem: leave the rest queued for the next run
        }
    }

    private static function someoneElse(ZkClient $zk, string $command): bool
    {
        $kv = DeviceService::parsePairs(substr($command, 21));
        $pin = trim((string) ($kv['PIN'] ?? ''));
        foreach ($zk->users() as $u) {
            if ($u['user_id'] === $pin) {
                return PinLink::clash(DeviceService::text((string) $u['name']), (string) ($kv['Name'] ?? ''));
            }
        }
        return false;
    }

    private static function finish(int $commandId, int $code): void
    {
        DB::update('device_commands', [
            'status' => $code >= 0 ? 'done' : 'failed',
            'return_code' => (string) $code,
            'sent_at' => now(),
            'completed_at' => now(),
        ], 'id = ?', [$commandId]);
    }

    private static function saved(array $device, ?array $info, ?string $error): void
    {
        $set = ['last_pull_at' => now(), 'last_error' => $error === null ? null : mb_substr($error, 0, 250)];
        if ($error !== null && (str_contains($error, 'wrong Comm Key') || str_contains($error, 'answered and asked for its key'))) {
            $set['last_contact_at'] = now();
        }
        if ($info !== null) {
            $set += [
                'last_seen_at' => now(),
                'last_ip' => mb_substr((string) $device['ip_address'], 0, 45),
                'firmware' => mb_substr((string) ($info['firmware'] ?? ''), 0, 80) ?: null,
                'push_version' => isset($info['transport']) ? strtoupper((string) $info['transport']) . ' 4370' : null,
                'user_count' => $info['users'] ?? null,
                'fp_count' => $info['fingers'] ?? null,
                'log_count' => $info['records'] ?? null,
            ];
            if (!empty($info['partial']) && !$set['firmware']) {
                unset($set['firmware']);
            }
            // Terminals added by IP get a temporary serial number until the real one is read.
            $serial = (string) ($info['serial'] ?? '');
            if (str_starts_with((string) $device['serial_number'], 'IP-') && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $serial)
                && !DB::val('SELECT id FROM devices WHERE serial_number = ?', [$serial])) {
                $set['serial_number'] = $serial;
            }
        }
        DB::update('devices', $set, 'id = ?', [$device['id']]);
    }
}
