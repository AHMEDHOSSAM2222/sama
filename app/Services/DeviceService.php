<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * Builds and queues commands for fingerprint terminals, written in the ZKTeco ADMS ("iclock") syntax.
 * Push terminals poll /iclock/getrequest and receive the queued commands (results come back on
 * /iclock/devicecmd); for IP ("pull") terminals DevicePull runs them over port 4370.
 */
final class DeviceService
{
    public const ONLINE_SECONDS = 180;
    public const PULL_ONLINE_SECONDS = 900;   // IP terminals are visited by the scheduled job every few minutes

    public static function queue(int $deviceId, string $command): void
    {
        if (DB::val('SELECT attendance_only FROM devices WHERE id = ?', [$deviceId])) {
            return;
        }
        DB::insert('device_commands', ['device_id' => $deviceId, 'command' => $command, 'created_at' => now()]);
    }

    /** Queues a command on every approved terminal (optionally except one). Returns how many. */
    public static function queueAll(string $command, ?int $exceptDeviceId = null): int
    {
        // Fingerprint templates can only be copied to push terminals.
        $ids = DB::all('SELECT id FROM devices WHERE approved = 1 AND attendance_only = 0' . (self::isTemplate($command) ? " AND mode = 'push'" : ''));
        $n = 0;
        foreach ($ids as $d) {
            if ((int) $d['id'] !== $exceptDeviceId) {
                self::queue((int) $d['id'], $command);
                $n++;
            }
        }
        return $n;
    }

    public static function isTemplate(string $command): bool
    {
        return str_starts_with($command, 'DATA UPDATE FINGERTMP ') || str_starts_with($command, 'DATA UPDATE BIODATA ');
    }

    /**
     * Saves punches from a terminal; the same punch twice is ignored. Returns how many were new.
     * @param iterable<array{0:string, 1:string, 2:int, 3:int}> $rows [PIN, 'Y-m-d H:i:s', key state, verify mode]
     */
    public static function storePunches(int $deviceId, iterable $rows): int
    {
        $pins = [];
        foreach (DB::all("SELECT id, device_pin FROM employees WHERE device_pin IS NOT NULL AND device_pin <> ''") as $e) {
            $pins[$e['device_pin']] = (int) $e['id'];
        }
        // Existing terminal links take precedence. Match the exact HR code only on
        // attendance-only terminals, never a partial name or a stripped numeric suffix.
        if (DB::val('SELECT attendance_only FROM devices WHERE id = ?', [$deviceId])) {
            $nobody = array_flip(array_column(DB::all('SELECT pin FROM pin_choices WHERE employee_id IS NULL'), 'pin')); // unlinked by HR
            foreach (DB::all("SELECT id, code FROM employees WHERE status = 'active'") as $e) {
                if (!isset($nobody[$e['code']])) {
                    $pins[$e['code']] ??= (int) $e['id'];
                }
            }
        }
        $usePunchState = Settings::bool('device_use_punch_state');
        $stmt = DB::pdo()->prepare(
            "INSERT IGNORE INTO attendance_logs (employee_id, device_pin, punch_time, punch_type, source, verify_mode, device_id)
             VALUES (?, ?, ?, ?, 'device', ?, ?)"
        );
        $unknown = [];
        $new = DB::tx(static function () use ($rows, $pins, $usePunchState, $stmt, $deviceId, &$unknown): int {
            $new = 0;
            foreach ($rows as [$pin, $time, $status, $verify]) {
                $pin = trim((string) $pin);
                $stmt->execute([
                    $pins[$pin] ?? null,
                    mb_substr($pin, 0, 24),
                    $time,
                    $usePunchState ? self::punchType((int) $status) : 'auto',
                    self::verifyMode((int) $verify),
                    $deviceId,
                ]);
                $new += $stmt->rowCount();
                if (!isset($pins[$pin]) && $stmt->rowCount()) {
                    $unknown[$pin] = $pin;
                }
            }
            return $new;
        });
        // A number nobody has that is an employee's code: it is theirs from now on, with these punches.
        if ($unknown && DB::val("SELECT 1 FROM employees WHERE status = 'active' AND code IN (" . DB::in($unknown) . ') LIMIT 1', array_values(array_map('strval', $unknown)))) {
            PinLink::autoQuietly();
        }
        return $new;
    }

    /**
     * A name as the terminal stores it, as valid UTF-8: terminals set to Arabic often use the Windows Arabic code page.
     */
    public static function text(string $raw, int $max = 0): string
    {
        $raw = trim($raw, " \0\t\r\n");
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $arabic = @iconv('CP1256', 'UTF-8//IGNORE', $raw);
            $raw = is_string($arabic) && $arabic !== '' ? $arabic : mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
        }
        $raw = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $raw));
        return $max > 0 ? mb_substr($raw, 0, $max) : $raw;
    }

    public static function clean(?string $value, int $max = 0): string
    {
        $v = trim(preg_replace('/[\t\r\n=]+/', ' ', (string) $value));
        return $max > 0 ? mb_substr($v, 0, $max) : $v;
    }

    public static function userCommand(array $emp): string
    {
        return sprintf(
            "DATA UPDATE USERINFO PIN=%s\tName=%s\tPri=0\tPasswd=\tCard=%s\tGrp=1\tTZ=0000000000000000\tVerify=0",
            self::clean($emp['device_pin']),
            self::clean(full_name($emp), 24),
            self::clean($emp['card_number'] ?? '')
        );
    }

    public static function deleteUserCommand(string $pin): string
    {
        return 'DATA DELETE USERINFO PIN=' . self::clean($pin);
    }

    public static function enrollCommand(string $pin, int $finger): string
    {
        return sprintf("ENROLL_FP PIN=%s\tFID=%d\tRETRY=3\tOVERWRITE=1", self::clean($pin), $finger);
    }

    public static function templateCommand(string $pin, array $tpl): string
    {
        if ($tpl['kind'] === 'BIODATA') {
            $m = json_decode((string) $tpl['meta'], true) ?: [];
            return sprintf(
                "DATA UPDATE BIODATA Pin=%s\tNo=%d\tIndex=%d\tValid=%d\tDuress=%d\tType=%d\tMajorVer=%s\tMinorVer=%s\tFormat=%s\tTmp=%s",
                self::clean($pin), $tpl['finger_index'], $m['Index'] ?? 0, $tpl['valid'], $m['Duress'] ?? 0,
                $m['Type'] ?? 1, $m['MajorVer'] ?? 0, $m['MinorVer'] ?? 0, $m['Format'] ?? 0, $tpl['template']
            );
        }
        return sprintf(
            "DATA UPDATE FINGERTMP PIN=%s\tFID=%d\tSize=%d\tValid=%d\tTMP=%s",
            self::clean($pin), $tpl['finger_index'], $tpl['size'] ?: strlen($tpl['template']), $tpl['valid'], $tpl['template']
        );
    }

    /**
     * The number of a new employee: their code when it is a number (code 30 = number 30 on the terminals). Other codes
     * get a free one (freePin), and so does a code whose number another employee has, HR gave to someone by hand, or is
     * someone else's name on a terminal; PinLink::auto() then links it or leaves it for HR.
     */
    public static function pinFor(int $id, string $code, ?array &$used = null): string
    {
        $emp = DB::one('SELECT * FROM employees WHERE id = ?', [$id]);
        if (preg_match('/^[0-9]{1,24}$/', $code) && !DB::val('SELECT 1 FROM employees WHERE device_pin = ? AND id <> ?', [$code, $id])
            && !DB::val('SELECT 1 FROM pin_choices WHERE pin = ? AND employee_id IS NOT NULL AND employee_id <> ?', [$code, $id])
            && !PinLink::twoPeople($code) && !($emp && PinLink::otherPerson($code, $emp))) {
            DB::run('DELETE FROM pin_choices WHERE pin = ?', [$code]);   // it was nobody's before this employee was added
            if ($used !== null) {
                $used[$code] = true;
            }
            return $code;
        }
        return self::freePin($id, $used);
    }

    /**
     * A number that nobody uses: not another employee's, nor their code, not on any terminal, not in any punch.
     * Starts at $preferred (the employee's id). Pass the same $used array for many employees at once (imports).
     */
    public static function freePin(int $preferred, ?array &$used = null): string
    {
        if ($used === null) {
            $used = [];
            $rows = DB::all("SELECT device_pin AS p FROM employees WHERE device_pin IS NOT NULL AND device_pin <> ''
                             UNION SELECT code FROM employees
                             UNION SELECT pin FROM device_users
                             UNION SELECT DISTINCT device_pin FROM attendance_logs WHERE device_pin IS NOT NULL AND device_pin <> ''");
            foreach ($rows as $r) {
                $used[(string) $r['p']] = true;
            }
        }
        $n = max(1, $preferred);
        while (isset($used[(string) $n])) {
            $n++;
        }
        $used[(string) $n] = true;
        return (string) $n;
    }

    /** Pushes an employee change to all terminals (if auto sync is on). */
    public static function syncEmployee(array $emp, ?string $oldPin = null): void
    {
        if (!Settings::bool('auto_sync_devices')) {
            return;
        }
        // A changed number is removed from the terminals only if nobody used it: when it punched, it may be
        // another person's number there (with their fingerprints), so it is left alone.
        if ($oldPin && $oldPin !== ($emp['device_pin'] ?? null)
            && !DB::val('SELECT 1 FROM employees WHERE device_pin = ?', [$oldPin])
            && !DB::val("SELECT 1 FROM attendance_logs WHERE device_pin = ? AND source = 'device' LIMIT 1", [$oldPin])) {
            self::queueAll(self::deleteUserCommand($oldPin));
        }
        if (empty($emp['device_pin'])) {
            return;
        }
        if (($emp['status'] ?? 'active') === 'active') {
            self::queueAll(self::userCommand($emp));
            return;
        }
        // Someone who left comes off the terminals, except one where the number is clearly another
        // person's (a different name): that person and their fingerprints stay.
        $keep = PinLink::otherPerson((string) $emp['device_pin'], $emp);
        foreach (DB::all('SELECT id FROM devices WHERE approved = 1') as $d) {
            if (!in_array((int) $d['id'], $keep, true)) {
                self::queue((int) $d['id'], self::deleteUserCommand($emp['device_pin']));
            }
        }
    }

    /** Queues every active employee (and stored fingerprints, for push terminals) to one terminal. Returns user count. */
    public static function syncAll(int $deviceId): int
    {
        if (DB::val('SELECT attendance_only FROM devices WHERE id = ?', [$deviceId])) {
            return 0;
        }
        $push = DB::val('SELECT mode FROM devices WHERE id = ?', [$deviceId]) !== 'pull';
        $emps = DB::all("SELECT id, device_pin, first_name, last_name, card_number FROM employees WHERE status = 'active' AND device_pin IS NOT NULL AND device_pin <> ''");
        $tpls = [];
        foreach (DB::all('SELECT * FROM fingerprint_templates WHERE valid = 1') as $t) {
            $tpls[(int) $t['employee_id']][] = $t;
        }
        foreach ($emps as $e) {
            self::queue($deviceId, self::userCommand($e));
            foreach ($push ? $tpls[(int) $e['id']] ?? [] : [] as $t) {
                self::queue($deviceId, self::templateCommand($e['device_pin'], $t));
            }
        }
        return count($emps);
    }

    /**
     * online: punches came in lately. failing (IP terminals): the terminal answers (address and Comm Key are right), but
     * the last download stopped. offline: it has not answered lately.
     */
    public static function status(array $device): string
    {
        if (($device['mode'] ?? 'push') !== 'pull') {
            return self::isOnline($device['last_seen_at'] ?? null, 'push') ? 'online' : 'offline';
        }
        if (!empty($device['last_error'])) {
            if (!self::isOnline($device['last_contact_at'] ?? null, 'pull')) {
                return 'offline';
            }
            return str_contains($device['last_error'], 'wrong Comm Key') ? 'auth_failed' : 'failing';
        }
        return self::isOnline($device['last_seen_at'] ?? null, 'pull') ? 'online' : 'offline';
    }

    /** The status badge of a terminal (see status()). */
    public static function badge(array $device): string
    {
        [$class, $label] = match (DeviceLive::active($device) ? 'live' : (isset($device['id']) && DevicePull::inProgress($device) ? 'busy' : self::status($device))) {
            'live' => ['badge-online', __('Live')],
            'busy' => ['badge-pending', __('Terminal in use')],
            'online' => ['badge-online', __('Online')],
            'auth_failed' => ['badge-late', __('Responding, Comm Key rejected')],
            'failing' => ['badge-late', __('Answers, download failing')],
            default => ['badge-offline', __('Offline')],
        };
        return '<span class="badge ' . $class . '"><span class="dot"></span> ' . e($label) . '</span>';
    }

    public static function isOnline(?string $lastSeen, string $mode = 'push'): bool
    {
        return $lastSeen !== null && time() - strtotime($lastSeen) < ($mode === 'pull' ? self::PULL_ONLINE_SECONDS : self::ONLINE_SECONDS);
    }

    public static function verifyMode(int $code): string
    {
        return match ($code) {
            1 => 'fingerprint',
            15 => 'face',
            25 => 'palm',
            2, 4 => 'card',
            0, 3 => 'password',
            default => 'other',
        };
    }

    public static function punchType(int $status): string
    {
        return [0 => 'in', 1 => 'out', 2 => 'break_out', 3 => 'break_in', 4 => 'ot_in', 5 => 'ot_out'][$status] ?? 'auto';
    }

    /** "PIN=1\tName=Ali" → ['PIN' => '1', 'Name' => 'Ali'] */
    public static function parsePairs(string $line): array
    {
        $out = [];
        foreach (explode("\t", $line) as $part) {
            $eq = strpos($part, '=');
            if ($eq !== false) {
                $out[trim(substr($part, 0, $eq))] = substr($part, $eq + 1);
            }
        }
        return $out;
    }

    public static function fingerName(int $index): string
    {
        $names = ['Left little', 'Left ring', 'Left middle', 'Left index', 'Left thumb',
                  'Right thumb', 'Right index', 'Right middle', 'Right ring', 'Right little'];
        return __($names[$index] ?? 'Finger') . ' (' . $index . ')';
    }
}
