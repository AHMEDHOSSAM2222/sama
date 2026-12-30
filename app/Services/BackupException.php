<?php
declare(strict_types=1);

namespace App\Services;

/** Why a backup or a restore did not work: an English text (translated where it is shown) and its values. */
final class BackupException extends \RuntimeException
{
    /** @param array<string, string|int> $params */
    public function __construct(string $text, public readonly array $params = [], ?\Throwable $previous = null)
    {
        parent::__construct($text, 0, $previous);
    }

    /** Any error in the form that is kept: [text, values]. @return array{0:string, 1:array<string, string|int>} */
    public static function keep(\Throwable $e): array
    {
        return $e instanceof self ? [$e->getMessage(), $e->params] : [':error', [':error' => mb_substr($e->getMessage(), 0, 400)]];
    }

    public static function text(\Throwable $e): string
    {
        return __(...self::keep($e));
    }
}
