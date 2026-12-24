<?php
/** The attendance and pay policy, all of it changed by HR here: hours and lateness tables, violations, overtime, pay, permissions. */
use App\Controllers\SettingsController;
use App\Services\AttendancePolicy;
$chk = static fn (string $k) => checked(($s[$k] ?? '0') === '1');
$num = static function (string $name, string $label, string $hint, int $min, int|float $max, string $step = '1') use ($s): string {
    return '<label>' . e(__($label)) . ($hint !== '' ? ' <span class="hint">' . e(__($hint)) . '</span>' : '') . '</label>'
        . '<input type="number" name="' . $name . '" value="' . e($s[$name]) . '" min="' . $min . '" max="' . $max . '" step="' . $step . '" required>';
};
$days = static fn (string $name, string $label) => '<select name="' . $name . '" aria-label="' . e(__($label)) . '">' . day_part_options($s[$name]) . '</select>';
$small = static fn (string $name, int $min, int $max) => '<input type="number" class="in-line" name="' . $name . '" value="' . e($s[$name]) . '" min="' . $min . '" max="' . $max . '" step="1" required>';
$modes = [
    'hours' => ['In hours', 'The time after the end of the shift, and all the hours worked on a day off or a holiday.'],
    'days'  => ['In days', 'A day worked on a day off or a holiday is an overtime day. Staying after the shift is not overtime.'],
    'both'  => ['Days and hours', 'A day worked on a day off or a holiday is an overtime day, and the time after the end of the shift counts in hours.'],
    'off'   => ['No overtime', 'Nothing is added to the pay.'],
];
?>
<?= render('settings/_tabs', ['active' => 'rules']) ?>
<p class="hint"><?= e(__('HR and the admin change these. Attendance reports use the rules as they are now; a payroll that was sent to Finance or approved keeps its numbers.')) ?>
  <?php if ($drafts): ?><b><?= e(__('The draft payroll of :months is worked out again when you save.', [':months' => implode(', ', $drafts)])) ?></b><?php endif; ?></p>

<h2 class="rules-title" id="shifts"><?= icon('clock') ?> <?= e(__('Working hours and lateness')) ?></h2>
<?= render('setup/shifts', ['shifts' => $shifts, 'back' => 'rules', 'groups' => $groups, 'canEdit' => $canOrganize]) ?>

<form method="post" action="<?= e(url('/settings/rules')) ?>" data-pay-rules data-shift-hours="<?= e($shiftHours) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-2" style="margin-top:20px">
    <div class="stack">
      <div class="card" id="lateness"><div class="card-header"><h2><?= icon('calendar') ?> <?= e(__('Violations and their deductions')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <div class="rule-rows">
            <div><span><?= e(__('One punch only (the check-in or the check-out is missing)')) ?></span><?= $days('missing_punch_days', 'One punch only (the check-in or the check-out is missing)') ?></div>
            <div data-late="table"><span><?= e(__('Leaving early without permission')) ?>
              <small class="hint"><?= strtr(e(__('Up to :n minutes early costs nothing.')), [':n' => $small('early_leave_grace', 0, 240)]) ?></small></span><?= $days('early_leave_days', 'Leaving early without permission') ?></div>
            <div><span><?= e(__('Absent without permission or leave')) ?></span><?= $days('absence_deduction_rate', 'Absent without permission or leave') ?></div>
            <div><span><?= e(__('Absent again in the same month')) ?>
              <small class="hint"><?= strtr(e(__('From absence number :n of the month; 0 = never.')), [':n' => $small('absence_repeat_from', 0, 31)]) ?></small></span><?= $days('absence_repeat_days', 'Absent again in the same month') ?></div>
            <div><span><?= e(__('Tampering with the attendance')) ?>
              <small class="hint"><?= e(__('HR records it on the employee\'s attendance page.')) ?></small></span><?= $days('tampering_days', 'Tampering with the attendance') ?></div>
          </div>
          <label class="check"><input type="checkbox" name="late_show_free" value="1"<?= $chk('late_show_free') ?>> <span><?= e(__('Record lateness also in the time without a deduction')) ?>
            <small class="hint"><?= e(__('With no deduction until 9:30, whoever comes at 9:20 is 20 minutes late and nothing is taken off. Off: they are on time.')) ?></small></span></label>
          <p class="hint" style="margin:0"><?= e(__('An approved permission, mission or leave has no deduction. HR can also change the deduction of any single day on the employee\'s attendance page.')) ?></p>
          <details><summary><?= e(__('More options')) ?></summary>
            <div class="stack" style="gap:12px;margin-top:12px">
              <div><b><?= e(__('How is lateness deducted?')) ?></b>
                <label class="check" style="margin-top:6px"><input type="radio" name="late_mode" value="table"<?= checked($s['late_mode'] !== 'minutes') ?>> <span><?= e(__('By the table of each shift')) ?> <small class="hint"><?= e(__('A quarter of a day, half a day, a day… by the time of arrival.')) ?></small></span></label>
                <label class="check" style="margin-top:6px"><input type="radio" name="late_mode" value="minutes"<?= checked($s['late_mode'] === 'minutes') ?>> <span><?= e(__('By the minute')) ?> <small class="hint"><?= e(__('Every minute of lateness and of leaving early is taken off the pay.')) ?></small></span></label></div>
              <div class="form-grid" data-late="minutes">
                <div class="field"><?= $num('late_deduction_rate', 'Lateness deduction rate', '× minute rate, 0 = off', 0, 10, '0.05') ?></div>
                <div class="field"><?= $num('early_deduction_rate', 'Early leave deduction rate', '× minute rate, 0 = off', 0, 10, '0.05') ?></div>
                <label class="check full"><input type="checkbox" name="late_after_grace" value="1"<?= $chk('late_after_grace') ?>> <span><?= e(__('Count lateness from the end of the grace period')) ?>
                  <small class="hint"><?= e(__('Off: whoever comes after the grace period is late from the start of the shift. On: only the minutes after the grace period count. The grace period is set on each shift.')) ?></small></span></label>
              </div>
              <div class="field"><?= $num('absence_streak_days', 'Days absent in a row that count as an absence streak', '', 2, 60) ?></div>
            </div></details>
        </div></div>

      <div class="card" id="overtime"><div class="card-header"><h2><?= icon('clock') ?> <?= e(__('Overtime')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <div class="form-grid">
            <div class="field"><label><?= e(__('How is overtime counted?')) ?></label>
              <select name="overtime_mode"><?php foreach ($modes as $m => [$label]): ?><option value="<?= $m ?>"<?= selected($s['overtime_mode'], $m) ?>><?= e(__($label)) ?></option><?php endforeach; ?></select>
              <?php foreach ($modes as $m => [, $hint]): ?><span class="hint" data-modes="<?= $m ?>"><?= e(__($hint)) ?></span><?php endforeach; ?></div>
            <div class="field"><?= $num('pay_day_hours', 'So many hours make a day', '0 = the hours of the shift', 0, 24, '0.5') ?></div>
          </div>
          <div class="chips" data-modes="hours both" data-overtime-chips data-hours="<?= e(__(':n hours')) ?>" data-names="<?= e(json_encode(array_map('day_part', [0.25, 0.5, 0.75, 1]), JSON_UNESCAPED_UNICODE)) ?>"><span></span><span></span><span></span><span></span></div>
          <div class="form-grid" data-modes="hours both">
            <div class="field"><label><?= e(__('Round the hours of each day')) ?></label>
              <select name="overtime_round_way"><option value="near"<?= selected($s['overtime_round_way'], 'near') ?>><?= e(__('to the nearest')) ?></option><option value="down"<?= selected($s['overtime_round_way'], 'down') ?>><?= e(__('down to')) ?></option></select></div>
            <div class="field"><label>&nbsp;</label>
              <select name="overtime_round_minutes" aria-label="<?= e(__('Round the hours of each day')) ?>"><?php foreach (SettingsController::OVERTIME_ROUNDS as $r): ?>
                <option value="<?= $r ?>"<?= selected($s['overtime_round_minutes'], $r) ?>><?= e($r === 1 ? __('no rounding') : ($r === 60 ? __('a whole hour') : __(':n minutes', [':n' => $r]))) ?></option><?php endforeach; ?></select></div>
            <p class="hint full" style="margin:0"><?= e(__('To the nearest whole hour, 2:30 counts as 3 hours and 3:30 as 4.')) ?></p>
          </div>
          <details data-modes="days hours both"><summary><?= e(__('More options')) ?></summary>
            <div class="form-grid" style="margin-top:12px">
              <div class="field" data-modes="days both"><label><?= e(__('A day off or a holiday worked is paid')) ?> <span class="hint"><?= e(__('× daily rate')) ?></span></label>
                <input type="number" value="<?= e($s['overtime_rate']) ?>" min="0" max="10" step="0.05" data-same="overtime_rate"></div>
              <div class="field" data-modes="hours"><label><?= e(__('An hour on a day off or a holiday is paid')) ?> <span class="hint"><?= e(__('× hour rate')) ?></span></label>
                <input type="number" value="<?= e($s['overtime_rate']) ?>" min="0" max="10" step="0.05" data-same="overtime_rate"></div>
              <input type="hidden" name="overtime_rate" value="<?= e($s['overtime_rate']) ?>">
              <div class="field" data-modes="hours both"><?= $num('overtime_hour_rate', 'An hour after the shift is paid', '× hour rate', 0, 10, '0.05') ?></div>
              <div class="field"><?= $num('overtime_min_minutes', 'Least work on a day off to count (min)', '', 0, 600) ?></div>
              <div class="field" data-modes="hours both"><?= $num('overtime_after_minutes', 'Least time after the shift to count (min)', '', 0, 600) ?></div>
              <div class="field" data-modes="days both"><?= $num('overtime_half_day_hours', 'Less than this many hours is half a day', '0 = always a whole day', 0, 24, '0.5') ?></div>
            </div></details>
        </div></div>
    </div>

    <div class="stack">
      <div class="card" id="pay"><div class="card-header"><h2><?= icon('money') ?> <?= e(__('Pay')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><?= $num('day_divisor', 'Day divisor', 'a day = the month\'s pay ÷ this', 1, 31) ?></div>
          <label class="check" style="align-self:end;padding-bottom:8px"><input type="checkbox" name="day_rate_allowances" value="1"<?= $chk('day_rate_allowances') ?>> <span><?= e(__('The allowances count in the day\'s pay')) ?></span></label>
          <label class="check full"><input type="checkbox" name="payroll_finance_approval" value="1"<?= $chk('payroll_finance_approval') ?>> <span><?= e(__('Finance approves the payroll before payslips are released')) ?>
            <small class="hint"><?= e(__('HR sends the month to Finance. Users with the page "Approve payroll" (Users page) approve it or return it with a note.')) ?></small></span></label>
          <div class="full pay-example">
            <b><?= e(__('Try it: an example with these rules')) ?></b>
            <div class="form-grid" style="grid-template-columns:repeat(2,minmax(0,1fr))">
              <div class="field"><label><?= e(__('Salary')) ?></label><input type="number" value="1000" min="0" step="any" data-example="salary"></div>
              <div class="field"><label><?= e(__('Allowances')) ?></label><input type="number" value="200" min="0" step="any" data-example="allowances"></div>
              <div class="field"><label><?= e(__('Days absent')) ?></label><input type="number" value="1" min="0" max="31" step="1" data-example="absent"></div>
              <div class="field" data-modes="days hours both"><label><?= e(__('Overtime days')) ?></label><input type="number" value="3" min="0" max="31" step="0.25" data-example="overtime"></div>
            </div>
            <dl class="dl">
              <dt><?= e(__('A day')) ?></dt><dd><b data-out="day" class="num"></b></dd>
              <dt><?= e(__('An hour')) ?></dt><dd><b data-out="hour" class="num"></b> <small class="muted">(<?= e(__('hours a day')) ?>: <span data-out="hours" class="num"></span>)</small></dd>
              <dt><?= e(__('Absence')) ?></dt><dd style="color:var(--danger)"><span dir="ltr">−<b data-out="absent" class="num"></b></span> <small class="muted">(<span data-out="absent-days" class="num"></span> <?= e(__('days')) ?>)</small></dd>
              <dt data-modes="days hours both"><?= e(__('Overtime')) ?></dt><dd data-modes="days hours both" style="color:var(--ok)"><span dir="ltr">+<b data-out="overtime" class="num"></b></span></dd>
              <dt><?= e(__('Net pay')) ?></dt><dd><b data-out="net" class="num" style="font-size:18px"></b></dd>
            </dl>
            <p class="hint" style="margin:8px 0 0"><?= e(__('Changes as you type; nothing is saved until you click Save.')) ?></p>
          </div>
        </div></div>

      <div class="card" id="requests"><div class="card-header"><h2><?= icon('globe') ?> <?= e(__('Permissions and missions')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><?= $num('permission_max_per_month', 'Max permissions per month', 'for each employee, 0 = no limit', 0, 31) ?></div>
          <div class="field"><?= $num('permission_max_hours_each', 'Longest permission (hours)', '0 = no limit', 0, 24, '0.5') ?></div>
          <div class="field"><?= $num('permission_max_hours_month', 'Max permission hours per month', 'for each employee, 0 = no limit', 0, 200, '0.5') ?></div>
          <div class="field"><?= $num('mission_max_hours_month', 'Max mission hours per month', 'for each employee, 0 = no limit', 0, 744, '0.5') ?></div>
          <p class="hint full" style="margin:0"><?= e(__('Permissions that were not used are not carried to the next month.')) ?> <?= e(__('A whole-day mission counts the hours of the shift.')) ?></p>
          <label class="check full"><input type="checkbox" name="mission_requires_attachment" value="1"<?= $chk('mission_requires_attachment') ?>> <span><?= e(__('Missions need an attachment: the employee sends a photo of the mission with the request')) ?></span></label>
        </div></div>

      <div class="card" id="long-service"><div class="card-header"><h2><?= icon('leave') ?> <?= e(__('Leave of long service')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><?= $num('leave_senior_years', 'Years of service completed', '0 = not used', 0, 60) ?></div>
          <div class="field"><?= $num('leave_senior_age', 'Age in years', '0 = not used', 0, 100) ?></div>
          <p class="hint full" style="margin:0"><?= e(__('Whoever reaches either of them gets the days of long service instead of the usual ones.')) ?> <a href="<?= e(url('/leave-types')) ?>"><?= e(__('Leave types and their days')) ?></a></p>
        </div></div>

      <div class="card" id="default-shift"><div class="card-header"><h2><?= icon('clock') ?> <?= e(__('Default shift')) ?></h2></div>
        <div class="card-body stack" style="gap:8px">
          <select name="default_shift_id" aria-label="<?= e(__('Default shift')) ?>"><option value="">—</option><?php foreach ($shifts as $sh): ?><option value="<?= (int) $sh['id'] ?>"<?= selected($s['default_shift_id'], $sh['id']) ?>><?= e($sh['name']) ?> (<?= e(time_range($sh['start_time'], $sh['end_time'])) ?>)</option><?php endforeach; ?></select>
          <p class="hint" style="margin:0"><?= e(__('For employees without a shift of their own whose team has no hours.')) ?></p>
        </div></div>
    </div>
  </div>
  <div class="form-actions"><button class="btn btn-primary"><?= e(__('Save settings')) ?></button></div>
</form>

<?php if ($canOrganize): ?>
<div class="card" style="margin-top:16px"><div class="card-header"><h2><?= e(__('Also set by HR')) ?></h2></div>
  <div class="card-body" style="display:flex;flex-wrap:wrap;gap:8px">
    <a class="btn" href="<?= e(url('/schedules')) ?>"><?= icon('calendar') ?> <?= e(__('Team hours')) ?></a>
    <a class="btn" href="<?= e(url('/holidays')) ?>"><?= icon('calendar') ?> <?= e(__('Public holidays')) ?></a>
    <a class="btn" href="<?= e(url('/leave-types')) ?>"><?= icon('leave') ?> <?= e(__('Leave types and their days')) ?></a>
    <a class="btn" href="<?= e(url('/settings')) ?>"><?= icon('check') ?> <?= e(__('Approval chain')) ?></a>
  </div></div>
<?php endif; ?>
