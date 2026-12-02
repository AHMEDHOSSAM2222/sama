<?php $cur = $active ?? ''; ?>
<nav class="tabs">
  <a href="<?= e(url('/leaves')) ?>" class="<?= $cur === 'leaves' ? 'active' : '' ?>"><?= e(__('Leaves')) ?></a>
  <a href="<?= e(url('/permissions')) ?>" class="<?= $cur === 'permissions' ? 'active' : '' ?>"><?= e(__('Permissions')) ?></a>
  <a href="<?= e(url('/missions')) ?>" class="<?= $cur === 'missions' ? 'active' : '' ?>"><?= e(__('Missions')) ?></a>
  <a href="<?= e(url('/approvals')) ?>"><?= e(__('Approvals')) ?></a>
</nav>
