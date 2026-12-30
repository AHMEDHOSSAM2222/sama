<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Just enough ZIP for Excel (.xlsx) files, in plain PHP with zlib, for servers where PHP's zip extension is off
 * (XAMPP for Windows ships with "extension=zip" commented out in php.ini).
 * Reads stored and deflated entries (what Excel, LibreOffice and Google Sheets write); writes deflated ones.
 */
final class Zip
{
    /** @var array<string,array{method:int,flags:int,crc:int,csize:int,usize:int,offset:int}> */
    private array $entries = [];

    private function __construct(private readonly string $data)
    {
    }

    /** Opens a ZIP file, or null when it is not one (ZIP64 files, which are 4 GB+, are not read). */
    public static function open(string $path): ?self
    {
        $data = @file_get_contents($path);
        if ($data === false || strlen($data) < 22) {
            return null;
        }
        $zip = new self($data);
        return $zip->readDirectory() ? $zip : null;
    }

    private function readDirectory(): bool
    {
        // The end record sits in the last 22 bytes, plus a comment of up to 64 KB
        $tail = substr($this->data, -min(strlen($this->data), 22 + 65535));
        $at = strrpos($tail, "PK\x05\x06");
        if ($at === false || strlen($tail) - $at < 22) {
            return false;
        }
        $end = unpack('vdisk/vcdDisk/vdiskEntries/ventries/Vsize/Voffset', substr($tail, $at + 4, 16));
        if ($end === false || $end['entries'] === 0xFFFF || $end['offset'] === 0xFFFFFFFF) {
            return false;
        }
        $pos = $end['offset'];
        for ($i = 0; $i < $end['entries']; $i++) {
            if (substr($this->data, $pos, 4) !== "PK\x01\x02" || strlen($this->data) < $pos + 46) {
                return false;
            }
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/vdisk/vinternal/Vexternal/Voffset', substr($this->data, $pos + 4, 42));
            $name = substr($this->data, $pos + 46, $h['nameLen']);
            $this->entries[$name] = [
                'method' => $h['method'], 'flags' => $h['flags'], 'crc' => $h['crc'],
                'csize' => $h['csize'], 'usize' => $h['usize'], 'offset' => $h['offset'],
            ];
            $pos += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
        }
        return true;
    }

    /** Like ZipArchive::getFromName(): the file's content, or false when it is missing, encrypted or damaged. */
    public function getFromName(string $name): string|false
    {
        $e = $this->entries[$name] ?? null;
        if ($e === null || ($e['flags'] & 1) || substr($this->data, $e['offset'], 4) !== "PK\x03\x04") {
            return false;
        }
        // Sizes come from the central directory: the local header may hold zeros when a data descriptor follows
        $local = unpack('vnameLen/vextraLen', substr($this->data, $e['offset'] + 26, 4));
        $raw = substr($this->data, $e['offset'] + 30 + $local['nameLen'] + $local['extraLen'], $e['csize']);
        $content = match ($e['method']) {
            0 => $raw,
            8 => @gzinflate($raw),
            default => false,
        };
        if ($content === false || strlen($content) !== $e['usize'] || crc32($content) !== $e['crc']) {
            return false;
        }
        return $content;
    }

    /** Nothing to release; here so the reader can stand in for ZipArchive. */
    public function close(): void
    {
    }

    /**
     * Sends a ZIP of files on the disk to the browser as it is read, so it may be larger than the memory. Not compressed:
     * they are pictures, PDFs and an already compressed database.
     *
     * @param array<string,string> $files name => path
     * @param (callable(string): void)|null $out where it goes (the tests)
     */
    public static function send(array $files, string $download, ?callable $out = null): void
    {
        $head = [];
        $total = 22;
        foreach ($files as $name => $path) {
            $size = (int) filesize($path);
            $head[$name] = [$size, (int) hexdec((string) hash_file('crc32b', $path)), getdate((int) filemtime($path))];
            $total += 30 + 46 + 2 * strlen((string) $name) + $size;
        }
        if ($total >= 0xFFFFFFFF || count($files) >= 0xFFFF) {
            throw new \LengthException('Too large for one ZIP file.');
        }
        if ($out === null) {
            header('Content-Type: application/zip');
            header('Content-Length: ' . $total);
            header('Content-Disposition: attachment; filename="' . $download . '"');
            header('Cache-Control: private, no-store');
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $out = static function (string $data): void {
                echo $data;
                flush();
            };
        }
        $offset = 0;
        $central = '';
        foreach ($head as $name => [$size, $crc, $d]) {
            $name = (string) $name;
            $same = pack('vvvvVVVvv', 0x0800, 0, ($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2),
                (max(0, $d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'], $crc, $size, $size, strlen($name), 0);
            $out(pack('Vv', 0x04034b50, 20) . $same . $name);
            $f = fopen($files[$name], 'rb');
            for ($left = $size; $left > 0 && ($part = fread($f, min($left, 262144))) !== false && $part !== ''; $left -= strlen($part)) {
                $out($part);
            }
            fclose($f);
            $central .= pack('Vvv', 0x02014b50, 20, 20) . $same . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
            $offset += 30 + strlen($name) + $size;
        }
        $out($central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), $offset, 0));
    }

    /**
     * A ZIP file holding the given files.
     *
     * @param array<string,string> $files name => content
     */
    public static function build(array $files): string
    {
        $now = getdate();
        $time = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
        $date = (max(0, $now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
        $utf8Names = 0x0800;
        $out = '';
        $central = '';
        foreach ($files as $name => $content) {
            $name = (string) $name;
            $deflated = gzdeflate($content, 6);
            [$method, $body] = $deflated !== false && strlen($deflated) < strlen($content) ? [8, $deflated] : [0, $content];
            $crc = crc32($content);
            $offset = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, $utf8Names, $method, $time, $date, $crc, strlen($body), strlen($content), strlen($name), 0)
                . $name . $body;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $utf8Names, $method, $time, $date, $crc, strlen($body), strlen($content), strlen($name), 0, 0, 0, 0, 0, $offset)
                . $name;
        }
        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }
}
