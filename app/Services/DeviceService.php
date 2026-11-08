<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * Builds and queues commands for fingerprint terminals that speak the ZKTeco
 * ADMS ("iclock" push) protocol. Terminals poll /iclock/getrequest and receive
 * the queued commands; results come back on /iclock/devicecmd.
 */
final class DeviceService
{
    public const ONLINE_SECONDS = 180;

    public static function queue(int $deviceId, string $command): void
    {
        DB::insert('device_commands', ['device_id' => $deviceId, 'command' => $command, 'created_at' => now()]);
    }

    /** Queues a command on every approved terminal (optionally except one). Returns how many. */
    public static function queueAll(string $command, ?int $exceptDeviceId = null): int
    {
        $ids = DB::all('SELECT id FROM devices WHERE approved = 1');
        $n = 0;
        foreach ($ids as $d) {
            if ((int) $d['id'] !== $exceptDeviceId) {
                self::queue((int) $d['id'], $command);
                $n++;
            }
        }
        return $n;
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

    /** Pushes an employee change to all terminals (if auto sync is on). */
    public static function syncEmployee(array $emp, ?string $oldPin = null): void
    {
        if (!Settings::bool('auto_sync_devices')) {
            return;
        }
        if ($oldPin && $oldPin !== ($emp['device_pin'] ?? null)) {
            self::queueAll(self::deleteUserCommand($oldPin));
        }
        if (empty($emp['device_pin'])) {
            return;
        }
        if (($emp['status'] ?? 'active') === 'active') {
            self::queueAll(self::userCommand($emp));
        } else {
            self::queueAll(self::deleteUserCommand($emp['device_pin']));
        }
    }

    /** Queues every active employee (and stored fingerprints) to one terminal. Returns user count. */
    public static function syncAll(int $deviceId): int
    {
        $emps = DB::all("SELECT id, device_pin, first_name, last_name, card_number FROM employees WHERE status = 'active' AND device_pin IS NOT NULL AND device_pin <> ''");
        $tpls = [];
        foreach (DB::all('SELECT * FROM fingerprint_templates WHERE valid = 1') as $t) {
            $tpls[(int) $t['employee_id']][] = $t;
        }
        foreach ($emps as $e) {
            self::queue($deviceId, self::userCommand($e));
            foreach ($tpls[(int) $e['id']] ?? [] as $t) {
                self::queue($deviceId, self::templateCommand($e['device_pin'], $t));
            }
        }
        return count($emps);
    }

    public static function isOnline(?string $lastSeen): bool
    {
        return $lastSeen !== null && time() - strtotime($lastSeen) < self::ONLINE_SECONDS;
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
