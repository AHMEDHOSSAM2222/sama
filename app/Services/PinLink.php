<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;

/**
 * Links the numbers (user ID / PIN) people have on the fingerprint terminals to employees.
 *
 * A row per number known from a terminal's list of people or from its punches, with the name typed on the
 * terminal, its recent punches, the employee who has it now and, when none (or the names clearly differ),
 * a suggested employee: same name, or an employee code equal to the number.
 * Saving moves the number's punches to the chosen employee (from the employee's hire date); nothing on the
 * terminals is deleted, so fingerprints are never lost.
 *
 * A number that is an employee's code (code 30 = number 30) is linked without anyone doing it: see auto().
 */
final class PinLink
{
    public const RECENT_DAYS = 90;

    /** Joined name prefixes: "عبد الله" = "عبدالله", "abd el rahman" = "abdelrahman". */
    private const JOIN = ['عبد', 'ابو', 'abd', 'abdel', 'abdul', 'abu', 'abo', 'el', 'al'];

    /**
     * @return array{rows: list<array>, employees: list<array>, missing: list<array>, read: bool}
     *         rows sorted by number; missing = active employees no terminal has; read = some terminal's list is known
     */
    public static function build(): array
    {
        $rows = [];
        $row = static function (string $pin) use (&$rows): void {
            $rows[$pin] ??= ['pin' => $pin, 'names' => [], 'devices' => [], 'admin' => false, 'on_device' => false,
                'punches' => 0, 'last' => null, 'unknown' => 0];
        };
        foreach (DB::all('SELECT u.pin, u.name, u.privilege, d.name AS device FROM device_users u JOIN devices d ON d.id = u.device_id ORDER BY d.id') as $u) {
            $pin = (string) $u['pin'];
            $row($pin);
            $rows[$pin]['on_device'] = true;
            $rows[$pin]['devices'][] = $u['device'];
            $rows[$pin]['admin'] = $rows[$pin]['admin'] || (int) $u['privilege'] > 0;
            if ($u['name'] !== null && $u['name'] !== '' && !in_array($u['name'], $rows[$pin]['names'], true)) {
                $rows[$pin]['names'][] = (string) $u['name'];
            }
        }
        $since = add_days(today(), -self::RECENT_DAYS) . ' 00:00:00';
        foreach (DB::all("SELECT device_pin AS pin, COUNT(*) AS n, MAX(punch_time) AS last FROM attendance_logs
                           WHERE source = 'device' AND punch_time >= ? AND device_pin IS NOT NULL AND device_pin <> '' GROUP BY device_pin", [$since]) as $p) {
            $row((string) $p['pin']);
            $rows[$p['pin']]['punches'] = (int) $p['n'];
            $rows[$p['pin']]['last'] = $p['last'];
        }
        foreach (DB::all("SELECT device_pin AS pin, COUNT(*) AS n, MAX(punch_time) AS last FROM attendance_logs
                           WHERE employee_id IS NULL AND source = 'device' AND device_pin IS NOT NULL AND device_pin <> '' GROUP BY device_pin") as $p) {
            $row((string) $p['pin']);
            $rows[$p['pin']]['unknown'] = (int) $p['n'];
            $rows[$p['pin']]['last'] = max((string) $rows[$p['pin']]['last'], (string) $p['last']);
        }

        $check = self::plan()['check'];
        foreach (array_keys($check) as $pin) {   // also when nobody punched with it lately
            $row((string) $pin);
        }

        // Recognize actual code-based matches without changing the employee's Device PIN.
        $codeMatches = [];
        foreach (DB::all("SELECT DISTINCT a.device_pin, a.employee_id, d.name
                            FROM attendance_logs a JOIN devices d ON d.id = a.device_id
                           WHERE d.attendance_only = 1 AND a.source = 'device' AND a.punch_time >= ?
                             AND a.employee_id IS NOT NULL AND a.device_pin IS NOT NULL", [$since]) as $match) {
            $pin = $match['device_pin'];
            if (isset($rows[$pin])) {
                $rows[$pin]['devices'][] = $match['name'];
                $codeMatches[$pin][$match['employee_id']] = true;
            }
        }

        $employees = DB::all(
            'SELECT e.id, e.code, e.first_name, e.last_name, e.status, e.hire_date, e.device_pin, t.name AS team, c.name AS company
               FROM employees e LEFT JOIN teams t ON t.id = e.team_id LEFT JOIN companies c ON c.id = e.company_id
              ORDER BY e.status, e.first_name, e.last_name'
        );
        $byPin = $byToken = [];
        foreach ($employees as $i => $e) {
            $employees[$i]['tokens'] = self::tokens(full_name($e));
            if ($e['device_pin'] !== null && $e['device_pin'] !== '') {
                $byPin[(string) $e['device_pin']] = $i;
            }
            foreach (array_unique($employees[$i]['tokens']) as $t) {
                $byToken[$t][] = $i;
            }
        }
        foreach ($employees as $i => $e) {
            $pin = $e['code'];
            if ($e['status'] === 'active' && isset($codeMatches[$pin][$e['id']]) && count($codeMatches[$pin]) === 1
                && !$rows[$pin]['unknown'] && !isset($byPin[$pin])) {
                $byPin[$pin] = $i;
            }
        }
        foreach ($byPin as $pin => $i) {
            if (isset($rows[$pin]) && (string) $pin === (string) $employees[$i]['code']) {
                $rows[$pin]['by_code'] = true;
            }
        }
        $listed = (bool) array_filter($rows, static fn ($r) => $r['on_device']);
        foreach ($rows as $pin => &$r) {
            $r['employee'] = isset($byPin[$pin]) ? $employees[$byPin[$pin]] : null;
            $r['linkable'] = (bool) preg_match('/^[A-Za-z0-9]{1,24}$/', (string) $pin);
            $r['conflict'] = count(array_unique(array_map(static fn ($n) => implode(' ', self::tokens($n)), $r['names']))) > 1;
            $r['tokens'] = $r['names'] ? self::tokens($r['names'][0]) : [];
            $r['mismatch'] = $r['employee'] !== null && $r['tokens'] && self::sameScript($r['tokens'], $r['employee']['tokens'])
                && !self::overlap($r['tokens'], $r['employee']['tokens']);
            $r['suggest'] = $r['reason'] = null;
        }
        unset($r);
        // An employee is taken (not suggested for another number) when their number is on a terminal with their name,
        // or (before any terminal's list is read) when it punches. A number someone else has on the terminal does not count.
        $taken = [];
        foreach ($rows as $pin => $r) {
            if (isset($byPin[$pin]) && !$r['mismatch'] && ($r['on_device'] || !$listed)) {
                $taken[$byPin[$pin]] = true;
            }
        }

        $suggested = [];
        foreach ($rows as $pin => &$r) {
            $tokens = $r['tokens'];
            if (($r['employee'] !== null && !$r['mismatch']) || !$r['linkable']) {
                continue;
            }
            $found = self::byName($tokens, $employees, $byToken, $taken);
            $reason = 'name';
            if ($found === null && !$r['mismatch']) {
                $found = self::byCode((string) $pin, $employees, $taken, $tokens);
                $reason = 'code';
            }
            if ($found !== null && ($r['employee'] === null || $found !== $byPin[$pin])) {
                $r['suggest'] = $employees[$found];
                $r['reason'] = $reason;
                $suggested[$found][] = $pin;
            }
        }
        unset($r);
        // One employee suggested for several numbers: keep the one with punches, if only one has them.
        foreach ($suggested as $pins) {
            if (count($pins) > 1) {
                $used = array_values(array_filter($pins, static fn ($p) => $rows[$p]['punches'] + $rows[$p]['unknown'] > 0));
                foreach ($pins as $p) {
                    if (count($used) !== 1 || $used[0] !== $p) {
                        $rows[$p]['suggest'] = $rows[$p]['reason'] = null;
                    }
                }
            }
        }
        $index = array_column($employees, null, 'id');
        foreach ($rows as $pin => &$r) {
            $r['why'] = $check[$pin]['why'] ?? null;
            if ($r['why'] !== null && $r['why'] !== 'two') {   // an employee's code, but not linked by itself
                [$r['suggest'], $r['reason']] = [$index[$check[$pin]['id']], 'code'];
            }
        }
        unset($r);
        foreach ($rows as &$r) {
            $r['state'] = match (true) {
                $r['why'] !== null => 'code',
                $r['mismatch'] => 'mismatch',
                $r['employee'] !== null => 'linked',
                $r['suggest'] !== null => 'suggested',
                default => 'unlinked',
            };
        }
        unset($r);
        uksort($rows, static fn ($a, $b) => strnatcmp((string) $a, (string) $b));

        $onDevice = array_filter($rows, static fn ($r) => $r['on_device']);
        $missing = $onDevice ? array_values(array_filter($employees, static fn ($e) => $e['status'] === 'active'
            && empty($rows[$e['code']]['by_code'])
            && ($e['device_pin'] === null || $e['device_pin'] === '' || !isset($onDevice[$e['device_pin']])))) : [];
        return ['rows' => array_values($rows), 'employees' => $employees, 'missing' => $missing, 'read' => (bool) $onDevice];
    }

    /**
     * Links numbers to employees. Each employee has one number; nothing is deleted from the terminals.
     * @param array<string, string> $changes number => employee code (or exact name); '' = not linked
     * @param bool $byHand HR chose them: auto() leaves these numbers alone from now on
     * @return array{linked:int, unlinked:int, moved:int, errors:list<string>}
     */
    public static function apply(array $changes, bool $byHand = true): array
    {
        $result = ['linked' => 0, 'unlinked' => 0, 'moved' => 0, 'errors' => []];
        $plan = [];
        foreach ($changes as $pin => $who) {
            $pin = trim((string) $pin);
            $who = trim((string) $who);
            if (!preg_match('/^[A-Za-z0-9]{1,24}$/', $pin)) {
                continue;
            }
            $new = null;
            if ($who !== '') {
                $new = self::find($who);
                if ($new === null) {
                    $result['errors'][] = __('Number :pin: no employee ":who".', [':pin' => $pin, ':who' => $who]);
                    continue;
                }
            }
            $old = DB::one('SELECT * FROM employees WHERE device_pin = ?', [$pin]);
            if (($old['id'] ?? null) === ($new['id'] ?? null)) {
                continue;
            }
            $plan[$pin] = ['new' => $new, 'old' => $old];
        }
        // One number per employee.
        $count = [];
        foreach ($plan as $p) {
            if ($p['new']) {
                $count[$p['new']['id']] = ($count[$p['new']['id']] ?? 0) + 1;
            }
        }
        foreach ($plan as $pin => $p) {
            if ($p['new'] && $count[$p['new']['id']] > 1) {
                $result['errors'][] = __(':name was chosen for more than one number (:pin). An employee has one number on the terminals.', [
                    ':name' => full_name($p['new']), ':pin' => $pin,
                ]);
                unset($plan[$pin]);
            }
        }
        if (!$plan) {
            return $result;
        }

        DB::tx(static function () use ($plan, $byHand, &$result): void {
            $ids = [];
            foreach ($plan as $p) {
                foreach (['new', 'old'] as $k) {
                    if ($p[$k]) {
                        $ids[(int) $p[$k]['id']] = true;
                    }
                }
            }
            $ids = array_keys($ids);
            DB::run('UPDATE employees SET device_pin = NULL WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
            foreach ($plan as $pin => $p) {
                if ($byHand) {
                    self::chose((string) $pin, $p['new'] ? (int) $p['new']['id'] : null);
                }
                $old = $p['old'] ? (int) $p['old']['id'] : null;
                if ($p['new']) {
                    // The number the employee leaves: when the terminal has someone else's name on it, its punches were
                    // that person's, not this employee's (they become unknown until that number is linked).
                    $left = (string) ($p['new']['device_pin'] ?? '');
                    $others = $left !== '' && !isset($plan[$left]) ? self::otherPerson($left, $p['new']) : [];
                    if ($others) {   // only the punches from the terminals that have the other person's name
                        $result['moved'] += DB::run("UPDATE attendance_logs SET employee_id = NULL WHERE source = 'device' AND device_pin = ? AND employee_id = ?
                                                      AND device_id IN (" . implode(',', array_fill(0, count($others), '?')) . ')',
                            [$left, $p['new']['id'], ...$others])->rowCount();
                    }
                    DB::update('employees', ['device_pin' => (string) $pin], 'id = ?', [$p['new']['id']]);
                    // The number's punches follow it, except those from before the employee was hired.
                    $sql = "UPDATE attendance_logs SET employee_id = ? WHERE source = 'device' AND device_pin = ? AND "
                        . ($old ? '(employee_id IS NULL OR employee_id = ?)' : 'employee_id IS NULL');
                    $args = $old ? [$p['new']['id'], $pin, $old] : [$p['new']['id'], $pin];
                    if (!empty($p['new']['hire_date'])) {
                        $sql .= ' AND punch_time >= ?';
                        $args[] = $p['new']['hire_date'] . ' 00:00:00';
                    }
                    $result['moved'] += DB::run($sql, $args)->rowCount();
                    $result['linked']++;
                } else {
                    $result['moved'] += DB::run("UPDATE attendance_logs SET employee_id = NULL WHERE source = 'device' AND device_pin = ? AND employee_id = ?", [$pin, $old])->rowCount();
                    $result['unlinked']++;
                }
            }
        });

        // The terminals show the employee's name for the number (fingerprints stay as they are).
        if (Settings::bool('auto_sync_devices')) {
            foreach ($plan as $pin => $p) {
                if ($p['new'] && $p['new']['status'] === 'active') {
                    DeviceService::queueAll(DeviceService::userCommand(['device_pin' => (string) $pin] + $p['new']));
                }
            }
        }
        return $result;
    }

    /** HR decided who has this number (null: nobody). An employee has one number, so an older choice for them ends. */
    public static function chose(string $pin, ?int $employeeId): void
    {
        if ($employeeId !== null) {
            DB::run('DELETE FROM pin_choices WHERE employee_id = ? AND pin <> ?', [$employeeId, $pin]);
        }
        DB::run('REPLACE INTO pin_choices (pin, employee_id, chosen_at) VALUES (?, ?, ?)', [$pin, $employeeId, now()]);
    }

    /**
     * Gives every active employee whose code is a number that number on the terminals (code 30 = number 30), with its
     * punches. Runs after anything that can bring a new number: a punch nobody has, a terminal's list of people, an
     * added or changed employee, an import, an update of the system. What it must not decide alone is in plan()['check'].
     * @return array{linked:int, moved:int}
     */
    public static function auto(): array
    {
        $plan = self::plan();
        if (!$plan['link']) {
            return ['linked' => 0, 'moved' => 0];
        }
        $result = self::apply($plan['link'], false);
        $lost = $plan['lost'];   // they only carried the number, never used it: a free one instead
        foreach ($lost ? DB::all("SELECT * FROM employees WHERE status = 'active' AND device_pin IS NULL AND id IN (" . DB::in($lost) . ')', $lost) : [] as $e) {
            $e['device_pin'] = DeviceService::freePin((int) $e['id']);
            DB::update('employees', ['device_pin' => $e['device_pin']], 'id = ?', [$e['id']]);
            DeviceService::syncEmployee($e);
        }
        if ($result['linked'] && $plan['seen']) {   // HR can look at them on the page
            Notifier::users(array_column(Auth::usersWith('devices'), 'id'), 'numbers_linked', ['n' => $plan['seen']], '/devices/link?show=linked');
        }
        return ['linked' => $result['linked'], 'moved' => $result['moved']];
    }

    /**
     * Which numbers auto() links to the employee with that code, and which ones wait for HR on the page:
     * numbers with someone else's name on a terminal or two people's names on two terminals ("name"), numbers another
     * employee already punches with ("held"), and employees who already punch with another number ("other"). Also numbers
     * already linked to their code when a terminal has someone else's name for them ("two"): the same number may be another
     * person in another branch, whose list came later.
     * Numbers HR linked or unlinked by hand are in neither.
     * @return array{link:array<string,string>, lost:list<int>, seen:int, check:array<string, array{id:int, why:string}>}
     */
    public static function plan(): array
    {
        $plan = ['link' => [], 'lost' => [], 'seen' => 0, 'check' => []];
        foreach (DB::all("SELECT e.id, e.code, e.first_name, e.last_name, u.name FROM employees e JOIN device_users u ON u.pin = e.device_pin
                           WHERE e.status = 'active' AND e.device_pin = e.code AND u.name IS NOT NULL
                             AND NOT EXISTS (SELECT 1 FROM pin_choices c WHERE c.pin = e.code AND c.employee_id = e.id)") as $e) {
            if (self::clash((string) $e['name'], full_name($e))) {
                $plan['check'][$e['code']] = ['id' => (int) $e['id'], 'why' => 'two'];
            }
        }
        $people = DB::all("SELECT * FROM employees WHERE status = 'active' AND code REGEXP '^[0-9]{1,24}$' AND (device_pin IS NULL OR device_pin <> code)");
        if (!$people) {
            return $plan;
        }
        $pins = [];
        foreach ($people as $e) {
            foreach ([$e['code'], $e['device_pin']] as $pin) {
                if ((string) $pin !== '') {
                    $pins['#' . $pin] = (string) $pin;   // "#": a key that stays text ("007" and "7" are two numbers)
                }
            }
        }
        $names = $used = $chosen = $holder = [];
        foreach (array_chunk(array_values($pins), 1000) as $part) {
            $in = DB::in($part);
            foreach (DB::all("SELECT pin, name FROM device_users WHERE pin IN ($in)", $part) as $u) {
                $names['#' . $u['pin']][] = (string) $u['name'];
            }
            foreach (DB::all("SELECT DISTINCT device_pin FROM attendance_logs WHERE source = 'device' AND device_pin IN ($in)", $part) as $p) {
                $used['#' . $p['device_pin']] = true;
            }
            foreach (DB::all("SELECT pin, employee_id FROM pin_choices WHERE pin IN ($in)", $part) as $c) {
                $chosen['#' . $c['pin']] = (int) $c['employee_id'];
            }
            foreach (DB::all("SELECT * FROM employees WHERE device_pin IN ($in)", $part) as $e) {
                $holder['#' . $e['device_pin']] = $e;
            }
        }
        $enrolled = array_flip(array_column(DB::all('SELECT DISTINCT employee_id FROM fingerprint_templates'), 'employee_id'));

        // Whether the terminals have this number under the employee's name, and whether under someone else's.
        $named = static function (string $pin, array $e) use ($names): array {
            $own = $other = false;
            foreach ($names['#' . $pin] ?? [] as $name) {
                $x = self::tokens($name);
                $y = self::tokens(full_name($e));
                if ($x && $y && self::sameScript($x, $y)) {
                    self::overlap($x, $y) ? $own = true : $other = true;
                }
            }
            return [$own, $other];
        };
        // Whether an employee really has the number they carry, or only got it from the system when they were added.
        // $elsewhere: there is a sign that it is not theirs (their code is a number on a terminal; the name there is another's).
        $has = static function (array $e, string $pin, bool $elsewhere) use ($names, $used, $chosen, $enrolled, $named): bool {
            $key = '#' . $pin;
            [$own, $other] = $named($pin, $e);
            return match (true) {
                isset($enrolled[$e['id']]), ($chosen[$key] ?? 0) === (int) $e['id'] => true,
                $other && !$own => isset($used[$key]) && !$elsewhere,
                default => isset($used[$key]) || (isset($names[$key]) && !$elsewhere),
            };
        };

        foreach ($people as $e) {
            $pin = (string) $e['code'];
            $key = '#' . $pin;
            $now = (string) $e['device_pin'];
            $other = $holder[$key] ?? null;
            $seen = isset($names[$key]) || isset($used[$key]);
            if ((isset($chosen[$key]) && $chosen[$key] !== (int) $e['id']) || ($now !== '' && ($chosen['#' . $now] ?? 0) === (int) $e['id'])) {
                continue;   // HR decided
            }
            [$own, $someone] = $named($pin, $e);
            $why = match (true) {
                $someone || self::differ($names[$key] ?? []) => 'name',
                $other && $has($other, $pin, $own) => 'held',
                $now !== '' && $has($e, $now, $seen) => 'other',
                default => null,
            };
            if ($why === null) {
                $plan['link'][$pin] = $pin;   // the number => the employee's code
                $plan['seen'] += $seen ? 1 : 0;
                if ($other) {
                    $plan['lost'][] = (int) $other['id'];
                }
            } elseif ($seen) {
                $plan['check'][$pin] = ['id' => (int) $e['id'], 'why' => $why];
            }
        }
        return $plan;
    }

    /** The numbers waiting for HR that can go to the employees with that code; not those that are two people on two terminals. */
    public static function codeChanges(): array
    {
        $out = [];
        foreach (self::plan()['check'] as $pin => $c) {
            if ($c['why'] !== 'two' && !self::twoPeople((string) $pin)) {
                $out[(string) $pin] = (string) $pin;
            }
        }
        return $out;
    }

    /** auto() where a failure must not stop the work around it (saving punches, updating the system). */
    public static function autoQuietly(): void
    {
        try {
            self::auto();
        } catch (\Throwable $e) {
            error_log('link by employee code: ' . $e->getMessage());
        }
    }

    /** After an update of the system: the links HR made by hand before stay as they are. */
    public static function keepOldLinks(): void
    {
        // The system gives a new employee their record's number; any other number that is on a terminal came from HR.
        DB::run("INSERT IGNORE INTO pin_choices (pin, employee_id, chosen_at)
                 SELECT e.device_pin, e.id, ? FROM employees e
                  WHERE e.device_pin IS NOT NULL AND e.device_pin <> '' AND e.device_pin <> CAST(e.id AS CHAR) COLLATE utf8mb4_unicode_ci AND e.device_pin <> e.code
                    AND (EXISTS (SELECT 1 FROM device_users u WHERE u.pin = e.device_pin)
                         OR EXISTS (SELECT 1 FROM attendance_logs a WHERE a.device_pin = e.device_pin AND a.source = 'device'))", [now()]);
    }

    /** One number that is clearly two people: different names on two terminals. */
    public static function twoPeople(string $pin): bool
    {
        return self::differ(array_column(DB::all("SELECT name FROM device_users WHERE pin = ? AND name IS NOT NULL", [$pin]), 'name'));
    }

    private static function differ(array $names): bool
    {
        foreach ($names as $i => $a) {
            foreach (array_slice($names, $i + 1) as $b) {
                if (self::clash($a, $b)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The suggestion for every number that has one and no employee yet. */
    public static function suggestions(): array
    {
        $out = [];
        foreach (self::build()['rows'] as $r) {
            if ($r['state'] === 'suggested') {
                $out[(string) $r['pin']] = (string) $r['suggest']['code'];
            }
        }
        return $out;
    }

    /** Words of a name, for comparing: lower case, one spelling of each Arabic letter, no marks. */
    public static function tokens(string $name): array
    {
        $s = mb_strtolower($name);
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ـ' => '']);
        $s = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $s);
        $s = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        $words = preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        for ($i = 0, $n = count($words); $i < $n; $i++) {
            $w = $words[$i];
            while (in_array($w, self::JOIN, true) && $i + 1 < $n) {
                $w .= $words[++$i];
            }
            $out[] = $w;
        }
        return $out;
    }

    /** Two names that are clearly different people: both in the same letters, no word in common. */
    public static function clash(string $a, string $b): bool
    {
        $x = self::tokens($a);
        $y = self::tokens($b);
        return $x && $y && self::sameScript($x, $y) && !self::overlap($x, $y);
    }

    private static function find(string $who): ?array
    {
        $emp = DB::one('SELECT * FROM employees WHERE code = ?', [$who]);
        if ($emp) {
            return $emp;
        }
        $same = DB::all("SELECT * FROM employees WHERE TRIM(CONCAT(first_name, ' ', last_name)) = ? LIMIT 2", [$who]);
        return count($same) === 1 ? $same[0] : null;
    }

    /** @return list<int> the terminals that have this number under a clearly different person's name than the employee's */
    public static function otherPerson(string $pin, array $emp): array
    {
        $name = full_name($emp);
        $ids = [];
        foreach (DB::all("SELECT device_id, name FROM device_users WHERE pin = ? AND name IS NOT NULL AND name <> ''", [$pin]) as $u) {
            if (self::clash((string) $u['name'], $name)) {
                $ids[] = (int) $u['device_id'];
            }
        }
        return $ids;
    }

    /** The one employee whose name contains every word of the terminal's name (its last word may be cut short). */
    private static function byName(array $tokens, array $employees, array $byToken, array $taken): ?int
    {
        if (!$tokens || (count($tokens) === 1 && mb_strlen($tokens[0]) < 3)) {
            return null;
        }
        $found = [];
        foreach ($byToken[$tokens[0]] ?? [] as $i) {
            if (!isset($taken[$i]) && self::covers($tokens, $employees[$i]['tokens'])) {
                $found[$i] = $i;
            }
        }
        if (count($found) > 1) {   // several: the one whose first name is the terminal's first word
            $found = array_filter($found, static fn ($i) => ($employees[$i]['tokens'][0] ?? '') === $tokens[0]);
        }
        return count($found) === 1 ? (int) reset($found) : null;
    }

    /** The one free employee whose code is the number (E0105 = 105), when the terminal's name does not say otherwise. */
    private static function byCode(string $pin, array $employees, array $taken, array $tokens): ?int
    {
        $num = static fn (string $s): ?string => preg_match('/^[A-Za-z\-_]*0*(\d+)$/', $s, $m) ? $m[1] : null;
        $want = $num($pin) ?? strtolower($pin);
        $found = [];
        foreach ($employees as $i => $e) {
            $code = (string) $e['code'];
            if (!isset($taken[$i]) && (strtolower($code) === strtolower($pin) || $num($code) === $want)
                && !($tokens && self::sameScript($tokens, $e['tokens']) && !self::overlap($tokens, $e['tokens']))) {
                $found[] = $i;
            }
        }
        return count($found) === 1 ? $found[0] : null;
    }

    private static function covers(array $terminal, array $employee): bool
    {
        $last = count($terminal) - 1;
        foreach ($terminal as $k => $t) {
            $ok = in_array($t, $employee, true);
            if (!$ok && $k === $last && mb_strlen($t) >= 2) {   // terminals keep 8 or 24 bytes of the name
                foreach ($employee as $w) {
                    if (str_starts_with($w, $t)) {
                        $ok = true;
                        break;
                    }
                }
            }
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    private static function overlap(array $a, array $b): bool
    {
        foreach ($a as $x) {
            foreach ($b as $y) {
                // the same word, one cut short, or an initial ("M. Saeed" = "Mahmoud Saeed")
                $lx = mb_strlen($x);
                $ly = mb_strlen($y);
                if ($x === $y || (($lx >= 3 || $lx === 1) && str_starts_with($y, $x)) || (($ly >= 3 || $ly === 1) && str_starts_with($x, $y))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Both names in Arabic letters, or both in Latin letters: otherwise they cannot be compared. */
    private static function sameScript(array $a, array $b): bool
    {
        $arabic = static fn (array $t) => (bool) preg_match('/\p{Arabic}/u', implode('', $t));
        $latin = static fn (array $t) => (bool) preg_match('/[a-z]/', implode('', $t));
        return ($arabic($a) && $arabic($b)) || ($latin($a) && $latin($b));
    }
}
