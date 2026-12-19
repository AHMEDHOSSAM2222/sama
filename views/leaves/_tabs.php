<?php $cur = $active ?? ''; ?>
<nav class="tabs">
  <a href="<?= e(url('/leaves')) ?>" class="<?= $cur === 'requests' ? 'active' : '' ?>"><?= e(__('Requests')) ?></a>
  <a href="<?= e(url('/leaves/balances')) ?>" class="<?= $cur === 'balances' ? 'active' : '' ?>"><?= e(__('Balances')) ?></a>
  <?php if (App\Core\Auth::can('requests')): ?><a href="<?= e(url('/leave-types')) ?>" class="<?= $cur === 'types' ? 'active' : '' ?>"><?= e(__('Leave types')) ?></a><?php endif; ?>
</nav>
