<?php
use App\Core\Auth;
use App\Services\LoginRole;

$admin = Auth::isAdmin();
$presets = Auth::ROLE_DEFAULTS;
?>
<div class="toolbar"><span class="spacer"></span>
  <?= export_buttons('/reports/departments') ?>
  <button type="button" class="btn btn-primary" data-open="dept-dialog" data-action="<?= e(url('/departments')) ?>" data-title="<?= e(__('New department')) ?>"><?= icon('plus') ?> <?= e(__('New department')) ?></button></div>
<div class="card">
  <?php if (!$departments): ?><div class="empty-state"><?= e(__('No departments yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Name')) ?></th><th><?= e(__('Team leader')) ?></th><th><?= e(__('Administrative manager')) ?></th><th><?= e(__('Logins of its staff')) ?></th><th class="right"><?= e(__('Active employees')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($departments as $d): ?>
      <tr><td><a href="<?= e(url('/employees', ['department_id' => $d['id']])) ?>"><?= e($d['name']) ?></a><?= $d['is_collection'] ? ' <a class="badge badge-info" href="#collection">' . e(__('Heads of collection: :n', [':n' => count($heads)])) . '</a>' : '' ?></td>
        <td><?= $d['team_leader_name'] ? e($d['team_leader_name']) : '<span class="muted">—</span>' ?></td>
        <td><?= $d['manager_name'] ? e($d['manager_name']) : '<span class="muted">' . e(__('Company-wide manager (Settings)')) . '</span>' ?></td>
        <?php $set = LoginRole::fromRow($d); ?>
        <td><?= $set ? e(LoginRole::label($set)) : '<span class="muted">' . e(__('Chosen per user')) . '</span>' ?></td>
        <td class="right num"><?= (int) $d['employees'] ?></td>
        <td class="actions">
          <button type="button" class="link-btn" data-open="dept-dialog" data-title="<?= e(__('Edit department')) ?>" data-action="<?= e(url('/departments/' . $d['id'])) ?>" data-values="<?= e(json_encode(['name' => $d['name'], 'is_collection' => (bool) $d['is_collection'], 'team_leader_id' => $d['team_leader_id'] ?? '', 'manager_id' => $d['manager_id'] ?? '', 'login_role' => $set['role'] ?? '', 'permissions' => $set ? LoginRole::pages($set) : []])) ?>"><?= e(__('Edit')) ?></button>
          &nbsp;<form method="post" action="<?= e(url('/departments/' . $d['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this department? Employees stay, without a department.')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php if ($heads || $teamless || array_filter(array_column($departments, 'is_collection'))): $canOpen = Auth::can('employees'); ?>
<section class="card" id="collection" style="margin-top:16px">
  <div class="card-header"><div style="flex:1"><h2><?= e(__('Collection: who holds which teams')) ?></h2>
    <small class="muted"><?= e(__('The heads of collection are equals: each one sees only their own teams, and approves for them after the team leader and before HR.')) ?></small></div>
    <a class="btn btn-sm" href="<?= e(url('/teams')) ?>"><?= icon('users') ?> <?= e(__('Share out the teams')) ?></a></div>
  <div class="card-body">
    <?= render('employees/_teamless', ['teamless' => $teamless]) ?>
    <?php if ($headless): ?>
    <div class="alert alert-warn" style="margin-bottom:14px"><b><?= e(__('Teams with no head of collection:')) ?></b>
      <?= e(implode(' ، ', array_map([\App\Services\Team::class, 'label'], $headless))) ?>.
      <?= e(__('Choose one for each on the Teams page (Edit → Head of collection).')) ?></div>
    <?php endif; ?>
    <?php if (!$heads): ?><div class="empty-state"><?= e(__('No head of collection yet. On the Teams page, edit each team and choose its head of collection.')) ?></div><?php endif; ?>
    <div class="team-cards">
    <?php foreach ($heads as $h): ?>
      <div class="head-card">
        <div class="person"><span class="avatar"><?= e(mb_strtoupper(mb_substr($h['first_name'], 0, 1) . mb_substr($h['last_name'], 0, 1))) ?></span>
          <div><?= $canOpen ? '<a href="' . e(url('/employees/' . $h['id'])) . '"><b>' . e(full_name($h)) . '</b></a>' : '<b>' . e(full_name($h)) . '</b>' ?>
            <br><small class="muted"><?= e(__('Head of collection')) ?> · <?= e(__('Teams: :n', [':n' => array_sum(array_map(static fn ($t) => 1 + count($t['inside']), $h['teams']))])) ?> · <?= e(__(':n employees', [':n' => $h['people']])) ?></small></div></div>
        <ul>
        <?php foreach ($h['teams'] as $t): ?>
          <li><span><b><?= e(($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name']) ?></b> <small class="muted"><?= e($t['company'] ?? __('Our own staff')) ?></small>
              <br><small class="muted"><?= $t['leader'] ? e(__('Team leader')) . ': ' . e($t['leader']) : e(__('No team leader')) ?></small></span>
            <b class="num"><?= count($t['members']) ?></b></li>
          <?php foreach ($t['inside'] as $in): ?>
          <li class="inside"><span><?= e($in['name']) ?> <small class="muted"><?= e(__('inside :team', [':team' => $t['name']])) ?></small></span><span class="num"><?= count($in['members']) ?></span></li>
          <?php endforeach; ?>
        <?php endforeach; ?>
        </ul>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>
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
      <label class="check"><input type="checkbox" name="is_collection" value="1">
        <span><?= e(__('This is the Collection department')) ?><small class="hint"><?= e(__('its people work in teams with a team leader and a head of collection; HR is told who is in no team')) ?></small></span></label>
      <?php if ($admin): ?>
      <div class="field"><label><?= e(__('Logins of its staff')) ?> <span class="hint"><?= e(__('a login made for someone in this department gets this role and these pages at once')) ?></span></label>
        <select name="login_role" data-role-select data-presets="<?= e(json_encode($presets)) ?>">
          <option value=""><?= e(__('Not set — chosen per user on the Users page')) ?></option>
          <?php foreach (LoginRole::ROLES as $r): ?><option value="<?= $r ?>"><?= e(role_label($r, true)) ?></option><?php endforeach; ?>
        </select></div>
      <fieldset style="margin:0" data-pages-field hidden>
        <legend><?= e(__('Pages they can open')) ?></legend>
        <div class="perm-grid">
          <?php foreach (Auth::PERMISSIONS as $key => [$label, $hint]): ?>
            <label class="check"><input type="checkbox" name="permissions[]" value="<?= e($key) ?>">
              <span><?= e(__($label)) ?><small class="hint"><?= e(__($hint)) ?></small></span></label>
          <?php endforeach; ?>
        </div>
        <label class="check" style="margin-top:10px"><input type="checkbox" name="apply_logins" value="1" checked>
          <span><?= e(__('Also give them to the logins of the people already in this department')) ?><small class="hint"><?= e(__('Admin logins never change.')) ?></small></span></label>
      </fieldset>
      <?php else: ?>
      <p class="hint" style="margin:0"><?= e(__('The admin chooses the role and pages that the logins of this department get.')) ?></p>
      <?php endif; ?>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
