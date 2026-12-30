<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\DB;
use App\Core\Settings;
use PDO;

/**
 * The backup, in plain PHP so that it works on Windows (XAMPP) with nothing to install:
 *
 *   <folder>/database/sama-2026-12-30-020000.sql.gz   the whole database, one file a day
 *   <folder>/files/…                                  the uploaded files, each copied once
 *
 * and the same again in a second place outside this computer. A copy is read back and checked before it counts.
 * Restoring first keeps a copy of what is there now.
 */
final class Backup
{
    private const NAME = '/^sama-(\d{4}-\d{2}-\d{2})-(\d{2})(\d{2})(\d{2})(-before-restore)?\.sql\.gz$/D';
    /** Old copies are deleted, but never the latest few. */
    private const KEEP_AT_LEAST = 5;
    /** Folders under "storage" that hold no uploaded files. */
    private const NOT_FILES = ['backups', 'logs', 'cache'];
    /** Bytes of rows written as one statement (XAMPP's MySQL takes 1 MB at once). */
    private const STATEMENT = 400_000;

    // ================================================================== where and when

    public static function storage(): string
    {
        return rtrim((string) (App::config('storage_path') ?: BASE_PATH . '/storage'), '/\\');
    }

    /** Outside the system's folder on Windows, so that it survives when XAMPP is removed: C:\sama-backup\hr. */
    public static function defaultFolder(): string
    {
        return PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:/', BASE_PATH)
            ? substr(BASE_PATH, 0, 2) . '\\sama-backup\\' . basename(BASE_PATH)
            : self::storage() . '/backups';
    }

    public static function folder(): string
    {
        return (string) Settings::get('backup_folder') ?: self::defaultFolder();
    }

    /**
     * A folder the admin typed, created and tried by writing to it.
     * @throws BackupException when it cannot be used
     */
    public static function checkFolder(string $folder): string
    {
        $folder = rtrim(trim($folder), '/\\');
        if (preg_match('/^[A-Za-z]:$/', $folder)) {
            $folder .= '\\sama-backup';   // "E:" alone: not loose files in the drive's root
        }
        if (!preg_match(PHP_OS_FAMILY === 'Windows' ? '~^([A-Za-z]:[/\\\\]|[/\\\\]{2}[^/\\\\])~' : '~^/~', $folder) || preg_match('~(^|[/\\\\])\.\.([/\\\\]|$)~', $folder)) {
            throw new BackupException('Write the whole path of the folder, e.g. E:\sama-backup or \\\\SERVER\backup.');
        }
        self::outside($folder);
        self::ready($folder);
        self::outside($folder);   // now that it exists: where it really is
        return $folder;
    }

    /** Never where a browser could download it, nor among the files it copies. */
    private static function outside(string $folder): void
    {
        foreach ([(string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), BASE_PATH, self::storage()] as $root) {
            if ($root !== '' && self::inside($folder, $root) && !self::inside($folder, self::storage() . '/backups')) {
                throw new BackupException('Choose a folder outside the system and the website: :folder is inside it.', [':folder' => $folder]);
            }
        }
    }

    private static function inside(string $path, string $root): bool
    {
        $clean = static function (string $p): string {
            $p = rtrim(str_replace('\\', '/', realpath($p) ?: $p), '/') . '/';
            return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($p) : $p;
        };
        return str_starts_with($clean($path), $clean($root));
    }

    /** Creates the folder when it is missing and writes a small file to be sure that it can. */
    private static function ready(string $folder): void
    {
        $test = $folder . '/database/.write-test-' . getmypid();
        if ((!is_dir("$folder/database") && !@mkdir("$folder/database", 0770, true) && !is_dir("$folder/database")) || @file_put_contents($test, 'ok') !== 2) {
            throw new BackupException('Cannot write to :folder. Is the drive connected, and may this computer write there?', [':folder' => $folder]);
        }
        @unlink($test);
    }

    /** The last moment at which a backup should have been made. */
    private static function lastSlot(int $now): int
    {
        $today = (int) strtotime(date('Y-m-d ', $now) . (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) Settings::get('backup_time')) ? Settings::get('backup_time') : '02:00'));
        return $today <= $now ? $today : (int) strtotime('-1 day', $today);
    }

    /** Checked on every page, so it only reads settings. After a failure it waits an hour. */
    public static function isDue(?int $now = null): bool
    {
        $now ??= time();
        return Settings::bool('backup_auto') && (int) Settings::get('backup_try_after', '0') <= $now && self::behind($now);
    }

    private static function behind(int $now): bool
    {
        return (self::last()['at'] ?? 0) < self::lastSlot($now);
    }

    /**
     * The daily backup, started by the first page after its time: beside the page on Windows, after the page elsewhere.
     * @param (\Closure(string $command): bool)|null $run for the tests
     */
    public static function startDue(?\Closure $run = null): void
    {
        Settings::set('backup_try_after', (string) (time() + 3600));
        if (($run || PHP_OS_FAMILY === 'Windows') && DevicePull::background('backup.php', '--due', $run)) {
            return;
        }
        self::runDue();
    }

    /** Nothing when somebody made one meanwhile. Errors are kept for the page and the admins' bell. */
    public static function runDue(): void
    {
        try {
            self::run(true);
        } catch (\Throwable $e) {
            error_log('Backup: ' . strtr($e->getMessage(), $e instanceof BackupException ? array_map('strval', $e->params) : []));
        }
    }

    // ================================================================== state

    /** @return array{at:int, file:string, size:int, rows:int, files:int, copy:?bool, copy_error:?array}|null the last good backup */
    public static function last(): ?array
    {
        $last = json_decode((string) Settings::get('backup_last', ''), true);
        return is_array($last) && isset($last['at']) ? $last + ['file' => '', 'size' => 0, 'rows' => 0, 'files' => 0, 'copy' => null, 'copy_error' => null] : null;
    }

    /** What the admin has to know: the last try failed, the second place was not reached, or no backup for days. */
    public static function problem(?int $now = null): ?string
    {
        $error = json_decode((string) Settings::get('backup_error', ''), true);
        if (is_array($error) && isset($error[0])) {
            return __((string) $error[0], (array) ($error[1] ?? []));
        }
        $last = self::last();
        if ($last !== null && is_array($last['copy_error'])) {
            return __((string) $last['copy_error'][0], (array) ($last['copy_error'][1] ?? []));
        }
        $days = $last === null ? 0 : intdiv(($now ?? time()) - $last['at'], 86400);
        return $days >= 3 ? __('The last backup is :n days old.', [':n' => $days]) : null;
    }

    /** @return list<array{name:string, at:int, size:int, before:bool}> the copies in the folder, newest first */
    public static function copies(?string $folder = null): array
    {
        $out = [];
        foreach (@scandir(($folder ?? self::folder()) . '/database') ?: [] as $name) {
            if (preg_match(self::NAME, $name, $m)) {
                $out[] = ['name' => $name, 'at' => (int) strtotime("$m[1] $m[2]:$m[3]:$m[4]"),
                    'size' => (int) @filesize(($folder ?? self::folder()) . '/database/' . $name), 'before' => isset($m[5])];
            }
        }
        usort($out, static fn ($a, $b) => [$b['at'], $b['name']] <=> [$a['at'], $a['name']]);
        return $out;
    }

    /** The full path of one of the copies, by its name. */
    public static function path(string $name): ?string
    {
        $path = self::folder() . '/database/' . $name;
        return preg_match(self::NAME, $name) && is_file($path) ? $path : null;
    }

    private static function lockName(): string
    {
        return 'sama_backup_' . substr(md5((string) (App::config('db')['name'] ?? '')), 0, 12);
    }

    // ================================================================== making one

    /**
     * Makes a backup now.
     * @return array{at:int, file:string, size:int, rows:int, files:int, copy:?bool, copy_error:?array}
     * @throws \Throwable the reason is also kept (problem()) and the admins get a notification
     */
    public static function run(bool $onlyIfDue = false): array
    {
        if (!DB::lock(self::lockName())) {
            throw new BackupException('A backup is running right now. Try again in a minute.');
        }
        @set_time_limit(0);
        try {
            Settings::flush();
            if ($onlyIfDue && !self::behind(time())) {
                return self::last() ?? [];
            }
            $folder = self::folder();
            $second = (string) Settings::get('backup_copy_to');
            $made = self::make($folder);
            $made['files'] = self::copyFiles(self::storage(), "$folder/files", self::NOT_FILES);
            self::clean($folder);
            $made += ['copy' => null, 'copy_error' => null];
            if ($second !== '') {
                try {
                    self::ready($second);
                    self::copyFile("$folder/database/{$made['file']}", "$second/database/{$made['file']}");
                    self::copyFiles(self::storage(), "$second/files", self::NOT_FILES);
                    self::explain($second);
                    self::clean($second);
                    $made['copy'] = true;
                } catch (\Throwable $e) {
                    $made['copy'] = false;
                    $made['copy_error'] = BackupException::keep($e);
                }
            }
            Settings::set('backup_last', (string) json_encode($made, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            Settings::set('backup_error', '');
            if ($made['copy'] === false) {
                self::tellAdmins();
            }
            return $made;
        } catch (\Throwable $e) {
            Settings::set('backup_error', (string) json_encode(BackupException::keep($e), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            self::tellAdmins();
            throw $e;
        } finally {
            DB::unlock(self::lockName());
        }
    }

    private static function tellAdmins(): void
    {
        Notifier::users(array_column(DB::all("SELECT id FROM users WHERE role = 'admin' AND active = 1"), 'id'), 'backup_problem', [], '/settings/backup');
    }

    /** The database into a new file of $folder. @return array{at:int, file:string, size:int, rows:int} */
    private static function make(string $folder, string $suffix = ''): array
    {
        self::ready($folder);
        self::explain($folder);
        $at = time();
        $name = date('\s\a\m\a-Y-m-d-His', $at) . "$suffix.sql.gz";
        $part = "$folder/database/$name.part";
        try {
            $rows = self::dump($part);
            self::check($part);
            if (!@rename($part, "$folder/database/$name")) {
                throw new BackupException('Cannot write to :folder. Is the drive connected, and may this computer write there?', [':folder' => $folder]);
            }
        } finally {
            if (is_file($part)) {
                @unlink($part);
            }
        }
        clearstatcache();
        return ['at' => $at, 'file' => $name, 'size' => (int) filesize("$folder/database/$name"), 'rows' => $rows];
    }

    /**
     * Every table as SQL, one statement a line (phpMyAdmin can import the file too), all of it as it was at one moment.
     * @return int rows
     */
    private static function dump(string $path): int
    {
        $pdo = DB::open();
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $gz = @gzopen($path, 'wb6');
        if (!$gz) {
            throw new BackupException('Cannot write to :folder. Is the drive connected, and may this computer write there?', [':folder' => dirname($path, 2)]);
        }
        $hash = hash_init('sha256');
        $write = static function (string $line, bool $last = false) use ($gz, $hash): void {
            if (!$last) {
                hash_update($hash, $line . "\n");
            }
            if (@gzwrite($gz, $line . "\n") !== strlen($line) + 1) {
                throw new BackupException('The backup could not be written: the disk is full or was disconnected.');
            }
        };
        $unbuffered = constant(defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? 'Pdo\Mysql::ATTR_USE_BUFFERED_QUERY' : 'PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        $total = 0;
        try {
            $write('-- Sama HR backup');
            $write('-- version: ' . (int) Settings::get('schema_version', '1'));
            $write('-- made: ' . date('Y-m-d H:i:s'));
            $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';");
            foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $name = '`' . str_replace('`', '``', (string) $table) . '`';
                $columns = $binary = [];
                foreach ($pdo->query("SHOW COLUMNS FROM $name")->fetchAll() as $c) {
                    if (!preg_match('/GENERATED|VIRTUAL|PERSISTENT/i', (string) $c['Extra'])) {
                        $binary[] = (bool) preg_match('/^(var)?binary|blob|^bit/i', (string) $c['Type']);
                        $columns[] = '`' . str_replace('`', '``', (string) $c['Field']) . '`';
                    }
                }
                $write("DROP TABLE IF EXISTS $name;");
                $write(str_replace(["\r", "\n"], ' ', (string) $pdo->query("SHOW CREATE TABLE $name")->fetch(PDO::FETCH_NUM)[1]) . ';');
                $into = "INSERT INTO $name (" . implode(',', $columns) . ') VALUES ';
                $pdo->setAttribute($unbuffered, false);
                $rows = $pdo->query('SELECT ' . implode(',', $columns) . " FROM $name", PDO::FETCH_NUM);
                $line = '';
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($row as $i => $v) {
                        $values[] = match (true) {
                            $v === null => 'NULL',
                            is_int($v) => (string) $v,
                            $binary[$i] => $v === '' ? "''" : '0x' . bin2hex((string) $v),
                            default => $pdo->quote((string) $v),
                        };
                    }
                    $row = '(' . implode(',', $values) . ')';
                    if ($line !== '' && strlen($line) + strlen($row) > self::STATEMENT) {
                        $write($into . $line . ';');
                        $line = '';
                    }
                    $line .= ($line === '' ? '' : ',') . $row;
                    $total++;
                }
                $rows->closeCursor();
                $pdo->setAttribute($unbuffered, true);
                if ($line !== '') {
                    $write($into . $line . ';');
                }
            }
            $write('SET FOREIGN_KEY_CHECKS = 1;');
            $write('-- complete: ' . hash_final($hash), true);
        } finally {
            $closed = gzclose($gz);
        }
        if (!$closed) {
            throw new BackupException('The backup could not be written: the disk is full or was disconnected.');
        }
        return $total;
    }

    /**
     * Reads a copy from start to end: whole and unchanged since it was made?
     * @return array{version:int, tables:list<string>, longest:int}
     * @throws BackupException
     */
    public static function check(string $path): array
    {
        $gz = @gzopen($path, 'rb');
        $hash = hash_init('sha256');
        $out = ['version' => 0, 'tables' => [], 'longest' => 0];
        $end = null;
        if ($gz) {
            for ($n = 0; ($line = gzgets($gz)) !== false; $n++) {
                if ($n === 0 && $line !== "-- Sama HR backup\n") {
                    break;
                }
                if (preg_match('/^-- complete: ([0-9a-f]{64})\n$/', $line, $m)) {
                    $end = $m[1];
                    break;
                }
                hash_update($hash, $line);
                $out['longest'] = max($out['longest'], strlen($line));
                if (preg_match('/^-- version: (\d+)$/', $line, $m)) {
                    $out['version'] = (int) $m[1];
                } elseif (preg_match('/^DROP TABLE IF EXISTS `(.+)`;$/', $line, $m)) {
                    $out['tables'][] = $m[1];
                }
            }
            gzclose($gz);
        }
        if ($end === null || !hash_equals($end, hash_final($hash))) {
            throw new BackupException('The copy :file is damaged or not finished. Use another one.', [':file' => basename($path)]);
        }
        return $out;
    }

    /** Copies the files that are missing or changed in $to. @return int how many files there are */
    private static function copyFiles(string $from, string $to, array $without = []): int
    {
        $n = 0;
        foreach (@scandir($from) ?: [] as $top) {
            if ($top[0] === '.' || in_array($top, $without, true) || !is_dir("$from/$top")) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$from/$top", \FilesystemIterator::SKIP_DOTS)) as $f) {
                $relative = $top . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen("$from/$top") + 1));
                if (!$f->isFile() || $f->getFilename()[0] === '.') {
                    continue;
                }
                $n++;
                $there = "$to/$relative";
                if (!is_file($there) || filesize($there) !== $f->getSize() || $f->getMTime() > filemtime($there) + 5) {
                    self::copyFile($f->getPathname(), $there);
                }
            }
        }
        return $n;
    }

    /** Under another name until it is complete, so that a cable pulled out leaves no half file that looks whole. */
    private static function copyFile(string $from, string $to): void
    {
        $dir = dirname($to);
        if ((!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) || !@copy($from, "$to.part") || @filesize("$to.part") !== filesize($from) || !@rename("$to.part", $to)) {
            @unlink("$to.part");
            throw new BackupException('The file :file could not be copied to :folder.', [':file' => basename($from), ':folder' => $dir]);
        }
        clearstatcache();
    }

    /** Deletes the copies older than the days to keep. */
    private static function clean(string $folder): void
    {
        $before = time() - max(1, Settings::int('backup_keep_days')) * 86400;
        foreach (array_slice(self::copies($folder), self::KEEP_AT_LEAST) as $c) {
            if ($c['at'] < $before) {
                @unlink("$folder/database/{$c['name']}");
            }
        }
    }

    /** A note in the folder for whoever finds it. */
    private static function explain(string $folder): void
    {
        @file_put_contents("$folder/README.txt", "\xEF\xBB\xBF" . str_replace("\n", "\r\n", <<<TXT
            Sama HR backup. Private: it holds salaries and employees' papers. Keep it in a safe place.
              database   the whole system, one file a day
              files      the uploaded files (employees' papers, medical reports, mission photos, messages)

            To restore: Settings > Backup in the system. On a new computer: install XAMPP and the system,
            then double-click scripts\\restore-backup.bat in the system's folder and give it this folder.

            نسخة احتياطية من سيستم الموارد البشرية. سرية: فيها المرتبات وورق الموظفين، فاحفظها في مكان أمين.
              database   السيستم كله، ملف لكل يوم
              files      الملفات المرفوعة (ورق الموظفين، التقارير الطبية، صور المأموريات، الرسائل)

            الاسترجاع: من الإعدادات > النسخ الاحتياطي. وعلى جهاز جديد: نزّل XAMPP والسيستم،
            وبعدين افتح scripts\\restore-backup.bat من فولدر السيستم واكتب له مكان الفولدر ده.

            TXT));
    }

    // ================================================================== restoring

    private static function flag(): string
    {
        return self::storage() . '/restoring.flag';
    }

    /** True while a copy is being put back: pages, terminals and the programs in the background wait. */
    public static function restoring(): bool
    {
        clearstatcache(true, self::flag());
        return is_file(self::flag()) && time() - (int) @filemtime(self::flag()) < 1800;
    }

    /**
     * Puts the database back as it was in $path, and the uploaded files that are missing. What is there now is kept in a copy
     * of its own first, and comes back by itself if the restore fails.
     *
     * @return array{before:?string, files:int} the copy of what was there, and how many files were put back
     */
    public static function restore(string $path): array
    {
        $info = self::check($path);
        if ($info['version'] > Installer::SCHEMA_VERSION) {
            throw new BackupException('This copy was made by a newer version of the system. Update the system first, then restore it.');
        }
        Installer::createDatabase();
        if (!DB::lock(self::lockName())) {
            throw new BackupException('A backup is running right now. Try again in a minute.');
        }
        @set_time_limit(0);
        ignore_user_abort(true);
        if (!is_dir(self::storage())) {
            @mkdir(self::storage(), 0770, true);
        }
        if (@file_put_contents(self::flag(), (string) time()) === false) {
            DB::unlock(self::lockName());
            throw new BackupException('Cannot write to :folder. Is the drive connected, and may this computer write there?', [':folder' => self::storage()]);
        }
        $pulls = false;
        try {
            for ($i = 0; $i < 25 && !($pulls = DevicePull::lock()); $i++) { // the program in the background lets go of the terminals
                sleep(1);
            }
            $now = Installer::isInstalled() ? Settings::all() : null;
            $before = $now === null ? null : self::make(self::folder(), '-before-restore')['file'];
            try {
                self::load($path, $info);
            } catch (\Throwable $e) {
                if ($before === null) {
                    throw $e;
                }
                try {
                    $safe = self::folder() . "/database/$before";
                    self::load($safe, self::check($safe));
                } catch (\Throwable $again) {
                    throw new BackupException('The restore stopped half way: :error. Run scripts\restore-backup.bat and choose :file, which holds everything as it was.',
                        [':error' => $again->getMessage(), ':file' => $before], $e);
                }
                throw new BackupException('The copy could not be restored: :error. The system is as it was.', [':error' => $e->getMessage()], $e);
            }
            Settings::flush();
            if (Installer::needsMigration()) {
                Installer::migrate();
            }
            self::settle($now);
            return ['before' => $before, 'files' => self::filesBack(dirname($path, 2) . '/files')];
        } finally {
            @unlink(self::flag());
            if ($pulls) {
                DevicePull::unlock();
            }
            DB::unlock(self::lockName());
        }
    }

    /** @param array{tables:list<string>, longest:int} $info */
    private static function load(string $path, array $info): void
    {
        $pdo = DB::open();
        if ($info['longest'] > (int) $pdo->query('SELECT @@max_allowed_packet')->fetchColumn() - 1024) {
            $pdo->exec('SET GLOBAL max_allowed_packet = ' . (int) (ceil($info['longest'] / 1048576) + 1) * 1048576);
            $pdo = DB::open(); // new connections use it
        }
        $pdo->exec('SET lock_wait_timeout = 60');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        // Tables that a newer version added are not in an older copy: they go too, and the update makes them again.
        preg_match_all('/^CREATE TABLE IF NOT EXISTS (\w+)/m', (string) file_get_contents(BASE_PATH . '/database/schema.sql'), $m);
        foreach (array_diff($m[1], $info['tables']) as $table) {
            $pdo->exec("DROP TABLE IF EXISTS `$table`");
        }
        $gz = gzopen($path, 'rb');
        try {
            for ($n = 1; ($line = gzgets($gz)) !== false; $n++) {
                if ($line[0] !== '-' && trim($line) !== '') {
                    $pdo->exec($line);
                }
                if ($n % 50 === 0) {
                    @touch(self::flag());
                }
            }
        } finally {
            gzclose($gz);
        }
    }

    /**
     * What was waiting to happen when the copy was made may have happened since: emails wait for HR instead of going out twice,
     * old orders to the terminals are dropped, and yesterday's attendance emails are not sent again.
     * @param array<string, string>|null $now the settings before the restore
     */
    private static function settle(?array $now): void
    {
        DB::run("UPDATE email_queue SET status = IF(kind IS NULL, 'discarded', 'held') WHERE status IN ('pending', 'sending')");
        DB::run("UPDATE device_commands SET status = 'failed', return_code = 'restored', completed_at = NOW() WHERE status IN ('pending', 'sent')");
        foreach ($now ?? [] as $key => $value) {
            if (str_starts_with($key, 'backup_') || (in_array($key, ['mail_day_late', 'mail_day_absent', 'attendance_mail_month'], true) && $value > (string) Settings::get($key))) {
                Settings::set($key, (string) $value);
            }
        }
    }

    /** Uploaded files that the system no longer has. */
    private static function filesBack(string $from): int
    {
        $n = 0;
        if (!is_dir($from)) {
            return 0;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $there = self::storage() . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
            if ($f->isFile() && !str_ends_with($there, '.part') && !is_file($there)) {
                self::copyFile($f->getPathname(), $there);
                $n++;
            }
        }
        return $n;
    }

    // ================================================================== everything in one file

    /** @return array<string, string> name in the ZIP => path: the newest copy and the uploaded files */
    public static function everything(): array
    {
        $folder = self::folder();
        $copies = self::copies($folder);
        $newest = array_values(array_filter($copies, static fn ($c) => !$c['before']))[0] ?? $copies[0] ?? null;
        if ($newest === null) {
            throw new BackupException('There is no copy yet. Make one first.');
        }
        $out = ['database/' . $newest['name'] => "$folder/database/{$newest['name']}"];
        if (is_file("$folder/README.txt")) {
            $out['README.txt'] = "$folder/README.txt";
        }
        if (is_dir("$folder/files")) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$folder/files", \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile() && !str_ends_with($f->getFilename(), '.part')) {
                    $out['files/' . str_replace('\\', '/', substr($f->getPathname(), strlen("$folder/files") + 1))] = $f->getPathname();
                }
            }
        }
        return $out;
    }
}
