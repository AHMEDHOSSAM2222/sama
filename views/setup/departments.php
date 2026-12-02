<div class="toolbar"><span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="dept-dialog" data-action="<?= e(url('/departments')) ?>" data-title="<?= e(__('New department')) ?>"><?= icon('plus') ?> <?= e(__('New department')) ?></button></div>
<div class="card">
  <?php if (!$departments): ?><div class="empty-state"><?= e(__('No departments yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Name')) ?></th><th><?= e(__('Team leader')) ?></th><th><?= e(__('Administrative manager')) ?></th><th class="right"><?= e(__('Active employees')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($departments as $d): ?>
      <tr><td><a href="<?= e(url('/employees', ['department_id' => $d['id']])) ?>"><?= e($d['name']) ?></a></td>
        <td><?= $d['team_leader_name'] ? e($d['team_leader_name']) : '<span class="muted">—</span>' ?></td>
        <td><?= $d['manager_name'] ? e($d['manager_name']) : '<span class="muted">' . e(__('Company-wide manager (Settings)')) . '</span>' ?></td>
        <td class="right num"><?= (int) $d['employees'] ?></td>
        <td class="actions">
          <button type="button" class="link-btn" data-open="dept-dialog" data-title="<?= e(__('Edit department')) ?>" data-action="<?= e(url('/departments/' . $d['id'])) ?>" data-values="<?= e(json_encode(['name' => $d['name'], 'team_leader_id' => $d['team_leader_id'] ?? '', 'manager_id' => $d['manager_id'] ?? ''])) ?>"><?= e(__('Edit')) ?></button>
          &nbsp;<form method="post" action="<?= e(url('/departments/' . $d['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this department? Employees stay, without a department.')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<dialog id="dept-dialog">
  <form method="post" action="<?= e(url('/departments')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New department')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120"></div>
      <div class="field"><label><?= e(__('Team leader')) ?> <span class="hint"><?= e(__('first approver for everyone in this department (an employee can have their own)')) ?></span></label>
        <select name="team_leader_id"><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label><?= e(__('Administrative manager')) ?> <span class="hint"><?= e(__('approves requests after the team leader')) ?></span></label>
        <select name="manager_id"><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
