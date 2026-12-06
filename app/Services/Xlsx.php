<?php
declare(strict_types=1);

namespace App\Services;

use ZipArchive;

/**
 * Minimal Excel (.xlsx) reader and writer — no external libraries.
 * Reading also accepts .csv (comma, semicolon or tab; UTF-8 or Windows-1256 Arabic).
 * Uses PHP's zip extension when it is on, and the built-in Zip class when it is off.
 */
final class Xlsx
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** False makes it use the built-in Zip class even when PHP's zip extension is on (the tests check both). */
    public static bool $nativeZip = true;

    public static function available(): bool
    {
        return self::native() || function_exists('gzinflate');
    }

    private static function native(): bool
    {
        return self::$nativeZip && class_exists(ZipArchive::class);
    }

    private static function openZip(string $path): ZipArchive|Zip|null
    {
        if (!self::native()) {
            return Zip::open($path);
        }
        $zip = new ZipArchive();
        return $zip->open($path) === true ? $zip : null;
    }

    /** @param array<string,string> $files name => content */
    private static function zipFiles(array $files): string
    {
        if (!self::native()) {
            return Zip::build($files);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString((string) $name, $content);
        }
        $zip->close();
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $data;
    }

    // ================================================================== reading

    /**
     * Rows of the first worksheet as arrays of strings (dates become "Y-m-d", times "H:i:s").
     *
     * @return list<list<string>>
     * @throws \RuntimeException
     */
    public static function read(string $path, string $originalName = ''): array
    {
        $ext = strtolower(pathinfo($originalName ?: $path, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if ($ext === 'csv' || $ext === 'txt' || !str_starts_with($head, "PK\x03\x04")) {
            if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
                throw new \RuntimeException(__('Old .xls files are not supported. Open the file in Excel and save it as .xlsx (Excel Workbook) or CSV.'));
            }
            return self::readCsv($path);
        }
        if (!self::available()) {
            throw new \RuntimeException(__('The PHP zip extension is needed to read .xlsx files. Enable it in php.ini or upload a CSV file.'));
        }
        $zip = self::openZip($path);
        if ($zip === null) {
            throw new \RuntimeException(__('This file is not a valid Excel workbook.'));
        }
        try {
            $shared = self::sharedStrings($zip);
            $dateStyles = self::dateStyles($zip);
            $sheetXml = $zip->getFromName(self::firstSheetPath($zip));
            if ($sheetXml === false) {
                throw new \RuntimeException(__('This file is not a valid Excel workbook.'));
            }
            return self::parseSheet($sheetXml, $shared, $dateStyles);
        } finally {
            $zip->close();
        }
    }

    private static function readCsv(string $path): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = @iconv('Windows-1256', 'UTF-8//IGNORE', $content);
            $content = $converted !== false ? $converted : mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
        }
        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = ',';
        foreach ([';', "\t"] as $d) {
            if (substr_count($firstLine, $d) > substr_count($firstLine, $delimiter)) {
                $delimiter = $d;
            }
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);
        $rows = [];
        while (($row = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
            $rows[] = array_map(static fn ($v) => trim((string) $v), $row);
        }
        fclose($fh);
        return $rows;
    }

    private static function xml(string $content): \SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            throw new \RuntimeException(__('This file is not a valid Excel workbook.'));
        }
        return $xml;
    }

    private static function firstSheetPath(ZipArchive|Zip $zip): string
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb !== false && $rels !== false) {
            $sheet = self::xml($wb)->children(self::NS)->sheets->sheet[0] ?? null;
            if ($sheet !== null) {
                $rid = (string) $sheet->attributes(self::NS_R)['id'];
                foreach (self::xml($rels)->children() as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = ltrim((string) $rel['Target'], '/');
                        return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                    }
                }
            }
        }
        return 'xl/worksheets/sheet1.xml';
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive|Zip $zip): array
    {
        $content = $zip->getFromName('xl/sharedStrings.xml');
        if ($content === false) {
            return [];
        }
        $out = [];
        foreach (self::xml($content)->children(self::NS)->si as $si) {
            $text = '';
            if (isset($si->t)) {
                $text = (string) $si->t;
            }
            foreach ($si->r as $run) {
                $text .= (string) $run->t;
            }
            $out[] = $text;
        }
        return $out;
    }

    /** @return array<int,bool> style index => is a date/time format */
    private static function dateStyles(ZipArchive|Zip $zip): array
    {
        $content = $zip->getFromName('xl/styles.xml');
        if ($content === false) {
            return [];
        }
        $xml = self::xml($content)->children(self::NS);
        $custom = [];
        foreach ($xml->numFmts->numFmt ?? [] as $f) {
            $code = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', self::attr($f, 'formatCode'));
            $custom[(int) self::attr($f, 'numFmtId')] = (bool) preg_match('/[dmyhs]/i', $code);
        }
        $out = [];
        $i = 0;
        foreach ($xml->cellXfs->xf ?? [] as $xf) {
            $id = (int) self::attr($xf, 'numFmtId');
            $out[$i++] = ($id >= 14 && $id <= 22) || ($id >= 45 && $id <= 47) || ($custom[$id] ?? false);
        }
        return $out;
    }

    private static function parseSheet(string $content, array $shared, array $dateStyles): array
    {
        $rows = [];
        foreach (self::xml($content)->children(self::NS)->sheetData->row as $row) {
            $cells = [];
            $next = 0;
            foreach ($row->c as $c) {
                $ref = self::attr($c, 'r');
                $col = $ref !== '' ? self::columnIndex($ref) : $next;
                $next = $col + 1;
                $type = self::attr($c, 't');
                $value = match ($type) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => self::inlineText($c),
                    'b' => (string) $c->v === '1' ? 'TRUE' : 'FALSE',
                    'e' => '',
                    default => (string) $c->v,
                };
                if (($type === '' || $type === 'n') && $value !== '' && is_numeric($value) && ($dateStyles[(int) self::attr($c, 's')] ?? false)) {
                    $value = self::serialToDate((float) $value);
                }
                $cells[$col] = trim($value);
            }
            if ($cells) {
                $line = array_fill(0, max(array_keys($cells)) + 1, '');
                foreach ($cells as $i => $v) {
                    $line[$i] = $v;
                }
                $r = (int) self::attr($row, 'r');
                $rows[$r > 0 ? $r - 1 : count($rows)] = $line;
            }
        }
        if (!$rows) {
            return [];
        }
        // Keep blank rows as empty arrays so row numbers match Excel.
        $out = [];
        for ($i = 0, $max = max(array_keys($rows)); $i <= $max; $i++) {
            $out[] = $rows[$i] ?? [];
        }
        return $out;
    }

    /** Un-prefixed attribute (attributes have no namespace, so $el['x'] fails on namespaced elements). */
    private static function attr(\SimpleXMLElement $el, string $name): string
    {
        return (string) ($el->attributes()[$name] ?? '');
    }

    private static function inlineText(\SimpleXMLElement $c): string
    {
        $is = $c->is;
        $text = isset($is->t) ? (string) $is->t : '';
        foreach ($is->r ?? [] as $run) {
            $text .= (string) $run->t;
        }
        return $text;
    }

    private static function columnIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/i', $ref, $m);
        $n = 0;
        foreach (str_split(strtoupper($m[0] ?? 'A')) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    /** Excel serial (1900 date system) → "Y-m-d", "H:i:s" or "Y-m-d H:i:s". */
    public static function serialToDate(float $serial): string
    {
        $seconds = (int) round($serial * 86400);
        $ts = $seconds - 2209161600; // 1899-12-30 00:00:00 UTC
        if ($serial < 1) {
            return gmdate('H:i:s', $seconds);
        }
        return $seconds % 86400 === 0 ? gmdate('Y-m-d', $ts) : gmdate('Y-m-d H:i:s', $ts);
    }

    // ================================================================== writing

    /**
     * Builds an .xlsx file.
     *
     * @param list<array{name:string,headers:list<string>,rows:iterable<list<mixed>>}> $sheets
     */
    public static function write(array $sheets, bool $rtl = false): string
    {
        $sheetFiles = [];
        $overrides = '';
        $sheetEntries = '';
        $rels = '';
        $used = [];
        foreach (array_values($sheets) as $i => $sheet) {
            $n = $i + 1;
            $name = self::sheetName($sheet['name'], $used);
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetEntries .= '<sheet name="' . self::esc($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $sheetFiles["xl/worksheets/sheet$n.xml"] = self::sheetXml($sheet['headers'], $sheet['rows'], $rtl);
        }
        $count = count($sheets);
        $rels .= '<Relationship Id="rId' . ($count + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $files = [];
        $files['[Content_Types].xml'] = $head
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $overrides . '</Types>';
        $files['_rels/.rels'] = $head
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
        $files['xl/workbook.xml'] = $head
            . '<workbook xmlns="' . self::NS . '" xmlns:r="' . self::NS_R . '"><sheets>' . $sheetEntries . '</sheets></workbook>';
        $files['xl/_rels/workbook.xml.rels'] = $head
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>';
        $files['xl/styles.xml'] = $head
            . '<styleSheet xmlns="' . self::NS . '">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDF3EF"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
        return self::zipFiles($files + $sheetFiles);
    }

    private static function sheetXml(array $headers, iterable $rows, bool $rtl): string
    {
        $widths = array_map(static fn ($h) => max(10, min(45, mb_strlen((string) $h) + 4)), $headers);
        $data = '<row r="1">';
        foreach (array_values($headers) as $c => $h) {
            $data .= '<c r="' . self::column($c) . '1" t="inlineStr" s="1"><is><t xml:space="preserve">' . self::esc((string) $h) . '</t></is></c>';
        }
        $data .= '</row>';
        $r = 1;
        foreach ($rows as $row) {
            $r++;
            $data .= '<row r="' . $r . '">';
            foreach (array_values((array) $row) as $c => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $ref = self::column($c) . $r;
                if (is_string($v) && preg_match('/^-?(0|[1-9]\d{0,9})(\.\d+)?$/', $v)) {
                    $v = str_contains($v, '.') ? (float) $v : (int) $v; // amounts, minutes; keeps codes like "007" or long IDs as text
                }
                if (is_int($v) || is_float($v)) {
                    $data .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
                } else {
                    $v = (string) $v;
                    $widths[$c] = max($widths[$c] ?? 10, min(45, mb_strlen($v) + 2));
                    $data .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($v) . '</t></is></c>';
                }
            }
            $data .= '</row>';
        }
        $cols = '';
        foreach ($widths as $c => $w) {
            $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="' . self::NS . '"><sheetViews><sheetView workbookViewId="0"' . ($rtl ? ' rightToLeft="1"' : '') . '>'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . $data . '</sheetData></worksheet>';
    }

    private static function column(int $index): string
    {
        $s = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    private static function esc(string $v): string
    {
        $v = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $v) ?? '';
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function sheetName(string $name, array &$used): string
    {
        $name = mb_substr(trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name)) ?: 'Sheet', 0, 31);
        $base = $name;
        for ($i = 2; in_array(mb_strtolower($name), $used, true); $i++) {
            $name = mb_substr($base, 0, 28) . " ($i)";
        }
        $used[] = mb_strtolower($name);
        return $name;
    }
}
