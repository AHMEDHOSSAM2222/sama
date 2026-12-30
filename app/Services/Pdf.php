<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Writes PDF files in plain PHP: text in the system's own font, Latin and Arabic (letters joined, right-to-left beside numbers
 * and Latin words), filled boxes, lines and a PNG picture. ReportFile lays the reports out with it.
 *
 * Places are in points (72 to the inch) from the top of the page and from the side where reading starts: the left in English,
 * the right in Arabic. So a page is laid out once for both.
 */
final class Pdf
{
    public const A4 = [595.28, 841.89];

    public readonly float $w;
    public readonly float $h;

    /** @var array<string, mixed> app/fonts/glyphs.php */
    private static array $font = [];

    /** @var array<string, array{0:string, 1:int}> glyphs of a line as they are drawn (hex), and their width in 1/1000 */
    private array $lines = [];
    /** @var array{0:array<int, true>, 1:array<int, true>} glyphs used: regular, bold */
    private array $used = [[], []];
    /** @var list<string> finished pages, compressed */
    private array $pages = [];
    private ?string $page = null;
    /** @var array{w:int, h:int, rgb:string, alpha:?string}|null */
    private ?array $picture = null;

    public function __construct(private readonly bool $rtl, bool $landscape = false)
    {
        [$this->w, $this->h] = $landscape ? [self::A4[1], self::A4[0]] : self::A4;
        self::$font = self::$font ?: require BASE_PATH . '/app/fonts/glyphs.php';
    }

    // ================================================================== drawing

    public function addPage(): void
    {
        $this->closePage();
        $this->page = '';
    }

    private function closePage(): void
    {
        if ($this->page !== null) {
            $this->pages[] = (string) gzcompress($this->page, 6);
            $this->page = null;
        }
    }

    public function pageCount(): int
    {
        return count($this->pages) + ($this->page === null ? 0 : 1);
    }

    /** One line; $y is the top of the line. $align: start, center or end of $width. */
    public function text(float $x, float $y, string $text, float $size, bool $bold = false, string $color = '161512', string $align = 'start', float $width = 0, ?bool $rtl = null): void
    {
        $line = $this->line($text, $bold, $rtl);
        if ($line[0] === '') {
            return;
        }
        $w = $line[1] * $size / 1000;
        $x += match ($align) { 'end' => $width - $w, 'center' => ($width - $w) / 2, default => 0 };
        $left = $this->rtl ? $this->w - $x - $w : $x;
        $this->page .= sprintf("%s BT /F%d %s Tf %s %s Td <%s> Tj ET\n", self::rgb($color) . ' rg', $bold ? 2 : 1, self::n($size), self::n($left),
            self::n($this->h - $y - self::$font['regular']['ascent'] * $size / 1000), $line[0]);
    }

    public function box(float $x, float $y, float $w, float $h, string $color): void
    {
        $this->page .= sprintf("%s rg %s %s %s %s re f\n", self::rgb($color), self::n($this->rtl ? $this->w - $x - $w : $x), self::n($this->h - $y - $h), self::n($w), self::n($h));
    }

    /** The PNG given to usePicture(). */
    public function picture(float $x, float $y, float $h): void
    {
        if ($this->picture === null) {
            return;
        }
        $w = $this->pictureWidth($h);
        $this->page .= sprintf("q %s 0 0 %s %s %s cm /Im1 Do Q\n", self::n($w), self::n($h), self::n($this->rtl ? $this->w - $x - $w : $x), self::n($this->h - $y - $h));
    }

    public function usePicture(string $png): bool
    {
        $this->picture = self::png($png);
        return $this->picture !== null;
    }

    public function pictureWidth(float $h): float
    {
        return $this->picture === null ? 0 : $h * $this->picture['w'] / $this->picture['h'];
    }

    /** The height of a line of text. */
    public static function lineHeight(float $size): float
    {
        return $size * 1.32;
    }

    // ================================================================== measuring

    public function width(string $text, float $size, bool $bold = false): float
    {
        return $this->line($text, $bold)[1] * $size / 1000;
    }

    /**
     * The text in lines that fit $width. A word that is too long alone is cut.
     * @return list<string>
     */
    public function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $text = trim((string) preg_replace('/[^\S\n]+/u', ' ', str_replace("\r", '', $text)));
        $out = [];
        foreach (explode("\n", $text) as $part) {
            if ($this->width($part, $size, $bold) <= $width) {
                $out[] = $part;
                continue;
            }
            $space = $this->width(' ', $size, $bold);
            $line = '';
            $used = 0.0;
            foreach (explode(' ', $part) as $word) {
                $w = $this->width($word, $size, $bold);
                if ($line !== '' && $used + $space + $w > $width) {
                    $out[] = $line;
                    $line = '';
                    $used = 0.0;
                }
                while ($w > $width && mb_strlen($word) > 1) {
                    for ($n = mb_strlen($word) - 1; $n > 1 && $this->width(mb_substr($word, 0, $n), $size, $bold) > $width; $n--);
                    $out[] = mb_substr($word, 0, $n);
                    $word = mb_substr($word, $n);
                    $w = $this->width($word, $size, $bold);
                }
                $used += ($line === '' ? 0 : $space) + $w;
                $line .= ($line === '' ? '' : ' ') . $word;
            }
            $out[] = $line;
        }
        return $out;
    }

    /** Is the text read from the right? As its first letter; numbers alone are not. */
    public static function readsRight(string $text): bool
    {
        return preg_match('/^[^\p{L}]*[\x{0600}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFC}]/u', $text) === 1
            && preg_match('/\p{L}/u', $text, $m) === 1 && preg_match('/\p{Arabic}/u', $m[0]) === 1;
    }

    // ================================================================== letters into glyphs

    /** @return array{0:string, 1:int} */
    private function line(string $text, bool $bold, ?bool $rtl = null): array
    {
        $key = ($bold ? 'b' : 'r') . ($rtl === null ? '' : (int) $rtl) . $text;
        if (isset($this->lines[$key])) {
            return $this->lines[$key];
        }
        $widths = self::$font[$bold ? 'bold' : 'regular']['widths'];
        $hex = '';
        $w = 0;
        foreach (self::glyphs($text, $rtl) as $g) {
            $hex .= sprintf('%04X', $g);
            $w += $widths[$g];
            $this->used[(int) $bold][$g] = true;
        }
        if (count($this->lines) > 50000) { // a very long report: names and words come again, the rest is measured anew
            $this->lines = array_slice($this->lines, -10000, null, true);
        }
        return $this->lines[$key] = [$hex, $w];
    }

    /**
     * The glyphs of a line from left to right: Arabic letters take the shape of their place in the word, and right-to-left
     * parts are turned round while numbers and Latin words keep their order (the main rules of Unicode's UAX #9).
     * @return list<int>
     */
    public static function glyphs(string $text, ?bool $rtl = null): array
    {
        self::$font = self::$font ?: require BASE_PATH . '/app/fonts/glyphs.php';
        ['chars' => $chars, 'forms' => $forms, 'lamalef' => $lamAlef] = self::$font;
        // no vowel marks (nothing would place them above the letters) and no marks of direction
        $text = (string) preg_replace(['/[\x{064B}-\x{0652}\x{0670}\x{00AD}\x{200B}\x{200D}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}]/u', '/[\s\p{Cc}]/u'], ['', ' '], $text);
        $cps = array_map(static fn (string $c): int => mb_ord($c, 'UTF-8'), $text === '' ? [] : mb_str_split($text, 1, 'UTF-8'));
        if (!preg_match('/[\x{0590}-\x{08FF}]/u', $text)) {
            return array_values(array_map(static fn (int $c): int => $chars[$c] ?? $chars[63], array_filter($cps, static fn (int $c): bool => $c !== 0x200C)));
        }

        // 1. each letter in its shape: [glyph, character]
        $row = [];
        $joined = false;   // does the letter before reach out to this one?
        for ($i = 0, $n = count($cps); $i < $n; $i++) {
            $c = $cps[$i];
            if ($c === 0x200C) { // keeps two letters apart
                $joined = false;
                continue;
            }
            $next = $cps[$i + 1] ?? 0;
            if ($c === 0x644 && isset($lamAlef[$next])) {
                $row[] = [$lamAlef[$next][$joined ? 1 : 0], $c];
                $joined = false;
                $i++;
                continue;
            }
            $f = $forms[$c] ?? null;
            if ($f === null) {
                $row[] = [$chars[$c] ?? $chars[63], $c];
                $joined = $c === 0x640;
                continue;
            }
            $after = $f[2] !== 0 && ($next === 0x640 || ($forms[$next][1] ?? 0) !== 0);
            $row[] = [$joined && $f[1] !== 0 ? ($after ? $f[3] : $f[1]) : ($after ? $f[2] : $f[0]), $c];
            $joined = $after;
        }

        // 2. what reads which way: L, R, a number, or nothing by itself
        $n = count($row);
        $type = [];
        foreach ($row as $i => [, $c]) {
            $type[$i] = match (true) {
                ($c >= 48 && $c <= 57) || ($c >= 0x660 && $c <= 0x669) || ($c >= 0x6F0 && $c <= 0x6F9) => 'n',
                $c >= 0x590 && $c <= 0x8FF && $c !== 0x60C && $c !== 0x66A => 'R',
                ($c >= 65 && $c <= 90) || ($c >= 97 && $c <= 122) || ($c >= 0xC0 && $c !== 0xD7 && $c !== 0xF7 && $c < 0x590) => 'L',
                default => '',
            };
        }
        $rtl ??= (static function () use ($type): bool {
            foreach ($type as $t) {
                if ($t === 'L' || $t === 'R') {
                    return $t === 'R';
                }
            }
            return false;
        })();
        for ($i = 0; $i < $n; $i++) { // 9:30, 2026-12-30, 1,500.50, -5, 50% are one number each
            if ($type[$i] !== '') {
                continue;
            }
            $c = $row[$i][1];
            [$before, $after] = [$type[$i - 1] ?? '', $type[$i + 1] ?? ''];
            if ($after === 'n' && ((in_array($c, [43, 44, 45, 46, 47, 58], true) && $before === 'n') || (in_array($c, [43, 45, 0x2212], true) && ($i === 0 || $row[$i - 1][1] === 32)))
                || ($before === 'n' && ($c === 37 || $c === 0x66A))) {
                $type[$i] = 'n';
            }
        }
        $strong = $rtl ? 'R' : 'L';
        foreach ($type as $i => $t) { // a number in Latin text goes with it
            if ($t === 'L' || $t === 'R') {
                $strong = $t;
            } elseif ($t === 'n' && $strong === 'L') {
                $type[$i] = 'L';
            }
        }
        $side = static fn (string $t): string => $t === 'n' ? 'R' : $t;
        $open = [];
        foreach ($row as $i => [, $c]) { // two brackets go together: Sama (HR) stays whole inside Arabic
            if ($type[$i] === '' && in_array($c, [40, 91, 123], true)) {
                $open[] = $i;
            } elseif ($type[$i] === '' && in_array($c, [41, 93, 125], true) && $open) {
                $from = array_pop($open);
                $inside = array_map($side, array_filter(array_slice($type, $from + 1, $i - $from - 1)));
                $other = $rtl ? 'L' : 'R';
                if ($inside && !in_array($rtl ? 'R' : 'L', $inside, true)) {
                    for ($k = $from - 1; $k >= 0 && $type[$k] === ''; $k--);
                    $type[$from] = $type[$i] = $k >= 0 && $side($type[$k]) === $other ? $other : ($rtl ? 'R' : 'L');
                } elseif ($inside) {
                    $type[$from] = $type[$i] = $rtl ? 'R' : 'L';
                }
            }
        }
        for ($i = 0; $i < $n; $i++) { // spaces and signs go with both neighbours when they agree, else with the line
            if ($type[$i] === '') {
                for ($j = $i; $j < $n && $type[$j] === ''; $j++);
                $a = $i === 0 ? ($rtl ? 'R' : 'L') : $side($type[$i - 1]);
                $b = $j === $n ? ($rtl ? 'R' : 'L') : $side($type[$j]);
                for ($k = $i; $k < $j; $k++) {
                    $type[$k] = $a === $b ? $a : ($rtl ? 'R' : 'L');
                }
                $i = $j - 1;
            }
        }

        // 3. turn the parts round
        $level = array_map(static fn (string $t): int => match ($t) { 'R' => 1, 'n' => 2, default => $rtl ? 2 : 0 }, $type);
        $mirror = [40 => 41, 41 => 40, 60 => 62, 62 => 60, 91 => 93, 93 => 91, 123 => 125, 125 => 123, 0xAB => 0xBB, 0xBB => 0xAB];
        $out = [];
        foreach ($row as $i => [$g, $c]) {
            $out[$i] = $level[$i] === 1 && isset($mirror[$c]) ? $chars[$mirror[$c]] : $g;
        }
        foreach ([2, 1] as $l) {
            for ($i = 0; $i < $n; $i++) {
                if ($level[$i] >= $l) {
                    for ($j = $i; $j < $n && $level[$j] >= $l; $j++);
                    array_splice($out, $i, $j - $i, array_reverse(array_slice($out, $i, $j - $i)));
                    array_splice($level, $i, $j - $i, array_reverse(array_slice($level, $i, $j - $i)));
                    $i = $j - 1;
                }
            }
        }
        return $out;
    }

    // ================================================================== the file

    /** @param (callable(self, int $page, int $pages): void)|null $footer drawn on every page once their number is known */
    public function output(string $title, string $lang, ?callable $footer = null): string
    {
        $this->closePage();
        $count = count($this->pages);
        $extra = [];
        for ($i = 0; $footer !== null && $i < $count; $i++) {
            $this->page = '';
            $footer($this, $i + 1, $count);
            $extra[$i] = (string) gzcompress($this->page, 6);
            $this->page = null;
        }
        $out = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $at = [];
        $add = static function (int $id, string $body, ?string $stream = null) use (&$out, &$at): void {
            $at[$id] = strlen($out);
            $out .= "$id 0 obj\n" . ($stream === null ? $body : substr($body, 0, -2) . '/Length ' . strlen($stream) . ">>\nstream\n$stream\nendstream") . "\nendobj\n";
        };
        // 1 catalog, 2 pages, 3 info, 4 resources, 5-14 fonts, 15-16 picture, then the pages
        $add(1, '<</Type/Catalog/Pages 2 0 R/Lang(' . $lang . ')/ViewerPreferences<</DisplayDocTitle true' . ($this->rtl ? '/Direction/R2L' : '') . '>>>>');
        $add(3, '<</Title<FEFF' . strtoupper(bin2hex(mb_convert_encoding($title, 'UTF-16BE', 'UTF-8'))) . '>/Producer(Sama HR)/CreationDate(D:' . date('YmdHis') . ')>>');
        $add(4, '<</ProcSet[/PDF/Text/ImageC]/Font<</F1 5 0 R/F2 10 0 R>>' . ($this->picture ? '/XObject<</Im1 15 0 R>>' : '') . '>>');
        $unicode = $this->unicode();
        foreach (['regular', 'bold'] as $b => $name) {
            $id = 5 + 5 * $b;
            $f = self::$font[$name];
            $glyphs = array_keys($this->used[$b]);
            sort($glyphs);
            $psName = '/SAMAHR+Alexandria-' . ucfirst($name);
            $add($id, "<</Type/Font/Subtype/Type0/BaseFont$psName/Encoding/Identity-H/DescendantFonts[" . ($id + 1) . ' 0 R]/ToUnicode ' . ($id + 4) . ' 0 R>>');
            $add($id + 1, "<</Type/Font/Subtype/CIDFontType2/BaseFont$psName/CIDSystemInfo<</Registry(Adobe)/Ordering(Identity)/Supplement 0>>/CIDToGIDMap/Identity/DW 600/W["
                . implode('', array_map(static fn (int $g): string => "$g [{$f['widths'][$g]}]", $glyphs)) . ']/FontDescriptor ' . ($id + 2) . ' 0 R>>');
            $add($id + 2, "<</Type/FontDescriptor/FontName$psName/Flags 4/FontBBox[" . implode(' ', $f['bbox']) . "]/ItalicAngle 0/Ascent {$f['ascent']}/Descent {$f['descent']}/CapHeight {$f['cap']}/StemV "
                . ($b ? 140 : 80) . '/FontFile2 ' . ($id + 3) . ' 0 R>>');
            $file = (string) file_get_contents(BASE_PATH . "/app/fonts/$name.ttf");
            $add($id + 3, '<</Filter/FlateDecode/Length1 ' . strlen($file) . '>>', (string) gzcompress($file, 6));
            $map = "/CIDInit /ProcSet findresource begin 12 dict begin begincmap /CIDSystemInfo <</Registry(Adobe)/Ordering(UCS)/Supplement 0>> def\n"
                . "/CMapName /Adobe-Identity-UCS def /CMapType 2 def 1 begincodespacerange <0000> <FFFF> endcodespacerange\n";
            foreach (array_chunk($glyphs, 100) as $chunk) {
                $map .= count($chunk) . " beginbfchar\n" . implode('', array_map(static fn (int $g): string => sprintf("<%04X> <%s>\n", $g, $unicode[$g] ?? '003F'), $chunk)) . "endbfchar\n";
            }
            $add($id + 4, '<</Filter/FlateDecode>>', (string) gzcompress($map . 'endcmap CMapName currentdict /CMap defineresource pop end end', 6));
        }
        if ($p = $this->picture) {
            $same = "/Type/XObject/Subtype/Image/Width {$p['w']}/Height {$p['h']}/BitsPerComponent 8/Filter/FlateDecode";
            $add(15, "<<$same/ColorSpace/DeviceRGB" . ($p['alpha'] !== null ? '/SMask 16 0 R' : '') . '>>', (string) gzcompress($p['rgb'], 6));
            if ($p['alpha'] !== null) {
                $add(16, "<<$same/ColorSpace/DeviceGray>>", (string) gzcompress($p['alpha'], 6));
            }
        }
        $kids = [];
        $id = 17;
        foreach ($this->pages as $i => $content) {
            $contents = [$id + 1];
            $add($id + 1, '<</Filter/FlateDecode>>', $content);
            if (isset($extra[$i])) {
                $contents[] = $id + 2;
                $add($id + 2, '<</Filter/FlateDecode>>', $extra[$i]);
            }
            $add($id, '<</Type/Page/Parent 2 0 R/Resources 4 0 R/MediaBox[0 0 ' . self::n($this->w) . ' ' . self::n($this->h) . ']/Contents[' . implode(' ', array_map(static fn (int $c): string => "$c 0 R", $contents)) . ']>>');
            $kids[] = "$id 0 R";
            $id += 3;
        }
        $add(2, '<</Type/Pages/Count ' . $count . '/Kids[' . implode(' ', $kids) . ']>>');
        $start = strlen($out);
        $out .= "xref\n0 $id\n0000000000 65535 f \n";
        for ($i = 1; $i < $id; $i++) {
            $out .= isset($at[$i]) ? sprintf("%010d 00000 n \n", $at[$i]) : "0000000000 00000 f \n";
        }
        return $out . "trailer\n<</Size $id/Root 1 0 R/Info 3 0 R>>\nstartxref\n$start\n%%EOF\n";
    }

    /** What each glyph says, for searching and copying. @return array<int, string> UTF-16 hex */
    private function unicode(): array
    {
        $out = [];
        foreach (self::$font['lamalef'] as $alef => $glyphs) {
            $out += array_fill_keys($glyphs, sprintf('0644%04X', $alef));
        }
        foreach (self::$font['forms'] as $c => $glyphs) {
            $out += array_fill_keys(array_filter($glyphs), sprintf('%04X', $c));
        }
        foreach (self::$font['chars'] as $c => $g) {
            $out += [$g => sprintf('%04X', $c)];
        }
        return $out;
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private static function rgb(string $hex): string
    {
        return implode(' ', array_map(static fn (string $c): string => self::n(hexdec($c) / 255), str_split($hex, 2)));
    }

    /**
     * A PNG (any but interlaced or 16-bit ones) as plain colours and transparency; XAMPP has PHP's image extension switched off.
     * @return array{w:int, h:int, rgb:string, alpha:?string}|null
     */
    private static function png(string $path): ?array
    {
        $data = (string) @file_get_contents($path);
        if (!str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return null;
        }
        $head = unpack('Nw/Nh/Cbits/Ctype/Ccompression/Cfilter/Cinterlace', substr($data, 16, 13));
        $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$head['type']] ?? null;
        if ($channels === null || $head['interlace'] !== 0 || $head['bits'] > 8 || $head['w'] * $head['h'] > 4_000_000) {
            return null;
        }
        $parts = ['PLTE' => '', 'tRNS' => '', 'IDAT' => ''];
        for ($p = 8; $p + 8 <= strlen($data); $p += 12 + $size) {
            $size = unpack('N', substr($data, $p, 4))[1];
            $name = substr($data, $p + 4, 4);
            if (isset($parts[$name])) {
                $parts[$name] .= substr($data, $p + 8, $size);
            }
        }
        $raw = (string) @gzuncompress($parts['IDAT']);
        $row = (int) ceil($head['w'] * $channels * $head['bits'] / 8);
        $step = max(1, intdiv($channels * $head['bits'], 8));
        if (strlen($raw) < ($row + 1) * $head['h']) {
            return null;
        }
        $rgb = $alpha = '';
        $above = array_fill(0, $row, 0);
        $scale = $head['bits'] < 8 && $head['type'] === 0 ? 255 / ((1 << $head['bits']) - 1) : 1;
        for ($y = 0; $y < $head['h']; $y++) {
            $filter = ord($raw[$y * ($row + 1)]);
            $line = array_values(unpack('C*', substr($raw, $y * ($row + 1) + 1, $row)));
            if ($filter !== 0) {
                for ($i = 0; $i < $row; $i++) {
                    $a = $i >= $step ? $line[$i - $step] : 0;
                    $b = $above[$i];
                    if ($filter === 4) {
                        $c = $i >= $step ? $above[$i - $step] : 0;
                        [$pa, $pb, $pc] = [abs($b - $c), abs($a - $c), abs($a + $b - 2 * $c)];
                        $add = $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
                    } else {
                        $add = match ($filter) { 1 => $a, 2 => $b, default => ($a + $b) >> 1 };
                    }
                    $line[$i] = ($line[$i] + $add) & 255;
                }
            }
            $above = $line;
            for ($x = 0; $x < $head['w']; $x++) {
                if ($channels === 1) {
                    $v = $head['bits'] === 8 ? $line[$x]
                        : ($line[intdiv($x * $head['bits'], 8)] >> (8 - $head['bits'] - $x * $head['bits'] % 8)) & ((1 << $head['bits']) - 1);
                    if ($head['type'] === 3) {
                        $rgb .= substr($parts['PLTE'], $v * 3, 3);
                        $alpha .= $parts['tRNS'][$v] ?? "\xFF";
                    } else {
                        $rgb .= str_repeat(chr((int) ($v * $scale)), 3);
                    }
                } else {
                    $i = $x * $channels;
                    $rgb .= $channels > 2 ? chr($line[$i]) . chr($line[$i + 1]) . chr($line[$i + 2]) : str_repeat(chr($line[$i]), 3);
                    $alpha .= $channels % 2 === 0 ? chr($line[$i + $channels - 1]) : '';
                }
            }
        }
        return ['w' => $head['w'], 'h' => $head['h'], 'rgb' => $rgb, 'alpha' => $alpha === '' || trim($alpha, "\xFF") === '' ? null : $alpha];
    }
}
