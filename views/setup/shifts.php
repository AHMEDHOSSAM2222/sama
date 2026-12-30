<?php
/** The shifts, each with its hours and its lateness table. On the Shifts page and at the top of Settings → Attendance and pay rules ($back = 'rules'). */
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\AttendancePolicy;
$default = (string) Settings::get('default_shift_id');
$table = AttendancePolicy::byTable();
$can = $canEdit ?? true;
$backField = !empty($back) ? '<input type="hidden" name="back" value="' . e($back) . '">' : '';
$values = static function (array $s): string {
    $info = AttendanceEngine::shiftInfo($s);
    $at = static fn (int $m) => AttendanceEngine::clock($info['start'] + $m);
    $steps = [];
    $last = 1.0;
    foreach ($info['late_table'] as [$upTo, $days]) {
        if ($upTo === null) {
            $last = $days;
        } elseif ($upTo > $info['grace']) {
            $steps[] = [$at($upTo), $days];
        }
    }
    return e(json_encode(['name' => $s['name'], 'start_time' => substr($s['start_time'], 0, 5), 'end_time' => substr($s['end_time'], 0, 5), 'weekend_days' => array_values($info['weekend']),
        'grace_until' => $at($info['grace']), 'late_steps' => json_encode(['steps' => $steps, 'last' => $last])], JSON_UNESCAPED_UNICODE));
};
$new = ['name' => '', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 15, 'weekend_days' => AttendanceEngine::defaultShift()['weekend_days'], 'late_rules' => null];
?>
<div class="toolbar"><span class="hint"><?= e(__('Employees without a shift use the default shift (set in Settings).')) ?></span><span class="spacer"></span>
  <?php if ($can): ?><?= export_buttons('/reports/shifts') ?><?php endif; ?>
  <?php if ($can): ?><button type="button" class="btn btn-primary" data-open="shift-dialog" data-action="<?= e(url('/shifts')) ?>" data-title="<?= e(__('New shift')) ?>" data-values="<?= $values($new) ?>"><?= icon('plus') ?> <?= e(__('New shift')) ?></button><?php endif; ?></div>
<?php if (!$shifts): ?><div class="card"><div class="empty-state"><?= e(__('No shifts yet.')) ?></div></div><?php else: ?>
<div class="shift-cards">
  <?php foreach ($shifts as $s): $info = AttendanceEngine::shiftInfo($s); ?>
  <div class="card">
    <div class="card-header"><div><h2><?= e($s['name']) ?><?= (string) $s['id'] === $default ? ' <span class="badge badge-info">' . e(__('Default')) . '</span>' : '' ?></h2>
      <div class="num"><?= e(time_range($s['start_time'], $s['end_time'])) ?><?= $s['end_time'] < $s['start_time'] ? ' <small class="muted">(' . e(__('overnight')) . ')</small>' : '' ?></div></div>
      <?php if ($can): ?><button type="button" class="btn btn-sm" data-open="shift-dialog" data-title="<?= e(__('Edit shift')) ?>" data-action="<?= e(url('/shifts/' . $s['id'])) ?>" data-values="<?= $values($s) ?>"><?= icon('edit') ?> <?= e(__('Edit')) ?></button><?php endif; ?></div>
    <?php if ($table): ?>
    <table class="late-table"><thead><tr><th><?= e(__('Arrives')) ?></th><th><?= e(__('Deduction')) ?></th></tr></thead><tbody>
      <?php foreach (AttendancePolicy::clockTable($info) as $row): ?>
      <tr><td class="num"><?= e($row['to'] === null ? __(':time or later', [':time' => time12($row['from'])]) : time_range($row['from'], $row['to'])) ?></td>
        <td><?= $row['days'] > 0 ? '<b>' . e(day_part($row['days'])) . '</b>' : '<span class="muted">' . e(day_part(0)) . (Settings::bool('late_show_free') ? ' · ' . e(__('recorded as late')) : '') . '</span>' ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php else: ?><p class="card-body" style="margin:0"><?= e(__('No deduction until :time; after it every minute of lateness counts.', [':time' => time12(AttendanceEngine::clock($info['start'] + $info['grace']))])) ?></p><?php endif; ?>
    <div class="shift-foot"><span><?= e(__('Days off')) ?>: <?= e(implode(', ', array_map(static fn ($d) => day_name($d), $info['weekend'])) ?: '—') ?></span>
      <span><?= e(__('Employees')) ?>: <b><?= (int) $s['employees'] ?></b></span>
      <?php if ($can): ?><span class="shift-actions">
        <?php if ($groups['department'] || $groups['team']): ?><button type="button" class="link-btn" data-open="assign-shift" data-title="<?= e(__('Put a department on this shift')) ?>: <?= e($s['name']) ?>" data-action="<?= e(url('/shifts/' . $s['id'] . '/assign')) ?>"><?= e(__('Put a department on this shift')) ?></button><?php endif; ?>
        <form method="post" action="<?= e(url('/shifts/' . $s['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this shift?')) ?>"><?= csrf_field() ?><?= $backField ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form></span><?php endif; ?></div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($can): ?>
<dialog id="shift-dialog">
  <form method="post" action="<?= e(url('/shifts')) ?>" data-shift-form>
    <?= csrf_field() ?><?= $backField ?><input type="hidden" name="late_steps">
    <div class="card-header"><h2 data-dialog-title><?= e(__('New shift')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="80"></div>
      <div class="field"><label><?= e(__('Start')) ?></label><input type="time" name="start_time" required></div>
      <div class="field"><label><?= e(__('End')) ?> <span class="hint"><?= e(__('earlier than start = overnight')) ?></span></label><input type="time" name="end_time" required></div>
      <div class="field full"><label><?= e(__('Weekly days off')) ?></label>
        <div class="weekday-picker"><?php foreach (AttendanceEngine::WEEK as $i): ?><label><input type="checkbox" name="weekend_days[]" value="<?= $i ?>"> <?= e(day_name($i)) ?></label><?php endforeach; ?></div></div>
      <div class="full late-steps">
        <b><?= e(__('Lateness: the time of arrival and its deduction')) ?></b>
        <?php if (!$table): ?><p class="hint" style="margin:0"><?= e(__('Lateness is counted by the minute now, so only the first line is used.')) ?></p><?php endif; ?>
        <div class="late-step"><span><?= e(__('Until')) ?></span><input type="time" name="grace_until" required aria-label="<?= e(__('No deduction')) ?>"><span><?= e(__('No deduction')) ?></span></div>
        <div data-late-steps></div>
        <template data-late-step><div class="late-step"><span><?= e(__('Until')) ?></span><input type="time" name="late_until[]" required aria-label="<?= e(__('Until')) ?>">
          <select name="late_days[]" aria-label="<?= e(__('Deduction')) ?>"><?= day_part_options(null) ?></select>
          <button type="button" class="icon-btn" data-remove-step aria-label="<?= e(__('Remove')) ?>" title="<?= e(__('Remove')) ?>"><?= icon('x') ?></button></div></template>
        <div class="late-step"><span><?= e(__('Later than that')) ?></span><i></i><select name="late_last" aria-label="<?= e(__('Later than that')) ?>"><?= day_part_options(1) ?></select></div>
        <button type="button" class="link-btn" data-add-step data-max="<?= AttendancePolicy::MAX_STEPS ?>"><?= icon('plus') ?> <?= e(__('Add a step')) ?></button>
      </div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<dialog id="assign-shift">
  <form method="post" action="">
    <?= csrf_field() ?><?= $backField ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('Put a department on this shift')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:8px">
      <select name="group" required aria-label="<?= e(__('Department or team')) ?>"><option value=""><?= e(__('Choose a department or a team.')) ?></option>
        <?php foreach (['department' => 'Departments', 'team' => 'Teams'] as $kind => $label): if ($groups[$kind]): ?><optgroup label="<?= e(__($label)) ?>"><?php foreach ($groups[$kind] as $g): ?>
          <option value="<?= $kind ?>-<?= (int) $g['id'] ?>"><?= e($g['name']) ?> (<?= (int) $g['employees'] ?>)</option><?php endforeach; ?></optgroup><?php endif; endforeach; ?></select>
      <p class="hint" style="margin:0"><?= e(__('Everyone in it moves to this shift. One person can still be changed on their own page. A team with hours of its own keeps its hours.')) ?></p>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
