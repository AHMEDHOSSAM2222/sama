<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><?= e(__('Waiting for my approval')) ?></h2><span class="badge badge-pending"><?= count($mine) ?></span></div>
  <?php if (!$mine): ?>
    <div class="empty-state"><?= e(__('Nothing is waiting for you.')) ?></div>
  <?php else: ?>
    <?php foreach ($mine as $item): ?><?= render('approvals/_card', compact('item', 'steps', 'balances')) ?><?php endforeach; ?>
  <?php endif; ?>
</div>

<?php if (App\Core\Auth::can('requests')): ?>
<div class="card">
  <div class="card-header"><h2><?= e(__('Waiting at team leaders and managers')) ?></h2><span class="badge"><?= count($others) ?></span></div>
  <?php if (!$others): ?>
    <div class="empty-state"><?= e(__('No requests are waiting at other approvers.')) ?></div>
  <?php else: ?>
    <?php foreach ($others as $item): ?><?= render('approvals/_card', compact('item', 'steps', 'balances') + ['onBehalf' => true]) ?><?php endforeach; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<p class="hint" style="margin-top:14px"><?= e(__('Every request goes: team leader → head of collection (or, for a team without one, the administrative manager) → HR. Steps without a person are skipped. Change this in Settings.')) ?></p>
