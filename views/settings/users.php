<?php
use App\Core\Auth;

$presets = Auth::ROLE_DEFAULTS + ['admin' => array_keys(Auth::PERMISSIONS)];
?>
<?php if (\App\Services\Registration::enabled() && $withoutAccount > 0): ?>
  <div class="alert alert-info"><?= e(__('Employees can create their own account from the sign-in page with their employee code and national ID. :n employees have no account yet.', [':n' => $withoutAccount])) ?>
    <?php if ($missingNationalId > 0): ?><b><?= e(__(':n of them have no national ID on file, so they cannot register until you add it.', [':n' => $missingNationalId])) ?></b><?php endif; ?></div>
<?php endif; ?>
<?php if ($notCodes): ?>
  <div class="alert alert-info row" style="justify-content:space-between;gap:12px"><span><?= e(__(':n users still sign in with a number that is not their employee code.', [':n' => $notCodes])) ?></span>
    <form method="post" action="<?= e(url('/users/use-codes')) ?>" data-confirm="<?= e(__('Change the username of :n users to their employee code? Their passwords stay the same. Tell them to sign in with their code from now on.', [':n' => $notCodes])) ?>"><?= csrf_field() ?><button class="btn btn-sm"><?= e(__('Make the username the employee code')) ?></button></form></div>
<?php endif; ?>
<p class="hint"><?= e(__('You choose which pages each user can open. Admins open everything and are the only ones who see this page. Team leaders and managers approve their team\'s requests from where they are assigned, without any page here; every login also has its own self-service pages.')) ?></p>
<form class="toolbar" method="get" action="<?= e(url('/users')) ?>">
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(__('Search by name, code or username')) ?>">
  <select name="role" data-autosubmit aria-label="<?= e(__('Role')) ?>">
    <option value=""><?= e(__('All roles')) ?></option>
    <?php foreach (\App\Services\LoginRole::ALL as $r): ?><option value="<?= $r ?>"<?= selected($role, $r) ?>><?= e(role_label($r)) ?></option><?php endforeach; ?>
  </select>
  <button class="btn"><?= e(__('Search')) ?></button>
  <span class="spacer"></span>
  <?= export_buttons('/reports/users') ?>
  <button type="button" class="btn btn-primary" data-open="user-dialog" data-action="<?= e(url('/users')) ?>" data-title="<?= e(__('New user')) ?>"><?= icon('plus') ?> <?= e(__('New user')) ?></button>
</form>
<div class="card"><div class="table-wrap"><table>
  <thead><tr><th><?= e(__('Username')) ?></th><th><?= e(__('Role')) ?></th><th><?= e(__('Pages this user can open')) ?></th><th><?= e(__('Last login')) ?></th><th><?= e(__('Status')) ?></th><th></th></tr></thead>
  <tbody>
  <?php if (!$users): ?><tr><td colspan="6" class="empty-state"><?= e(__('No users found.')) ?></td></tr><?php endif; ?>
  <?php foreach ($users as $u): $perms = Auth::permissions($u); ?>
    <tr>
      <td><b><?= e($u['username']) ?></b>
        <?php if ($u['employee_id']): ?><br><small><a href="<?= e(url('/employees/' . $u['employee_id'])) ?>"><?= e(full_name($u)) ?></a> <span class="muted"><?= e($u['code']) ?></span></small><?php endif; ?></td>
      <td><?= e(role_label($u['role'])) ?></td>
      <td>
        <?php if ($u['role'] === 'admin'): ?>
          <span class="badge badge-submitted"><?= e(__('Everything')) ?></span>
        <?php elseif (!$perms): ?>
          <span class="muted"><?= e(__('Self-service only')) ?></span>
        <?php else: ?>
          <div class="perm-tags"><?php foreach ($perms as $p): ?><span class="badge badge-neutral"><?= e(permission_label($p)) ?></span><?php endforeach; ?></div>
        <?php endif; ?>
        <?php if ($u['role'] !== 'admin' && $u['permissions'] === null && $perms): ?><small class="muted"><?= e(__('role default')) ?></small><?php endif; ?>
      </td>
      <td><small><?= e($u['last_login_at'] ? fmt_date($u['last_login_at']) : '—') ?></small></td>
      <td><?= status_badge($u['active'] ? 'active' : 'inactive') ?></td>
      <td class="actions">
        <button type="button" class="link-btn" data-open="user-dialog" data-title="<?= e(__('Edit user')) ?>" data-action="<?= e(url('/users/' . $u['id'])) ?>"
          data-values="<?= e(json_encode(['username' => $u['username'], 'role' => $u['role'], 'active' => (int) $u['active'], 'password' => '', 'permissions' => $perms])) ?>"><?= e(__('Edit')) ?></button>
        &nbsp;<form method="post" action="<?= e(url('/users/' . $u['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this user?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div><?= pager($pager) ?></div>
<dialog id="user-dialog" class="dialog-wide">
  <form method="post" action="<?= e(url('/users')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New user')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field"><label><?= e(__('Username')) ?> <span class="hint"><?= e(__('empty = the employee code')) ?></span></label><input type="text" name="username" autocomplete="off" dir="ltr"></div>
      <div class="field"><label><?= e(__('Password')) ?> <span class="hint"><?= e(__('empty = keep current')) ?></span></label><input type="password" name="password" autocomplete="new-password"></div>
      <div class="field"><label><?= e(__('Role')) ?> <span class="hint"><?= e(__('fills in its usual pages')) ?></span></label>
        <select name="role" data-role-select data-presets="<?= e(json_encode($presets)) ?>">
          <?php foreach (\App\Services\LoginRole::ALL as $r): ?><option value="<?= $r ?>"><?= e(role_label($r, true)) ?></option><?php endforeach; ?>
        </select></div>
      <div class="field"><label><?= e(__('Link to employee')) ?> <span class="hint"><?= e(__('new users only')) ?></span></label>
        <select name="employee_id"><option value="">—</option><?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"><?= e(full_name($e)) ?> (<?= e($e['code']) ?>)</option><?php endforeach; ?></select></div>
      <fieldset class="full" style="margin:0">
        <legend><?= e(__('Pages this user can open')) ?></legend>
        <p class="hint" data-admin-note hidden style="margin:0 0 10px"><?= e(__('An admin opens every page and manages users and their permissions.')) ?></p>
        <div class="perm-grid">
          <?php foreach (Auth::PERMISSIONS as $key => [$label, $hint]): ?>
            <label class="check"><input type="checkbox" name="permissions[]" value="<?= e($key) ?>">
              <span><?= e(__($label)) ?><small class="hint"><?= e(__($hint)) ?></small></span></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <label class="check full"><input type="checkbox" name="active" value="1" checked> <?= e(__('Account active')) ?></label>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
