<?php
declare(strict_types=1);

namespace App\Services;

/** Minimal CBOR (RFC 8949) decoder — enough for WebAuthn attestation objects and COSE keys. */
final class Cbor
{
    public static function decode(string $data): mixed
    {
        $offset = 0;
        return self::decodeItem($data, $offset);
    }

    /** Decodes one item starting at $offset and advances $offset past it. */
    public static function decodeItem(string $data, int &$offset): mixed
    {
        $ib = self::byte($data, $offset);
        $major = $ib >> 5;
        $info = $ib & 0x1f;

        if ($major === 7) {
            return match (true) {
                $info === 20 => false,
                $info === 21 => true,
                $info === 22, $info === 23 => null,
                $info === 25 => self::halfFloat(self::take($data, $offset, 2)),
                $info === 26 => unpack('G', self::take($data, $offset, 4))[1],
                $info === 27 => unpack('E', self::take($data, $offset, 8))[1],
                $info < 20 => $info,
                default => throw new \RuntimeException('CBOR: unsupported simple value'),
            };
        }

        $length = self::length($data, $offset, $info);

        switch ($major) {
            case 0:
                return $length;
            case 1:
                return -1 - $length;
            case 2: // byte string
            case 3: // text string
                return self::take($data, $offset, $length);
            case 4:
                $items = [];
                for ($i = 0; $i < $length; $i++) {
                    $items[] = self::decodeItem($data, $offset);
                }
                return $items;
            case 5:
                $map = [];
                for ($i = 0; $i < $length; $i++) {
                    $key = self::decodeItem($data, $offset);
                    if (!is_int($key) && !is_string($key)) {
                        throw new \RuntimeException('CBOR: unsupported map key type');
                    }
                    $map[$key] = self::decodeItem($data, $offset);
                }
                return $map;
            case 6: // tag — ignore it and return the tagged value
                return self::decodeItem($data, $offset);
        }
        throw new \RuntimeException('CBOR: unknown major type');
    }

    private static function length(string $data, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        return match ($info) {
            24 => self::byte($data, $offset),
            25 => unpack('n', self::take($data, $offset, 2))[1],
            26 => unpack('N', self::take($data, $offset, 4))[1],
            27 => unpack('J', self::take($data, $offset, 8))[1],
            default => throw new \RuntimeException('CBOR: indefinite or reserved length not supported'),
        };
    }

    private static function byte(string $data, int &$offset): int
    {
        if ($offset >= strlen($data)) {
            throw new \RuntimeException('CBOR: unexpected end of data');
        }
        return ord($data[$offset++]);
    }

    private static function take(string $data, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > strlen($data)) {
            throw new \RuntimeException('CBOR: unexpected end of data');
        }
        $out = substr($data, $offset, $length);
        $offset += $length;
        return $out;
    }

    private static function halfFloat(string $bytes): float
    {
        $half = unpack('n', $bytes)[1];
        $exp = ($half >> 10) & 0x1f;
        $mant = $half & 0x3ff;
        $val = match (true) {
            $exp === 0 => $mant * 2 ** -24,
            $exp === 31 => $mant === 0 ? INF : NAN,
            default => ($mant + 1024) * 2 ** ($exp - 25),
        };
        return ($half & 0x8000) ? -$val : $val;
    }
}
