<?php if (\App\Services\Registration::enabled() && $withoutAccount > 0): ?>
  <div class="alert alert-info"><?= e(__('Employees can create their own account from the sign-in page with their employee code and national ID. :n employees have no account yet.', [':n' => $withoutAccount])) ?>
    <?php if ($missingNationalId > 0): ?><b><?= e(__(':n of them have no national ID on file, so they cannot register until you add it.', [':n' => $missingNationalId])) ?></b><?php endif; ?></div>
<?php endif; ?>
<div class="toolbar"><span class="hint"><?= e(__('Employee logins can also be managed from each employee page.')) ?></span><span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="user-dialog" data-action="<?= e(url('/users')) ?>" data-title="<?= e(__('New user')) ?>"><?= icon('plus') ?> <?= e(__('New user')) ?></button></div>
<div class="card"><div class="table-wrap"><table>
  <thead><tr><th><?= e(__('Username')) ?></th><th><?= e(__('Role')) ?></th><th><?= e(__('Employee')) ?></th><th><?= e(__('Last login')) ?></th><th><?= e(__('Status')) ?></th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr>
      <td><b><?= e($u['username']) ?></b></td>
      <td><?= e(role_label($u['role'])) ?></td>
      <td><?= $u['employee_id'] ? '<a href="' . e(url('/employees/' . $u['employee_id'])) . '">' . e(full_name($u)) . '</a>' : '—' ?></td>
      <td><small><?= e($u['last_login_at'] ?? '—') ?></small></td>
      <td><?= status_badge($u['active'] ? 'active' : 'inactive') ?></td>
      <td class="actions">
        <button type="button" class="link-btn" data-open="user-dialog" data-title="<?= e(__('Edit user')) ?>" data-action="<?= e(url('/users/' . $u['id'])) ?>" data-values="<?= e(json_encode(['username' => $u['username'], 'role' => $u['role'], 'active' => (int) $u['active'], 'password' => ''])) ?>"><?= e(__('Edit')) ?></button>
        &nbsp;<form method="post" action="<?= e(url('/users/' . $u['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this user?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
<dialog id="user-dialog">
  <form method="post" action="<?= e(url('/users')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New user')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field"><label><?= e(__('Username')) ?></label><input type="text" name="username" required autocomplete="off"></div>
      <div class="field"><label><?= e(__('Password')) ?> <span class="hint"><?= e(__('empty = keep current')) ?></span></label><input type="password" name="password" autocomplete="new-password"></div>
      <div class="field"><label><?= e(__('Role')) ?></label><select name="role"><option value="employee"><?= e(role_label('employee')) ?></option><option value="finance"><?= e(role_label('finance', true)) ?></option><option value="hr"><?= e(role_label('hr', true)) ?></option><option value="admin"><?= e(role_label('admin', true)) ?></option></select></div>
      <div class="field"><label><?= e(__('Link to employee')) ?> <span class="hint"><?= e(__('new users only')) ?></span></label>
        <select name="employee_id"><option value="">—</option><?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"><?= e(full_name($e)) ?> (<?= e($e['code']) ?>)</option><?php endforeach; ?></select></div>
      <label class="check full"><input type="checkbox" name="active" value="1" checked> <?= e(__('Account active')) ?></label>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
