<?php
declare(strict_types=1);

// Makes a backup of the database and the uploaded files (Settings → Backup). The system starts it by itself once a day;
// --due: only when today's was not made yet.

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Settings;
use App\Services\Backup;
use App\Services\BackupException;

if (Backup::restoring()) {
    exit(0);
}
Settings::applyTimezone();
if (in_array('--due', $argv, true)) {
    Backup::runDue();
    exit(0);
}
try {
    $b = Backup::run();
    echo date('Y-m-d H:i:s') . " {$b['file']}: {$b['rows']} rows, " . round($b['size'] / 1048576, 1) . " MB, {$b['files']} uploaded files, in " . Backup::folder() . "\n";
    if ($b['copy'] === false) {
        fwrite(STDERR, __(...$b['copy_error']) . "\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, BackupException::text($e) . "\n");
    exit(1);
}
