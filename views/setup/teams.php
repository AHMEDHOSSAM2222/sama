<form class="toolbar" method="get" action="<?= e(url('/teams')) ?>">
  <?php if ($companies): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Company / bank')) ?>">
    <option value=""><?= e(__('All companies and banks')) ?></option><?= company_options($companies, $company) ?>
    <option value="none"<?= selected($company, 'none') ?>><?= e(__('Our own staff (no company)')) ?></option>
  </select>
  <?php endif; ?>
  <span class="hint"><?= e(__('Teams inside a bank or company, e.g. CIB "Active", and teams inside a team, e.g. "PIL Active" inside "Active". The team leader approves the team\'s requests first, then the head of collection, then HR. Both see the team under "My team"; the leader and head of the outer team also see the teams inside it.')) ?></span>
  <span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="team-dialog" data-action="<?= e(url('/teams')) ?>" data-title="<?= e(__('New team')) ?>" data-values="<?= e(json_encode(['company_id' => is_int($company) ? $company : ''])) ?>"><?= icon('plus') ?> <?= e(__('New team')) ?></button></form>
<div class="card">
  <?php if (!$teams): ?><div class="empty-state"><?= e(__('No teams yet. Add the first one, e.g. "Active" in CIB, and choose its team leader.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Team')) ?></th><th><?= e(__('Company / bank')) ?></th><th><?= e(__('Team leader')) ?></th><th><?= e(__('Head of collection')) ?></th><th><?= e(__('Hours')) ?></th><th class="right"><?= e(__('Active employees')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($teams as $t): $org = ['team_id' => $t['id']] + ($t['company_id'] ? ['company_id' => $t['company_id']] : ['company_id' => 'none']); ?>
      <tr<?= $t['parent_id'] ? ' class="subteam-row"' : '' ?>><td<?= $t['parent_id'] ? ' class="subteam"' : '' ?>>
          <?php if ($t['parent_id']): ?><span class="subteam-mark" aria-hidden="true"></span><?php endif; ?>
          <a href="<?= e(url('/employees', $org)) ?>"><b><?= e($t['name']) ?></b></a>
          <?php if ($t['parent_id']): ?><br><small class="muted nowrap"><?= e(__('inside :team', [':team' => $t['parent']])) ?></small>
          <?php elseif ($t['inside']): ?><br><small class="muted nowrap"><?= e(__('Teams inside: :n', [':n' => $t['inside']])) ?></small><?php endif; ?></td>
        <td><?= $t['company'] ? e($t['company']) . ' <span class="badge ' . ($t['kind'] === 'bank' ? 'badge-info' : 'badge-neutral') . '">' . e(company_kind($t['kind'])) . '</span>' : '<span class="muted">' . e(__('Our own staff')) . '</span>' ?></td>
        <td><?= $t['leader_name'] ? '<a href="' . e(url('/employees/' . $t['team_leader_id'])) . '">' . e($t['leader_name']) . '</a>'
            : '<span class="muted">' . e($t['parent_id'] && $t['parent_leader_name'] ? __('None — :name (team leader of :team) approves', [':name' => $t['parent_leader_name'], ':team' => $t['parent']]) : __('None — the department\'s team leader approves')) . '</span>' ?></td>
        <td><?= $t['head_name'] ? '<a href="' . e(url('/employees/' . $t['head_id'])) . '">' . e($t['head_name']) . '</a>'
            : '<span class="muted">' . e($t['parent_id'] && $t['parent_head_name'] ? __('None — :name (head of collection of :team) approves', [':name' => $t['parent_head_name'], ':team' => $t['parent']]) : __('None — the administrative manager approves')) . '</span>' ?></td>
        <td><?php $own = \App\Services\AttendanceEngine::parseSchedule($t['schedule']); ?>
          <a href="<?= e(url('/schedules', $t['company_id'] ? ['company_id' => $t['company_id']] : []) . '#week') ?>"><?= $own ? '<small class="num">' . e(schedule_label($own)) . '</small>'
            : '<small class="muted">' . e($t['parent_id'] && \App\Services\AttendanceEngine::parseSchedule($t['parent_schedule']) ? __('Same as :team', [':team' => $t['parent']]) : __('Members\' shifts')) . '</small>' ?></a></td>
        <td class="right num"><a href="<?= e(url('/employees', $org)) ?>"><?= (int) $t['employees'] ?></a></td>
        <td class="actions">
          <a class="link-btn" href="<?= e(url('/attendance', $t['company_id'] ? ['company_id' => $t['company_id'], 'team_id' => $t['id']] : ['team_id' => $t['id']])) ?>"><?= e(__('Attendance')) ?></a>
          &nbsp;<button type="button" class="link-btn" data-open="team-dialog" data-title="<?= e(__('Edit team')) ?>" data-action="<?= e(url('/teams/' . $t['id'])) ?>" data-values="<?= e(json_encode(['company_id' => $t['company_id'] ?? '', 'parent_id' => $t['parent_id'] ?? '', 'name' => $t['name'], 'team_leader_id' => $t['team_leader_id'] ?? '', 'head_id' => $t['head_id'] ?? ''])) ?>"><?= e(__('Edit')) ?></button>
          <?php if (!$t['parent_id']): ?>&nbsp;<button type="button" class="link-btn" data-open="team-dialog" data-title="<?= e(__('New team inside :team', [':team' => $t['name']])) ?>" data-action="<?= e(url('/teams')) ?>" data-values="<?= e(json_encode(['company_id' => $t['company_id'] ?? '', 'parent_id' => $t['id']])) ?>"><?= e(__('Add a team inside')) ?></button><?php endif; ?>
          &nbsp;<form method="post" action="<?= e(url('/teams/' . $t['id'] . '/delete')) ?>" data-confirm="<?= e($t['inside'] ? __('Delete this team? Its employees stay, without a team, and the teams inside it become teams of their own.') : __('Delete this team? Its employees stay, without a team.')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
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
        <select name="company_id" data-company-select><?= company_options($companies, '') ?><option value=""><?= e(__('Our own staff (no company)')) ?></option></select></div>
      <?php if ($parents): ?>
      <div class="field"><label><?= e(__('Inside team')) ?> <span class="hint"><?= e(__('optional: put this team inside another team, e.g. "PIL Active" inside "Active"')) ?></span></label>
        <select name="parent_id" data-follows-company><option value="">— <?= e(__('A team on its own')) ?></option><?= team_options($parents, '') ?></select></div>
      <?php endif; ?>
      <div class="field"><label><?= e(__('Team name')) ?> <span class="hint"><?= e(__('e.g. Active')) ?></span></label><input type="text" name="name" required maxlength="120"></div>
      <div class="field"><label><?= e(__('Team leader')) ?> <span class="hint"><?= e(__('approves the team\'s leaves, permissions and missions first')) ?></span></label>
        <select name="team_leader_id"><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label><?= e(__('Head of collection')) ?> <span class="hint"><?= e(__('approves after the team leader, before HR')) ?></span></label>
        <select name="head_id"><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
