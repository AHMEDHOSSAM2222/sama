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
  <div class="card-header"><h2><?= e(__('Waiting at other approvers')) ?></h2><span class="badge"><?= count($others) ?></span></div>
  <?php if (!$others): ?>
    <div class="empty-state"><?= e(__('No requests are waiting at other approvers.')) ?></div>
  <?php else: ?>
    <?php foreach ($others as $item): ?><?= render('approvals/_card', compact('item', 'steps', 'balances') + ['onBehalf' => true]) ?><?php endforeach; ?>
  <?php endif; ?>
</div>
<?php endif; ?>
<p class="hint" style="margin-top:14px"><?= e(__('Collectors (employees in a team): team leader → head of collection (or, for a team without one, the administrative manager) → HR. Core staff (no team) and heads of collection: HR → CEO. Steps without a person, or whose person left the company, are skipped. Change this in Settings.')) ?></p>
