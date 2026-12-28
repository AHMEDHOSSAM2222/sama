<?php
declare(strict_types=1);

namespace App\Core;

final class Lang
{
    public const SUPPORTED = ['en' => 'English', 'ar' => 'العربية'];

    /** @var array<string,string>|null */
    private static ?array $strings = null;

    /** @var array<string, array<string,string>>|null what the admin changed (Settings → Names and texts): language → original key → text */
    private static ?array $custom = null;

    private static ?string $forced = null;

    public static function current(): string
    {
        if (self::$forced !== null) {
            return self::$forced;
        }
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
            self::$strings = array_replace(self::current() !== 'en' && is_file($file) ? require $file : [], self::custom(self::current()));
        }
        $out = self::$strings[$text] ?? $text;
        return $replace ? strtr($out, array_map('strval', $replace)) : $out;
    }

    /** @return array<string,string> */
    public static function custom(string $lang): array
    {
        if (self::$custom === null) {
            self::$custom = [];
            try {
                foreach (DB::all('SELECT lang, source, value FROM custom_texts') as $t) {
                    self::$custom[$t['lang']][$t['source']] = $t['value'];
                }
            } catch (\PDOException) { // not installed yet, or the database is down: the original texts
            }
        }
        return self::$custom[$lang] ?? [];
    }

    /**
     * Runs $fn with another language (e.g. to write emails in the company's language).
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function using(string $lang, callable $fn): mixed
    {
        [$prevLang, $prevStrings] = [self::$forced, self::$strings];
        self::$forced = isset(self::SUPPORTED[$lang]) ? $lang : 'en';
        self::$strings = null;
        try {
            return $fn();
        } finally {
            self::$forced = $prevLang;
            self::$strings = $prevStrings;
        }
    }

    public static function reset(): void
    {
        self::$strings = self::$custom = null;
    }
}
