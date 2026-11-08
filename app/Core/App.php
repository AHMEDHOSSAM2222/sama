<?php
declare(strict_types=1);

namespace App\Core;

final class App
{
    /** @var array<string,mixed> */
    public static array $config = [];

    public static function config(string $key, mixed $default = null): mixed
    {
        $value = self::$config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    /** Base path when the app is served from a sub-folder (e.g. http://localhost/sama/public). */
    public static function basePath(): string
    {
        static $base = null;
        if ($base === null) {
            $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
            $base = rtrim(str_replace('/index.php', '', $script), '/');
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            // Project root used as web root: /sama/... is rewritten to /sama/public/...
            if ($base !== '' && !str_starts_with($uri, $base) && str_ends_with($base, '/public')) {
                $base = substr($base, 0, -7);
            }
            if (PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli') {
                $base = '';
            }
        }
        return $base;
    }

    public static function origin(): string
    {
        $url = (string) self::config('app_url', '');
        if ($url !== '') {
            $p = parse_url($url);
            return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (self::config('trust_proxy') && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function rpId(): string
    {
        return (string) parse_url(self::origin(), PHP_URL_HOST);
    }

    public static function isHttps(): bool
    {
        return str_starts_with(self::origin(), 'https://');
    }

    public static function clientIp(): string
    {
        if (self::config('trust_proxy') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}
