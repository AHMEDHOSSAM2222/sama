<?php
declare(strict_types=1);

// Sends queued email notifications and retries failed ones, and the attendance emails when due
// (yesterday's lateness and absence from 08:00; last month's summary on the 1st).
// Schedule it every few minutes:
//   Linux cron:        */5 * * * *  php /var/www/sama/scripts/send-emails.php
//   Windows (XAMPP):   Task Scheduler → C:\xampp\php\php.exe C:\xampp\htdocs\sama\scripts\send-emails.php

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

App\Core\Settings::applyTimezone();
if (App\Services\Installer::needsMigration()) {
    App\Services\Installer::migrate();
}
$due = App\Services\AttendanceMail::runDue();
if ($due['day'] !== null || $due['month'] !== null) {
    echo date('Y-m-d H:i:s') . " attendance: {$due['late']} late and {$due['absent']} absent on " . ($due['day'] ?? '-')
        . ", {$due['summaries']} summaries for " . ($due['month'] ?? '-') . "\n";
}
$result = App\Services\Mailer::processQueue(200);
echo date('Y-m-d H:i:s') . " sent {$result['sent']}, failed {$result['failed']}\n";
exit($result['failed'] > 0 ? 1 : 0);
