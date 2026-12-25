<?php
$team = $scope['split'] ? ($scope['team'] ?? 'all') : null; // the day and month tabs stay on the chosen team
$pending = $scope['pending'];
?>
<nav class="tabs">
  <?php if ($scope['split']): ?><a href="<?= e(url('/team')) ?>" class="<?= ($active ?? '') === 'teams' ? 'active' : '' ?>"><?= e(__('Teams')) ?></a><?php endif; ?>
  <a href="<?= e(url('/team', ['team_id' => $team])) ?>" class="<?= ($active ?? '') === 'today' ? 'active' : '' ?>"><?= e(__('Daily')) ?></a>
  <a href="<?= e(url('/team/monthly', ['team_id' => $team])) ?>" class="<?= ($active ?? '') === 'monthly' ? 'active' : '' ?>"><?= e(__('Monthly')) ?></a>
  <a href="<?= e(url('/approvals')) ?>"><?= e(__('Approvals')) ?><?= !empty($pending) ? '<span class="count">' . (int) $pending . '</span>' : '' ?></a>
</nav>
