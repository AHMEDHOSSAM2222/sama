<?php
/** What HR took off this month ($adjust = MonthAdjustment::page()), and for HR the two dialogs. $emp, $month, $total. */
use App\Services\MonthAdjustment;
$list = $adjust['list'];
if (!$list && !$adjust['can']) {
    return;
}
$num = static fn ($n) => rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');
?>
<?php if ($list): ?>
<div class="card" style="margin-bottom:16px" id="adjustments">
  <div class="card-header"><h2><?= e(__('HR changes to this month')) ?></h2></div>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Change')) ?></th><th><?= e(__('Reason')) ?></th><th><?= e(__('By')) ?></th><?php if ($adjust['can']): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($list as $a): $off = $a['cancelled_at'] !== null; ?>
      <tr<?= $off ? ' class="muted"' : '' ?>>
        <td><?php if ($off): ?><s><?= e(MonthAdjustment::text($a)) ?></s><?php else: ?><b><?= e(MonthAdjustment::text($a)) ?></b><?php endif; ?></td>
        <td><?= e($a['reason']) ?></td>
        <td><?= e($a['created_by_name'] ?? '—') ?><br><small class="muted"><?= e(fmt_date($a['created_at'])) ?></small>
          <?php if ($off): ?><br><small><?= e(__('Cancelled by :user on :date', [':user' => $a['cancelled_by_name'] ?? '—', ':date' => fmt_date($a['cancelled_at'])])) ?></small><?php endif; ?></td>
        <?php if ($adjust['can']): ?><td class="actions"><?php if (!$off): ?>
          <form method="post" action="<?= e(url('/attendance/adjustments/' . $a['id'] . '/cancel')) ?>" data-confirm="<?= e(__('Cancel this change? The month counts as it was before it, and the employee is told.')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Cancel the change')) ?></button></form>
        <?php endif; ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>

<?php if ($adjust['can']): $action = url('/attendance/employee/' . $emp['id'] . '/adjust'); ?>
<dialog id="adjust-month">
  <form method="post" action="<?= e($action) ?>" data-adjust>
    <?= csrf_field() ?><input type="hidden" name="month" value="<?= e($month) ?>">
    <div class="card-header"><h2><?= e(__('Adjust the month')) ?>: <?= e(full_name($emp)) ?> · <?= e($month) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <?php $mode = App\Core\Settings::get('overtime_mode'); // the overtime as Settings count it
      foreach (array_filter([
          'absent_days' => ['Absent days to take off', $total['absent']],
          'overtime_days' => in_array($mode, ['days', 'both'], true) ? ['Overtime days to take off', $total['overtime']] : null,
      ]) as $name => [$label, $has]): ?>
      <div class="field"><label><?= e(__($label)) ?></label>
        <input type="number" name="<?= $name ?>" min="0" max="<?= e($num($has)) ?>" step="0.5" value="0" inputmode="decimal"<?= $has ? '' : ' disabled' ?>>
        <span class="hint"><?= e(__('Now')) ?> <b><?= e($num($has)) ?></b> · <?= e(__('After')) ?> <b data-left="<?= $name ?>" data-from="<?= e($num($has)) ?>"><?= e($num($has)) ?></b></span></div>
      <?php endforeach; ?>
      <?php foreach (array_filter([
          'overtime_after' => in_array($mode, ['hours', 'both'], true) ? ['Overtime hours after the shift to take off', $total['overtime_after']] : null,
          'overtime_off' => $mode === 'hours' ? ['Overtime hours on days off to take off', $total['overtime_off']] : null,
      ]) as $name => [$label, $has]): $was = $has ? fmt_minutes($has) : '0:00'; ?>
      <div class="field"><label><?= e(__($label)) ?></label>
        <input type="text" name="<?= $name ?>" value="0:00" dir="ltr" inputmode="numeric" pattern="\d{1,3}(:[0-5]\d|\.\d{1,2})?" title="<?= e(__('Write the hours like 1:30 or 1.5.')) ?>"<?= $has ? '' : ' disabled' ?>>
        <span class="hint"><?= e(__('Now')) ?> <b><?= e($was) ?></b> · <?= e(__('After')) ?> <b data-left="<?= $name ?>" data-from="<?= (int) $has ?>" data-hours><?= e($was) ?></b></span></div>
      <?php endforeach; ?>
      <div class="field full"><label><?= e(__('Reason')) ?> <span class="hint"><?= e(__('the employee sees it')) ?></span></label>
        <input type="text" name="reason" maxlength="255" required placeholder="<?= e(__('e.g. came in on days off this month')) ?>"></div>
      <p class="hint full" style="margin:0"><?= e(__('Each number is on its own: write only what you want to take off. The deduction and the pay follow what is left.')) ?></p>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<dialog id="add-violation">
  <form method="post" action="<?= e($action) ?>">
    <?= csrf_field() ?><input type="hidden" name="month" value="<?= e($month) ?>">
    <div class="card-header"><h2><?= e(__('Record a violation')) ?>: <?= e(full_name($emp)) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field"><label><?= e(__('Violation')) ?></label><select name="penalty_kind"><?php foreach (App\Services\AttendancePolicy::VIOLATIONS as $kind => $label): ?><option value="<?= $kind ?>"><?= e(__($label)) ?></option><?php endforeach; ?></select></div>
      <?php [$first, $last] = month_bounds($month); ?>
      <div class="field"><label><?= e(__('Date')) ?></label><input type="date" name="date" required min="<?= e($first) ?>" max="<?= e(min($last, today())) ?>" value="<?= e(max($first, min($last, today()))) ?>"></div>
      <div class="field"><label><?= e(__('Deduction')) ?></label><select name="penalty_days"><?= day_part_options(App\Core\Settings::float('tampering_days') ?: 1, array_slice(App\Services\AttendancePolicy::PARTS, 1)) ?></select></div>
      <div class="field full"><label><?= e(__('Reason')) ?> <span class="hint"><?= e(__('the employee sees it')) ?></span></label><input type="text" name="reason" maxlength="255" required></div>
      <p class="hint full" style="margin:0"><?= e(__('It is added to what the rules deduct for the day.')) ?></p>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<dialog id="adjust-day">
  <form method="post" action="<?= e($action) ?>" data-adjust>
    <?= csrf_field() ?><input type="hidden" name="month" value="<?= e($month) ?>"><input type="hidden" name="date">
    <div class="card-header"><h2 data-dialog-title></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full" data-when="cut_days"><label><?= e(__('The deduction of this day')) ?></label>
        <select name="cut_days"><option value="" hidden></option><?php $parts = array_unique([...array_map('floatval', App\Services\AttendancePolicy::PARTS), ...array_map(static fn ($n) => round($n, 2), array_values($total['day_cuts']))]); sort($parts); ?><?= day_part_options(null, $parts) ?></select>
        <span class="hint"><?= e(__('For an absence: "No deduction" takes the absence off too, and "One day" is an absence HR agreed to.')) ?></span></div>
      <div class="field" data-when="late_minutes"><label><?= e(__('Lateness to take off (minutes)')) ?></label><input type="number" name="late_minutes" min="0" step="1" inputmode="numeric">
        <span class="hint"><?= e(__('all of it, or write less')) ?></span></div>
      <div class="field" data-when="early_minutes"><label><?= e(__('Early leave to take off (minutes)')) ?></label><input type="number" name="early_minutes" min="0" step="1" inputmode="numeric">
        <span class="hint"><?= e(__('all of it, or write less')) ?></span></div>
      <div class="field full"><label><?= e(__('Reason')) ?> <span class="hint"><?= e(__('the employee sees it')) ?></span></label><input type="text" name="reason" maxlength="255" required></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
