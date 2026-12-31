<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Lang;
use App\Core\Settings;

/**
 * A report as a file, all with the same head: the company's logo and name, what the report is, for when and whom, and who made it.
 *
 *   ['title' => …, 'file' => 'attendance-2026-12', 'info' => ['Month' => 'December 2026', …], 'sheets' => [
 *       ['name' => …, 'headers' => ['Code', …], 'rows' => [[…], …], 'totals' => [column => value], 'excel_only' => ['Client', …], 'bold' => [row number, …]]]]
 *
 * Column names, sheet names and the labels of "info" are translated here; everything else is written as it is given.
 */
final class ReportFile
{
    private const MARGIN = 30.0;
    private const INK = '161512';
    private const MUTED = '6B665A';
    private const LINE = 'E4DFD1';

    public static function logo(): string
    {
        return BASE_PATH . '/public/assets/img/logo.png';
    }

    /** Sends the file and stops. $format: xlsx or pdf. */
    public static function send(array $report, string $format): never
    {
        @set_time_limit(300);
        $pdf = $format === 'pdf';
        if (!$pdf && !Xlsx::available()) {
            $sheet = $report['sheets'][0];
            csv_download($report['file'] . '.csv', array_map('__', $sheet['headers']), $sheet['rows']);
        }
        self::output($pdf ? self::pdf($report) : self::xlsx($report), $report['file'], $pdf);
    }

    /** Several reports as one PDF, each on its own page. */
    public static function sendPages(array $reports, string $file): never
    {
        @set_time_limit(300);
        self::output(self::pdf(...$reports), $file, true);
    }

    private static function output(string $data, string $file, bool $pdf): never
    {
        header('Content-Type: ' . ($pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        $file .= $pdf ? '.pdf' : '.xlsx';
        header('Content-Disposition: attachment; filename="' . preg_replace('/-*[^\x20-\x7e]+/', '', $file) . '"; filename*=UTF-8\'\'' . rawurlencode($file)); // a name can have Arabic in it
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: private, no-store');
        echo $data;
        exit;
    }

    /** "Month: December 2026 · Branch: Cairo" */
    public static function info(array $report): string
    {
        $parts = [];
        foreach ($report['info'] ?? [] as $label => $value) {
            if ((string) $value !== '') {
                $parts[] = __((string) $label) . ': ' . $value;
            }
        }
        return implode(' · ', $parts);
    }

    private static function madeBy(): string
    {
        $user = Auth::user();
        $when = fmt_date(date('Y-m-d')) . ' ' . time12(date('H:i'));
        return $user ? __('Made by :name on :when', [':name' => full_name($user) ?: $user['username'], ':when' => $when]) : $when;
    }

    // ================================================================== Excel

    public static function xlsx(array $report): string
    {
        $sheets = [];
        foreach ($report['sheets'] as $s) {
            $sheets[] = ['name' => __($s['name'] ?? 'Sheet1'), 'headers' => array_map('__', $s['headers']), 'totals' => $s['totals'] ?? null] + $s;
        }
        return Xlsx::write($sheets, Lang::current() === 'ar', [
            'logo' => self::logo(),
            'lines' => [(string) Settings::get('company_name'), $report['title'], self::info($report), self::madeBy()],
        ]);
    }

    // ================================================================== PDF

    /** Several reports (the payslips of a month) go in one file, each from the top of a page. */
    public static function pdf(array ...$reports): string
    {
        $rtl = Lang::current() === 'ar';
        $measure = new Pdf($rtl);
        $landscape = false;
        $plans = [];
        foreach ($reports as $i => $report) {
            foreach ($report['sheets'] as $s) {
                $plans[$i][] = $p = self::plan($measure, $s);
                $landscape = $landscape || !self::fits($p, 8.5, Pdf::A4[0]);
            }
        }
        $pdf = new Pdf($rtl, $landscape);
        $pdf->usePicture(self::logo());
        foreach ($reports as $i => $report) {
            self::write($pdf, $report, $plans[$i]);
        }
        $title = $reports[0]['title'];
        $foot = Settings::get('company_name') . ' · ' . $title;
        $one = count($reports) === 1;
        return $pdf->output($title . ' - ' . Settings::get('company_name'), Lang::current(), static function (Pdf $pdf, int $page, int $pages) use ($foot, $one): void {
            $y = $pdf->h - 24;
            $pdf->box(self::MARGIN, $y - 6, $pdf->w - 2 * self::MARGIN, 0.6, self::LINE);
            $pdf->text(self::MARGIN, $y, $foot, 7.5, false, self::MUTED);
            if ($one) {
                $pdf->text(self::MARGIN, $y, __('Page :p of :n', [':p' => $page, ':n' => $pages]), 7.5, false, self::MUTED, 'end', $pdf->w - 2 * self::MARGIN);
            }
        });
    }

    private static function write(Pdf $pdf, array $report, array $plans): void
    {
        $pdf->addPage();
        $y = self::head($pdf, $report);
        foreach ($plans as $i => $p) {
            if ($i > 0 && $y > $pdf->h * 0.72) {
                $pdf->addPage();
                $y = self::nextHead($pdf, $report);
            } elseif ($i > 0) {
                $y += 14;
            }
            if (count($plans) > 1) {
                $pdf->text(self::MARGIN, $y, $p['name'], 11, true);
                $y += 19;
            }
            $y = self::table($pdf, $report, $p, $y);
        }
    }

    /** The first page: logo and company, the report's name, for what, and by whom. @return float where the table starts */
    private static function head(Pdf $pdf, array $report): float
    {
        $m = self::MARGIN;
        $wide = $pdf->w - 2 * $m;
        $logo = 54.0;
        $pdf->picture($m, 24, $logo);
        $x = $m + ($pdf->pictureWidth($logo) ? $pdf->pictureWidth($logo) + 14 : 0);
        $made = self::madeBy();
        $pdf->text($m, 27, (string) Settings::get('company_name'), 9, true, self::MUTED, 'end', $wide);
        $pdf->text($m, 40, $made, 7.5, false, self::MUTED, 'end', $wide);
        $y = 27.0;
        foreach (array_slice($pdf->wrap($report['title'], $wide - $x + $m - $pdf->width($made, 7.5) - 16, 16, true), 0, 2) as $line) {
            $pdf->text($x, $y, $line, 16, true);
            $y += 21;
        }
        $y += 3;
        foreach (array_slice($pdf->wrap(self::info($report), $wide - $x + $m, 9), 0, 4) as $line) {
            $pdf->text($x, $y, $line, 9, false, self::MUTED);
            $y += 12.5;
        }
        $y = max($y + 4, 24 + $logo + 8);
        $pdf->box($m, $y, $wide, 2, 'F0C010');
        return $y + 14;
    }

    private static function nextHead(Pdf $pdf, array $report): float
    {
        $pdf->text(self::MARGIN, 22, $report['title'], 9, true);
        $pdf->text(self::MARGIN, 22, (string) Settings::get('company_name'), 8, false, self::MUTED, 'end', $pdf->w - 2 * self::MARGIN);
        $pdf->box(self::MARGIN, 37, $pdf->w - 2 * self::MARGIN, 1.2, 'F0C010');
        return 46.0;
    }

    /**
     * The columns that the page and the PDF have room for: without the 'excel_only' ones and those empty from top to bottom.
     * @return list<int>
     */
    public static function visible(array $sheet): array
    {
        $out = [];
        foreach (array_values($sheet['headers']) as $c => $header) {
            if (in_array($header, $sheet['excel_only'] ?? [], true)) {
                continue;
            }
            $empty = (bool) $sheet['rows'];
            foreach ($sheet['rows'] as $row) {
                if (($row[$c] ?? '') !== '') {
                    $empty = false;
                    break;
                }
            }
            if (!$empty) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** What a column holds: money, number (also times and dates) or text. */
    public static function kind(array $cells): string
    {
        $kind = null;
        foreach ($cells as $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $is = match (true) {
                is_int($v), is_float($v) => 'number',
                preg_match('/^-?\d[\d,]*\.\d\d$/', (string) $v) === 1 => 'money',
                preg_match('/^[-+]?[\d.,:%\/ ]+( ?(AM|PM|ص|م))?$/u', (string) $v) === 1 => 'number',
                default => 'text',
            };
            if ($is === 'text') {
                return 'text';
            }
            $kind = $kind === null || $kind === $is ? $is : 'number';
        }
        return $kind ?? 'text';
    }

    /** A cell as text: money with thousands, other numbers without useless zeros, times in the reader's language. */
    public static function cell(mixed $v): string
    {
        return match (true) {
            is_string($v) && preg_match('/^(.*\d) (AM|PM)$/', $v, $m) === 1 => $m[1] . ' ' . __($m[2]),
            is_float($v) => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.'),
            is_string($v) && preg_match('/^-?\d+\.\d\d$/', $v) === 1 => number_format((float) $v, 2),
            default => trim((string) $v),
        };
    }

    /**
     * A sheet's text, and how wide its columns want to be (for letters of size 1): as wide as their longest text, and the least
     * that cuts no word.
     */
    private static function plan(Pdf $pdf, array $sheet): array
    {
        $keep = self::visible($sheet);
        $headers = array_map(static fn (int $c): string => __(array_values($sheet['headers'])[$c]), $keep);
        $rows = [];
        foreach ($sheet['rows'] as $row) {
            $row = array_values((array) $row);
            $rows[] = array_map(static fn (int $c): string => self::cell($row[$c] ?? null), $keep);
        }
        $totals = isset($sheet['totals']) ? array_map(static fn (int $c): string => self::cell($sheet['totals'][$c] ?? null), $keep) : null;
        $want = $least = $align = [];
        foreach ($headers as $c => $h) {
            $texts = array_unique(array_column(array_slice($rows, 0, 3000), $c));
            $words = static fn (string $t, bool $bold): float => max(array_map(static fn ($w) => $pdf->width($w, 1, $bold), explode(' ', str_replace("\n", ' ', $t))));
            $longest = $word = 0.0;
            $kind = self::kind($texts);
            foreach ($texts as $t) {
                if ($t !== '') {
                    $longest = max($longest, min(20.0, $pdf->width($t, 1)));
                    $word = max($word, min(12.0, $words($t, false)));
                }
            }
            if ($kind !== 'text') {
                $word = $longest;   // a time or a date is never cut in two
            }
            $total = $pdf->width($totals[$c] ?? '', 1, true);
            $least[$c] = max($word, min(12.0, $words($h, true)), min(12.0, $total), 1.2);
            $want[$c] = max($least[$c], $longest, min(20.0, $pdf->width($h, 1, true) * ($pdf->width($h, 1, true) > 6 ? 0.55 : 1)));
            $align[$c] = ['money' => 'end', 'number' => 'center', 'text' => 'start'][$kind];
        }
        return ['name' => __($sheet['name'] ?? ''), 'headers' => $headers, 'rows' => $rows, 'totals' => $totals, 'want' => $want, 'least' => $least, 'align' => $align,
            'pad' => count($headers) > 30 ? 1.2 : (count($headers) > 14 ? 2.5 : 4.0), 'colours' => isset($sheet['bold']) ? [] : self::colours($sheet), 'empty' => $sheet['empty'] ?? null,
            'bold' => array_flip($sheet['bold'] ?? [])];
    }

    private static function fits(array $plan, float $size, float $page, string $by = 'want'): bool
    {
        return array_sum($plan[$by]) * $size + 2 * $plan['pad'] * count($plan['headers']) <= $page - 2 * self::MARGIN;
    }

    /** @return array{0:float, 1:list<float>} the size of the letters and the widths of the columns */
    private static function columns(array $plan, float $page): array
    {
        $room = $page - 2 * self::MARGIN - 2 * $plan['pad'] * count($plan['headers']);
        foreach ([9.0, 8.5, 8.0, 7.5, 7.0] as $size) {
            if (self::fits($plan, $size, $page)) {
                $grow = min(2.0, $room / (array_sum($plan['want']) * $size));
                return [$size, array_map(static fn (float $w): float => $w * $size * $grow + 2 * $plan['pad'], $plan['want'])];
            }
        }
        foreach ([7.5, 7.0, 6.5, 6.0, 5.5] as $size) {
            if (self::fits($plan, $size, $page, 'least')) {
                $least = array_sum($plan['least']) * $size;
                $part = ($room - $least) / max(0.001, array_sum($plan['want']) * $size - $least);
                return [$size, array_map(static fn (float $w, float $l): float => ($l + ($w - $l) * $part) * $size + 2 * $plan['pad'], $plan['want'], $plan['least'])];
            }
        }
        $size = 5.5;
        $part = $room / (array_sum($plan['least']) * $size);
        return [$size, array_map(static fn (float $l): float => $l * $size * $part + 2 * $plan['pad'], $plan['least'])];
    }

    /** Words that say at once what is wrong or right, in colour. @return array<string, array{0:string, 1:string}> word => [colour on paper, on the page (--c-…)] */
    public static function colours(array $sheet): array
    {
        $kinds = ['absent' => 'B42318', 'late' => 'A15C07', 'present' => '1E7B4F', 'leave' => '1D5FA8'];
        $out = [];
        foreach (['Absent' => 'absent', 'Rejected' => 'absent', 'Expired' => 'absent', 'Late' => 'late', 'Pending' => 'late', 'Expires soon' => 'late', 'Approved' => 'present', 'Present' => 'present', 'On leave' => 'leave'] as $word => $kind) {
            $out[__($word)] = [$kinds[$kind], $kind];
        }
        foreach ($sheet['colours'] ?? [] as $word => $kind) {
            $out[$word] = [$kinds[$kind], $kind];
        }
        return $out;
    }

    private static function table(Pdf $pdf, array $report, array $plan, float $y): float
    {
        [$size, $widths] = self::columns($plan, $pdf->w);
        $pad = $plan['pad'];
        $step = Pdf::lineHeight($size);
        $all = array_sum($widths);
        $bottom = $pdf->h - 38;
        $colours = array_map(static fn ($c) => $c[0], $plan['colours']);
        $split = [];
        $wrap = static function (string $text, int $c, bool $bold) use ($pdf, $widths, $pad, $size, &$split): array {
            if ($text === '') {
                return [];
            }
            $key = $c . ($bold ? 'b' : '') . $text;
            if (!isset($split[$key])) {
                if (count($split) > 20000) {
                    $split = [];
                }
                $lines = $pdf->wrap($text, $widths[$c] - 2 * $pad + 0.05, $size, $bold);
                $split[$key] = count($lines) > 10 ? [...array_slice($lines, 0, 9), $lines[9] . ' …'] : $lines;
            }
            return $split[$key];
        };
        $row = static function (array $cells, float $y, bool $bold, ?string $fill) use ($pdf, $widths, $wrap, $plan, $pad, $size, $step, $all, $colours): float {
            $lines = [];
            foreach ($cells as $c => $text) {
                $lines[$c] = $wrap($text, $c, $bold);
            }
            $h = max(1, ...array_map('count', $lines)) * $step + 2 * ($size * 0.42);
            if ($fill !== null) {
                $pdf->box(self::MARGIN, $y, $all, $h, $fill);
            }
            $x = self::MARGIN;
            foreach ($lines as $c => $parts) {
                $ty = $y + ($h - count($parts) * $step) / 2;
                foreach ($parts as $part) {
                    $colour = $bold ? self::INK : ($colours[$cells[$c]] ?? (in_array($cells[$c], ['0', '0.00'], true) ? 'A8A296' : self::INK));
                    $pdf->text($x + $pad, $ty, $part, $size, $bold, $colour, $plan['align'][$c], $widths[$c] - 2 * $pad);
                    $ty += $step;
                }
                $x += $widths[$c];
            }
            return $h;
        };
        $height = static function (array $cells, bool $bold) use ($wrap, $step, $size): float {
            $n = 1;
            foreach ($cells as $c => $text) {
                $n = max($n, count($wrap($text, $c, $bold)));
            }
            return $n * $step + 2 * ($size * 0.42);
        };
        $titles = static fn (float $y): float => $y + $row($plan['headers'], $y, true, 'F4E6AE');

        if (!$plan['rows']) {
            $pdf->text(self::MARGIN, $y, $plan['empty'] ?? __('Nothing to show.'), 10, false, self::MUTED);
            return $y + 18;
        }
        if ($y + $height($plan['headers'], true) + $height($plan['rows'][0], false) > $bottom) {
            $pdf->addPage();
            $y = self::nextHead($pdf, $report);
        }
        $y = $titles($y);
        foreach ($plan['rows'] as $i => $cells) {
            $strong = isset($plan['bold'][$i]);
            $h = $height($cells, $strong);
            if ($y + $h > $bottom) {
                $pdf->addPage();
                $y = $titles(self::nextHead($pdf, $report));
            }
            $row($cells, $y, $strong, $strong ? 'F7F3E6' : ($i % 2 && !$plan['bold'] ? 'FBF9F3' : null));
            $y += $h;
            $pdf->box(self::MARGIN, $y - 0.4, $all, 0.4, self::LINE);
        }
        if ($plan['totals'] !== null) {
            if ($y + $height($plan['totals'], true) > $bottom) {
                $pdf->addPage();
                $y = $titles(self::nextHead($pdf, $report));
            }
            $pdf->box(self::MARGIN, $y - 0.4, $all, 1.2, self::INK);
            $y += $row($plan['totals'], $y + 0.8, true, 'F7F3E6') + 0.8;
        }
        if (count($plan['rows']) > 1 && !$plan['bold']) {
            $pdf->text(self::MARGIN, $y + 5, __('Rows: :n', [':n' => number_format(count($plan['rows']))]), 7.5, false, self::MUTED);
            $y += 16;
        }
        return $y;
    }
}
