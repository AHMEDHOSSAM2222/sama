<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Services\DeviceLive;
use App\Services\DevicePull;
use App\Services\DeviceService;
use App\Services\TerminalBusyException;
use App\Services\ZkClient;

final class DeviceController
{
    public function index(): void
    {
        Auth::requirePermission('devices');
        view('devices/index', [
            'title' => __('Fingerprint terminals'),
            'devices' => DB::all(
                "SELECT d.*, b.name AS branch, c.name AS company,
                        (SELECT COUNT(*) FROM device_commands c WHERE c.device_id = d.id AND c.status = 'pending') AS pending_cmds,
                        (SELECT COUNT(*) FROM device_users u WHERE u.device_id = d.id) AS people,
                        (SELECT MAX(punch_time) FROM attendance_logs a WHERE a.device_id = d.id) AS last_punch
                   FROM devices d LEFT JOIN branches b ON b.id = d.branch_id LEFT JOIN companies c ON c.id = b.company_id ORDER BY d.approved, d.name"
            ),
            'branches' => branch_list(),
            'serverHost' => parse_url(App::origin(), PHP_URL_HOST),
            'serverPort' => parse_url(App::origin(), PHP_URL_PORT) ?: (App::isHttps() ? 443 : 80),
            'toCheck' => count(\App\Services\PinLink::plan()['check']),
            'unlinked' => DB::one("SELECT COUNT(DISTINCT device_pin) AS pins, COUNT(*) AS punches FROM attendance_logs WHERE employee_id IS NULL AND source = 'device'"),
        ]);
    }

    public function store(): void
    {
        Auth::requirePermission('devices');
        $pull = input('mode') === 'pull';
        $sn = trim((string) input('serial_number', ''));
        $name = trim((string) input('name', ''));
        $conn = $pull ? $this->connectionInput('/devices') : [];
        if ($pull && $sn === '') {
            $sn = $this->ipSerial($conn['ip_address'], $conn['port']);
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $sn) || $name === '') {
            flash('error', __('Enter the serial number (letters and numbers) and a name.'));
            redirect('/devices');
        }
        if (DB::val('SELECT id FROM devices WHERE serial_number = ?', [$sn])) {
            flash('error', __('A terminal with this serial number already exists.'));
            redirect('/devices');
        }
        $id = DB::insert('devices', [
            'serial_number' => $sn,
            'name' => mb_substr($name, 0, 120),
            'location' => mb_substr((string) input('location', ''), 0, 120) ?: null,
            'branch_id' => $this->branchInput(),
            'mode' => $pull ? 'pull' : 'push',
            'approved' => 1,
            'att_since' => $pull ? today() : null,   // punches from before stay on the terminal unless asked for
        ] + $conn);
        if (!$pull) {
            DeviceService::syncAll($id);
            flash('success', __('Terminal added. Employees will be sent to it when it connects.'));
            redirect('/devices');
        }
        // An IP terminal gets the employees at the first download, only if nobody is on it yet (see DevicePull::run).

        $this->pullNow($this->find($id), null, __('Terminal added.') . ' ');
        redirect('/devices/' . $id);
    }

    public function show(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        view('devices/show', [
            'title' => $device['name'],
            'device' => $device,
            'serverHost' => parse_url(App::origin(), PHP_URL_HOST),
            'branches' => branch_list(),
            'commands' => DB::all('SELECT * FROM device_commands WHERE device_id = ? ORDER BY id DESC LIMIT 200', [$device['id']]),
            'punches' => DB::all(
                'SELECT a.*, e.first_name, e.last_name, e.code FROM attendance_logs a LEFT JOIN employees e ON e.id = a.employee_id
                  WHERE a.device_id = ? ORDER BY a.punch_time DESC LIMIT 50',
                [$device['id']]
            ),
            'people' => (int) DB::val('SELECT COUNT(*) FROM device_users WHERE device_id = ?', [$device['id']]),
            'technical' => $device['mode'] === 'pull' ? $this->technical($device) : '',
        ]);
    }

    /** Everything whoever supports the system needs to see why a terminal does not download, to copy in one go. */
    private function technical(array $d): string
    {
        $id = (int) $d['id'];
        $saved = DB::one("SELECT COUNT(*) AS n, COUNT(DISTINCT device_pin) AS pins, MIN(punch_time) AS first, MAX(punch_time) AS last FROM attendance_logs WHERE device_id = ?", [$id]);
        $removed = (int) DB::val("SELECT COUNT(*) FROM attendance_logs WHERE device_id IS NULL AND employee_id IS NULL AND source = 'device'");
        $top = DB::all('SELECT device_pin, COUNT(*) AS n FROM attendance_logs WHERE device_id = ? GROUP BY device_pin ORDER BY n DESC, device_pin LIMIT 8', [$id]);
        $mark = ZkClient::hexPunch((string) $d['att_mark']);
        return implode("\n", array_filter([
            'version ' . app_version() . ' · PHP ' . PHP_VERSION . ' ' . PHP_OS_FAMILY . (extension_loaded('sockets') ? '' : ' · no sockets extension'),
            "firmware {$d['firmware']} · {$d['push_version']} · setting {$d['transport']}" . ($d['attendance_only'] ? ' · attendance only' : ''),
            "read up to {$d['att_next']} of {$d['log_count']}" . ($d['att_gap_to'] !== null ? ", missing {$d['att_gap_from']} to {$d['att_gap_to']}" : ''),
            $d['att_mark'] ? "last punch read: {$d['att_mark']}" . ($mark ? " = {$mark['pin']}  {$mark['time']}" : '') : '',
            "saved {$saved['n']} punches, {$saved['pins']} numbers, {$saved['first']} to {$saved['last']}" . ($removed ? " · $removed unlinked from removed terminals" : ''),
            $top ? 'most punches: ' . implode(', ', array_map(static fn ($t) => "{$t['device_pin']} ({$t['n']})", $top)) : '',
            (string) $d['diagnosis'],
            'live punches ' . ($d['live_at'] ? "until {$d['live_at']}" : 'off') . ($d['live_info'] ? ", last {$d['live_info']}" : '') . ' · background task '
                . (DevicePull::workerActive() ? 'on' : 'off') . ' · from ' . ($d['att_since'] ?? 'the start'),
            $d['last_error'] ? "last error {$d['last_pull_at']}: {$d['last_error']}" : '',
        ]));
    }

    public function update(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        $name = (string) input('name', '');
        if ($name === '') {
            flash('error', __('Name is required.'));
        } else {
            $pull = input('mode', $device['mode']) === 'pull';
            DB::update('devices', [
                'name' => mb_substr($name, 0, 120),
                'location' => mb_substr((string) input('location', ''), 0, 120) ?: null,
                'branch_id' => $this->branchInput(),
                'mode' => $pull ? 'pull' : 'push',
                'attendance_only' => (int) ($pull && input('attendance_only')),
                'att_since' => $pull ? ($device['att_since'] ?? today()) : null,
            ] + ($pull ? $this->connectionInput('/devices/' . $id) : []), 'id = ?', [$device['id']]);
            flash('success', __('Terminal updated.'));
        }
        redirect('/devices/' . $id);
    }

    public function approve(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        DB::update('devices', ['approved' => 1], 'id = ?', [$device['id']]);
        $n = DeviceService::syncAll((int) $device['id']);
        flash('success', __('Terminal approved. :n employees queued for upload.', [':n' => $n]));
        redirect('/devices');
    }

    public function destroy(string $id): void
    {
        Auth::requirePermission('devices');
        DB::run('DELETE FROM devices WHERE id = ?', [(int) $id]);
        flash('success', __('Terminal removed. Its punches are kept.'));
        redirect('/devices');
    }

    public function command(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        $action = (string) input('action', '');
        if (!empty($device['attendance_only']) && !in_array($action, ['test', 'download', 'pull', 'clear_pending', 'start_over'], true)) {
            abort(400, __('Attendance only'));
        }
        if ($device['mode'] === 'pull') {
            $this->pullCommand($device, $action);
            back('/devices/' . $id);
        }
        switch ($action) {
            case 'sync':
                $n = DeviceService::syncAll((int) $device['id']);
                flash('success', __(':n employees queued for upload.', [':n' => $n]));
                break;
            case 'pull':
                $from = valid_date(input('from')) ? input('from') : today();
                DeviceService::queue((int) $device['id'], sprintf("DATA QUERY ATTLOG StartTime=%s 00:00:00\tEndTime=%s 23:59:59", $from, today()));
                DB::update('devices', ['attlog_stamp' => null], 'id = ?', [$device['id']]);
                flash('success', __('The terminal will re-send punches since :d.', [':d' => $from]));
                break;
            case 'info':
                DeviceService::queue((int) $device['id'], 'INFO');
                flash('success', __('Command queued.'));
                break;
            case 'reboot':
                DeviceService::queue((int) $device['id'], 'REBOOT');
                flash('success', __('Command queued.'));
                break;
            case 'clear_log':
                DeviceService::queue((int) $device['id'], 'CLEAR LOG');
                flash('success', __('Command queued.'));
                break;
            case 'clear_pending':
                DB::run("DELETE FROM device_commands WHERE device_id = ? AND status = 'pending'", [$device['id']]);
                flash('success', __('Pending commands cleared.'));
                break;
            default:
                flash('error', __('Unknown command.'));
        }
        back('/devices/' . $id);
    }

    /** Actions on an IP terminal run right away (queued commands that fail to reach it are retried by the scheduled job). */
    private function pullCommand(array $device, string $action): void
    {
        $id = (int) $device['id'];
        $from = null;
        switch ($action) {
            case 'test':
                set_time_limit(120);
                try {
                    $i = DevicePull::test($device);
                    if (!empty($i['partial'])) {
                        flash('warning', __('Connected after retry. Some model or clock details were unavailable. Check the download separately.'));
                    }
                    flash('success', __('Connected over :t. :model, serial :sn, :users users, :fp fingerprints, :logs punches stored. Terminal clock: :time.', [
                        ':t' => strtoupper($i['transport']), ':model' => $i['name'] ?: $i['platform'] ?: __('Terminal'), ':sn' => $i['serial'] ?: '—',
                        ':users' => $i['users'], ':fp' => $i['fingers'], ':logs' => $i['records'], ':time' => $i['time'] ?? '—',
                    ]));
                } catch (TerminalBusyException $e) {
                    flash('warning', __('Test deferred. Another operation is using this terminal. Refresh to check progress, then test again.'));
                } catch (\Throwable $e) {
                    flash('error', DevicePull::explain($e->getMessage(), $device));
                }
                return;
            case 'download':
                break;
            case 'pull':
                $from = valid_date(input('from')) ? (string) input('from') : today();
                break;
            case 'start_over':
                if (DevicePull::inProgress($device)) {
                    flash('warning', __('Another operation is using this terminal. No second download started. Refresh to check progress.'));
                    return;
                }
                $n = DevicePull::startOver($id);
                $this->pullNow($this->find($id), null, __(':n unlinked punches deleted.', [':n' => $n]) . ' ');
                return;
            case 'sync':
                DeviceService::syncAll($id);
                break;
            case 'reboot':
                DeviceService::queue($id, 'REBOOT');
                break;
            case 'clear_log':
                DeviceService::queue($id, 'CLEAR LOG');
                break;
            case 'clear_pending':
                DB::run("DELETE FROM device_commands WHERE device_id = ? AND status = 'pending'", [$id]);
                flash('success', __('Pending commands cleared.'));
                return;
            default:
                flash('error', __('Unknown command.'));
                return;
        }
        $this->pullNow($device, $from);
    }

    /** Files the terminal wrote to a USB drive (attlog.dat, user.dat): works when the network download does not. */
    public function usb(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        set_time_limit(600);
        $files = $_FILES['files'] ?? ['error' => []];
        foreach ((array) $files['error'] as $i => $code) {
            $error = \App\Services\DocumentService::uploadError((int) $code);
            $tmp = (string) ($files['tmp_name'][$i] ?? '');
            $label = (string) ($files['name'][$i] ?? '') . ': ';
            if ($error !== null || !is_uploaded_file($tmp)) {
                flash('error', ($code === UPLOAD_ERR_NO_FILE ? '' : $label) . ($error ?? __('The upload failed. Please try again.')));
                continue;
            }
            try {
                $r = DevicePull::importUsb((int) $device['id'], (string) file_get_contents($tmp));
                flash('success', $label . ($r['kind'] === 'people'
                    ? __(':n people read. Now link their numbers to your employees.', [':n' => $r['read']])
                    : __(':read punches in the file, :new of them new.', [':read' => number_format($r['read']), ':new' => number_format($r['new'])])));
            } catch (\RuntimeException $e) {
                flash('error', $label . $e->getMessage());
            }
        }
        redirect('/devices/' . $id);
    }

    private function pullNow(array $device, ?string $from, string $prefix = ''): void
    {
        set_time_limit(600);
        try {
            $r = DevicePull::run($device, $from);
            $msg = __(':new new punches downloaded (:read stored on the terminal).', [':new' => $r['new'], ':read' => $r['records']]);
            if ($r['done'] || $r['failed']) {
                $msg .= ' ' . __(':n commands done.', [':n' => $r['done']]);
            }
            if ($r['failed']) {
                $msg .= ' ' . __(':n failed.', [':n' => $r['failed']]);
            }
            if ($r['older']) {
                $msg .= ' ' . __('The latest punches are here; :n older ones follow by themselves in the next downloads.', [':n' => number_format($r['older'])]);
            }
            if ($r['held']) {
                $msg .= ' ' . __(':n employee changes were not sent: the terminal says that nobody is on it although it has punches, and writing to it could replace real people.', [':n' => $r['held']]);
            }
            if ($r['clock']) {
                $msg .= ' ' . __('The terminal clock was :time and has been set to the server time.', [':time' => $r['clock']]);
            }
            if ($r['uploaded']) {
                $msg .= ' ' . __(':n employees uploaded to it.', [':n' => $r['uploaded']]);
            }
            if ($r['people']) {
                $msg .= ' ' . __('The terminal already has :n people on it, so your employees were not uploaded to it. Link its numbers to your employees on "Link terminal numbers" first; to upload them anyway, click "Upload all employees".', [':n' => $r['people']]);
            }
            flash($r['failed'] ? 'error' : 'success', $prefix . $msg);
        } catch (\Throwable $e) {
            $busy = $e instanceof TerminalBusyException;
            $message = $busy
                ? __('Another operation is using this terminal. No second download started. Refresh to check progress.')
                : DevicePull::explain($e->getMessage(), $device);
            if (empty($device['attendance_only']) && DB::val("SELECT 1 FROM device_commands WHERE device_id = ? AND status = 'pending' LIMIT 1", [$device['id']])) {
                $message .= ' ' . __('Queued changes will be sent the next time it connects.');
            }
            flash($busy ? 'warning' : 'error', $prefix . $message);
        }
    }

    /** @return array{attendance_only:int,ip_address:string, port:int, comm_key:int, transport:string} */
    private function connectionInput(string $back): array
    {
        $ip = trim((string) input('ip_address', ''));
        $port = (int) input('port', 4370) ?: 4370;
        $key = trim((string) input('comm_key', '')) === '' ? 0 : (int) input('comm_key');
        if (!preg_match('/^[A-Za-z0-9.\-]{1,255}$/', $ip) || $port < 1 || $port > 65535 || $key < 0 || $key > 999999) {
            flash('error', __('Enter the terminal\'s IP address (or host name), port (usually 4370) and Comm Key (0 if none).'));
            redirect($back);
        }
        $transport = (string) input('transport', 'auto');
        return ['attendance_only' => (int) (bool) input('attendance_only'), 'ip_address' => $ip, 'port' => $port, 'comm_key' => $key, 'transport' => in_array($transport, ['tcp', 'udp'], true) ? $transport : 'auto'];
    }

    /** Temporary serial number for a terminal added by IP; replaced by the real one after the first connection. */
    private function ipSerial(string $ip, int $port): string
    {
        $base = 'IP-' . substr(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $ip), '-'), 0, 50) . ($port !== 4370 ? '-' . $port : '');
        $sn = $base;
        for ($i = 2; DB::val('SELECT id FROM devices WHERE serial_number = ?', [$sn]); $i++) {
            $sn = $base . '-' . $i;
        }
        return $sn;
    }

    private function branchInput(): ?int
    {
        $id = input_int('branch_id');
        return $id && DB::val('SELECT id FROM branches WHERE id = ?', [$id]) ? $id : null;
    }

    public function live(string $id): void
    {
        Auth::requirePermission('devices');
        Auth::requirePermission(...Auth::SEE_ATTENDANCE);
        $d = $this->find((int) $id);
        if (!$d['approved'] || $d['mode'] !== 'pull') {
            abort(400, __('This terminal sends its punches by itself.'));
        }
        session_write_close();
        // The page asks again at once, so a punch shows a second after it happens. PHP's own small server (development)
        // serves one page at a time: there it must not wait long.
        $wait = max(0, min(20, (int) input('wait', 0)));
        if (PHP_SAPI === 'cli-server' && !getenv('PHP_CLI_SERVER_WORKERS')) {
            $wait = min(2, $wait);
        }
        set_time_limit(300);
        $until = microtime(true) + $wait;
        // "after": the newest punch the page shows. All terminals together on the attendance page.
        $newest = static fn (): int => input('all')
            ? (int) DB::val('SELECT MAX(id) FROM attendance_logs')
            : (int) DB::val('SELECT MAX(id) FROM attendance_logs WHERE device_id = ?', [$id]);
        $after = input('after') !== null ? (int) input('after') : $newest();
        $error = null;
        // Where the background task runs, it is connected to the terminal and saves the punches: the page only looks.
        $worker = DevicePull::workerActive();
        $listening = $worker && DeviceLive::active($d);
        if ($worker && !$listening && !$d['last_error']) {
            json_response(['message' => __('Connecting to the terminal…'), 'newest' => $newest(), 'live' => false]);
        }
        if (!$worker) {
            if (DevicePull::inProgress($d)) {
                json_response(['message' => __('Terminal in use'), 'newest' => $newest(), 'live' => false]);
            }
            $live = DeviceLive::listen($d, $newest() > $after ? 0 : $wait);
            $error = $live->error;
            $listening = $error === null;
            if ($live->heard) {
                $until = 0;
            }
        }
        while ($error === null && $listening && $newest() <= $after && microtime(true) < $until) {
            usleep(700_000);   // somebody else is listening (the background task or another page) and saves the punches
        }
        $d = $this->find((int) $id);
        if ($error !== null || (!$listening && $d['last_error'])) {
            error_log('terminal ' . $d['name'] . ': ' . ($error ?? $d['last_error']));
            json_response(['message' => DevicePull::explain((string) ($error ?? $d['last_error']), $d), 'newest' => $newest(), 'live' => false], 502);
        }
        $last = DB::one("SELECT a.device_pin, a.punch_time, a.employee_id, e.first_name, e.last_name FROM attendance_logs a LEFT JOIN employees e ON e.id = a.employee_id
                          WHERE a.device_id = ? ORDER BY a.id DESC LIMIT 1", [$id]);
        json_response([
            'message' => __('Live: waiting for the next punch.') . ($last ? ' ' . __('Last one: :pin, :name, :time', [
                ':pin' => $last['device_pin'], ':name' => $last['employee_id'] ? full_name($last) : __('Not linked'), ':time' => fmt_stamp($last['punch_time'], true),
            ]) : ''),
            'newest' => $newest(),
            'live' => true,
        ]);
    }

    private function find(int $id): array
    {
        $d = DB::one('SELECT * FROM devices WHERE id = ?', [$id]);
        if (!$d) {
            abort(404, __('Terminal not found.'));
        }
        return $d;
    }
}
