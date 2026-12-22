<?php
use App\Controllers\SettingsController;
$chk = static fn (string $k) => checked(($s[$k] ?? '0') === '1');
$num = static function (string $name, string $label, string $hint, int $min, int|float $max, string $step = '1') use ($s): string {
    return '<label>' . e(__($label)) . ($hint !== '' ? ' <span class="hint">' . e(__($hint)) . '</span>' : '') . '</label>'
        . '<input type="number" name="' . $name . '" value="' . e($s[$name]) . '" min="' . $min . '" max="' . $max . '" step="' . $step . '" required>';
};
$modes = [
    'days'  => ['In days', 'A day worked on a day off or a holiday is an overtime day. Staying after the shift is not overtime.'],
    'hours' => ['In hours', 'The time after the end of the shift, and all the hours worked on a day off or a holiday.'],
    'both'  => ['Days and hours', 'A day worked on a day off or a holiday is an overtime day, and the time after the end of the shift counts in hours.'],
    'off'   => ['No overtime', 'Nothing is added to the pay.'],
];
?>
<?= render('settings/_tabs', ['active' => 'rules']) ?>
<p class="hint"><?= e(__('HR and the admin change these. Attendance reports use the rules as they are now; a payroll that was sent to Finance or approved keeps its numbers.')) ?>
  <?php if ($drafts): ?><b><?= e(__('The draft payroll of :months is worked out again when you save.', [':months' => implode(', ', $drafts)])) ?></b><?php endif; ?></p>

<form method="post" action="<?= e(url('/settings/rules')) ?>" data-pay-rules data-shift-hours="<?= e($shiftHours) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-2">
    <div class="stack">
      <div class="card" id="overtime"><div class="card-header"><h2><?= icon('clock') ?> <?= e(__('Overtime')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <b><?= e(__('How is overtime counted?')) ?></b>
          <?php foreach (SettingsController::OVERTIME_MODES as $m): ?>
          <label class="check"><input type="radio" name="overtime_mode" value="<?= $m ?>"<?= checked($s['overtime_mode'] === $m) ?>> <span><?= e(__($modes[$m][0])) ?>
            <small class="hint"><?= e(__($modes[$m][1])) ?></small></span></label>
          <?php endforeach; ?>
          <div class="form-grid" data-modes="days hours both">
            <div class="field" data-modes="days both"><label><?= e(__('A day off or a holiday worked is paid')) ?> <span class="hint"><?= e(__('× daily rate')) ?></span></label>
              <input type="number" value="<?= e($s['overtime_rate']) ?>" min="0" max="10" step="0.05" data-same="overtime_rate"></div>
            <div class="field" data-modes="hours"><label><?= e(__('An hour on a day off or a holiday is paid')) ?> <span class="hint"><?= e(__('× hour rate')) ?></span></label>
              <input type="number" value="<?= e($s['overtime_rate']) ?>" min="0" max="10" step="0.05" data-same="overtime_rate"></div>
            <input type="hidden" name="overtime_rate" value="<?= e($s['overtime_rate']) ?>">
            <div class="field" data-modes="hours both"><?= $num('overtime_hour_rate', 'An hour after the shift is paid', '× hour rate', 0, 10, '0.05') ?></div>
            <div class="field"><?= $num('overtime_min_minutes', 'Least work on a day off to count (min)', '', 0, 600) ?></div>
            <div class="field" data-modes="hours both"><?= $num('overtime_after_minutes', 'Least time after the shift to count (min)', '', 0, 600) ?></div>
            <div class="field" data-modes="days both"><?= $num('overtime_half_day_hours', 'Less than this many hours is half a day', '0 = always a whole day', 0, 24, '0.5') ?></div>
            <div class="field" data-modes="hours both"><label><?= e(__('Round the hours of each day down to')) ?></label>
              <select name="overtime_round_minutes"><?php foreach (SettingsController::OVERTIME_ROUNDS as $r): ?>
                <option value="<?= $r ?>"<?= selected($s['overtime_round_minutes'], $r) ?>><?= e($r === 1 ? __('no rounding') : ($r === 60 ? __('a whole hour') : __(':n minutes', [':n' => $r]))) ?></option><?php endforeach; ?></select></div>
          </div>
        </div></div>

      <div class="card" id="lateness"><div class="card-header"><h2><?= icon('calendar') ?> <?= e(__('Lateness and absence')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><?= $num('late_deduction_rate', 'Lateness deduction rate', '× minute rate, 0 = off', 0, 10, '0.05') ?></div>
          <div class="field"><?= $num('early_deduction_rate', 'Early leave deduction rate', '× minute rate, 0 = off', 0, 10, '0.05') ?></div>
          <div class="field"><?= $num('absence_deduction_rate', 'Absence deduction rate', '× daily rate, 0 = off', 0, 10, '0.05') ?></div>
          <div class="field"><?= $num('absence_streak_days', 'Days absent in a row that count as an absence streak', '', 2, 60) ?></div>
          <label class="check full"><input type="checkbox" name="late_after_grace" value="1"<?= $chk('late_after_grace') ?>> <span><?= e(__('Count lateness from the end of the grace period')) ?>
            <small class="hint"><?= e(__('Off: whoever comes after the grace period is late from the start of the shift. On: only the minutes after the grace period count. The grace period is set on each shift.')) ?></small></span></label>
        </div></div>
    </div>

    <div class="stack">
      <div class="card" id="pay"><div class="card-header"><h2><?= icon('money') ?> <?= e(__('Pay')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><?= $num('day_divisor', 'Day divisor', 'daily rate = salary ÷ this', 1, 31) ?></div>
          <div class="field"><?= $num('pay_day_hours', 'Hours in a day\'s pay', 'hour rate = daily rate ÷ this; 0 = the hours of the shift', 0, 24, '0.5') ?></div>
          <label class="check full"><input type="checkbox" name="payroll_finance_approval" value="1"<?= $chk('payroll_finance_approval') ?>> <span><?= e(__('Finance approves the payroll before payslips are released')) ?>
            <small class="hint"><?= e(__('HR sends the month to Finance. Users with the page "Approve payroll" (Users page) approve it or return it with a note.')) ?></small></span></label>
          <div class="full" style="border-top:1px solid var(--border);padding-top:12px">
            <div class="field"><label><?= e(__('Example: a salary of')) ?></label><input type="number" value="9000" min="0" step="100" data-salary></div>
            <dl class="dl" style="margin-top:12px">
              <dt><?= e(__('A day')) ?></dt><dd><b data-out="day" class="num"></b></dd>
              <dt><?= e(__('An hour')) ?></dt><dd><b data-out="hour" class="num"></b> <small class="muted">(<?= e(__('hours a day')) ?>: <span data-out="hours" class="num"></span>)</small></dd>
              <dt data-modes="days both"><?= e(__('A day off worked')) ?></dt><dd data-modes="days both" style="color:var(--ok)"><span dir="ltr">+<b data-out="ot-day" class="num"></b></span></dd>
              <dt data-modes="hours"><?= e(__('An hour on a day off')) ?></dt><dd data-modes="hours" style="color:var(--ok)"><span dir="ltr">+<b data-out="ot-off" class="num"></b></span></dd>
              <dt data-modes="hours both"><?= e(__('An hour after the shift')) ?></dt><dd data-modes="hours both" style="color:var(--ok)"><span dir="ltr">+<b data-out="ot-after" class="num"></b></span></dd>
              <dt><?= e(__('An absent day')) ?></dt><dd style="color:var(--danger)"><span dir="ltr">−<b data-out="absent" class="num"></b></span></dd>
              <dt><?= e(__('An hour of lateness')) ?></dt><dd style="color:var(--danger)"><span dir="ltr">−<b data-out="late" class="num"></b></span></dd>
              <dt><?= e(__('An hour of early leave')) ?></dt><dd style="color:var(--danger)"><span dir="ltr">−<b data-out="early" class="num"></b></span></dd>
            </dl>
            <p class="hint" style="margin:8px 0 0"><?= e(__('Changes as you type; nothing is saved until you click Save.')) ?></p>
          </div>
        </div></div>

      <div class="card" id="requests"><div class="card-header"><h2><?= icon('globe') ?> <?= e(__('Permissions and missions')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><?= $num('permission_max_hours_month', 'Max permission hours per month', 'for each employee, 0 = no limit', 0, 200, '0.5') ?></div>
          <div class="field"><?= $num('permission_max_per_month', 'Max permissions per month', 'for each employee, 0 = no limit', 0, 31) ?></div>
          <div class="field"><?= $num('mission_max_hours_month', 'Max mission hours per month', 'for each employee, 0 = no limit', 0, 744, '0.5') ?>
            <span class="hint"><?= e(__('A whole-day mission counts the hours of the shift.')) ?></span></div>
          <label class="check full"><input type="checkbox" name="mission_requires_attachment" value="1"<?= $chk('mission_requires_attachment') ?>> <span><?= e(__('Missions need an attachment: the employee sends a photo of the mission with the request')) ?></span></label>
        </div></div>

      <div class="card" id="default-shift"><div class="card-header"><h2><?= icon('clock') ?> <?= e(__('Default shift')) ?></h2></div>
        <div class="card-body stack" style="gap:8px">
          <select name="default_shift_id" aria-label="<?= e(__('Default shift')) ?>"><option value="">—</option><?php foreach ($shifts as $sh): ?><option value="<?= (int) $sh['id'] ?>"<?= selected($s['default_shift_id'], $sh['id']) ?>><?= e($sh['name']) ?> (<?= e(substr($sh['start_time'], 0, 5)) ?> – <?= e(substr($sh['end_time'], 0, 5)) ?>)</option><?php endforeach; ?></select>
          <p class="hint" style="margin:0"><?= e(__('For employees without a shift of their own whose team has no hours.')) ?></p>
        </div></div>
    </div>
  </div>
  <div class="form-actions"><button class="btn btn-primary"><?= e(__('Save settings')) ?></button></div>
</form>

<?php if ($canOrganize): ?>
<h2 style="margin:24px 0 8px;font-size:16px" id="shifts"><?= e(__('Shifts: start, end, grace period and days off')) ?></h2>
<?= render('setup/shifts', ['shifts' => $shifts, 'back' => 'rules']) ?>
<div class="card" style="margin-top:16px"><div class="card-header"><h2><?= e(__('Also set by HR')) ?></h2></div>
  <div class="card-body" style="display:flex;flex-wrap:wrap;gap:8px">
    <a class="btn" href="<?= e(url('/schedules')) ?>"><?= icon('calendar') ?> <?= e(__('Team hours')) ?></a>
    <a class="btn" href="<?= e(url('/holidays')) ?>"><?= icon('calendar') ?> <?= e(__('Public holidays')) ?></a>
    <a class="btn" href="<?= e(url('/leave-types')) ?>"><?= icon('leave') ?> <?= e(__('Leave types and their days')) ?></a>
    <a class="btn" href="<?= e(url('/settings')) ?>"><?= icon('check') ?> <?= e(__('Approval chain')) ?></a>
  </div></div>
<?php endif; ?>
