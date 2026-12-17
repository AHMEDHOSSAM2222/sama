<div class="table-wrap"><table class="table-compact">
  <thead><tr><th><?= e(__('Type')) ?></th><th class="right"><?= e(__('Entitled')) ?></th><th class="right"><?= e(__('Used')) ?></th><th class="right"><?= e(__('Pending')) ?></th><th class="right"><?= e(__('Remaining')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($balances as $b): ?>
    <tr><td><span class="dot" style="color:<?= e($b['type']['color']) ?>"></span> <?= e($b['type']['name']) ?>
        <?php if ($b['locked']): ?><br><span class="lock-note"><?= e(__('Available from :date', [':date' => fmt_date($b['available_from'])])) ?></span><?php endif; ?></td>
      <td class="right num"><?= $b['entitled'] === null ? '∞' : e((float) $b['entitled']) ?></td>
      <td class="right num"><?= e((float) $b['used']) ?></td>
      <td class="right num"><?= e((float) $b['pending']) ?></td>
      <td class="right num"><b><?= $b['remaining'] === null ? '∞' : e((float) $b['remaining']) ?></b></td></tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot><tr><td><span class="dot" style="color:var(--c-absent)"></span> <?= e(__('Absent days this year')) ?></td><td colspan="4" class="right num"><b><?= (int) $absent ?></b></td></tr></tfoot>
</table></div>
