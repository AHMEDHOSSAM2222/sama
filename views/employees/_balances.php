<?php // the total balance first (annual 14 + casual 7 = 21), then its parts, then the other types, then absent days ?>
<?php if ($balances): ?><p class="hint leave-year in-card"><?= e(__('Leave year')) ?>: <b><?= e(leave_year_text($balances[0]['year'])) ?></b></p><?php endif; ?>
<div class="table-wrap"><table<?= ($compact ?? true) ? ' class="table-compact"' : '' ?>>
  <thead><tr><th><?= e(__('Type')) ?></th><th class="right"><?= e(__('Entitled')) ?></th><th class="right"><?= e(__('Used')) ?></th><th class="right"><?= e(__('Pending')) ?></th><th class="right"><?= e(__('Remaining')) ?></th></tr></thead>
  <tbody>
  <?php foreach (\App\Services\LeaveService::display($balances) as $row): ?>
    <?php if ($p = $row['pool']): ?>
    <tr class="row-total"><td><?= e(__('Total balance')) ?></td>
      <td class="right num"><?= e((float) $p['entitled']) ?></td><td class="right num"><?= e((float) $p['used']) ?></td>
      <td class="right num"><?= e((float) $p['pending']) ?></td><td class="right num"><?= e((float) $p['remaining']) ?></td></tr>
    <?php else: $b = $row['balance']; ?>
    <tr><td<?= $row['part'] ? ' class="part"' : '' ?>><span class="dot" style="color:<?= e($b['type']['color']) ?>"></span> <?= e($b['type']['name']) ?>
        <?php if ($b['locked']): ?><br><span class="lock-note"><?= e(__('Available from :date', [':date' => fmt_date($b['available_from'])])) ?></span><?php endif; ?></td>
      <td class="right num"><?= $b['entitled'] === null ? '<span class="muted">' . e(__('Unlimited')) . '</span>' : e((float) $b['entitled']) ?></td>
      <td class="right num"><?= e((float) $b['used']) ?></td>
      <td class="right num"><?= e((float) $b['pending']) ?></td>
      <td class="right num"><?= $b['remaining'] === null ? '<span class="muted">' . e(__('Unlimited')) . '</span>' : '<b>' . e((float) $b['remaining']) . '</b>' ?></td></tr>
    <?php endif; ?>
  <?php endforeach; ?>
  </tbody>
  <tfoot>
    <tr><td><span class="dot" style="color:var(--c-absent)"></span> <?= e(__('Absent days in :year', [':year' => date('Y')])) ?></td><td colspan="4" class="right num"><b><?= e($absent ?? 0) ?></b></td></tr>
  </tfoot>
</table></div>
