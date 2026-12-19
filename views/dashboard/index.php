<?php
/**
 * @var array $branches  ['all' => totals, 'list' => one row per branch] head count and today's attendance
 * @var list<array> $streaks  employees absent $minStreak+ working days in a row
 */
// Today's buckets, in the order they are stacked; colours are the chart tokens in app.css
$parts = [
    'present' => __('Present'),
    'late'    => __('Late'),
    'absent'  => __('Absent'),
    'leave'   => __('On leave or mission'),
    'pending' => __('Not yet in'),
    'off'     => __('Day off'),
];
$all = $branches['all'];
$list = $branches['list'];
$came = static fn (array $g) => $g['present'] + $g['late'];
?>
<div class="stats">
  <a class="stat stat-total" href="<?= e(url(App\Core\Auth::can('employees') ? '/employees' : '/attendance')) ?>">
    <div class="stat-label"><?= icon('users') ?><?= e(__('Total employees')) ?></div>
    <div class="stat-value"><?= number_format($all['total']) ?></div>
  </a>
  <?php foreach ($list as $g): ?>
    <a class="stat" href="<?= e(App\Core\Auth::can('employees') ? $g['people'] : ($g['href'] ?: url('/attendance'))) ?>"><?php /* who only sees attendance (the CEO): that branch's day */ ?>
      <div class="stat-label"><?= icon('pin') ?><?= e($g['label']) ?></div>
      <div class="stat-value"><?= number_format($g['total']) ?></div>
    </a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-header"><h2><?= e(__('Employees in each branch')) ?></h2>
    <?php if ($all['total']): ?><small class="muted"><?= e(__(':n employees', [':n' => number_format($all['total'])]) . ' · ' . __(':came came in today', [':came' => number_format($came($all))])) ?></small><?php endif; ?>
    <a class="btn btn-sm" href="<?= e(url('/attendance', ['date' => today()])) ?>"><?= e(__('Daily report')) ?></a></div>
  <div class="card-body">
    <?php if (!$list): ?>
      <p class="muted" style="margin:0"><?= e(__('Nothing to show yet.')) ?></p>
    <?php else: $max = max(1, ...array_column($list, 'total')); ?>
      <ul class="hbars hbars-stacked">
        <?php foreach ($list as $g): $tag = $g['href'] ? 'a' : 'div'; ?>
          <li><<?= $tag ?> class="hbar-row"<?= $g['href'] ? ' href="' . e($g['href']) . '"' : '' ?>
              aria-label="<?= e($g['label'] . ': ' . __(':n employees', [':n' => $g['total']]) . ', ' . __('Present') . ' ' . $came($g) . ', ' . __('Absent') . ' ' . $g['absent']) ?>">
            <span class="hbar-label"><b><?= e($g['label']) ?></b>
              <small><?= e(__(':came of :n came in', [':came' => number_format($came($g)), ':n' => number_format($g['total'])])) ?><?= $g['absent'] ? ' · ' . e(__(':n absent', [':n' => number_format($g['absent'])])) : '' ?></small></span>
            <span class="hbar-track" style="width:<?= round($g['total'] / $max * 100, 2) ?>%">
              <?php foreach ($parts as $key => $label): if (!$g[$key]) continue; ?>
                <span class="seg seg-<?= $key ?>" style="flex-grow:<?= $g[$key] ?>" data-tip="<?= e(number_format($g[$key])) ?>" data-tip-label="<?= e($g['label'] . ' · ' . $label) ?>"></span>
              <?php endforeach; ?>
            </span>
            <span class="hbar-value"><?= number_format($g['total']) ?></span>
          </<?= $tag ?>></li>
        <?php endforeach; ?>
      </ul>
      <div class="viz-legend">
        <?php foreach ($parts as $key => $label): if (!$all[$key]) continue; ?>
          <span><i class="swatch" style="background:var(--c-<?= $key ?>)"></i><?= e($label) ?></span>
        <?php endforeach; ?>
      </div>
      <details class="viz-table">
        <summary><?= e(__('Show as a table')) ?></summary>
        <div class="table-wrap"><table>
          <thead><tr><th><?= e(__('Branch')) ?></th><th class="right"><?= e(__('Employees')) ?></th><?php foreach ($parts as $label): ?><th class="right"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
          <tbody>
            <?php foreach ($list as $g): ?>
              <tr><td><?= e($g['label']) ?></td><td class="right num"><?= number_format($g['total']) ?></td><?php foreach (array_keys($parts) as $key): ?><td class="right num"><?= number_format($g[$key]) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            <tr><th><?= e(__('Total')) ?></th><th class="right num"><?= number_format($all['total']) ?></th><?php foreach (array_keys($parts) as $key): ?><th class="right num"><?= number_format($all[$key]) ?></th><?php endforeach; ?></tr>
          </tbody>
        </table></div>
      </details>
    <?php endif; ?>
  </div>
</div>

<?php if ($teams || $teamsOff): $now = now(); ?>
<div class="card" id="teams-today" style="margin-top:16px">
  <div class="card-header"><h2><?= e(__('Teams working today')) ?></h2>
    <small class="muted"><?= e(__(':n working', [':n' => count($teams)])) ?><?= $teamsOff ? ' · ' . e(__(':n off today', [':n' => $teamsOff])) : '' ?></small>
    <a class="btn btn-sm" href="<?= e(url('/schedules')) ?>"><?= e(__('Team hours')) ?></a></div>
  <?php if (!$teams): ?><div class="card-body muted"><?= e(__('No team works today.')) ?></div><?php else: ?>
  <div class="table-wrap"><table class="table-compact">
    <thead><tr><th><?= e(__('Team')) ?></th><th><?= e(__('Hours')) ?></th><th class="right"><?= e(__('Came in')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($teams as $t): $d = $t['day']; ?>
      <tr><td><a href="<?= e(url('/attendance', ['date' => today(), 'team_id' => $t['id']] + ($t['company_id'] ? ['company_id' => $t['company_id']] : []))) ?>"><b><?= e(($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name']) ?></b></a><?php if ($t['company']): ?> <small class="muted"><?= e($t['company']) ?></small><?php endif; ?></td>
        <td class="nowrap num"><?= e(implode(' · ', array_keys($d['hours']))) ?><?php if ($d['special']): ?> <span class="badge badge-info"><?= e(__('Special day')) ?></span><?php endif; ?></td>
        <td class="right num"><b><?= $d['in'] ?></b> <small class="muted">/ <?= $d['working'] ?></small></td>
        <td class="nowrap"><?= match (true) {
            $now < $d['start'] => '<span class="badge badge-neutral">' . e(__('Starts :t', [':t' => substr($d['start'], 11, 5)])) . '</span>',
            $now <= $d['end'] => '<span class="badge badge-present">' . e(__('Working now')) . '</span>',
            default => '<span class="badge badge-neutral">' . e(__('Finished')) . '</span>',
        } ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" id="streaks" style="margin-top:16px">
  <div class="card-header"><h2><?= e(__('Absence streaks')) ?></h2>
    <small class="muted"><?= e(__('absent :n working days in a row or more', [':n' => $minStreak])) ?></small>
    <?php if ($streaks): ?><span class="badge badge-absent"><?= count($streaks) ?></span><?php endif; ?></div>
  <?php if (!$streaks): ?>
    <div class="card-body muted"><?= e(__('Nobody has been absent :n working days in a row.', [':n' => $minStreak])) ?></div>
  <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Absent for')) ?></th><th><?= e(__('Branch')) ?></th><th><?= e(__('Last attendance')) ?></th><th></th></tr></thead>
      <tbody>
      <?php $allStreaks = input('streaks') === 'all'; foreach ($allStreaks ? $streaks : array_slice($streaks, 0, 25) as $s): $emp = $s['employee']; $last = $lastSeen[$emp['id']] ?? null; ?>
        <tr>
          <td style="min-width:10rem"><a href="<?= e(employee_url($emp['id'])) ?>"><b><?= e(full_name($emp)) ?></b></a> <small class="muted"><?= e($emp['code']) ?></small>
            <?php if ($where = org_label($emp['company'], null, $emp['team'])): ?><br><small class="muted"><?= e($where) ?></small><?php endif; ?></td>
          <td class="nowrap"><span class="badge badge-absent"><?= e(__($s['more'] ? 'over :n working days' : ':n working days', [':n' => $s['days']])) ?></span>
            <br><small class="muted"><?= $s['more'] ? e(__('more than 3 months')) : e(__('since :date', [':date' => fmt_date($s['since'])])) ?></small></td>
          <td><?= $emp['branch'] ? e($emp['branch']) : '<span class="muted">—</span>' ?></td>
          <td class="nowrap"><?= $last ? e(fmt_date($last)) : '<span class="muted">' . e(__('Never')) . '</span>' ?></td>
          <td class="actions"><a class="btn btn-sm" href="<?= e(url('/attendance/employee/' . $emp['id'])) ?>"><?= e(__('Attendance')) ?></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if (!$allStreaks && count($streaks) > 25): ?><div class="card-footer"><a href="<?= e(url('/', ['streaks' => 'all'])) ?>#streaks"><?= e(__('See all :n', [':n' => count($streaks)])) ?></a></div><?php endif; ?>
  <?php endif; ?>
</div>
