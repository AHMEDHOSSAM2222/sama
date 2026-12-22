<?php use App\Core\Settings; $default = Settings::get('default_shift_id'); ?>
<div class="toolbar"><span class="hint"><?= e(__('Employees without a shift use the default shift (set in Settings).')) ?></span><span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="shift-dialog" data-action="<?= e(url('/shifts')) ?>" data-title="<?= e(__('New shift')) ?>"
    data-values="<?= e(json_encode(['name' => '', 'start_time' => '09:00', 'end_time' => '17:00', 'grace_minutes' => 15, 'weekend_days' => ['5', '6']])) ?>"><?= icon('plus') ?> <?= e(__('New shift')) ?></button></div>
<div class="card">
  <?php if (!$shifts): ?><div class="empty-state"><?= e(__('No shifts yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Name')) ?></th><th><?= e(__('Hours')) ?></th><th class="right"><?= e(__('Grace')) ?></th><th><?= e(__('Days off')) ?></th><th class="right"><?= e(__('Employees')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($shifts as $s): $off = array_filter(explode(',', $s['weekend_days']), 'strlen'); ?>
      <tr>
        <td><b><?= e($s['name']) ?></b><?= (string) $s['id'] === $default ? ' <span class="badge badge-info">' . e(__('Default')) . '</span>' : '' ?></td>
        <td class="num nowrap"><?= e(substr($s['start_time'], 0, 5)) ?> – <?= e(substr($s['end_time'], 0, 5)) ?><?= $s['end_time'] < $s['start_time'] ? ' <small class="muted">(' . e(__('overnight')) . ')</small>' : '' ?></td>
        <td class="right num"><?= (int) $s['grace_minutes'] ?> <?= e(__('min')) ?></td>
        <td><?= e(implode(', ', array_map(static fn ($d) => day_name((int) $d), $off)) ?: '—') ?></td>
        <td class="right num"><?= (int) $s['employees'] ?></td>
        <td class="actions">
          <button type="button" class="link-btn" data-open="shift-dialog" data-title="<?= e(__('Edit shift')) ?>" data-action="<?= e(url('/shifts/' . $s['id'])) ?>"
            data-values="<?= e(json_encode(['name' => $s['name'], 'start_time' => substr($s['start_time'], 0, 5), 'end_time' => substr($s['end_time'], 0, 5), 'grace_minutes' => (int) $s['grace_minutes'], 'weekend_days' => array_values($off)])) ?>"><?= e(__('Edit')) ?></button>
          &nbsp;<form method="post" action="<?= e(url('/shifts/' . $s['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this shift?')) ?>"><?= csrf_field() ?><?php if (!empty($back)): ?><input type="hidden" name="back" value="<?= e($back) ?>"><?php endif; ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<dialog id="shift-dialog">
  <form method="post" action="<?= e(url('/shifts')) ?>">
    <?= csrf_field() ?><?php if (!empty($back)): ?><input type="hidden" name="back" value="<?= e($back) ?>"><?php endif; ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New shift')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="80"></div>
      <div class="field"><label><?= e(__('Start')) ?></label><input type="time" name="start_time" required></div>
      <div class="field"><label><?= e(__('End')) ?> <span class="hint"><?= e(__('earlier than start = overnight')) ?></span></label><input type="time" name="end_time" required></div>
      <div class="field"><label><?= e(__('Grace period (minutes)')) ?></label><input type="number" name="grace_minutes" min="0" max="240" required></div>
      <div class="field full"><label><?= e(__('Weekly days off')) ?></label>
        <div class="weekday-picker"><?php for ($i = 0; $i < 7; $i++): ?><label><input type="checkbox" name="weekend_days[]" value="<?= $i ?>"> <?= e(day_name($i)) ?></label><?php endfor; ?></div></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
