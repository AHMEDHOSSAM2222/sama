<?= render('team/_tabs', ['active' => 'today', 'scope' => $scope]) ?>
<?php
$team = $scope['split'] ? ($scope['team'] ?? 'all') : $scope['team'];
$stat = static fn (string $key, string $label, string $color) => '<a class="stat" href="' . e(url('/team', ['team_id' => $team, 'date' => $date, 'status' => $key])) . '"><div class="stat-label"><span class="stat-dot" style="background:' . $color . '"></span>'
    . e(__($label)) . '</div><div class="stat-value">' . (int) ($counts[$key] ?? 0) . '</div></a>';
$atWork = count(array_filter($rows, static fn ($r) => $r['day']['open']));
?>
<form class="toolbar" method="get" action="<?= e(url('/team')) ?>">
  <a class="btn btn-sm" href="<?= e(url('/team', ['team_id' => $team, 'date' => add_days($date, -1)])) ?>">‹</a>
  <input type="date" name="date" value="<?= e($date) ?>" data-autosubmit>
  <a class="btn btn-sm" href="<?= e(url('/team', ['team_id' => $team, 'date' => add_days($date, 1)])) ?>">›</a>
  <?php if ($date !== today()): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('/team', ['team_id' => $team])) ?>"><?= e(__('Today')) ?></a><?php endif; ?>
  <?= render('team/_picker', ['scope' => $scope, 'team' => $team]) ?>
  <span class="muted"><?= e($scope['title'] ? __(':n employees', [':n' => $size]) : __(':n people in your team', [':n' => $size])) ?></span>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url('/team', ['team_id' => $team, 'date' => $date, 'status' => $status, 'export' => 'xlsx'])) ?>"><?= icon('download') ?> Excel</a>
</form>

<div class="stats">
  <a class="stat" href="<?= e(url('/team', ['team_id' => $team, 'date' => $date])) ?>"><div class="stat-label"><?= e(__('Team')) ?></div><div class="stat-value"><?= $size ?></div></a>
  <?= $stat('present', 'Present', 'var(--ok)') ?>
  <?= $stat('late', 'Late', 'var(--warn)') ?>
  <?= $stat('absent', 'Absent', 'var(--danger)') ?>
  <?= $stat('leave', 'On leave', 'var(--info)') ?>
  <?= $stat('mission', 'Mission', 'var(--info)') ?>
  <?= $stat('pending', 'Not yet in', 'var(--faint)') ?>
</div>

<?php if ($status !== ''): ?>
  <p><a class="chip active" href="<?= e(url('/team', ['team_id' => $team, 'date' => $date])) ?>"><?= e(__('Showing')) ?>: <?= e(strip_tags(status_badge($status))) ?> ✕</a></p>
<?php endif; ?>

<div class="card">
  <?php if (!$rows): ?>
    <div class="empty-state"><?= e(__('No records.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th><?= e(__('Employee')) ?></th><th><?= e(__('Hours')) ?></th><th><?= e(__('Check in')) ?></th><th><?= e(__('Check out')) ?></th>
      <th class="right"><?= e(__('Worked')) ?></th><th class="right"><?= e(__('Late')) ?></th><th class="right"><?= e(__('Early leave')) ?></th><th class="right"><?= e(overtime_label()) ?></th><th><?= e(__('Status')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $d = $r['day']; $emp = $r['employee']; ?>
      <tr>
        <td><a href="<?= e(url('/team/' . $emp['id'], ['month' => substr($date, 0, 7)])) ?>"><b><?= e(full_name($emp)) ?></b></a><br><small class="muted"><?= e($emp['code']) ?><?= ($of = $scope['split'] ? ($scope['names'][(int) $emp['id']] ?? $emp['department']) : $emp['department']) ? ' · ' . e($of) : '' ?></small></td>
        <td class="nowrap num" title="<?= e($emp['shift']['name']) ?>"><?= e(day_hours($d)) ?><?= ($note = special_note($d)) !== '' ? ' <span class="badge badge-info">' . e($note) . '</span>' : '' ?></td>
        <td class="num"><?= e(fmt_time($d['in'])) ?></td>
        <td class="num"><?= $d['open'] ? '<span class="badge badge-info">' . e(__('At work')) . '</span>' : ($d['incomplete'] ? '<span class="badge badge-late">' . e(__('Missing')) . '</span>' : e(fmt_time($d['out']))) ?></td>
        <td class="right num"><?= e(fmt_minutes($d['worked'])) ?></td>
        <td class="right num"><?= $d['late'] ? '<span style="color:var(--warn)">' . e(fmt_minutes($d['late'])) . '</span>' : '—' ?></td>
        <td class="right num"><?= e(fmt_minutes($d['early'])) ?></td>
        <td class="right num"><?= e(overtime_text($d)) ?></td>
        <td><?= status_badge($d['status']) ?><?php if ($d['late_free'] && !array_sum($d['cut'])): ?> <small class="muted"><?= e(__('No deduction')) ?></small><?php endif; ?><?php if ($c = array_sum($d['cut'])): ?> <small style="color:var(--danger)"><?= e(__('Deduction')) ?>: <?= e(day_part($c)) ?></small><?php endif; ?>
          <?php if ($d['leave'] && $d['status'] === 'leave'): ?> <small class="muted"><?= e($d['leave']['name']) ?></small><?php endif; ?>
          <?php if ($d['mission']): ?> <small class="muted"><?= e($d['mission']) ?></small><?php endif; ?>
          <?php if ($d['holiday']): ?> <small class="muted"><?= e($d['holiday']) ?></small><?php endif; ?>
          <?php if ($d['permission']): ?><br><small class="muted"><?= e(__('Permission')) ?> <?= e(fmt_minutes($d['permission'])) ?></small><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php if ($date === today() && $atWork): ?><p class="hint"><?= e(__(':n at work right now.', [':n' => $atWork])) ?></p><?php endif; ?>
