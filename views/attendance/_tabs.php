<?php $cur = $active ?? ''; ?>
<nav class="tabs">
  <a href="<?= e(url('/attendance')) ?>" class="<?= $cur === 'daily' ? 'active' : '' ?>"><?= e(__('Daily')) ?></a>
  <a href="<?= e(url('/attendance/monthly')) ?>" class="<?= $cur === 'monthly' ? 'active' : '' ?>"><?= e(__('Monthly')) ?></a>
  <a href="<?= e(url('/attendance/logs')) ?>" class="<?= $cur === 'logs' ? 'active' : '' ?>"><?= e(__('Punch log')) ?></a>
</nav>
