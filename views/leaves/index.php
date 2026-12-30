<div class="toolbar">
  <div class="chips">
    <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $label): ?>
      <a class="chip<?= $status === $k ? ' active' : '' ?>" href="<?= e(url('/leaves', ['status' => $k])) ?>"><?= e(__($label)) ?><?php if (isset($counts[$k])): ?> <b><?= (int) $counts[$k] ?></b><?php endif; ?></a>
    <?php endforeach; ?>
  </div>
  <span class="spacer"></span>
  <?= export_buttons('/leaves', ['status' => $status]) ?>
  <?php if ($canDecide = App\Core\Auth::can('requests')): ?><button type="button" class="btn btn-primary" data-open="leave-dialog"><?= icon('plus') ?> <?= e(__('New leave')) ?></button><?php endif; ?>
</div>

<div class="card">
  <?php if (!$requests): ?>
    <div class="empty-state"><?= e(__('No leave requests.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Dates')) ?></th><th class="right"><?= e(__('Days')) ?></th><th><?= e(__('Reason')) ?></th><th><?= e(__('Status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($requests as $r): ?>
      <tr>
        <td><a href="<?= e(employee_url($r['employee_id'])) ?>"><?= e(full_name($r)) ?></a> <small class="muted"><?= e($r['code']) ?></small></td>
        <td><span class="dot" style="color:<?= e($r['color']) ?>"></span> <?= e($r['type_name']) ?><?= $r['paid'] ? '' : ' <small class="muted">(' . e(__('unpaid')) . ')</small>' ?><?= leave_attachment($r) ?></td>
        <td class="nowrap"><?= e(fmt_date($r['start_date'])) ?> → <?= e(fmt_date($r['end_date'])) ?></td>
        <td class="right num"><?= e((float) $r['days']) ?></td>
        <td><?= e($r['reason'] ?? '') ?><?= $r['review_note'] ? '<br><small class="muted">' . e($r['review_note']) . '</small>' : '' ?></td>
        <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td>
        <td class="actions">
          <?php if ($r['status'] === 'pending' && $canDecide): ?>
            <form method="post" action="<?= e(url('/leaves/' . $r['id'] . '/approve')) ?>"><?= csrf_field() ?><button class="btn btn-sm"><?= icon('check') ?> <?= e(__('Approve')) ?></button></form>
            <form method="post" action="<?= e(url('/leaves/' . $r['id'] . '/reject')) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-danger"><?= icon('x') ?> <?= e(__('Reject')) ?></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= $pager ? pager($pager) : '' ?>
  <?php endif; ?>
</div>

<?php if ($canDecide): ?>
<dialog id="leave-dialog">
  <form method="post" action="<?= e(url('/leaves')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('New leave')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Employee')) ?></label>
        <select name="employee_id" required><option value="">—</option><?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"><?= e(full_name($e)) ?> (<?= e($e['code']) ?>)</option><?php endforeach; ?></select></div>
      <div class="field full"><label><?= e(__('Leave type')) ?></label>
        <select name="leave_type_id" required><?= leave_type_options($types) ?></select></div>
      <div class="field"><label><?= e(__('From')) ?></label><input type="date" name="start_date" value="<?= e(today()) ?>" required></div>
      <div class="field"><label><?= e(__('To')) ?></label><input type="date" name="end_date" value="<?= e(today()) ?>" required></div>
      <div class="field full"><label><?= e(__('Reason')) ?></label><textarea name="reason" maxlength="500"></textarea></div>
      <?= render('leaves/_attachment_field', ['required' => false]) ?>
      <label class="check full"><input type="checkbox" name="approve" value="1" checked> <?= e(__('Approve immediately (skip the approval chain)')) ?></label>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
