<?php
$group ??= null;
$path ??= '/employees';
$groups ??= [];
$chosen ??= null;
$keep = array_filter($filters, static fn ($v) => $v !== null && $v !== '');
$cols = 8;
// the department (core staff) or team (collectors) each row sits under; a header row starts each one
$groupOf = static fn (array $e): string => match ($group) {
    'core' => 'd' . ($e['department_id'] ?? ''),
    'collectors' => 't' . ($e['group_team_id'] ?? ''),
    default => '',
};
$counts = array_column($groups, 'count', 'id');
$header = static function (array $e) use ($group, $counts): string {
    if ($group === 'core') {
        $n = $counts[(string) ($e['department_id'] ?? '')] ?? 0;
        return '<b>' . e($e['department'] ?? __('No department')) . '</b> <span class="muted">· ' . e(__(':n employees', [':n' => $n])) . '</span>';
    }
    $team = ($e['group_parent'] ? $e['group_parent'] . ' / ' : '') . $e['group_team'];
    $people = array_filter([
        $e['group_leader'] ? __('Team leader') . ': ' . $e['group_leader'] : null,
        $e['group_head'] ? __('Head of collection') . ': ' . $e['group_head'] : null,
    ]);
    return ($e['group_company'] ? '<span class="muted">' . e($e['group_company']) . ' ·</span> ' : '') . '<b>' . e($team) . '</b>'
        . ($people ? ' <small class="muted">— ' . e(implode(' · ', $people)) . '</small>' : '');
};
?>
<nav class="tabs">
  <a href="<?= e(url('/employees')) ?>" class="<?= $group === null ? 'active' : '' ?>"><?= e(__('All employees')) ?></a>
  <a href="<?= e(url('/employees/core')) ?>" class="<?= $group === 'core' ? 'active' : '' ?>"><?= e(__('Core staff')) ?></a>
  <a href="<?= e(url('/employees/collectors')) ?>" class="<?= $group === 'collectors' ? 'active' : '' ?>"><?= e(__('Collectors')) ?></a>
</nav>

<form class="toolbar" method="get" action="<?= e(url($path)) ?>">
  <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="<?= e(__('Search name, code, phone…')) ?>">
  <?php if ($group === 'core'): ?>
    <?php if ($filters['department_id']): ?><input type="hidden" name="department_id" value="<?= e((string) $filters['department_id']) ?>"><?php endif; ?>
  <?php else: ?>
  <select name="department_id" data-autosubmit>
    <option value=""><?= e(__('All departments')) ?></option>
    <?php foreach ($departments as $d): ?>
      <option value="<?= (int) $d['id'] ?>"<?= selected($filters['department_id'], $d['id']) ?>><?= e($d['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <?= render('setup/_org_filter', ['companies' => $companies, 'branches' => $branches, 'teams' => $teams, 'filter' => $filters, 'none' => $group === null]) ?>
  <select name="status" data-autosubmit>
    <option value="active"<?= selected($filters['status'], 'active') ?>><?= e(__('Active')) ?></option>
    <option value="inactive"<?= selected($filters['status'], 'inactive') ?>><?= e(__('Left the company')) ?></option>
    <option value="all"<?= selected($filters['status'], 'all') ?>><?= e(__('All')) ?></option>
  </select>
  <button class="btn" type="submit"><?= e(__('Search')) ?></button>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url($path, $keep + ['export' => 'xlsx'])) ?>"><?= icon('download') ?> Excel</a>
  <a class="btn btn-primary" href="<?= e(url('/employees/create')) ?>"><?= icon('plus') ?> <?= e(__('Add employee')) ?></a>
</form>

<?php if ($group): ?>
<p class="hint" style="margin:0 0 10px"><?= e($group === 'core'
    ? __('Employees with no team: Legal, Accounts, HR, Head Collection, IT… Their requests go to HR, then the CEO.')
    : __('Employees who work in a team at a bank or company, and the team leaders. Their requests go to the team leader, then the head of collection, then HR.')) ?></p>
<?php if ($groups): $param = $group === 'core' ? 'department_id' : 'team_id'; $base = array_diff_key($keep, [$param => 1, 'page' => 1]); ?>
<div class="chips" style="margin-bottom:14px">
  <a class="chip<?= $chosen === null ? ' active' : '' ?>" href="<?= e(url($path, $base)) ?>"><?= e(__('All')) ?> <b><?= (int) array_sum(array_column($groups, 'count')) ?></b></a>
  <?php foreach ($groups as $g): ?>
    <a class="chip<?= $chosen === $g['id'] ? ' active' : '' ?>" href="<?= e(url($path, $base + [$param => $g['id'] === '' ? 'none' : $g['id']])) ?>"><?= e($g['label']) ?> <b><?= (int) $g['count'] ?></b></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="card">
  <?php if (!$employees): ?>
    <div class="empty-state"><?= e(match ($group) {
        'core' => __('No core staff found. Core staff are employees with no team.'),
        'collectors' => __('No collectors found. Collectors are employees in a team: choose the team on the employee page.'),
        default => __('No employees found.'),
    }) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th><?= e(__('Employee')) ?></th>
      <?php if ($group): ?><th><?= e(__('Branch')) ?></th><?php else: ?><th><?= e(__('Department')) ?></th><?php endif; ?>
      <th><?= e(__('Job title')) ?></th>
      <th><?= e(__('Shift')) ?></th><th><?= e(__('Device PIN')) ?></th><th><?= e(__('Fingerprint')) ?></th>
      <th><?= e(__('Login')) ?></th><th><?= e(__('Status')) ?></th>
    </tr></thead>
    <tbody>
    <?php $last = null; foreach ($employees as $e): ?>
      <?php if ($group && $groupOf($e) !== $last): $last = $groupOf($e); ?>
      <tr class="group-row"><td colspan="<?= $cols ?>"><div class="group-label"><?= $header($e) ?></div></td></tr>
      <?php endif; ?>
      <tr>
        <td><div class="person"><span class="avatar"><?= e(mb_strtoupper(mb_substr($e['first_name'], 0, 1) . mb_substr($e['last_name'], 0, 1))) ?></span>
          <div><a href="<?= e(url('/employees/' . $e['id'])) ?>"><b><?= e(full_name($e)) ?></b></a><small><?= e($e['code']) ?></small>
          <?php if ($group === 'collectors' && (int) $e['group_leader_id'] === (int) $e['id']): ?> <span class="badge badge-info"><?= e(__('Team leader')) ?></span><?php endif; ?></div></div></td>
        <?php if ($group): ?>
        <td><?= e($e['branch'] ?? '—') ?></td>
        <?php else: ?>
        <td><?= e($e['department'] ?? '—') ?><?= $e['company'] || $e['team'] || $e['branch'] ? '<br><small class="muted">' . icon('pin') . ' ' . e(org_label($e['company'], $e['branch'], $e['team'])) . '</small>' : '' ?></td>
        <?php endif; ?>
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
