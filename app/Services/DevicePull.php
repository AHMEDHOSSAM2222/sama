<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;

/**
 * "Pull" terminals: the server connects to the terminal's IP on port 4370, runs the queued commands
 * (add / remove employees …) and downloads new punches. Run by scripts/pull-devices.php every few
 * minutes, and by the "Download now" buttons.
 */
final class DevicePull
{
    /** Minutes between automatic downloads from IP terminals. */
    public const EVERY = 5;

    public static function workerActive(): bool
    {
        $age = time() - Settings::int('terminal_worker_seen');
        return $age >= 0 && $age < 35;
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
                if (self::inProgress($d)) {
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

    public static function inProgress(array $device): bool
    {
        return ($device['mode'] ?? '') === 'pull'
            && DB::val('SELECT IS_USED_LOCK(?)', [self::deviceLock($device)]) !== null;
    }

    public static function client(array $device, float $timeout = 5.0): ZkClient
    {
        return new ZkClient(
            (string) $device['ip_address'],
            (int) ($device['port'] ?: 4370),
            (int) ($device['comm_key'] ?? 0),
            (string) ($device['transport'] ?: 'auto'),
            $timeout,
            self::$dataTimeout
        );
    }

    /** Connects and reads the terminal's details (the "Test connection" button). */
    public static function test(array $device): array
    {
        $zk = self::connect($device);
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
     * @return array{read:int, new:int, records:int, done:int, failed:int, clock:?string}
     *         read = punches downloaded this time (the ones after those read before), records = punches on the terminal
     */
    public static function run(array $device, ?string $from = null, bool $forceReadOnly = false): array
    {
        $zk = self::connect($device);
        $id = (int) $device['id'];
        $result = ['read' => 0, 'new' => 0, 'records' => 0, 'done' => 0, 'failed' => 0, 'clock' => null, 'people' => null, 'uploaded' => null];
        $step = 'reading its details';
        try {
            // Refresh after taking the terminal lock: a scheduled worker may have an old snapshot.
            $current = DB::one('SELECT attendance_only, att_next, att_mark FROM devices WHERE id = ?', [$id]);
            $readOnly = $forceReadOnly || !empty($current['attendance_only']);
            if ($readOnly) {
                $device = $current + $device;
            }
            $info = $zk->info() + ['transport' => $zk->transport()];
            DB::update('devices', ['log_count' => $info['records']], 'id = ?', [$id]);   // shown with how many were downloaded so far
            $step = 'setting its clock';
            if (!$readOnly && Settings::bool('device_sync_clock') && $info['time'] && abs(strtotime($info['time']) - time()) > 60 && $zk->setTime(now())) {
                $result['clock'] = $info['time'];
            }

            // First contact with a terminal just added: the employees are uploaded only if nobody is on it yet.
            // A terminal that already has people keeps them as they are, so their numbers can be linked first.
            if (!$readOnly && empty($device['users_read_at']) && !DB::val('SELECT 1 FROM device_commands WHERE device_id = ? LIMIT 1', [$id])) {
                $step = 'reading the people on it';
                try {
                    $people = count(array_filter($zk->users(true), static fn ($u) => (int) $u['privilege'] === 0));
                } catch (\RuntimeException $e) {
                    if ($e instanceof \PDOException) {
                        throw $e;
                    }
                    $people = null;   // unknown: nothing is uploaded now, the next download looks again
                    $zk->reconnect(); // the terminal may still be sending the list: start a clean session
                }
                if ($people === 0) {
                    $result['uploaded'] = DeviceService::syncAll($id);
                } elseif ($people !== null) {
                    $result['people'] = $people;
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
                } else {
                    $commands[] = $c;
                }
            }

            // Punches first: they matter most, and are saved even if sending employees fails afterwards.
            // Only the punches after the last one read are downloaded, and they are saved block by block, so a download
            // that stops half way keeps what it got and the next one carries on from there.
            $step = 'reading punches';
            $since = $from !== null ? $from . ' 00:00:00' : self::since($id);
            $cursor = $from !== null ? [0, null] : [(int) ($device['att_next'] ?? 0), $device['att_mark'] ?? null];
            $save = static function (array $rows, int $next, ?string $mark) use ($id, $since, &$result, &$cursor): void {
                $result['read'] += count($rows);
                $result['new'] += DeviceService::storePunches($id, (static function () use ($rows, $since) {
                    foreach ($rows as $r) {
                        if ($r['time'] >= $since) {
                            yield [$r['pin'], $r['time'], $r['state'], $r['verify']];
                        }
                    }
                })());
                $cursor = [$next, $mark];
                DB::update('devices', ['att_next' => $next, 'att_mark' => $mark], 'id = ?', [$id]);
                if (PHP_SAPI !== 'cli') {
                    @set_time_limit(300);   // each block saved gives it more time (on Windows the limit counts the waiting too)
                }
            };
            for ($try = 1; ; $try++) {
                $before = $cursor[0];
                try {
                    $result['records'] = $zk->punches($cursor[0], $cursor[1], $save);
                    break;
                } catch (\RuntimeException $e) {
                    if ($e instanceof \PDOException) {
                        throw $e;
                    }
                    // Once more on a new session, from the last punch saved: a terminal that stalled half way usually
                    // carries on. Again while each try gets further, up to three tries.
                    if ($try >= 3 || ($try > 1 && $cursor[0] === $before)) {
                        throw new \RuntimeException(sprintf('%s (punches read so far: %d of %d; the next download carries on from there)',
                            $e->getMessage(), $cursor[0], max($cursor[0], (int) ($info['records'] ?? 0))), (int) $e->getCode(), $e);
                    }
                    $zk->reconnect();
                }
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

            // The list of people on the terminal (for linking its numbers to employees): when it may have changed.
            if (!$readOnly && ($commands || (string) $sizes['users'] !== (string) ($device['user_count'] ?? '')
                || empty($device['users_read_at']) || strtotime((string) $device['users_read_at']) < time() - 3600)) {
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
            self::saved($device, $info, null);
        } catch (\Throwable $e) {
            if ($e instanceof \RuntimeException && !$e instanceof \PDOException) {
                // Say which step stopped: connecting and the Comm Key worked.
                $e = new \RuntimeException('connected, but the terminal stopped answering while ' . $step . ': ' . $e->getMessage(), (int) $e->getCode(), $e);
            }
            self::saved($device, null, $e->getMessage());
            throw $e;
        } finally {
            self::close($zk, $device);
        }
        return $result;
    }

    /** Reads the people stored on the terminal (the "Read names from the terminals" button). Returns how many. */
    public static function readUsers(array $device): int
    {
        $zk = self::connect($device);
        try {
            $users = $zk->users(true);
            $info = $zk->info() + ['transport' => $zk->transport()];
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
    }

    /** Turns a connection error into advice for HR (the technical text stays in devices.last_error). */
    public static function explain(string $error, array $device): string
    {
        if (str_contains($error, 'SQLSTATE') || str_contains($error, 'server has gone away')) {
            return __('This is not the terminal: the database (MySQL) closed its connection while the download was running. The system now opens it again by itself, so click "Download punches now" again: what was downloaded is kept. If it happens again, check that MySQL is running (on XAMPP: XAMPP Control Panel → MySQL) and look at its error log. Technical detail: :e', [':e' => $error]);
        }
        if (str_contains($error, 'Comm Key')) {
            return __('The terminal has a Comm Key (communication password) and :key is not it. On the terminal open Menu → Comm. → PC Connection (older models: Menu → Options → Comm Opt) to see the Comm Key, type the same number in "Comm Key" on this page, click Save, then "Test connection". The address and port are right: the terminal answered.', [':key' => (int) ($device['comm_key'] ?? 0)]);
        }
        if (str_contains($error, 'another download from this terminal is still running')) {
            return __('A download from this terminal is still running (the automatic one every 5 minutes, the scheduled task or another user). The terminal talks to one program at a time; wait a minute and try again.');
        }
        if (preg_match('/stopped answering while reading punches.*punches read so far: (\d+) of (\d+)/', $error, $m)) {
            return __('Connected to the terminal (the Comm Key is right), but it stopped answering while reading punches. The punches read so far are saved (:done of :total) and the next download carries on from where this one stopped, by itself within 5 minutes or when you click "Download punches now". If it stops again and again, change Protocol on this page (TCP or UDP), save and try again. Technical detail: :e', [
                ':done' => $m[1], ':total' => $m[2], ':e' => $error,
            ]);
        }
        if (preg_match('/stopped answering while (reading its details|setting its clock|reading punches|sending employees)/', $error, $m)) {
            return __('Connected to the terminal (the Comm Key is right), but it stopped answering while :step. Click "Download punches now" again: punches already saved are kept and duplicates are ignored. If it keeps stopping at the same step, change Protocol on this page (TCP or UDP), save and try again, and run scripts/zk-test.php on this computer to see where it stops. Technical detail: :e', [
                ':step' => __($m[1]), ':e' => $error,
            ]);
        }
        $where = [':ip' => $device['ip_address'], ':port' => (int) ($device['port'] ?: 4370), ':e' => $error];
        $only = ($device['transport'] ?? 'auto') !== 'auto' && !str_contains($error, ' / TCP:')
            ? ' ' . __('Protocol on this page is set to :p only: set it to "Automatic (TCP, then UDP)", save and try again.', [':p' => strtoupper((string) $device['transport'])])
            : '';
        if (str_contains($error, 'closed it without answering') || str_contains($error, 'connected, but the terminal did not answer')) {
            return __('The terminal at :ip accepted the connection but did not answer. That usually means another program is connected to it right now: ZKTeco software on a PC (ZKTime, ZKBio Time, Attendance Management…) or another attendance system. ZKTeco terminals talk to one program at a time, so close that program or turn off its automatic download / real-time monitoring, then try again. It also happens for a minute after the terminal restarts. Technical detail: :e', $where) . $only;
        }
        if (str_contains($error, 'port closed') && !str_contains($error, 'cannot reach')) {
            return __('Something at :ip answered, but port :port is closed. Check the port on the terminal (Menu → Comm. → PC Connection, usually 4370) and that :ip is the terminal\'s address (Menu → Comm. → Ethernet). Technical detail: :e', $where);
        }
        if (preg_match('/cannot reach|no answer|timeout|timed out|port closed/', $error)) {
            return __('The terminal did not answer at :ip port :port. Check that it is switched on and connected, the IP address (Menu → Comm. → Ethernet) and that this server can reach that network (same office network, VPN or port forwarding). Technical detail: :e', $where) . $only;
        }
        return __('Cannot connect to the terminal: :e', [':e' => $error]);
    }

    /**
     * Connects to the terminal. Only one connection per terminal at a time across the web server, the automatic
     * download and the scheduled script: a second session makes the terminal stop sending the first one its table.
     */
    private static function connect(array $device): ZkClient
    {
        if (empty($device['ip_address'])) {
            throw new \RuntimeException(__('This terminal has no IP address.'));
        }
        if (!DB::lock(self::deviceLock($device), self::$busyWait)) {
            throw new TerminalBusyException('another download from this terminal is still running');   // not saved as the terminal's error
        }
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
            try {
                self::saved($device, null, $e->getMessage());
            } finally {
                DB::unlock(self::deviceLock($device));
            }
            throw $e;
        }
    }

    private static function close(ZkClient $zk, array $device): void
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

    /** Only punches from shortly before the newest stored one are saved again (duplicates are ignored anyway). */
    private static function since(int $deviceId): string
    {
        $last = DB::val('SELECT MAX(punch_time) FROM attendance_logs WHERE device_id = ?', [$deviceId]);
        if (!$last) {
            return '2000-01-01 00:00:00';
        }
        // A wrong terminal clock can leave punches "in the future": never skip today's punches because of them.
        return date('Y-m-d H:i:s', min(strtotime((string) $last), time()) - 2 * 86400);
    }

    private static function saved(array $device, ?array $info, ?string $error): void
    {
        $set = ['last_pull_at' => now(), 'last_error' => $error === null ? null : mb_substr($error, 0, 250)];
        if ($error !== null && str_contains($error, 'wrong Comm Key')) {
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
