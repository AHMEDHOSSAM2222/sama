<?= render('requests/_tabs', ['active' => 'permissions']) ?>
<?= render('requests/_filters', ['base' => '/permissions', 'filters' => $filters, 'dialog' => 'perm-dialog', 'newLabel' => __('New permission')]) ?>
<div class="card">
  <?php if (!$rows): ?><div class="empty-state"><?= e(__('No permissions.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Date')) ?></th><th><?= e(__('Time')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Reason')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= e(employee_url($r['employee_id'], 'permissions')) ?>"><?= e(full_name($r)) ?></a><br><small class="muted"><?= e($r['code']) ?><?= $r['department'] ? ' · ' . e($r['department']) : '' ?></small></td>
        <td class="nowrap"><?= e(fmt_date($r['permission_date'])) ?></td>
        <td class="num nowrap"><?= e(substr($r['from_time'], 0, 5)) ?> → <?= e(substr($r['to_time'], 0, 5)) ?><br><small class="muted"><?= e(fmt_minutes((int) $r['minutes'])) ?></small></td>
        <td><?= e(permission_kind($r['kind'])) ?></td>
        <td><?= e($r['reason'] ?? '') ?></td>
        <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= $pager ? pager($pager) : '' ?>
  <?php endif; ?>
</div>
<?php if (App\Core\Auth::can('requests')): ?>
<dialog id="perm-dialog">
  <form method="post" action="<?= e(url('/permissions')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('New permission')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body"><?= render('requests/_permission_form', ['employees' => $employees]) ?></div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
