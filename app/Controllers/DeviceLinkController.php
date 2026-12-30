<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\DevicePull;
use App\Services\PinLink;

/** "Link terminal numbers": which employee each number on the fingerprint terminals belongs to. */
final class DeviceLinkController
{
    private const FILTERS = ['all', 'unlinked', 'suggested', 'code', 'mismatch', 'linked'];

    public function index(): void
    {
        Auth::requirePermission('devices');
        $data = PinLink::build();
        $rows = $data['rows'];
        $counts = array_fill_keys(self::FILTERS, 0);
        $counts['all'] = count($rows);
        $unknown = 0;
        foreach ($rows as $r) {
            $counts[$r['state']]++;
            $unknown += $r['unknown'];
        }
        $counts['unlinked'] += $counts['suggested'];   // "Not linked" includes the ones with a suggestion

        $show = in_array(input('show'), self::FILTERS, true) ? (string) input('show') : 'all';
        $q = mb_strtolower(trim((string) input('q', '')));
        $rows = array_values(array_filter($rows, static function (array $r) use ($show, $q): bool {
            if ($show === 'unlinked' ? !in_array($r['state'], ['unlinked', 'suggested'], true) : ($show !== 'all' && $r['state'] !== $show)) {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $hay = [(string) $r['pin'], ...$r['names'], ...$r['devices']];
            foreach (['employee', 'suggest'] as $k) {
                if ($r[$k]) {
                    $hay[] = (string) $r[$k]['code'];
                    $hay[] = full_name($r[$k]);
                }
            }
            return str_contains(mb_strtolower(implode(' ', $hay)), $q);
        }));

        if (input('export')) {
            report_download('terminal-numbers-' . today(), __('Terminal numbers'), ['headers' => ['Number on the terminal', 'Name on the terminal', 'Terminals', 'Punches (90 days)', 'Last punch', 'Code', 'Employee', 'Status'],
                'rows' => array_map(static fn ($r) => [
                    (string) $r['pin'], implode(' / ', $r['names']), implode(', ', array_unique($r['devices'])), $r['punches'], excel_time($r['last'], true),
                    $r['employee']['code'] ?? '', $r['employee'] ? full_name($r['employee']) : '', __(self::stateLabel($r['state'])),
                ], $rows)]);
        }

        [$page, $pager] = paginate($rows, 100);
        view('devices/link', [
            'title' => __('Link terminal numbers'),
            'rows' => $page,
            'pager' => $pager,
            'counts' => $counts,
            'unknown' => $unknown,
            'show' => $show,
            'byCode' => $counts['code'] > 0 && PinLink::codeChanges() !== [],
            'q' => (string) input('q', ''),
            'employees' => $data['employees'],
            'missing' => $data['missing'],
            'read' => $data['read'],
            'pullDevices' => (int) DB::val("SELECT COUNT(*) FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL"),
            'stateLabel' => [self::class, 'stateLabel'],
        ]);
    }

    public function save(): void
    {
        Auth::requirePermission('devices');
        $same = (string) input('same', '');
        if ($same !== '') {   // "Same person": the name on the terminal is theirs, only written differently
            $emp = DB::one('SELECT id, first_name, last_name FROM employees WHERE device_pin = ?', [$same]);
            if ($emp) {
                PinLink::chose($same, (int) $emp['id']);
                flash('success', __('Number :pin stays with :name.', [':pin' => $same, ':name' => full_name($emp)]));
            }
            back('/devices/link');
        }
        if (input('accept') === 'all') {
            $changes = PinLink::suggestions();
        } elseif (input('accept') === 'codes') {
            $changes = PinLink::codeChanges();
        } else {
            $changes = [];
            $was = is_array($_POST['was'] ?? null) ? $_POST['was'] : [];
            foreach (is_array($_POST['pin'] ?? null) ? $_POST['pin'] : [] as $pin => $code) {
                if (is_string($code) && trim($code) !== trim((string) ($was[$pin] ?? ''))) {
                    $changes[(string) $pin] = $code;
                }
            }
        }
        $r = PinLink::apply($changes);
        PinLink::autoQuietly();   // a number this freed may be someone's code
        if ($r['linked'] || $r['unlinked']) {
            flash('success', __(':n numbers linked, :u unlinked. :m punches moved to the right employees.', [
                ':n' => $r['linked'], ':u' => $r['unlinked'], ':m' => $r['moved'],
            ]));
        } elseif (!$r['errors']) {
            flash('success', __('Nothing changed.'));
        }
        if ($r['errors']) {
            flash('error', implode(' ', array_slice($r['errors'], 0, 10)));
        }
        back('/devices/link');
    }

    /** Reads the list of people from every IP terminal now. */
    public function read(): void
    {
        Auth::requirePermission('devices');
        set_time_limit(600);
        $ok = [];
        $failed = [];
        foreach (DB::all("SELECT * FROM devices WHERE mode = 'pull' AND approved = 1 AND ip_address IS NOT NULL ORDER BY id") as $d) {
            try {
                $ok[] = __(':name: :n people', [':name' => $d['name'], ':n' => DevicePull::readUsers($d)]);
            } catch (\Throwable $e) {
                $failed[] = $d['name'] . ': ' . DevicePull::explain($e->getMessage(), $d);
            }
        }
        if ($ok) {
            flash('success', __('Read from the terminals.') . ' ' . implode(' · ', $ok));
        }
        if ($failed) {
            flash('error', implode(' ', $failed));
        }
        if (!$ok && !$failed) {
            flash('error', __('There is no terminal added by IP address to read from.'));
        }
        back('/devices/link');
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'linked' => 'Linked',
            'suggested' => 'Suggestion',
            'code' => 'Needs your check',
            'mismatch' => 'Different name',
            default => 'Not linked',
        };
    }
}
