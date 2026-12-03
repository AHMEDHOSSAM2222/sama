<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require BASE_PATH . '/app/helpers.php';

$configFile = is_file(BASE_PATH . '/config/config.php')
    ? BASE_PATH . '/config/config.php'
    : BASE_PATH . '/config/config.example.php';
App\Core\App::$config = require $configFile;
if ((string) getenv('STORAGE_PATH') !== '') { // also for a config.php copied before this setting existed
    App\Core\App::$config['storage_path'] = (string) getenv('STORAGE_PATH');
}

// Until settings are loaded from the database.
date_default_timezone_set('Africa/Cairo');
