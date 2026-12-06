<div class="card">
  <?php if (!$slips): ?><div class="empty-state"><?= e(__('No payslips yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
  <?php if ($seesPay): ?>
    <thead><tr><th><?= e(__('Month')) ?></th><th class="right"><?= e(__('Gross')) ?></th><th class="right"><?= e(__('Deductions')) ?></th><th class="right"><?= e(__('Net pay')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($slips as $s): ?>
      <tr><td><b><?= e($s['period']) ?></b></td><td class="right num"><?= e(money($s['gross_pay'])) ?></td><td class="right num"><?= e(money($s['total_deductions'])) ?></td>
        <td class="right num"><b><?= e(money($s['net_pay'])) ?></b></td><td class="actions"><a class="btn btn-sm" href="<?= e(url('/payslips/' . $s['id'])) ?>"><?= icon('print') ?> <?= e(__('View')) ?></a></td></tr>
    <?php endforeach; ?>
  <?php else: /* employees see what was deducted and why, not their pay */ ?>
    <?php $deduction = static fn ($v) => (float) $v > 0 ? e(money($v, false)) : '<span class="muted">0.00</span>'; ?>
    <thead>
      <tr><th rowspan="2"><?= e(__('Month')) ?></th><th colspan="5" class="th-group"><?= e(__('Deductions')) ?> (<?= e(\App\Core\Settings::get('currency')) ?>)</th><th rowspan="2"></th></tr>
      <tr><th class="right"><?= e(__('Absence')) ?></th><th class="right"><?= e(__('Lateness')) ?></th><th class="right"><?= e(__('Unpaid leave')) ?></th>
        <th class="right"><?= e(__('Other deductions')) ?></th><th class="right"><?= e(__('Total deductions')) ?></th></tr>
    </thead>
    <tbody>
    <?php foreach ($slips as $s): ?>
      <tr><td class="nowrap"><b><?= e($s['period']) ?></b></td>
        <td class="right num"><?= $deduction($s['absence_deduction']) ?></td><td class="right num"><?= $deduction($s['late_deduction']) ?></td>
        <td class="right num"><?= $deduction($s['unpaid_leave_deduction']) ?></td><td class="right num"><?= $deduction($s['other_deductions']) ?></td>
        <td class="right num"><b><?= e(money($s['total_deductions'], false)) ?></b></td>
        <td class="actions"><a class="btn btn-sm" href="<?= e(url('/payslips/' . $s['id'])) ?>"><?= icon('print') ?> <?= e(__('View')) ?></a></td></tr>
    <?php endforeach; ?>
  <?php endif; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
