<div class="toolbar">
  <span class="hint"><?= e(__('The banks and companies you work for. Each one has its own teams (e.g. Active), each with a team leader, and its own employees. HR chooses every employee\'s company, team, branch and department on the employee page.')) ?></span>
  <span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="company-dialog" data-action="<?= e(url('/companies')) ?>" data-title="<?= e(__('New company or bank')) ?>"><?= icon('plus') ?> <?= e(__('New company or bank')) ?></button></div>
<div class="card">
  <?php if (!$companies): ?><div class="empty-state"><?= e(__('No companies or banks yet. Add the first one, e.g. a bank you place staff at.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Name')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Contact person')) ?></th><th class="right"><?= e(__('Teams')) ?></th><th class="right"><?= e(__('Branches')) ?></th><th class="right"><?= e(__('Active employees')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($companies as $c): ?>
      <tr><td><a href="<?= e(url('/teams', ['company_id' => $c['id']])) ?>"><b><?= e($c['name']) ?></b></a><?= $c['address'] ? '<br><small class="muted">' . e($c['address']) . '</small>' : '' ?></td>
        <td><span class="badge <?= $c['kind'] === 'bank' ? 'badge-info' : 'badge-neutral' ?>"><?= e(company_kind($c['kind'])) ?></span></td>
        <td><?= $c['contact_name'] ? e($c['contact_name']) : '<span class="muted">—</span>' ?><?= $c['phone'] ? '<br><small class="muted" dir="ltr">' . e($c['phone']) . '</small>' : '' ?></td>
        <td class="right num"><a href="<?= e(url('/teams', ['company_id' => $c['id']])) ?>"><?= (int) $c['teams'] ?></a></td>
        <td class="right num"><a href="<?= e(url('/branches', ['company_id' => $c['id']])) ?>"><?= (int) $c['branches'] ?></a></td>
        <td class="right num"><a href="<?= e(url('/employees', ['company_id' => $c['id']])) ?>"><?= (int) $c['employees'] ?></a></td>
        <td class="actions">
          <a class="link-btn" href="<?= e(url('/attendance', ['company_id' => $c['id']])) ?>"><?= e(__('Attendance')) ?></a>
          &nbsp;<button type="button" class="link-btn" data-open="company-dialog" data-title="<?= e(__('Edit')) ?>" data-action="<?= e(url('/companies/' . $c['id'])) ?>" data-values="<?= e(json_encode(['name' => $c['name'], 'kind' => $c['kind'], 'contact_name' => $c['contact_name'] ?? '', 'phone' => $c['phone'] ?? '', 'address' => $c['address'] ?? ''])) ?>"><?= e(__('Edit')) ?></button>
          &nbsp;<form method="post" action="<?= e(url('/companies/' . $c['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this company with its teams and branches?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
        </td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php if ($ownStaff): ?><div class="card-footer muted"><?= e(__(':n active employees are our own staff (no company).', [':n' => $ownStaff])) ?>
    <a href="<?= e(url('/employees', ['company_id' => 'none'])) ?>"><?= e(__('Show them')) ?></a></div><?php endif; ?>
</div>
<dialog id="company-dialog">
  <form method="post" action="<?= e(url('/companies')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New company or bank')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120"></div>
      <div class="field"><label><?= e(__('Type')) ?></label><select name="kind"><option value="bank"><?= e(company_kind('bank')) ?></option><option value="company"><?= e(company_kind('company')) ?></option></select></div>
      <div class="field"><label><?= e(__('Contact person')) ?></label><input type="text" name="contact_name" maxlength="120"></div>
      <div class="field"><label><?= e(__('Phone')) ?></label><input type="tel" name="phone" maxlength="40" dir="ltr"></div>
      <div class="field"><label><?= e(__('Address')) ?></label><input type="text" name="address" maxlength="255"></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
