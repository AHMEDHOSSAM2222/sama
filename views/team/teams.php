<?= render('team/_tabs', ['active' => 'teams', 'scope' => $scope]) ?>
<?php
$stat = static fn (string $key, string $label, string $color) => '<a class="stat" href="' . e(url('/team', ['team_id' => 'all', 'date' => $date, 'status' => $key])) . '"><div class="stat-label"><span class="stat-dot" style="background:' . $color . '"></span>'
    . e(__($label)) . '</div><div class="stat-value">' . (int) ($counts[$key] ?? 0) . '</div></a>';
$people = count($scope['ids']);
$seen = array_flip($scope['ids']);
// how many of these people are in each state on the day, each opening the list of them
$numbers = static function (int|string $team, array $ids) use ($count, $date): string {
    $n = $count($ids);
    $html = '';
    foreach (['present' => ['Present', 'var(--ok)'], 'late' => ['Late', 'var(--warn)'], 'absent' => ['Absent', 'var(--danger)'], 'pending' => ['Not yet in', 'var(--faint)'],
        'leave' => ['On leave', 'var(--info)'], 'mission' => ['Mission', 'var(--info)']] as $key => [$label, $color]) {
        $v = (int) ($n[$key] ?? 0);
        if ($v || in_array($key, ['present', 'late', 'absent'], true)) {
            $html .= '<a href="' . e(url('/team', ['team_id' => $team, 'date' => $date, 'status' => $key])) . '"><b' . ($v && $key === 'absent' ? ' style="color:var(--danger)"' : '') . '>' . $v . '</b>'
                . '<span><i class="stat-dot" style="background:' . $color . '"></i>' . e(__($label)) . '</span></a>';
        }
    }
    return $html;
};
$leader = static fn (array $t): string => $t['leader'] === null ? '<span class="muted">' . e(__('No team leader')) . '</span>'
    : (isset($seen[$t['leader_id']]) ? '<a href="' . e(url('/team/' . $t['leader_id'], ['month' => substr($date, 0, 7)])) . '">' . e($t['leader']) . '</a>' : e($t['leader']));
$open = static fn (int|string $team, string $path = '/team') => e(url($path, ['team_id' => $team] + ($path === '/team' ? ['date' => $date] : ['month' => substr($date, 0, 7)])));
?>
<form class="toolbar" method="get" action="<?= e(url('/team')) ?>">
  <a class="btn btn-sm" href="<?= e(url('/team', ['date' => add_days($date, -1)])) ?>">‹</a>
  <input type="date" name="date" value="<?= e($date) ?>" data-autosubmit>
  <a class="btn btn-sm" href="<?= e(url('/team', ['date' => add_days($date, 1)])) ?>">›</a>
  <?php if ($date !== today()): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('/team')) ?>"><?= e(__('Today')) ?></a><?php endif; ?>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url('/team', ['team_id' => 'all', 'date' => $date, 'export' => 'xlsx'])) ?>"><?= icon('download') ?> Excel</a>
</form>

<div class="stats">
  <a class="stat" href="<?= $open('all') ?>"><div class="stat-label"><?= e(__('All my teams')) ?></div><div class="stat-value"><?= $people ?></div></a>
  <?= $stat('present', 'Present', 'var(--ok)') ?>
  <?= $stat('late', 'Late', 'var(--warn)') ?>
  <?= $stat('absent', 'Absent', 'var(--danger)') ?>
  <?= $stat('leave', 'On leave', 'var(--info)') ?>
  <?= $stat('mission', 'Mission', 'var(--info)') ?>
  <?= $stat('pending', 'Not yet in', 'var(--faint)') ?>
</div>

<div class="team-cards">
<?php foreach ($scope['teams'] as $t): ?>
  <section class="card team-card">
    <div class="card-header">
      <div><h2><a href="<?= $open($t['id']) ?>"><?= e(($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name']) ?></a></h2>
        <small class="muted"><?= e($t['company'] ?? __('Our own staff')) ?></small></div>
      <a class="team-size" href="<?= $open($t['id']) ?>"><b><?= count($t['members']) ?></b> <small><?= e(__('employees in it')) ?></small></a>
    </div>
    <div class="card-body">
      <p class="team-leader"><?= icon('user') ?> <?= e(__('Team leader')) ?>: <?= $leader($t) ?></p>
      <div class="team-numbers"><?= $numbers($t['id'], $t['members']) ?></div>
      <?php foreach ($t['inside'] as $in): ?>
      <div class="team-inside">
        <div><a href="<?= $open($in['id']) ?>"><b><?= e($in['name']) ?></b></a> <small class="muted"><bdi><?= e(__('inside :team', [':team' => $t['name']])) ?></bdi> · <bdi><?= e(__(':n employees', [':n' => count($in['members'])])) ?></bdi></small>
          <?php if ($in['leader_id'] !== $t['leader_id']): ?><br><small class="muted"><?= e(__('Team leader')) ?>: <?= $leader($in) ?></small><?php endif; ?></div>
        <div class="team-numbers small"><?= $numbers($in['id'], $in['members']) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="card-footer"><a class="btn btn-sm" href="<?= $open($t['id']) ?>"><?= icon('clock') ?> <?= e(__('Daily')) ?></a>
      <a class="btn btn-sm" href="<?= $open($t['id'], '/team/monthly') ?>"><?= icon('calendar') ?> <?= e(__('Monthly')) ?></a></div>
  </section>
<?php endforeach; ?>
<?php if ($scope['others']): ?>
  <section class="card team-card">
    <div class="card-header">
      <div><h2><a href="<?= $open('others') ?>"><?= e(__('Others you are responsible for')) ?></a></h2>
        <small class="muted"><?= e(__('Not in the teams above')) ?></small></div>
      <a class="team-size" href="<?= $open('others') ?>"><b><?= count($scope['others']) ?></b> <small><?= e(__('employees in it')) ?></small></a>
    </div>
    <div class="card-body"><div class="team-numbers"><?= $numbers('others', $scope['others']) ?></div></div>
    <div class="card-footer"><a class="btn btn-sm" href="<?= $open('others') ?>"><?= icon('clock') ?> <?= e(__('Daily')) ?></a>
      <a class="btn btn-sm" href="<?= $open('others', '/team/monthly') ?>"><?= icon('calendar') ?> <?= e(__('Monthly')) ?></a></div>
  </section>
<?php endif; ?>
</div>
