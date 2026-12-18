<div class="table-wrap"><table class="table-compact">
  <thead><tr><th><?= e(__('Type')) ?></th><th class="right"><?= e(__('Entitled')) ?></th><th class="right"><?= e(__('Used')) ?></th><th class="right"><?= e(__('Pending')) ?></th><th class="right"><?= e(__('Remaining')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($balances as $b): ?>
    <tr><td><span class="dot" style="color:<?= e($b['type']['color']) ?>"></span> <?= e($b['type']['name']) ?><?php if ($b['counts_from']): ?><br><small class="muted"><?= e(__('comes off the :type balance', [':type' => $b['counts_from']['name']])) ?></small><?php endif; ?>
        <?php if ($b['locked']): ?><br><span class="lock-note"><?= e(__('Available from :date', [':date' => fmt_date($b['available_from'])])) ?></span><?php endif; ?></td>
      <td class="right num"><?= $b['entitled'] === null ? '∞' : e((float) $b['entitled']) ?></td>
      <td class="right num"><?= e((float) $b['used']) ?></td>
      <td class="right num"><?= e((float) $b['pending']) ?></td>
      <td class="right num"><b><?= $b['remaining'] === null ? '∞' : e((float) $b['remaining']) ?></b></td></tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot>
  <?php foreach (\App\Services\LeaveService::pools($balances) as $p): ?>
    <tr><td><b><?= e(__('Total balance')) ?></b><br><small class="muted"><?= e(implode(' + ', $p['names'])) ?></small></td><td class="right num"><b><?= e((float) $p['entitled']) ?></b></td>
      <td class="right num"><?= e((float) $p['used']) ?></td><td class="right num"><?= e((float) $p['pending']) ?></td><td class="right num"><b><?= e((float) $p['remaining']) ?></b></td></tr>
  <?php endforeach; ?>
    <tr><td><span class="dot" style="color:var(--c-absent)"></span> <?= e(__('Absent days this year')) ?></td><td colspan="4" class="right num"><b><?= (int) ($absent ?? 0) ?></b></td></tr>
  </tfoot>
</table></div>
