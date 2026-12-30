<form class="toolbar" method="get" action="<?= e(url('/branches')) ?>">
  <?php if ($companies): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Client')) ?>">
    <option value=""><?= e(__('All clients')) ?></option><?= company_options($companies, $company) ?>
  </select>
  <?php endif; ?>
  <span class="hint"><?= e(__('Your offices, e.g. Cairo, Assiut and Alexandria (a client can have branches of its own too). Each employee and fingerprint terminal belongs to a branch; staff of any client can work in your offices.')) ?></span>
  <span class="spacer"></span>
  <?= export_buttons('/reports/branches') ?>
  <button type="button" class="btn btn-primary" data-open="branch-dialog" data-action="<?= e(url('/branches')) ?>" data-title="<?= e($companyName ? __('New branch of :company', [':company' => $companyName]) : __('New branch')) ?>" data-values="<?= e(json_encode(['company_id' => $company ?: ''])) ?>"><?= icon('plus') ?> <?= e(__('New branch')) ?></button></form>
<?php if ($branches && $unassigned > 0): ?>
  <div class="alert alert-info"><?= e(__(':n active employees have no branch yet. Choose their branch on the employee page, or import it from Excel.', [':n' => $unassigned])) ?>
    <a href="<?= e(url('/employees', ['branch_id' => 'none'])) ?>"><?= e(__('Show them')) ?></a></div>
<?php endif; ?>
<div class="card">
  <?php if (!$branches): ?><div class="empty-state"><?= e(__('No branches yet. Add your first branch, e.g. "Head office".')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Name')) ?></th><?php if ($companies): ?><th><?= e(__('Client')) ?></th><?php endif; ?><th class="right"><?= e(__('Active employees')) ?></th><th class="right"><?= e(__('Inactive employees')) ?> <span class="hint"><?= e(__('left the company')) ?></span></th><th class="right"><?= e(__('Terminals')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($branches as $b): ?>
      <tr><td><a href="<?= e(url('/employees', ['branch_id' => $b['id']] + ($b['company_id'] ? ['company_id' => $b['company_id']] : []))) ?>"><b><?= e($b['name']) ?></b></a>
          <br><small><a class="nowrap" href="<?= e(url('/schedules', ['branch_id' => $b['id']])) ?>"><?= icon('calendar') ?> <?= e(__('Teams and days')) ?></a> <span class="muted">· <?= e(__(':n teams', [':n' => (int) $b['teams']])) ?></span></small></td>
        <?php if ($companies): ?><td><?= $b['company'] ? e($b['company']) : '<span class="muted">' . e(__('Our offices')) . '</span>' ?></td><?php endif; ?>
        <td class="right num"><?= (int) $b['employees'] ?></td>
        <td class="right num"><?= $b['inactive'] ? '<a href="' . e(url('/employees', ['branch_id' => $b['id'], 'status' => 'inactive'] + ($b['company_id'] ? ['company_id' => $b['company_id']] : []))) . '">' . (int) $b['inactive'] . '</a>' : '<span class="muted">0</span>' ?></td>
        <td class="right num"><?= (int) $b['devices'] ?></td>
        <td class="actions">
          <a class="link-btn" href="<?= e(url('/attendance', ['branch_id' => $b['id']] + ($b['company_id'] ? ['company_id' => $b['company_id']] : []))) ?>"><?= e(__('Attendance')) ?></a>
          &nbsp;<button type="button" class="link-btn" data-open="branch-dialog" data-title="<?= e(__('Edit branch')) ?>" data-action="<?= e(url('/branches/' . $b['id'])) ?>" data-values="<?= e(json_encode(['company_id' => $b['company_id'] ?? '', 'name' => $b['name']])) ?>"><?= e(__('Edit')) ?></button>
          &nbsp;<form method="post" action="<?= e(url('/branches/' . $b['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this branch? Employees and terminals stay, without a branch.')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<dialog id="branch-dialog">
  <form method="post" action="<?= e(url('/branches')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New branch')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <input type="hidden" name="company_id" value="">
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label for="branch-name"><?= e(__('Branch name')) ?></label><input type="text" id="branch-name" name="name" required maxlength="120" placeholder="<?= e(__('e.g. Cairo')) ?>" autofocus></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
