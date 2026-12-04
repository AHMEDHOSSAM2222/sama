<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Services\DeviceService;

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
                        (SELECT MAX(punch_time) FROM attendance_logs a WHERE a.device_id = d.id) AS last_punch
                   FROM devices d LEFT JOIN branches b ON b.id = d.branch_id LEFT JOIN companies c ON c.id = b.company_id ORDER BY d.approved, d.name"
            ),
            'branches' => branch_list(),
            'serverHost' => parse_url(App::origin(), PHP_URL_HOST),
            'serverPort' => parse_url(App::origin(), PHP_URL_PORT) ?: (App::isHttps() ? 443 : 80),
        ]);
    }

    public function store(): void
    {
        Auth::requirePermission('devices');
        $sn = (string) input('serial_number', '');
        $name = (string) input('name', '');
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
            'approved' => 1,
        ]);
        DeviceService::syncAll($id);
        flash('success', __('Terminal added. Employees will be sent to it when it connects.'));
        redirect('/devices');
    }

    public function show(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        view('devices/show', [
            'title' => $device['name'],
            'device' => $device,
            'branches' => branch_list(),
            'commands' => DB::all('SELECT * FROM device_commands WHERE device_id = ? ORDER BY id DESC LIMIT 200', [$device['id']]),
            'punches' => DB::all(
                'SELECT a.*, e.first_name, e.last_name, e.code FROM attendance_logs a LEFT JOIN employees e ON e.id = a.employee_id
                  WHERE a.device_id = ? ORDER BY a.punch_time DESC LIMIT 50',
                [$device['id']]
            ),
        ]);
    }

    public function update(string $id): void
    {
        Auth::requirePermission('devices');
        $device = $this->find((int) $id);
        $name = (string) input('name', '');
        if ($name === '') {
            flash('error', __('Name is required.'));
        } else {
            DB::update('devices', [
                'name' => mb_substr($name, 0, 120),
                'location' => mb_substr((string) input('location', ''), 0, 120) ?: null,
                'branch_id' => $this->branchInput(),
            ], 'id = ?', [$device['id']]);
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
        switch ($action) {
            case 'sync':
                $n = DeviceService::syncAll((int) $device['id']);
                flash('success', __(':n employees queued for upload.', [':n' => $n]));
                break;
            case 'pull':
                $from = valid_date(input('from')) ? input('from') : add_days(today(), -30);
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

    private function branchInput(): ?int
    {
        $id = input_int('branch_id');
        return $id && DB::val('SELECT id FROM branches WHERE id = ?', [$id]) ? $id : null;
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
