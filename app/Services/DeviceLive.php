<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Live punches from one IP terminal: keeps the connection open, and the terminal sends every punch the moment it happens.
 * This does not touch the terminal's stored punches, so it works at once however many of them there are. The stored ones
 * are read only when something was missed (a punch made while nobody was connected).
 *
 * Used by scripts/pull-devices.php --loop (all terminals, all the time) and by the pages that show live punches.
 */
final class DeviceLive
{
    /** Seconds after the last sign of life during which a terminal counts as live. */
    private const FRESH = 35;
    /** Seconds between two looks at the number of stored punches; they also keep the connection open. */
    private const CHECK = 10;
    /** Seconds before the stored punches are tried again after that failed: it can take minutes and holds up everything else. */
    private const AGAIN = 600;

    private ?ZkClient $zk = null;
    private array $device = [];
    private float $retryAt = 0;
    private float $checkAt = 0;
    private int $fullAt = 0;            // the whole round (clock, people, queued changes) is done again then
    private int $downloadAfter = 0;
    private ?int $records = null;       // punches stored on the terminal when it was last looked at
    private int $events = 0;            // live punches since then
    private int $command = 0;           // the newest queued change seen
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
            $this->say('released for another operation');
            $this->close();
            DB::update('devices', ['live_at' => null], 'id = ?', [$this->id]);
            $this->retryAt = microtime(true) + 2;
        }
        if (microtime(true) < $this->retryAt || ($this->zk !== null && microtime(true) < $this->checkAt)) {
            return;
        }
        $new = $this->zk === null;
        try {
            if ($new) {
                $this->zk = DevicePull::open($device, true);
                $this->busy = false;
                $live = $this->zk->watch(fn (array $punch, string $raw) => $this->save($punch, $raw));
                $this->say($live ? 'connected, waiting for punches' : 'connected; it cannot send live punches, so its memory is read every ' . self::CHECK . ' seconds');
                $this->alive($live ? null : 'live punches refused');
                $this->records = null;
                $this->events = 0;
            }
            $this->check();
            $this->error = null;
            $this->checkAt = microtime(true) + self::CHECK;
        } catch (TerminalBusyException) {
            if (!$this->busy) {
                $this->say('in use by another program or page, waiting');
            }
            $this->busy = true;
            $this->retryAt = microtime(true) + 2;
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $this->lost($e, $new ? 30 : 3);
        }
    }

    /** Looks at the number of stored punches: when there are more than the live ones account for, the rest is read. */
    private function check(): void
    {
        $records = $this->zk->sizes(true)['records'];
        $d = DB::one('SELECT * FROM devices WHERE id = ?', [$this->id]) ?? $this->device;
        $known = $d['last_error'] === null && $d['last_pull_at'] && strtotime($d['last_pull_at']) > time() - 300;
        if ($this->records === null && $known && $records === (int) $d['att_next'] && $this->readOnly) {
            $this->records = $records;   // read by the page a moment ago
        }
        if ($d['last_error'] !== null && str_contains($d['last_error'], 'while reading punches') && !$this->downloadAfter) {
            $this->downloadAfter = strtotime((string) $d['last_pull_at']) + self::AGAIN;
        }
        $command = $this->readOnly ? 0 : (int) DB::val("SELECT MAX(id) FROM device_commands WHERE device_id = ? AND status = 'pending'", [$this->id]);
        $due = $this->records === null || $records > $this->records + $this->events || $records < $this->records
            || (!$this->readOnly && time() >= $this->fullAt) || $command > $this->command;
        if ($due && time() >= $this->downloadAfter) {
            $this->command = $command;
            $this->events = 0;
            $this->downloadAfter = 0;
            try {
                $r = DevicePull::run($d, null, $this->readOnly, $this->zk);
                $this->records = $r['records'];
                $this->heard += $r['new'];
                $this->fullAt = time() + 3600;
                $this->say("{$r['new']} new punches from its memory ({$r['read']} read, {$r['records']} on it)" . ($r['done'] ? ", {$r['done']} changes sent" : '')
                    . ($r['failed'] ? ", {$r['failed']} failed" : '') . ($r['clock'] ? ", clock fixed (was {$r['clock']})" : ''));
            } catch (\RuntimeException $e) {
                if ($e instanceof \PDOException) {
                    throw $e;
                }
                // Its memory cannot be read now. Live punches do not need it: a clean connection, and go on listening.
                $this->downloadAfter = time() + self::AGAIN;
                $this->say('its stored punches could not be read, live punches go on: ' . $e->getMessage());
                $this->zk->reconnect();
                $this->records = $records;
            }
        } elseif ($this->records === null) {
            $this->records = $records;
        }
        if (!$this->zk->watching()) {
            $this->zk->watch();
        }
        $this->alive();
        if (DB::val('SELECT last_error FROM devices WHERE id = ?', [$this->id]) === null) {
            DB::update('devices', ['last_seen_at' => now(), 'last_pull_at' => now(), 'log_count' => $records], 'id = ?', [$this->id]);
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

    /** Takes the punches the terminal has sent. */
    public function receive(): void
    {
        try {
            $this->zk?->listen();
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }
            $this->lost($e, 3);
        }
    }

    /**
     * Waits up to $seconds until one of the terminals sends something, and takes it.
     * @param array<self> $all
     */
    public static function wait(array $all, float $seconds): void
    {
        $r = array_filter(array_map(static fn (self $l) => $l->zk?->socket(), $all));
        if (!$r) {
            usleep((int) ($seconds * 1e6));
            return;
        }
        $w = $e = null;
        if (@stream_select($r, $w, $e, (int) $seconds, (int) (($seconds - (int) $seconds) * 1e6))) {
            foreach (array_keys($r) as $k) {
                $all[$k]->receive();
            }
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
                self::wait([$live], max(0.0, min(1.0, $until - microtime(true))));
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
            $this->zk = null;
            DevicePull::close($zk, $this->device);
        }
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
