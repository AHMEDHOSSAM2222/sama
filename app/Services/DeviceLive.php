<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Live punches from one IP terminal: keeps the connection open, and the terminal sends every punch the moment it happens.
 * This does not touch the terminal's stored punches, so it works at once however many of them there are. The stored ones
 * are read only when something was missed (a punch made while nobody was connected), the latest first, and live punches
 * are taken meanwhile too.
 *
 * Used by scripts/pull-devices.php --loop (all terminals, all the time) and by the pages that show live punches.
 */
final class DeviceLive
{
    /** Seconds after the last sign of life during which a terminal counts as live. */
    private const FRESH = 35;
    /** Seconds between two looks at the number of stored punches; they also keep the connection open. */
    private const CHECK = 10;
    /** Seconds before the stored punches are tried again after that failed: first soon, then rarely. Live punches do not need them. */
    private const AGAIN = [60, 600];
    /** Seconds before a refused Comm Key is tried again, unless somebody changes the settings or connects from the page. */
    private const REFUSED = 300;

    private ?ZkClient $zk = null;
    private array $device = [];
    private float $retryAt = 0;
    private float $checkAt = 0;
    private float $refusedAt = 0;
    private array $refused = [];        // the settings that the terminal refused
    private int $fullAt = 0;            // the clock, the people on it and queued changes are looked at again then
    private int $downloadAfter = 0;
    private ?int $records = null;       // punches stored on the terminal when it was last looked at
    private int $events = 0;            // live punches since then
    private int $command = 0;           // the newest queued change seen
    private int $failed = 0;            // times its stored punches could not be read, one after the other
    private float $beatAt = 0;
    private bool $busy = false;

    /** Punches received or found so far. */
    public int $heard = 0;
    /** What went wrong last, null while it works. */
    public ?string $error = null;

    /** @param (\Closure(string $line): void)|null $log */
    public function __construct(private int $id, private bool $readOnly = false, private ?\Closure $log = null)
    {
    }

    /** Punches of this terminal are being received as they happen. */
    public static function active(array $device): bool
    {
        $at = $device['live_at'] ?? null;
        return $at !== null && abs(time() - strtotime((string) $at)) < self::FRESH;
    }

    /** Connects when needed, and looks for punches that were missed. Call it about once a second with the terminal's row. */
    public function tick(array $device): void
    {
        $this->device = $device;
        if ($this->zk !== null && DevicePull::wanted($device)) {
            $this->letGo();
        }
        if (microtime(true) < $this->retryAt || ($this->zk !== null && microtime(true) < $this->checkAt)) {
            return;
        }
        $new = $this->zk === null;
        $settings = [$device['ip_address'], $device['port'], $device['comm_key'], $device['transport']];
        if ($new && $this->refused === $settings && microtime(true) < $this->refusedAt + self::REFUSED
            && str_contains((string) $device['last_error'], 'wrong Comm Key')) {
            return;
        }
        $this->refused = [];
        try {
            if ($new) {
                $this->zk = DevicePull::open($device, true);
                $this->zk->beat = $this->beat(...);
                $this->zk->blockWait = 5.0;
                $this->busy = false;
                $live = $this->zk->watch(fn (array $punch, string $raw) => $this->save($punch, $raw));
                $this->say($live ? 'connected, waiting for punches' : 'connected; it cannot send live punches, so its memory is read every ' . self::CHECK . ' seconds');
                $this->alive($live ? null : 'live punches refused');
                $this->records = null;
                $this->events = 0;
            }
            $this->checkAt = microtime(true) + self::CHECK;
            $this->check();
            $this->error = null;
        } catch (TerminalBusyException) {
            if (!$this->busy) {
                $this->say('in use by another program or page, waiting');
            }
            $this->busy = true;
            $this->retryAt = microtime(true) + 2;
        } catch (TerminalWantedException) {
            $this->letGo();
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'wrong Comm Key')) {
                [$this->refused, $this->refusedAt] = [$settings, microtime(true)];
            }
            $this->lost($e, $new ? 30 : 3);
        }
    }

    /** Waits at most $seconds for the terminal to send something, and takes it. */
    public function rest(float $seconds): void
    {
        try {
            if (ZkClient::await($this->zk?->socket(), $seconds)) {
                $this->zk->listen();
            }
        } catch (TerminalWantedException) {
            $this->letGo();
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }
            $this->lost($e, 3);
        }
    }

    /** Looks at the number of stored punches: when there are more than the live ones account for, the rest is read. */
    private function check(): void
    {
        $records = $this->zk->sizes(true)['records'];
        $d = DB::one('SELECT * FROM devices WHERE id = ?', [$this->id]) ?? $this->device;
        if ($this->records === null) {   // just connected: the punches made meanwhile
            $missed = $records !== (int) $d['att_next'];
            if (!$this->downloadAfter && str_contains((string) $d['last_error'], DevicePull::UNREAD)) {
                $this->downloadAfter = strtotime((string) $d['last_pull_at']) + self::AGAIN[1];   // another page tried a moment ago
            }
        } else {
            $missed = $records > $this->records + $this->events || $records < $this->records;
        }
        if (($missed || $d['att_gap_to'] !== null) && time() >= $this->downloadAfter) {
            $this->events = 0;
            try {
                $r = DevicePull::missed($d, $this->zk);
                $this->records = $r['records'];
                $this->heard += $r['new'];
                if ($r['read'] || $missed) {
                    $this->say("{$r['new']} new punches from its memory ({$r['read']} read, {$r['records']} on it)");
                }
                if ($r['older'] && $r['read']) {
                    $this->checkAt = 0;   // go on with the older ones at once
                }
                $this->wait($r['older'] && !$r['read']);
            } catch (\RuntimeException $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                // Its memory cannot be read now. Live punches do not need it: a clean connection, and go on listening.
                $this->wait(true);
                $this->say('its stored punches could not be read, live punches go on: ' . $e->getMessage());
                $this->zk->reconnect();
                $this->records = $records;
            }
        } elseif ($this->records === null) {
            $this->records = $records;
        }
        if (!$this->readOnly) {
            $this->round($d);
        }
        if (!$this->zk->watching()) {
            $this->zk->watch();
        }
        $this->alive();
        if (DB::val('SELECT last_error FROM devices WHERE id = ?', [$this->id]) === null) {
            DB::update('devices', ['last_seen_at' => now(), 'last_pull_at' => now(), 'log_count' => $records], 'id = ?', [$this->id]);
        }
    }

    /** The clock, the people on it and the queued changes: when it connects, once an hour, and when somebody changed something. */
    private function round(array $d): void
    {
        $command = (int) DB::val("SELECT MAX(id) FROM device_commands WHERE device_id = ? AND status = 'pending'", [$this->id]);
        if (time() < $this->fullAt && $command <= $this->command) {
            return;
        }
        $this->command = max($this->command, $command);
        $this->fullAt = time() + 3600;
        try {
            $r = DevicePull::run($d, null, false, $this->zk);
            if ($r['done'] || $r['failed'] || $r['clock']) {
                $this->say("{$r['done']} changes sent, {$r['failed']} failed" . ($r['clock'] ? ", clock fixed (was {$r['clock']})" : ''));
            }
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }
            $this->fullAt = time() + 600;
            $this->say('its details could not be read, live punches go on: ' . $e->getMessage());
            $this->zk->reconnect();
        }
    }

    private function wait(bool $failed): void
    {
        $this->downloadAfter = $failed ? time() + self::AGAIN[min($this->failed, 1)] : 0;
        $this->failed = $failed ? $this->failed + 1 : 0;
    }

    /** While something is read: it is still connected, and a button that needs the terminal gets it. */
    private function beat(float $waited): void
    {
        if (microtime(true) >= $this->beatAt) {
            $this->beatAt = microtime(true) + 5;
            $this->alive();
        }
        if ($waited > 3 && DevicePull::wanted($this->device)) {
            throw new TerminalWantedException();
        }
    }

    private function alive(?string $info = null): void
    {
        $set = ['last_contact_at' => now()] + ($info !== null ? ['live_info' => $info] : []);
        if ($this->zk?->watching()) {
            $set['live_at'] = now();
        }
        DB::update('devices', $set, 'id = ?', [$this->id]);
    }

    /** @param array{pin:string, time:string, state:int, verify:int} $punch */
    private function save(array $punch, string $raw): void
    {
        $new = DeviceService::storePunches($this->id, [[$punch['pin'], $punch['time'], $punch['state'], $punch['verify']]]);
        $this->events++;
        $this->heard++;
        $this->alive(mb_substr("{$punch['pin']} {$punch['time']} = $raw", 0, 255));
        if ($this->log) {
            $e = DB::one('SELECT e.first_name, e.last_name FROM attendance_logs a JOIN employees e ON e.id = a.employee_id
                           WHERE a.device_id = ? AND a.device_pin = ? ORDER BY a.punch_time DESC LIMIT 1', [$this->id, $punch['pin']]);
            $this->say("PUNCH  {$punch['pin']}  " . ($e ? full_name($e) : '(number not linked to an employee)') . "  {$punch['time']}" . ($new ? '  saved' : '  already saved'));
        }
    }

    /** For a page: listens until somebody punches, at most $seconds. */
    public static function listen(array $device, float $seconds): self
    {
        $live = new self((int) $device['id'], true);
        $until = microtime(true) + $seconds;
        try {
            do {
                $live->tick($device);
                if ($live->zk === null) {
                    break;
                }
                $live->rest(max(0.0, min(1.0, $until - microtime(true))));
            } while (!$live->heard && $live->zk !== null && microtime(true) < $until);
        } finally {
            $live->close();
        }
        return $live;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function close(): void
    {
        if ($this->zk !== null) {
            $zk = $this->zk;
            $zk->beat = $this->zk = null;
            DevicePull::close($zk, $this->device);
        }
    }

    private function letGo(): void
    {
        $this->say('released for another operation');
        $this->close();
        DB::update('devices', ['live_at' => null], 'id = ?', [$this->id]);
        $this->retryAt = microtime(true) + 2;
    }

    private function lost(\RuntimeException $e, int $wait): void
    {
        $this->error = $e->getMessage();
        $this->say('ERROR ' . $e->getMessage());
        $this->close();
        DB::update('devices', ['live_at' => null], 'id = ?', [$this->id]);
        $this->retryAt = microtime(true) + $wait;
    }

    private function say(string $line): void
    {
        if ($this->log) {
            ($this->log)($line);
        }
    }
}
