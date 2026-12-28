<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Lang;

/**
 * Settings → Names and texts: the admin changes any name or sentence written in the system, in Arabic and in English.
 * A changed text is kept in custom_texts and Lang shows it instead of the original everywhere: pages, bell, emails, Excel.
 */
final class CustomTexts
{
    public const LANGS = ['ar', 'en'];
    public const MAX = 1000;

    /** The names people see most, shown first: the whole menu (Nav), then what the system calls its things. */
    public const NAMES = [
        'Home', 'Employees', 'All employees', 'Core staff', 'Collectors', 'Messages to employees', 'Import from Excel',
        'Attendance', 'Daily', 'Monthly', 'Punch log', 'Team hours', 'Fingerprint terminals',
        'Requests', 'Approvals', 'Leaves', 'Leave balances', 'Permissions', 'Missions', 'Payroll', 'Complaints', 'Complaints and requests',
        'Company', 'Clients', 'Teams', 'Branches', 'Departments', 'Shifts', 'Public holidays', 'Leave types',
        'Settings', 'General', 'Attendance and pay rules', 'Email notifications', 'Emails: when and to whom', 'Names and texts', 'Users and permissions',
        'My page', 'My day', 'My attendance', 'My leaves', 'My permissions', 'My missions', 'My payslips', 'My messages', 'My complaints and requests',
        'My fingerprint', 'My team', 'My teams', 'My requests', 'Payslips', 'Messages',
        'Employee', 'Employee code', 'Job title', 'Department', 'Client', 'Team', 'Branch', 'Shift', 'Hire date', 'Base salary', 'Allowances',
        'Team leader', 'Head of collection', 'Administrative manager', 'HR', 'Finance', 'CEO',
        'Leave', 'Permission', 'Mission', 'Overtime', 'Present', 'Absent', 'Late', 'Check in', 'Check out',
    ];

    /** The English of the few texts whose key is not English itself. */
    private const ENGLISH = ['kind:bank' => 'Bank', 'kind:company' => 'Company'];

    /**
     * Every text of the system by its number: the original and what is shown now, in each language.
     * @return array<string, array{id:string, key:string, original:array<string,string>, now:array<string,string>, changed:bool}>
     */
    public static function all(): array
    {
        $custom = ['ar' => Lang::custom('ar'), 'en' => Lang::custom('en')];
        $out = [];
        foreach (require BASE_PATH . '/lang/ar.php' as $key => $arabic) {
            $key = (string) $key;
            $original = ['ar' => $arabic, 'en' => self::ENGLISH[$key] ?? $key];
            $now = ['ar' => $custom['ar'][$key] ?? $original['ar'], 'en' => $custom['en'][$key] ?? $original['en']];
            $id = self::id($key);
            $out[$id] = ['id' => $id, 'key' => $key, 'original' => $original, 'now' => $now, 'changed' => $now !== $original];
        }
        return $out;
    }

    public static function id(string $key): string
    {
        return substr(sha1($key), 0, 16);
    }

    /** @return list<array> the main names, in the order of the menu */
    public static function names(array $all): array
    {
        return array_values(array_filter(array_map(static fn ($key) => $all[self::id($key)] ?? null, self::NAMES)));
    }

    /**
     * The texts with all of these words in one of the languages, now or originally: the closest first. The spelling of the
     * Arabic letters does not matter, and a number is skipped: the text has :n where the page shows 3.
     * @return list<array>
     */
    public static function search(array $all, string $query): array
    {
        $query = self::plain($query);
        $words = array_filter(explode(' ', $query), static fn ($w) => $w !== '');
        $words = array_filter($words, static fn ($w) => !ctype_digit($w)) ?: $words;
        if (!$words) {
            return [];
        }
        $found = [];
        foreach ($all as $t) {
            $best = null;
            foreach (self::LANGS as $lang) {
                foreach (array_unique([$t['now'][$lang], $t['original'][$lang]]) as $text) {
                    $text = self::plain($text);
                    foreach ($words as $w) {
                        if (!str_contains($text, $w)) {
                            continue 2;
                        }
                    }
                    $rank = [$text === $query ? 0 : (str_starts_with($text, $query) ? 1 : (str_contains($text, $query) ? 2 : 3)), mb_strlen($text)];
                    $best = $best === null ? $rank : min($best, $rank);
                }
            }
            if ($best !== null) {
                $found[] = [$best, $t];
            }
        }
        usort($found, static fn ($a, $b) => $a[0] <=> $b[0]);
        return array_column($found, 1);
    }

    /**
     * The texts in which a word would change to another one, with 'new' = what they would become. Nothing is saved.
     * @return list<array>
     */
    public static function replacing(array $all, string $from, string $to): array
    {
        $out = [];
        foreach ($all as $t) {
            $new = array_map(static fn ($text) => self::replaceWord($text, $from, $to), $t['now']);
            if ($new !== $t['now']) {
                $out[] = $t + ['new' => $new];
            }
        }
        usort($out, static fn ($a, $b) => mb_strlen($a['now']['ar']) <=> mb_strlen($b['now']['ar']));
        return $out;
    }

    /**
     * "mission" → "task" also makes "Missions" "Tasks", but leaves "permission" alone. An Arabic word is also changed after
     * ال, و, ب … and in any spelling of its letters. Where the new word is written already nothing changes, nor inside :name.
     */
    private static function replaceWord(string $text, string $from, string $to): string
    {
        [$from, $to] = [self::clean($from), self::clean($to)];
        if ($from === '' || $to === '') {
            return $text;
        }
        $pattern = static function (string $word): string {
            $p = strtr(preg_quote($word, '/'), ['ا' => '[اأإآ]', 'أ' => '[اأإآ]', 'إ' => '[اأإآ]', 'آ' => '[اأإآ]', 'ه' => '[هة]', 'ة' => '[هة]', 'ي' => '[يى]', 'ى' => '[يى]']);
            return (preg_match('/^[A-Za-z]/', $word) ? '(?<![A-Za-z])' : '') . $p . (preg_match('/[A-Za-z]$/', $word) ? '(?=s?(?![A-Za-z]))' : '');
        };
        $lower = !preg_match('/^[A-Z]{2}/', $to); // "HR" stays "HR" inside a sentence
        return (string) preg_replace_callback(
            '/(:[a-z][a-z_]*)|(' . $pattern($to) . ')|' . $pattern($from) . '/iu',
            static fn ($m) => ($m[1] ?? '') !== '' || ($m[2] ?? '') !== '' ? $m[0]
                : (ctype_upper($m[0][0]) ? ucfirst($to) : (ctype_lower($m[0][0]) && $lower ? lcfirst($to) : $to)),
            $text
        );
    }

    /** The parts of a text that the system fills in (:n, :name …). @return list<string> */
    public static function parts(string $text): array
    {
        return preg_match_all('/:[a-z][a-z_]*/', $text, $m) ? array_values(array_unique($m[0])) : [];
    }

    /**
     * Saves what the page sent: language → number → text, and what the page showed before ($was), so that a page left open
     * does not undo what was changed since. An empty text, or the original one, brings the original back.
     * @return array{saved:int, restored:int, names:array<string,string>, wrong:array<string, array<string, array{value:string, why:string}>>}
     *     names: short texts that changed, old → new; wrong[id][lang] was not saved
     */
    public static function save(array $texts, array $was = []): array
    {
        $all = self::all();
        $out = ['saved' => 0, 'restored' => 0, 'names' => [], 'wrong' => []];
        foreach (self::LANGS as $lang) {
            foreach (is_array($texts[$lang] ?? null) ? $texts[$lang] : [] as $id => $value) {
                $t = $all[(string) $id] ?? null;
                if ($t === null || !is_string($value)) {
                    continue;
                }
                $value = self::clean($value);
                $original = $t['original'][$lang];
                $before = $was[$lang][$id] ?? null;
                if ($value === self::clean($t['now'][$lang]) || (is_string($before) && $value === self::clean($before))) {
                    continue;
                }
                if ($value === '' || $value === self::clean($original)) {
                    $out['restored'] += DB::run('DELETE FROM custom_texts WHERE lang = ? AND id = ?', [$lang, $t['id']])->rowCount();
                    $out['names'][$t['now'][$lang]] = $original;
                    continue;
                }
                $lost = array_values(array_filter(self::parts($original), static fn ($p) => !in_array($p, self::parts($value), true)));
                $why = match (true) {
                    $lost !== [] => __('Keep :parts as it is: the system puts a number or a name there.', [':parts' => implode(' ', $lost)]),
                    (bool) preg_match('/[<>]/', $value) => __('The signs < and > are not allowed.'),
                    mb_strlen($value) > self::MAX => __('The text is too long.'),
                    default => null,
                };
                if ($why !== null) {
                    $out['wrong'][$t['id']][$lang] = ['value' => mb_substr($value, 0, self::MAX), 'why' => $why];
                    continue;
                }
                DB::run('INSERT INTO custom_texts (lang, id, source, value, updated_at) VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', [$lang, $t['id'], $t['key'], $value, now()]);
                $out['saved']++;
                $out['names'][$t['now'][$lang]] = $value;
            }
        }
        $out['names'] = array_filter($out['names'], static fn ($to, $from) => mb_strlen((string) $from) <= 40 && self::parts($from . $to) === [], ARRAY_FILTER_USE_BOTH);
        Lang::reset();
        return $out;
    }

    /** One line, without the odd spaces a copied text carries. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Importer::norm($text)));
    }
}
