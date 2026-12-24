<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;
use App\Services\DeviceService;
use App\Services\PinLink;

/**
 * ZKTeco ADMS / "iclock" push protocol endpoint for fingerprint terminals.
 *
 * Point the terminal to this server (Menu → Comm. → Cloud Server Setting):
 *   Server address = this server's IP / domain, Server port = the web port, Proxy = off.
 *
 *   GET  /iclock/cdata?SN=…&options=all      handshake → returns options
 *   POST /iclock/cdata?SN=…&table=ATTLOG     attendance punches (PIN \t time \t status \t verify …)
 *   POST /iclock/cdata?SN=…&table=OPERLOG    user / fingerprint changes (USER …, FP …)
 *   POST /iclock/cdata?SN=…&table=BIODATA    biometric templates (newer firmware)
 *   GET  /iclock/getrequest?SN=…             terminal polls for queued commands
 *   POST /iclock/devicecmd?SN=…              results of executed commands
 */
final class IclockController
{
    public function cdata(): void
    {
        $sn = $this->serial();
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $this->handshake($sn);
        }
        $this->upload($sn);
    }

    public function getrequest(): void
    {
        $device = $this->device($this->serial());
        if (!$device || !$device['approved']) {
            $this->reply('OK');
        }
        if (!empty($_GET['INFO'])) {
            $info = explode(',', (string) $_GET['INFO']);
            DB::update('devices', [
                'firmware'   => mb_substr(trim($info[0] ?? ''), 0, 80) ?: null,
                'user_count' => isset($info[1]) && is_numeric($info[1]) ? (int) $info[1] : null,
                'fp_count'   => isset($info[2]) && is_numeric($info[2]) ? (int) $info[2] : null,
                'log_count'  => isset($info[3]) && is_numeric($info[3]) ? (int) $info[3] : null,
            ], 'id = ?', [$device['id']]);
        }
        if (!empty($device['attendance_only'])) {
            $this->reply('OK');
        }
        $commands = DB::all(
            "SELECT id, command FROM device_commands WHERE device_id = ? AND status = 'pending' ORDER BY id LIMIT 30",
            [$device['id']]
        );
        if (!$commands) {
            $this->reply('OK');
        }
        $ids = array_column($commands, 'id');
        DB::run(
            "UPDATE device_commands SET status = 'sent', sent_at = ? WHERE id IN (" . DB::in($ids) . ')',
            [now(), ...$ids]
        );
        $this->reply(implode("\n", array_map(static fn ($c) => 'C:' . $c['id'] . ':' . $c['command'], $commands)) . "\n");
    }

    public function devicecmd(): void
    {
        $device = $this->device($this->serial());
        if (!$device) {
            $this->reply('OK');
        }
        $body = (string) file_get_contents('php://input');
        $info = [];
        foreach (preg_split('/\r\n|\n|\r/', $body) as $line) {
            if (str_starts_with($line, 'ID=')) {
                parse_str($line, $r);
                if (isset($r['ID']) && is_numeric($r['ID'])) {
                    $ok = isset($r['Return']) && (int) $r['Return'] >= 0;
                    DB::update('device_commands', [
                        'status'       => $ok ? 'done' : 'failed',
                        'return_code'  => mb_substr((string) ($r['Return'] ?? ''), 0, 20),
                        'completed_at' => now(),
                    ], 'id = ? AND device_id = ?', [(int) $r['ID'], $device['id']]);
                    if ($ok) {
                        $this->rememberUser($device, (string) DB::val('SELECT command FROM device_commands WHERE id = ? AND device_id = ?', [(int) $r['ID'], $device['id']]));
                    }
                }
            } elseif (preg_match('/^~?(\w+)=(.*)$/', $line, $m)) {
                $info[$m[1]] = trim($m[2]);
            }
        }
        // Reply to the INFO command carries device details.
        $update = array_filter([
            'firmware'   => isset($info['FWVersion']) ? mb_substr($info['FWVersion'], 0, 80) : null,
            'user_count' => isset($info['UserCount']) ? (int) $info['UserCount'] : null,
            'fp_count'   => isset($info['FPCount']) ? (int) $info['FPCount'] : null,
            'log_count'  => isset($info['TransactionCount']) ? (int) $info['TransactionCount'] : null,
        ], static fn ($v) => $v !== null);
        if ($update) {
            DB::update('devices', $update, 'id = ?', [$device['id']]);
        }
        $this->reply('OK');
    }

    public function ping(): void
    {
        $this->device($this->serial());
        $this->reply('OK');
    }

    // ------------------------------------------------------------------ internals

    private function handshake(string $sn): never
    {
        $device = $this->device($sn);
        if (!$device) {
            $this->reply('Unknown device', 403);
        }
        if (!empty($_GET['pushver'])) {
            DB::update('devices', ['push_version' => mb_substr((string) $_GET['pushver'], 0, 20)], 'id = ?', [$device['id']]);
        }
        $offset = (new \DateTime('now'))->getOffset() / 3600;
        $lines = [
            'GET OPTION FROM: ' . $sn,
            'ATTLOGStamp=' . ($device['attlog_stamp'] ?: 'None'),
            'OPERLOGStamp=' . ($device['operlog_stamp'] ?: '9999'),
            'ATTPHOTOStamp=None',
            'ErrorDelay=30',
            'Delay=10',
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            "TransFlag=TransData AttLog\tOpLog\tEnrollUser\tChgUser\tEnrollFP\tChgFP",
            'TimeZone=' . (fmod($offset, 1.0) === 0.0 ? (int) $offset : $offset),
            'Realtime=1',
            'Encrypt=None',
            'ServerVer=2.4.1',
        ];
        $this->reply(implode("\r\n", $lines) . "\r\n");
    }

    private function upload(string $sn): never
    {
        $device = $this->device($sn);
        if (!$device) {
            $this->reply('Unknown device', 403);
        }
        if (!$device['approved']) {
            // Not "OK" → the terminal keeps the data and retries after it is approved.
            $this->reply('Device not approved', 403);
        }
        $table = strtoupper((string) ($_GET['table'] ?? ''));
        $body = (string) file_get_contents('php://input');
        $stamp = isset($_GET['Stamp']) ? mb_substr((string) $_GET['Stamp'], 0, 30) : null;

        switch ($table) {
            case 'ATTLOG':
                $n = $this->importAttlog($device, $body);
                if ($stamp !== null) {
                    DB::update('devices', ['attlog_stamp' => $stamp], 'id = ?', [$device['id']]);
                }
                $this->reply('OK: ' . $n);
            case 'OPERLOG':
            case 'BIODATA':
                $n = $this->importOperlog($device, $body);
                if ($stamp !== null && $table === 'OPERLOG') {
                    DB::update('devices', ['operlog_stamp' => $stamp], 'id = ?', [$device['id']]);
                }
                $this->reply('OK: ' . $n);
            default:
                $this->reply('OK');
        }
    }

    private function importAttlog(array $device, string $body): int
    {
        $rows = [];
        foreach (preg_split('/\r\n|\n|\r/', trim($body)) as $line) {
            $f = explode("\t", $line);
            if (count($f) < 2) {
                continue;
            }
            $pin = trim($f[0]);
            $time = trim($f[1]);
            if ($pin === '' || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $time)) {
                continue;
            }
            $status = isset($f[2]) && is_numeric(trim($f[2])) ? (int) $f[2] : 255;
            $verify = isset($f[3]) && is_numeric(trim($f[3])) ? (int) $f[3] : 1;
            $rows[] = [$pin, $time, $status, $verify];
        }
        DeviceService::storePunches((int) $device['id'], $rows);
        return count($rows);
    }

    private function importOperlog(array $device, string $body): int
    {
        $n = 0;
        foreach (preg_split('/\r\n|\n|\r/', trim($body)) as $line) {
            if ($line === '') {
                continue;
            }
            $n++;
            if (str_starts_with($line, 'USER ')) {   // a person added or changed on the terminal
                $kv = DeviceService::parsePairs(substr($line, 5));
                $pin = trim((string) ($kv['PIN'] ?? ''));
                if ($pin !== '' && strlen($pin) <= 24) {
                    DB::run(
                        'INSERT INTO device_users (device_id, pin, name, privilege, updated_at) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE name = VALUES(name), privilege = VALUES(privilege), updated_at = VALUES(updated_at)',
                        [$device['id'], $pin, DeviceService::text((string) ($kv['Name'] ?? ''), 40) ?: null, min(255, max(0, (int) ($kv['Pri'] ?? 0))), now()]
                    );
                    if (DB::val("SELECT 1 FROM employees WHERE status = 'active' AND code = ? AND (device_pin IS NULL OR device_pin <> code)", [$pin])) {
                        PinLink::autoQuietly();   // their code: linked now, so the fingerprints that follow are kept too
                    }
                }
            } elseif (str_starts_with($line, 'FP ')) {
                $kv = DeviceService::parsePairs(substr($line, 3));
                if (isset($kv['PIN'], $kv['FID'], $kv['TMP']) && $kv['TMP'] !== '') {
                    $this->saveTemplate($device, $kv['PIN'], (int) $kv['FID'], 'FP', $kv['TMP'], (int) ($kv['Size'] ?? 0), (int) ($kv['Valid'] ?? 1), null);
                }
            } elseif (str_starts_with($line, 'BIODATA ') || str_starts_with($line, 'Pin=')) {
                $kv = DeviceService::parsePairs(preg_replace('/^BIODATA /', '', $line));
                // Type 1 = fingerprint (other types are face / palm templates).
                if (isset($kv['Pin'], $kv['Tmp']) && (int) ($kv['Type'] ?? 1) === 1 && $kv['Tmp'] !== '') {
                    $meta = array_intersect_key($kv, array_flip(['Index', 'Duress', 'Type', 'MajorVer', 'MinorVer', 'Format']));
                    $this->saveTemplate($device, $kv['Pin'], (int) ($kv['No'] ?? 0), 'BIODATA', $kv['Tmp'], strlen($kv['Tmp']), (int) ($kv['Valid'] ?? 1), json_encode($meta));
                }
            }
        }
        return $n;
    }

    /** Keeps the list of people on a push terminal current when it confirms adding, changing or removing one. */
    private function rememberUser(array $device, string $command): void
    {
        if (str_starts_with($command, 'DATA UPDATE USERINFO ')) {
            $kv = DeviceService::parsePairs(substr($command, 21));
            $pin = trim((string) ($kv['PIN'] ?? ''));
            if ($pin !== '') {
                DB::run(
                    'INSERT INTO device_users (device_id, pin, name, privilege, updated_at) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE name = VALUES(name), updated_at = VALUES(updated_at)',
                    [$device['id'], mb_substr($pin, 0, 24), DeviceService::text((string) ($kv['Name'] ?? ''), 40) ?: null, (int) ($kv['Pri'] ?? 0), now()]
                );
            }
        } elseif (str_starts_with($command, 'DATA DELETE USERINFO PIN=')) {
            DB::run('DELETE FROM device_users WHERE device_id = ? AND pin = ?', [$device['id'], trim(substr($command, 25))]);
        }
    }

    private function saveTemplate(array $device, string $pin, int $finger, string $kind, string $tmp, int $size, int $valid, ?string $meta): void
    {
        $emp = DB::one('SELECT id, device_pin FROM employees WHERE device_pin = ?', [trim($pin)]);
        if (!$emp || $finger < 0 || $finger > 9) {
            return;
        }
        DB::run(
            'INSERT INTO fingerprint_templates (employee_id, finger_index, kind, template, size, valid, meta, source_device_id, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE template = VALUES(template), size = VALUES(size), valid = VALUES(valid),
                                     meta = VALUES(meta), source_device_id = VALUES(source_device_id), updated_at = VALUES(updated_at)',
            [$emp['id'], $finger, $kind, $tmp, $size, $valid, $meta, $device['id'], now()]
        );
        if (Settings::bool('sync_fingerprints')) {
            $tpl = ['kind' => $kind, 'finger_index' => $finger, 'template' => $tmp, 'size' => $size, 'valid' => $valid, 'meta' => $meta];
            DeviceService::queueAll(DeviceService::templateCommand($emp['device_pin'], $tpl), (int) $device['id']);
        }
    }

    private function serial(): string
    {
        $sn = (string) ($_GET['SN'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $sn)) {
            $this->reply('Missing or invalid SN', 400);
        }
        return $sn;
    }

    /** Finds the terminal (auto-registering unknown ones as pending) and records that it was seen. */
    private function device(string $sn): ?array
    {
        $device = DB::one('SELECT * FROM devices WHERE serial_number = ?', [$sn]);
        if (!$device) {
            if (!Settings::bool('auto_register_devices')) {
                return null;
            }
            DB::run('INSERT IGNORE INTO devices (serial_number, name, approved) VALUES (?, ?, 0)', [$sn, 'Terminal ' . $sn]);
            $device = DB::one('SELECT * FROM devices WHERE serial_number = ?', [$sn]);
        }
        DB::update('devices', ['last_seen_at' => now(), 'last_ip' => App::clientIp()], 'id = ?', [$device['id']]);
        return $device;
    }

    private function reply(string $body, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
        exit;
    }
}
