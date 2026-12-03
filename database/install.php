<?php
declare(strict_types=1);

/**
 * Creates the database tables, default settings and the first admin account.
 *
 *   php database/install.php --admin=admin --password=secret123 [--company="My Co"] [--weekend=5,6]
 *
 * You can also skip this script: open the site in the browser and the setup page does the same.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\DB;
use App\Services\Installer;

$opts = getopt('', ['admin::', 'password::', 'company::', 'weekend::']);
$admin = $opts['admin'] ?? 'admin';
$password = $opts['password'] ?? null;
$company = $opts['company'] ?? 'Sama Alwasl';
$weekend = $opts['weekend'] ?? '5,6';

echo "Creating tables…\n";
Installer::createSchema();
Installer::migrate();
Installer::seedDefaults($company, $weekend);

if ((int) DB::val('SELECT COUNT(*) FROM users') === 0) {
    $generated = $password === null;
    $password ??= substr(base64url_encode(random_bytes(9)), 0, 12);
    if (strlen($password) < 8) {
        fwrite(STDERR, "Password must be at least 8 characters.\n");
        exit(1);
    }
    Installer::createAdmin($admin, $password);
    echo "Admin account created: $admin" . ($generated ? " / $password  (change it after signing in)" : '') . "\n";
} else {
    echo "Users already exist — admin account not changed.\n";
}
echo "Done.\n";
