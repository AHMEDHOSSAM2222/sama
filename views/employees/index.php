<form class="toolbar" method="get" action="<?= e(url('/employees')) ?>">
  <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="<?= e(__('Search name, code, phone…')) ?>">
  <select name="department_id" data-autosubmit>
    <option value=""><?= e(__('All departments')) ?></option>
    <?php foreach ($departments as $d): ?>
      <option value="<?= (int) $d['id'] ?>"<?= selected($filters['department_id'], $d['id']) ?>><?= e($d['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <?= render('setup/_org_filter', ['companies' => $companies, 'branches' => $branches, 'teams' => $teams, 'filter' => $filters, 'none' => true]) ?>
  <select name="status" data-autosubmit>
    <option value="active"<?= selected($filters['status'], 'active') ?>><?= e(__('Active')) ?></option>
    <option value="inactive"<?= selected($filters['status'], 'inactive') ?>><?= e(__('Left the company')) ?></option>
    <option value="all"<?= selected($filters['status'], 'all') ?>><?= e(__('All')) ?></option>
  </select>
  <button class="btn" type="submit"><?= e(__('Search')) ?></button>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url('/employees', $filters + ['export' => 'xlsx'])) ?>"><?= icon('download') ?> Excel</a>
  <a class="btn btn-primary" href="<?= e(url('/employees/create')) ?>"><?= icon('plus') ?> <?= e(__('Add employee')) ?></a>
</form>

<div class="card">
  <?php if (!$employees): ?>
    <div class="empty-state"><?= e(__('No employees found.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th><?= e(__('Employee')) ?></th><th><?= e(__('Department')) ?></th><th><?= e(__('Job title')) ?></th>
      <th><?= e(__('Shift')) ?></th><th><?= e(__('Device PIN')) ?></th><th><?= e(__('Fingerprint')) ?></th>
      <th><?= e(__('Login')) ?></th><th><?= e(__('Status')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($employees as $e): ?>
      <tr>
        <td><div class="person"><span class="avatar"><?= e(mb_strtoupper(mb_substr($e['first_name'], 0, 1) . mb_substr($e['last_name'], 0, 1))) ?></span>
          <div><a href="<?= e(url('/employees/' . $e['id'])) ?>"><b><?= e(full_name($e)) ?></b></a><small><?= e($e['code']) ?></small></div></div></td>
        <td><?= e($e['department'] ?? '—') ?><?= $e['company'] || $e['team'] || $e['branch'] ? '<br><small class="muted">' . icon('pin') . ' ' . e(org_label($e['company'], $e['branch'], $e['team'])) . '</small>' : '' ?></td>
        <td><?= e($e['job_title'] ?? '—') ?></td>
        <td><?= e($e['shift_name'] ?? __('Default')) ?></td>
        <td class="mono"><?= e($e['device_pin'] ?? '—') ?></td>
        <td>
          <?php if ($e['templates']): ?><span class="badge badge-info" title="<?= e(__('Fingerprints stored from terminals')) ?>"><?= icon('device') ?> <?= (int) $e['templates'] ?></span><?php endif; ?>
          <?php if ($e['passkeys']): ?><span class="badge badge-present" title="<?= e(__('Phone / laptop fingerprints')) ?>"><?= icon('fingerprint') ?> <?= (int) $e['passkeys'] ?></span><?php endif; ?>
          <?php if (!$e['templates'] && !$e['passkeys']): ?><span class="muted">—</span><?php endif; ?>
        </td>
        <td><?= $e['username'] ? e($e['username']) . ' <small class="muted">' . e(role_label($e['role'])) . '</small>' : '<span class="muted">—</span>' ?></td>
        <td><?= status_badge($e['status'] === 'active' ? 'active' : 'left') ?><?php if ($e['status'] !== 'active' && ($e['left_on'] || $e['left_reason'])): ?>
          <br><small class="muted nowrap"><?= e(trim(($e['left_on'] ? fmt_date($e['left_on']) : '') . ' ' . ($e['left_reason'] ? __(App\Controllers\EmployeeController::LEFT_REASONS[$e['left_reason']] ?? '') : ''))) ?></small><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= pager($pager) ?>
  <?php endif; ?>
</div>
