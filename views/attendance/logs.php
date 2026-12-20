<?= render('attendance/_tabs', ['active' => 'logs']) ?>
<form class="toolbar" method="get" action="<?= e(url('/attendance/logs')) ?>">
  <input type="date" name="from" value="<?= e($filters['from']) ?>">
  <input type="date" name="to" value="<?= e($filters['to']) ?>">
  <select name="employee_id">
    <option value=""><?= e(__('All employees')) ?></option>
    <?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"<?= selected($filters['employee_id'], $e['id']) ?>><?= e(full_name($e)) ?></option><?php endforeach; ?>
  </select>
  <select name="source">
    <option value=""><?= e(__('All sources')) ?></option>
    <?php foreach (\App\Controllers\FingerprintController::enabled() || in_array($filters['source'], ['webauthn', 'kiosk'], true) ? ['device', 'webauthn', 'kiosk', 'manual'] : ['device', 'manual'] as $s): ?><option value="<?= $s ?>"<?= selected($filters['source'], $s) ?>><?= e(source_label($s)) ?></option><?php endforeach; ?>
  </select>
  <label class="check"><input type="checkbox" name="unmatched" value="1"<?= checked($filters['unmatched']) ?>> <?= e(__('Unknown PIN only')) ?></label>
  <button class="btn"><?= e(__('Filter')) ?></button>
  <span class="spacer"></span>
  <?php if (App\Core\Auth::can('attendance')): ?><button type="button" class="btn" data-open="punch-dialog"><?= icon('plus') ?> <?= e(__('Add punch')) ?></button><?php endif; ?>
  <a class="btn" href="<?= e(url('/attendance/logs', $filters + ['export' => 'xlsx'])) ?>"><?= icon('download') ?> Excel</a>
</form>

<div class="card">
  <?php if (!$logs): ?>
    <div class="empty-state"><?= e(__('No punches in this period.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Time')) ?></th><th><?= e(__('Employee')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Source')) ?></th><th><?= e(__('Verified by')) ?></th><th><?= e(__('Note')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($logs as $l): ?>
      <tr>
        <td class="nowrap num"><?= e(substr($l['punch_time'], 0, 16)) ?></td>
        <td><?php if ($l['employee_id']): ?><a href="<?= e(employee_url($l['employee_id'])) ?>"><?= e(full_name($l)) ?></a> <small class="muted"><?= e($l['code']) ?><?= $l['device_pin'] !== null ? ' · ' . e(__('Device PIN')) . ' ' . e($l['device_pin']) : '' ?></small>
            <?php else: ?><span class="badge badge-late"><?= e(__('Unknown PIN')) ?> <?= e($l['device_pin']) ?></span><?php endif; ?></td>
        <td><?= e(__(['auto' => 'Punch', 'in' => 'Check in', 'out' => 'Check out', 'break_out' => 'Break out', 'break_in' => 'Break in', 'ot_in' => 'Overtime in', 'ot_out' => 'Overtime out'][$l['punch_type']] ?? $l['punch_type'])) ?></td>
        <td><?= e(source_label($l['source'])) ?><?= $l['device_name'] ? '<br><small class="muted">' . e($l['device_name']) . '</small>' : '' ?></td>
        <td><?= e(__(ucfirst((string) $l['verify_mode']))) ?></td>
        <td><?= e($l['note'] ?? '') ?><?= $l['created_by_name'] ? '<br><small class="muted">' . e(__('by')) . ' ' . e($l['created_by_name']) . '</small>' : '' ?></td>
        <td class="actions"><?php if (App\Core\Auth::can('attendance')): ?><form method="post" action="<?= e(url('/attendance/logs/' . $l['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this punch?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= pager($pager) ?>
  <?php endif; ?>
</div>
<?php if (App\Core\Auth::can('attendance')): ?><?= render('attendance/_punch_dialog', ['employees' => $employees, 'selected' => $filters['employee_id']]) ?><?php endif; ?>
