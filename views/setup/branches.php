<form class="toolbar" method="get" action="<?= e(url('/branches')) ?>">
  <?php if ($companies): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Company / bank')) ?>">
    <option value=""><?= e(__('All companies and banks')) ?></option><?= company_options($companies, $company) ?>
  </select>
  <?php endif; ?>
  <span class="hint"><?= e(__('Your offices, e.g. Cairo, Assiut and Alexandria (a bank can have branches of its own too). Each employee and fingerprint terminal belongs to a branch; staff of any bank can work in your offices.')) ?></span>
  <span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="branch-dialog" data-action="<?= e(url('/branches')) ?>" data-title="<?= e(__('New branch')) ?>" data-values="<?= e(json_encode(['company_id' => $company ?: ''])) ?>"><?= icon('plus') ?> <?= e(__('New branch')) ?></button></form>
<?php if ($branches && $unassigned > 0): ?>
  <div class="alert alert-info"><?= e(__(':n active employees have no branch yet. Choose their branch on the employee page, or import it from Excel.', [':n' => $unassigned])) ?>
    <a href="<?= e(url('/employees', ['branch_id' => 'none'])) ?>"><?= e(__('Show them')) ?></a></div>
<?php endif; ?>
<div class="card">
  <?php if (!$branches): ?><div class="empty-state"><?= e(__('No branches yet. Add your first branch, e.g. "Head office".')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Name')) ?></th><?php if ($companies): ?><th><?= e(__('Company / bank')) ?></th><?php endif; ?><th><?= e(__('Address')) ?></th><th><?= e(__('Branch manager')) ?></th><th class="right"><?= e(__('Active employees')) ?></th><th class="right"><?= e(__('Terminals')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($branches as $b): ?>
      <tr><td><a href="<?= e(url('/employees', ['branch_id' => $b['id']] + ($b['company_id'] ? ['company_id' => $b['company_id']] : []))) ?>"><b><?= e($b['name']) ?></b></a><?= $b['phone'] ? '<br><small class="muted" dir="ltr">' . e($b['phone']) . '</small>' : '' ?></td>
        <?php if ($companies): ?><td><?= $b['company'] ? e($b['company']) : '<span class="muted">' . e(__('Our offices')) . '</span>' ?></td><?php endif; ?>
        <td><?= $b['address'] ? e($b['address']) : '<span class="muted">—</span>' ?></td>
        <td><?= $b['manager_name'] ? e($b['manager_name']) : '<span class="muted">—</span>' ?></td>
        <td class="right num"><?= (int) $b['employees'] ?></td>
        <td class="right num"><?= (int) $b['devices'] ?></td>
        <td class="actions">
          <a class="link-btn" href="<?= e(url('/attendance', ['branch_id' => $b['id']] + ($b['company_id'] ? ['company_id' => $b['company_id']] : []))) ?>"><?= e(__('Attendance')) ?></a>
          &nbsp;<button type="button" class="link-btn" data-open="branch-dialog" data-title="<?= e(__('Edit branch')) ?>" data-action="<?= e(url('/branches/' . $b['id'])) ?>" data-values="<?= e(json_encode(['company_id' => $b['company_id'] ?? '', 'name' => $b['name'], 'address' => $b['address'] ?? '', 'phone' => $b['phone'] ?? '', 'manager_id' => $b['manager_id'] ?? ''])) ?>"><?= e(__('Edit')) ?></button>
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
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label><?= e(__('Company / bank')) ?></label>
        <select name="company_id"><option value=""><?= e(__('Our offices')) ?></option><?= company_options($companies, '') ?></select></div>
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120"></div>
      <div class="field"><label><?= e(__('Address')) ?></label><input type="text" name="address" maxlength="255"></div>
      <div class="field"><label><?= e(__('Phone')) ?></label><input type="tel" name="phone" maxlength="40" dir="ltr"></div>
      <div class="field"><label><?= e(__('Branch manager')) ?> <span class="hint"><?= e(__('sees the attendance of everyone in the branch under "My team"')) ?></span></label>
        <select name="manager_id"><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
