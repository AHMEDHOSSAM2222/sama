<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\Notifier;
use App\Services\Reports;

/**
 * Team hours (مواعيد التيمات): which teams work on a day and who came in, each team's weekly hours,
 * and special days (a team works on its day off, or is off one day).
 */
final class ScheduleController
{
    public function index(): void
    {
        Auth::requirePermission('attendance', 'attendance_view', 'organization');
        $date = valid_date((string) input('date', '')) ? (string) input('date') : today();
        $company = input('company_id') === 'none' ? 'none' : input_int('company_id');
        // one branch (from the Branches page): its teams, counting only the people who work there
        $branch = input_int('branch_id');
        $branchRow = $branch ? DB::one('SELECT b.id, b.name, b.company_id, c.name AS company FROM branches b LEFT JOIN companies c ON c.id = b.company_id WHERE b.id = ?', [$branch]) : null;
        $branch = $branchRow ? (int) $branchRow['id'] : null;
        if ($branch) {
            $company = null;
        }
        $teams = self::teams($company, $branch);

        // everyone's hours that day: one day for everyone is what the dashboard computes too
        $byTeam = [];
        foreach (AttendanceEngine::compute($date, $date, $branch ? ['branch_id' => $branch] : []) as $row) {
            $emp = $row['employee'];
            $inCompany = match (true) {
                $company === 'none' => $emp['company_id'] === null,
                is_int($company) => (int) $emp['company_id'] === $company,
                default => true,
            };
            if ($inCompany || $emp['team_id']) {
                $byTeam[(int) $emp['team_id']][] = $row;
            }
        }
        $shown = array_flip(array_map(static fn ($t) => (int) $t['id'], $teams));
        $day = [];
        foreach ($teams as $t) {
            $day[(int) $t['id']] = self::dayOf($byTeam[(int) $t['id']] ?? [], $date);
        }
        $noTeam = self::dayOf($byTeam[0] ?? [], $date); // employees without a team (of the chosen company)

        if (export_format()) {
            $leaders = team_leader_names();
            $line = static fn (string $team, ?string $client, ?string $leader, array $d): array
                => [$team, $client, $leader, implode(' · ', array_keys($d['hours'])) ?: __('Day off'), $d['members'], $d['working'], $d['in'], $d['late'], $d['absent'], $d['leave']];
            $lines = array_map(static fn ($t) => $line(($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name'], $t['company'], $leaders[(int) $t['id']] ?? '', $day[(int) $t['id']]), $teams);
            if ($noTeam['members']) {
                $lines[] = $line(__('No team'), null, null, $noTeam);
            }
            report_download("team-hours-$date", __('Team hours'), ['headers' => ['Team', 'Client', 'Team leader', 'Hours', 'Employees', 'Working', 'Came in', 'Late', 'Absent', 'Leave'], 'rows' => $lines],
                ['Period' => Reports::periodLabel($date, $date), 'Branch' => $branchRow['name'] ?? '', 'Client' => is_int($company) ? (string) DB::val('SELECT name FROM companies WHERE id = ?', [$company]) : '']);
        }

        foreach ($teams as &$t) {
            $t['week'] = self::week($t, array_column($byTeam[(int) $t['id']] ?? [], 'employee'));
        }
        unset($t);

        view('schedules/index', [
            'title' => $branchRow ? __('Teams of :branch', [':branch' => $branchRow['name']]) : __('Team hours'),
            'date' => $date,
            'company' => $company,
            'branch' => $branchRow,
            'branches' => branch_list(),
            'companies' => company_list(),
            'teams' => $teams,
            'day' => $day,
            'noTeam' => $noTeam,
            'canEdit' => Auth::can('organization'),
            'afterShift' => self::countsAfterShift(),
            'special' => DB::all(
                'SELECT d.*, t.name, t.company_id, c.name AS company, p.name AS parent FROM team_days d
                   JOIN teams t ON t.id = d.team_id LEFT JOIN companies c ON c.id = t.company_id LEFT JOIN teams p ON p.id = t.parent_id
                  WHERE d.work_date >= ?' . ($shown ? ' AND d.team_id IN (' . implode(',', array_keys($shown)) . ')' : ' AND 0') . '
                  ORDER BY d.work_date, c.name, COALESCE(p.name, t.name), t.parent_id IS NOT NULL, t.name LIMIT 300',
                [min($date, today())]
            ),
        ]);
    }

    /** Saves a team's own weekly hours, or clears them so each member follows their shift again. */
    public function saveTeam(string $id): void
    {
        Auth::requirePermission('organization');
        $team = DB::one('SELECT id, name FROM teams WHERE id = ?', [(int) $id]);
        if (!$team) {
            flash('error', __('Team not found.'));
            redirect('/schedules');
        }
        $back = self::back();
        if (input('uses') !== 'own') {
            DB::update('teams', ['schedule' => null, 'schedule_grace' => null], 'id = ?', [$team['id']]);
            flash('success', __('Hours of :team saved.', [':team' => $team['name']]));
            redirect('/schedules', $back);
        }
        $hours = [];
        $time = static fn ($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
        foreach ((array) ($_POST['on'] ?? []) as $dow) {
            $dow = (int) $dow;
            $from = substr((string) input('from_' . $dow, ''), 0, 5);
            $to = substr((string) input('to_' . $dow, ''), 0, 5);
            if ($dow < 0 || $dow > 6) {
                continue;
            }
            if (!$time($from) || !$time($to) || $from === $to) {
                flash('error', __('Enter a start and an end time for :day.', [':day' => day_name($dow, false)]));
                redirect('/schedules', $back);
            }
            $hours[(string) $dow] = [$from, $to];
        }
        $grace = input_int('schedule_grace') ?? 0;
        if (!$hours || $grace < 0 || $grace > 240) {
            flash('error', $hours ? __('Grace minutes must be between 0 and 240.') : __('Tick at least one day the team works.'));
            redirect('/schedules', $back);
        }
        $days = AttendanceEngine::parseSchedule(json_encode($hours));
        DB::update('teams', ['schedule' => AttendanceEngine::encodeSchedule($days), 'schedule_grace' => $grace], 'id = ?', [$team['id']]);
        flash('success', __('Hours of :team saved.', [':team' => $team['name']]));
        redirect('/schedules', $back);
    }

    /** Special day: chosen teams work other hours on a date (or a few dates), or are off. */
    public function addDay(): void
    {
        $user = Auth::requirePermission('organization');
        $from = (string) input('date', '');
        $to = (string) input('to_date', '') ?: $from;
        $back = ['date' => valid_date($from) ? $from : today()] + array_diff_key(self::back(), ['date' => 1]);
        if (!valid_date($from) || !valid_date($to) || $to < $from || count(date_range($from, $to)) > 62) {
            flash('error', __('Choose a valid date (a range of up to 62 days).'));
            redirect('/schedules', $back);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['team_ids'] ?? [])))));
        $teams = $ids ? DB::all('SELECT id, name, parent_id FROM teams WHERE id IN (' . DB::in($ids) . ')', $ids) : [];
        if (!$teams) {
            flash('error', __('Choose at least one team.'));
            redirect('/schedules', $back);
        }
        $off = input('kind') === 'off';
        $start = substr((string) input('from_time', ''), 0, 5);
        $end = substr((string) input('to_time', ''), 0, 5);
        $time = static fn ($t) => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
        if (!$off && (!$time($start) || !$time($end) || $start === $end)) {
            flash('error', __('Enter the hours the team works that day.'));
            redirect('/schedules', $back);
        }
        $extra = !$off && input('extra') ? 1 : 0;
        $note = mb_substr(trim((string) input('note', '')), 0, 160) ?: null;
        DB::tx(static function () use ($teams, $from, $to, $off, $start, $end, $extra, $note, $user): void {
            foreach (date_range($from, $to) as $d) {
                foreach ($teams as $t) {
                    DB::run(
                        'INSERT INTO team_days (team_id, work_date, start_time, end_time, extra, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE start_time = VALUES(start_time), end_time = VALUES(end_time), extra = VALUES(extra), note = VALUES(note), created_by = VALUES(created_by)',
                        [$t['id'], $d, $off ? null : $start . ':00', $off ? null : $end . ':00', $extra, $note, $user['id']]
                    );
                }
            }
        });
        if (input('notify')) { // the people of each team and of the teams inside it (unless chosen too: they hear about their own)
            $teamIds = array_map(static fn ($t) => (int) $t['id'], $teams);
            $in = DB::in($teamIds);
            foreach ($teams as $t) {
                $people = array_map('intval', array_column(DB::all(
                    "SELECT id FROM employees WHERE status = 'active' AND (team_id = ? OR team_id IN (SELECT id FROM teams WHERE parent_id = ? AND id NOT IN ($in)))",
                    [$t['id'], $t['id'], ...$teamIds]
                ), 'id'));
                Notifier::teamDay($people, [
                    'team' => $t['name'], 'from' => $from, 'to' => $to, 'off' => $off,
                    'hours' => $off ? null : $start . '–' . $end, 'extra' => $extra && self::countsAfterShift(), 'note' => $note,
                ]);
            }
        }
        flash('success', __('Special day saved for :n teams.', [':n' => count($teams)]));
        redirect('/schedules', $back);
    }

    public function deleteDay(string $id): void
    {
        Auth::requirePermission('organization');
        DB::run('DELETE FROM team_days WHERE id = ?', [(int) $id]);
        flash('success', __('Special day removed: the team is back to its usual hours that day.'));
        redirect('/schedules', self::back());
    }

    /** Whether Settings count the time after a shift as overtime at all (not when it is counted in days, or not counted). */
    public static function countsAfterShift(): bool
    {
        return in_array((string) Settings::get('overtime_mode'), ['hours', 'both'], true);
    }

    /**
     * Teams in display order (a team, then the teams inside it), with their hours and active members.
     * For one branch: the teams with people there (and the teams those sit in); members = the people there,
     * elsewhere = the team's people in other branches (the team's hours apply to them too).
     */
    private static function teams(int|string|null $company, ?int $branch = null): array
    {
        $here = "SELECT team_id FROM employees WHERE status = 'active' AND team_id IS NOT NULL AND branch_id = " . (int) $branch;
        return DB::all(
            "SELECT t.id, t.name, t.company_id, t.parent_id, t.schedule, t.schedule_grace, c.name AS company, c.kind,
                    p.name AS parent, p.schedule AS parent_schedule, p.schedule_grace AS parent_grace,
                    (SELECT COUNT(*) FROM employees e WHERE e.team_id = t.id AND e.status = 'active'" . ($branch ? " AND e.branch_id = $branch" : '') . ') AS members,
                    ' . ($branch ? "(SELECT COUNT(*) FROM employees e WHERE e.team_id = t.id AND e.status = 'active' AND (e.branch_id IS NULL OR e.branch_id <> $branch))" : '0') . ' AS elsewhere
               FROM teams t LEFT JOIN companies c ON c.id = t.company_id LEFT JOIN teams p ON p.id = t.parent_id'
            . match (true) {
                $branch !== null => " WHERE (t.id IN ($here) OR t.id IN (SELECT parent_id FROM teams WHERE parent_id IS NOT NULL AND id IN ($here)))",
                $company === 'none' => ' WHERE t.company_id IS NULL',
                is_int($company) => ' WHERE t.company_id = ' . $company,
                default => '',
            }
            . ' ORDER BY c.name IS NULL, c.name, COALESCE(p.name, t.name), t.parent_id IS NOT NULL, t.name'
        );
    }

    /**
     * A team's day: how many of its people work, at what hours, and how many came in.
     * @param list<array{employee:array,days:array}> $rows
     */
    public static function dayOf(array $rows, string $date): array
    {
        $out = ['members' => 0, 'working' => 0, 'in' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'pending' => 0,
            'off' => 0, 'hours' => [], 'start' => null, 'end' => null, 'special' => false, 'holiday' => null, 'gift' => false,
            'extra' => 0, 'extra_done' => 0]; // asked for overtime that day, and did it
        foreach ($rows as $row) {
            $d = $row['days'][$date] ?? null;
            if (!$d || $d['status'] === 'not_hired') {
                continue;
            }
            $out['members']++;
            $out['special'] = $out['special'] || $d['special'];
            if ($d['extra']) {
                $out['extra']++;
                $out['extra_done'] += $d['extra_done'] ? 1 : 0;
            }
            if ($d['offday'] && !$d['extra']) {
                $out['off']++;
                $out['gift'] = $out['gift'] || $d['gift'];
                $out['holiday'] ??= $d['holiday'];
                $out['in'] += $d['punches'] > 0 ? 1 : 0; // came in on a day off
                continue;
            }
            $out['working']++;
            $hours = fmt_time($d['plan_start']) . ' – ' . fmt_time($d['plan_end']);
            $out['hours'][$hours] = ($out['hours'][$hours] ?? 0) + 1;
            $out['start'] = min($out['start'] ?? $d['plan_start'], $d['plan_start']);
            $out['end'] = max($out['end'] ?? $d['plan_end'], $d['plan_end']);
            match (true) {
                $d['punches'] > 0 => [$out['in']++, $d['late'] > 0 ? $out['late']++ : null],
                $d['status'] === 'absent' => $out['absent']++,
                in_array($d['status'], ['leave', 'mission'], true) => $out['leave']++,
                $d['status'] === 'pending' || ($d['offday'] && $d['extra_done'] === null) => $out['pending']++,
                default => null,
            };
        }
        arsort($out['hours']);
        return $out;
    }

    /**
     * What a team's week looks like: its own hours, the hours of the team it sits in, or its members' shifts.
     * @param list<array> $members employees from AttendanceEngine::employees()
     * @return array{source:string, days:array<int,array{0:int,1:int}>, grace:?int, shift:?string, shifts:int}
     */
    private static function week(array $team, array $members): array
    {
        if ($days = AttendanceEngine::parseSchedule($team['schedule'])) {
            return ['source' => 'own', 'days' => $days, 'grace' => $team['schedule_grace'] !== null ? (int) $team['schedule_grace'] : null, 'shift' => null, 'shifts' => 0];
        }
        if ($days = AttendanceEngine::parseSchedule($team['parent_schedule'])) {
            return ['source' => 'outer', 'days' => $days, 'grace' => $team['parent_grace'] !== null ? (int) $team['parent_grace'] : null, 'shift' => null, 'shifts' => 0];
        }
        $shifts = [];
        foreach ($members as $emp) {
            $shifts[$emp['shift']['name'] . ' ' . $emp['shift']['label'] . ' ' . implode(',', $emp['shift']['weekend'])] = $emp['shift'];
        }
        if (count($shifts) === 1) {
            $s = reset($shifts);
            return ['source' => 'shift', 'days' => $s['days'], 'grace' => $s['grace'], 'shift' => $s['name'], 'shifts' => 1];
        }
        $default = AttendanceEngine::shiftInfo(AttendanceEngine::defaultShift());
        return $shifts
            ? ['source' => 'mixed', 'days' => [], 'grace' => null, 'shift' => null, 'shifts' => count($shifts)]
            : ['source' => 'shift', 'days' => $default['days'], 'grace' => $default['grace'], 'shift' => $default['name'], 'shifts' => 0];
    }

    /** The page's filters, to come back to after saving. */
    private static function back(): array
    {
        return array_filter([
            'date' => valid_date((string) input('back_date', '')) ? (string) input('back_date') : null,
            'company_id' => input('back_company', '') !== '' ? (string) input('back_company') : null,
            'branch_id' => input_int('back_branch') ?: null,
        ]);
    }
}
