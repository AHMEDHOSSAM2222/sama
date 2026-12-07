<?php /** Who approves the employee's requests, in order: $route from Workflow::route(). */ ?>
<div class="route-hint">
  <span class="muted"><?= e(__('Your request goes to')) ?>:</span>
  <ol class="route"><?php foreach ($route as $i => $step): ?><li><span><?= e($step) ?></span></li><?php endforeach; ?></ol>
  <span class="hint"><?= e(__('You can see where it is waiting in the list.')) ?></span>
</div>
