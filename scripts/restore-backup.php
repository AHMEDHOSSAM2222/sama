<?php
declare(strict_types=1);

// Puts a backup back, also on a new computer. On Windows: double-click scripts\restore-backup.bat.
//   php scripts/restore-backup.php [the backup's folder, or one of its .sql.gz files] [--yes]

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Settings;
use App\Services\Backup;
use App\Services\BackupException;

$ask = static function (string $question): string {
    echo $question;
    return trim((string) fgets(STDIN), " \t\r\n\"'");
};
$stop = static function (string $why): never {
    fwrite(STDERR, "\n$why\n");
    exit(1);
};
$yes = in_array('--yes', $argv, true);
$path = (string) (array_values(array_filter(array_slice($argv, 1), static fn ($a) => $a !== '--yes'))[0] ?? '');
try {
    Settings::applyTimezone();
} catch (Throwable) { // a new computer: no database yet
}
if ($path === '') {
    $usual = Backup::folder();
    $path = $ask("Folder of the backup (Enter = $usual): ") ?: $usual;
}
$path = rtrim($path, '/\\');
if (is_dir($path)) {
    $copies = Backup::copies(is_dir("$path/database") ? $path : dirname($path)) ?: $stop("No backup was found in $path");
    $folder = is_dir("$path/database") ? $path : dirname($path);
    foreach (array_slice($copies, 0, 40) as $i => $c) {
        printf("%3d  %s  %6.1f MB%s\n", $i + 1, date('Y-m-d  h:i a', $c['at']), $c['size'] / 1048576, $c['before'] ? '  (made before a restore)' : '');
    }
    $usual = (array_search(false, array_column($copies, 'before'), true) ?: 0) + 1; // the newest daily one
    $n = $yes ? $usual : (int) ($ask("Number of the copy to restore (Enter = $usual): ") ?: $usual);
    $path = isset($copies[$n - 1]) ? "$folder/database/{$copies[$n - 1]['name']}" : $stop('There is no such number.');
}
if (!is_file($path)) {
    $stop("Not found: $path");
}
if (!$yes) {
    echo "\nThe system goes back to: " . basename($path) . "\nEverything entered after it is replaced (a copy of what is there now is kept first).\n";
    if ($ask('Write YES to go on: ') !== 'YES') {
        $stop('Nothing was changed.');
    }
}
echo "Restoring, please wait ...\n";
try {
    $r = Backup::restore($path);
} catch (Throwable $e) {
    $stop('ERROR: ' . BackupException::text($e));
}
echo "\nDone. Uploaded files put back: {$r['files']}\n" . ($r['before'] !== null ? "What was there before is in: {$r['before']}\n" : '')
    . "Open the system in the browser and sign in with a username and password of that day.\n";
