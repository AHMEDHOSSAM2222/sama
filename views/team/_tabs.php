<nav class="tabs">
  <a href="<?= e(url('/team')) ?>" class="<?= ($active ?? '') === 'today' ? 'active' : '' ?>"><?= e(__('Daily')) ?></a>
  <a href="<?= e(url('/team/monthly')) ?>" class="<?= ($active ?? '') === 'monthly' ? 'active' : '' ?>"><?= e(__('Monthly')) ?></a>
  <a href="<?= e(url('/approvals')) ?>"><?= e(__('Approvals')) ?><?= !empty($pending) ? '<span class="count">' . (int) $pending . '</span>' : '' ?></a>
</nav>
