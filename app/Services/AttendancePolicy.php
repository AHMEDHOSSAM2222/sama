<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * The company's attendance policy (سياسة الحضور والانصراف): how many days of pay each thing costs. All of it is set
 * by HR in Settings → Attendance and pay rules:
 *   - lateness: each shift has its own table, after its grace period (up to 30 minutes a quarter of a day, up to an
 *     hour half a day, later a whole day), or the old way, by the minute. Inside the grace period the lateness is
 *     recorded without a deduction (Settings: late_show_free);
 *   - a missing punch, leaving early without permission: a part of a day each;
 *   - an absence without permission or leave: so many days, and more from the Nth absence of the same month.
 * An approved permission, mission or leave excuses its time. HR can set the deduction of a single day by hand
 * (MonthAdjustment), and record a violation such as tampering.
 */
final class AttendancePolicy
{
    /** Minutes after the start of the shift (null = any later) => days of pay, for a shift that has no table of its own. */
    public const LATE_TABLE = [[30, 0.25], [60, 0.5], [null, 1.0]];
    public const MAX_STEPS = 6;

    /** What an office hands out: the choices HR sees for a deduction. */
    public const PARTS = [0, 0.25, 0.5, 0.75, 1, 1.25, 1.5, 1.75, 2, 2.5, 3, 4, 5];

    /** Violations HR records by hand => what it is called. The usual deduction of tampering is a setting. */
    public const VIOLATIONS = ['tampering' => 'Tampering with the attendance', 'other' => 'Other violation'];

    public static function byTable(): bool
    {
        return Settings::get('late_mode') === 'table';
    }

    /** The settings that decide deductions, read once for a report. */
    public static function rules(): array
    {
        return [
            'table'        => self::byTable(),
            'late_rate'    => Settings::float('late_deduction_rate'),
            'early_rate'   => Settings::float('early_deduction_rate'),
            'early_days'   => Settings::float('early_leave_days'),
            'early_grace'  => Settings::int('early_leave_grace'),
            'missing_days' => Settings::float('missing_punch_days'),
            'absent_days'  => Settings::float('absence_deduction_rate'),
            'repeat_from'  => Settings::int('absence_repeat_from'),
            'repeat_days'  => Settings::float('absence_repeat_days'),
        ];
    }

    /** A shift's stored table as [[minutes after the start, days], …], the last one with null. @return list<array{0:?int,1:float}> */
    public static function table(?string $json): array
    {
        $steps = [];
        $last = null;
        foreach ((array) json_decode((string) $json, true) as $step) {
            if (!is_array($step) || count($step) !== 2 || !is_numeric($step[1])) {
                return self::LATE_TABLE;
            }
            if ($step[0] === null) {
                $last = [null, (float) $step[1]];
            } else {
                $steps[] = [(int) $step[0], (float) $step[1]];
            }
        }
        if (!$last) {
            return self::LATE_TABLE;
        }
        usort($steps, static fn ($a, $b) => $a[0] <=> $b[0]);
        return [...$steps, $last];
    }

    /** Days of pay for so many minutes of lateness (past the grace period). */
    public static function lateDays(int $minutes, array $table): float
    {
        foreach ($table as [$upTo, $days]) {
            if ($upTo === null || $minutes <= $upTo) {
                return (float) $days;
            }
        }
        return 0.0;
    }

    /**
     * The table as people read it, in times of day: [from, to, days], the first row without a deduction and the last
     * one without an end. @param array $shift shiftInfo() @return list<array{from:string,to:?string,days:float}>
     */
    public static function clockTable(array $shift): array
    {
        $at = static fn (int $minutes) => AttendanceEngine::clock($shift['start'] + $minutes);
        $rows = [['from' => $at(0), 'to' => $at($shift['grace']), 'days' => 0.0]];
        $done = $shift['grace'];
        foreach ($shift['late_table'] as [$upTo, $days]) {
            if ($upTo !== null && $upTo <= $done) {
                continue; // inside the grace period
            }
            $rows[] = ['from' => $at($done + 1), 'to' => $upTo === null ? null : $at($upTo), 'days' => (float) $days];
            $done = $upTo ?? $done;
        }
        return $rows;
    }

    /**
     * What a day at work costs, in days of pay: its lateness, leaving early and a missing punch. Nothing on a day off or
     * on approved leave. With lateness by the minute, late and early stay 0 here (minutes() has them).
     * @return array{late:float,early:float,missing:float}
     */
    public static function day(array $d, array $rules, array $table): array
    {
        $cut = ['late' => 0.0, 'early' => 0.0, 'missing' => 0.0];
        if ($d['offday'] || !$d['punches']) {
            return $cut;
        }
        if ($rules['table'] && !$d['leave']) {
            $cut['late'] = $d['late'] > 0 && empty($d['late_free']) ? self::lateDays($d['late'], $table) : 0.0;
            $cut['early'] = $d['early'] > $rules['early_grace'] ? $rules['early_days'] : 0.0;
        }
        if ($d['missing'] && !$d['leave']) {
            $cut['missing'] = $rules['missing_days'];
        }
        return $cut;
    }

    /** Lateness by the minute: the minutes taken off the pay, with the rates of Settings. */
    public static function minutes(array $d, array $rules): float
    {
        return $rules['table'] ? 0.0 : (empty($d['late_free']) ? $d['late'] : 0) * $rules['late_rate'] + $d['early'] * $rules['early_rate'];
    }

    /** What the Nth absence of a month costs (1 = the first). */
    public static function absence(int $n, array $rules): float
    {
        return $rules['repeat_from'] > 0 && $n >= $rules['repeat_from'] ? $rules['repeat_days'] : $rules['absent_days'];
    }

    /** What $count absences of one month cost together; half a day costs half of its absence. */
    public static function absences(float $count, array $rules): float
    {
        $days = 0.0;
        for ($n = 1; $count > 0; $n++, $count--) {
            $days += self::absence($n, $rules) * min(1.0, $count);
        }
        return $days;
    }
}
