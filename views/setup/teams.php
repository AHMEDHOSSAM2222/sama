<form class="toolbar" method="get" action="<?= e(url('/teams')) ?>">
  <?php if ($companies): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Company / bank')) ?>">
    <option value=""><?= e(__('All companies and banks')) ?></option><?= company_options($companies, $company) ?>
    <option value="none"<?= selected($company, 'none') ?>><?= e(__('Our own staff (no company)')) ?></option>
  </select>
  <?php endif; ?>
  <span class="hint"><?= e(__('Teams inside a bank or company, e.g. CIB "Active". The team leader approves the team\'s requests first and sees the team under "My team".')) ?></span>
  <span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="team-dialog" data-action="<?= e(url('/teams')) ?>" data-title="<?= e(__('New team')) ?>" data-values="<?= e(json_encode(['company_id' => is_int($company) ? $company : ''])) ?>"><?= icon('plus') ?> <?= e(__('New team')) ?></button></form>
<div class="card">
  <?php if (!$teams): ?><div class="empty-state"><?= e(__('No teams yet. Add the first one, e.g. "Active" in CIB, and choose its team leader.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Team')) ?></th><th><?= e(__('Company / bank')) ?></th><th><?= e(__('Team leader')) ?></th><th class="right"><?= e(__('Active employees')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($teams as $t): $org = ['team_id' => $t['id']] + ($t['company_id'] ? ['company_id' => $t['company_id']] : ['company_id' => 'none']); ?>
      <tr><td><a href="<?= e(url('/employees', $org)) ?>"><b><?= e($t['name']) ?></b></a></td>
        <td><?= $t['company'] ? e($t['company']) . ' <span class="badge ' . ($t['kind'] === 'bank' ? 'badge-info' : 'badge-neutral') . '">' . e(company_kind($t['kind'])) . '</span>' : '<span class="muted">' . e(__('Our own staff')) . '</span>' ?></td>
        <td><?= $t['leader_name'] ? '<a href="' . e(url('/employees/' . $t['team_leader_id'])) . '">' . e($t['leader_name']) . '</a>' : '<span class="muted">' . e(__('None — the department\'s team leader approves')) . '</span>' ?></td>
        <td class="right num"><a href="<?= e(url('/employees', $org)) ?>"><?= (int) $t['employees'] ?></a></td>
        <td class="actions">
          <a class="link-btn" href="<?= e(url('/attendance', $t['company_id'] ? ['company_id' => $t['company_id'], 'team_id' => $t['id']] : ['team_id' => $t['id']])) ?>"><?= e(__('Attendance')) ?></a>
          &nbsp;<button type="button" class="link-btn" data-open="team-dialog" data-title="<?= e(__('Edit team')) ?>" data-action="<?= e(url('/teams/' . $t['id'])) ?>" data-values="<?= e(json_encode(['company_id' => $t['company_id'] ?? '', 'name' => $t['name'], 'team_leader_id' => $t['team_leader_id'] ?? ''])) ?>"><?= e(__('Edit')) ?></button>
          &nbsp;<form method="post" action="<?= e(url('/teams/' . $t['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this team? Its employees stay, without a team.')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<dialog id="team-dialog">
  <form method="post" action="<?= e(url('/teams')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New team')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label><?= e(__('Company / bank')) ?></label>
        <select name="company_id"><?= company_options($companies, '') ?><option value=""><?= e(__('Our own staff (no company)')) ?></option></select></div>
      <div class="field"><label><?= e(__('Team name')) ?> <span class="hint"><?= e(__('e.g. Active')) ?></span></label><input type="text" name="name" required maxlength="120"></div>
      <div class="field"><label><?= e(__('Team leader')) ?> <span class="hint"><?= e(__('approves the team\'s leaves, permissions and missions first')) ?></span></label>
        <select name="team_leader_id"><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
