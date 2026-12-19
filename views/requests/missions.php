<?= render('requests/_tabs', ['active' => 'missions']) ?>
<?= render('requests/_filters', ['base' => '/missions', 'filters' => $filters, 'dialog' => 'mission-dialog', 'newLabel' => __('New mission')]) ?>
<div class="card">
  <?php if (!$rows): ?><div class="empty-state"><?= e(__('No missions.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Destination')) ?></th><th><?= e(__('Dates')) ?></th><th><?= e(__('Time')) ?></th><th><?= e(__('Purpose')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= e(employee_url($r['employee_id'], 'missions')) ?>"><?= e(full_name($r)) ?></a><br><small class="muted"><?= e($r['code']) ?><?= $r['department'] ? ' · ' . e($r['department']) : '' ?></small></td>
        <td><b><?= e($r['destination']) ?></b><?= leave_attachment($r, 'mission') ?></td>
        <td class="nowrap"><?= e(fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? '<br>→ ' . e(fmt_date($r['end_date'])) : '' ?></td>
        <td class="num nowrap"><?= $r['from_time'] ? e(substr($r['from_time'], 0, 5)) . ' → ' . e(substr($r['to_time'], 0, 5)) : e(__('Whole day')) ?></td>
        <td><?= e($r['purpose'] ?? '') ?></td>
        <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= $pager ? pager($pager) : '' ?>
  <?php endif; ?>
</div>
<?php if (App\Core\Auth::can('requests')): ?>
<dialog id="mission-dialog">
  <form method="post" action="<?= e(url('/missions')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('New mission')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body"><?= render('requests/_mission_form', ['employees' => $employees]) ?></div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
