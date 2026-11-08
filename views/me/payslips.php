<div class="card">
  <?php if (!$slips): ?><div class="empty-state"><?= e(__('No payslips yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Month')) ?></th><th class="right"><?= e(__('Gross')) ?></th><th class="right"><?= e(__('Deductions')) ?></th><th class="right"><?= e(__('Net pay')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($slips as $s): ?>
      <tr><td><b><?= e($s['period']) ?></b></td><td class="right num"><?= e(money($s['gross_pay'])) ?></td><td class="right num"><?= e(money($s['total_deductions'])) ?></td>
        <td class="right num"><b><?= e(money($s['net_pay'])) ?></b></td><td class="actions"><a class="btn btn-sm" href="<?= e(url('/payslips/' . $s['id'])) ?>"><?= icon('print') ?> <?= e(__('View')) ?></a></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
