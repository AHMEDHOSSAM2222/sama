<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Settings;
use App\Services\Backup;
use App\Services\BackupException;
use App\Services\Zip;

/** Settings → Backup: only the admin, because a copy holds everything (salaries, employees' papers). */
final class BackupController
{
    public function index(): void
    {
        Auth::requireRole('admin');
        $typed = $_SESSION['backup_typed'] ?? null; // not saved: shown again with the reason
        unset($_SESSION['backup_typed']);
        view('settings/backup', [
            'title' => __('Backup'),
            'last' => Backup::last(),
            'problem' => Backup::problem(),
            'folder' => Backup::folder(),
            'copies' => Backup::copies(),
            's' => ($typed ?? []) + ['backup_folder' => Backup::folder()] + Settings::all(),
        ]);
    }

    public function save(): void
    {
        Auth::requireRole('admin');
        $in = ['backup_auto' => input('backup_auto') ? '1' : '0', 'backup_time' => (string) input('backup_time', ''), 'backup_keep_days' => (string) input('backup_keep_days', ''),
            'backup_folder' => (string) input('backup_folder', ''), 'backup_copy_to' => (string) input('backup_copy_to', '')];
        try {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $in['backup_time']) || !ctype_digit($in['backup_keep_days']) || (int) $in['backup_keep_days'] < 7 || (int) $in['backup_keep_days'] > 3650) {
                throw new BackupException('Write the time, and keep the copies for 7 days or more.');
            }
            $save = $in;
            $save['backup_folder'] = $in['backup_folder'] === '' || $in['backup_folder'] === Backup::defaultFolder() ? '' : Backup::checkFolder($in['backup_folder']);
            $save['backup_copy_to'] = $in['backup_copy_to'] === '' ? '' : Backup::checkFolder($in['backup_copy_to']);
            if ($save['backup_copy_to'] !== '' && realpath($save['backup_copy_to']) === realpath($save['backup_folder'] ?: Backup::defaultFolder())) {
                throw new BackupException('The second place is the same folder. Choose one on another drive or another computer.');
            }
        } catch (BackupException $e) {
            $_SESSION['backup_typed'] = $in;
            flash('error', BackupException::text($e));
            redirect('/settings/backup');
        }
        foreach ($save as $key => $value) {
            Settings::set($key, $value);
        }
        flash('success', __('Settings saved.'));
        redirect('/settings/backup');
    }

    public function run(): void
    {
        Auth::requireRole('admin');
        session_write_close();   // other pages of this browser go on meanwhile
        try {
            $made = Backup::run();
            $message = ['success', __('Backup made: :file', [':file' => $made['file']])];
            if ($made['copy'] === false) {
                $message = ['error', __('The backup was made on this computer, but not in the second place: :error', [':error' => __(...$made['copy_error'])])];
            }
        } catch (\Throwable $e) {
            error_log((string) $e);
            $message = ['error', BackupException::text($e)];
        }
        @session_start();
        flash(...$message);
        redirect('/settings/backup');
    }

    public function download(string $name): void
    {
        Auth::requireRole('admin');
        $path = Backup::path($name) ?? throw new HttpException(404, __('Page not found'));
        session_write_close();
        send_file($path, 'application/gzip', $name, true);
    }

    /** The newest copy and all the uploaded files in one ZIP, e.g. for a USB drive. */
    public function everything(): void
    {
        Auth::requireRole('admin');
        try {
            $files = Backup::everything();
            session_write_close();
            @set_time_limit(0);
            Zip::send($files, 'sama-backup-' . date('Y-m-d') . '.zip');
        } catch (\DomainException | BackupException $e) {
            @session_start();
            flash('error', $e instanceof BackupException ? BackupException::text($e) : $e->getMessage());
            redirect('/settings/backup');
        } catch (\LengthException) {
            @session_start();
            flash('error', __('The files are too large for one ZIP. Copy the folder itself: :folder', [':folder' => Backup::folder()]));
            redirect('/settings/backup');
        }
        exit;
    }

    public function restore(string $name): void
    {
        $user = Auth::requireRole('admin');
        $path = Backup::path($name) ?? throw new HttpException(404, __('Page not found'));
        if (!password_verify((string) ($_POST['password'] ?? ''), (string) DB::val('SELECT password_hash FROM users WHERE id = ?', [$user['id']]))) {
            flash('error', __('The password is not right. Nothing was changed.'));
            redirect('/settings/backup');
        }
        session_write_close();
        try {
            $r = Backup::restore($path);
            $message = ['success', __('The system is back to :file. What was there before is kept in :before.', [':file' => $name, ':before' => (string) $r['before']])
                . ($r['files'] ? ' ' . __('Uploaded files put back: :n', [':n' => $r['files']]) : '')];
        } catch (\Throwable $e) {
            error_log((string) $e);
            $message = ['error', BackupException::text($e)];
        }
        @session_start();
        flash(...$message);
        redirect('/settings/backup');
    }
}
