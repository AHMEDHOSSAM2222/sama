<?php
declare(strict_types=1);

namespace App\Core;

final class Lang
{
    public const SUPPORTED = ['en' => 'English', 'ar' => 'العربية'];

    /** @var array<string,string>|null */
    private static ?array $strings = null;

    public static function current(): string
    {
        $lang = $_SESSION['lang'] ?? $_COOKIE['lang'] ?? 'en';
        return isset(self::SUPPORTED[$lang]) ? $lang : 'en';
    }

    public static function dir(): string
    {
        return self::current() === 'ar' ? 'rtl' : 'ltr';
    }

    public static function translate(string $text, array $replace = []): string
    {
        if (self::$strings === null) {
            $file = BASE_PATH . '/lang/' . self::current() . '.php';
            self::$strings = self::current() !== 'en' && is_file($file) ? require $file : [];
        }
        $out = self::$strings[$text] ?? $text;
        return $replace ? strtr($out, array_map('strval', $replace)) : $out;
    }

    public static function reset(): void
    {
        self::$strings = null;
    }
}
