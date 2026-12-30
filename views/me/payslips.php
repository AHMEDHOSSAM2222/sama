<div class="card">
  <?php if ($slips): ?><div class="card-header"><h2><?= e(__('My payslips')) ?></h2><?= export_buttons('/me/payslips', [], true) ?></div><?php endif; ?>
  <?php if (!$slips): ?><div class="empty-state"><?= e(__('No payslips yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
  <?php /* HR and Finance see the money; employees see how many days of pay were taken off and why, not their pay */
        $kinds = ['absence_deduction' => 'Absence', 'late_deduction' => 'Lateness and violations', 'unpaid_leave_deduction' => 'Unpaid leave', 'other_deductions' => 'Other deductions']; ?>
    <thead>
      <tr><th rowspan="2"><?= e(__('Month')) ?></th><?php if ($seesPay): ?><th rowspan="2" class="right"><?= e(__('Gross')) ?></th><?php endif; ?>
        <th colspan="4" class="th-group"><?= $seesPay ? e(__('Deductions')) . ' (' . e(\App\Core\Settings::get('currency')) . ')' : e(__('Deductions (days)')) ?></th><?php if ($seesPay): ?><th rowspan="2" class="right"><?= e(__('Net pay')) ?></th><?php endif; ?><th rowspan="2"></th></tr>
      <tr><?php foreach ($kinds as $label): ?><th class="right"><?= e(__($label)) ?></th><?php endforeach; ?></tr>
    </thead>
    <tbody>
    <?php foreach ($slips as $s): ?>
      <tr><td class="nowrap"><b><?= e($s['period']) ?></b></td><?php if ($seesPay): ?><td class="right num"><?= e(money($s['gross_pay'])) ?></td><?php endif; ?>
        <?php foreach ($kinds as $f => $label): ?>
        <td class="right num"><?= $seesPay ? e(money($s[$f], false)) : days_html(deduction_days($s, $f)) ?><?php if ($f === 'absence_deduction' && $seesPay && ($why = absence_text($s))): ?><br><small class="muted nowrap"><?= e($why) ?></small><?php endif; ?></td>
        <?php endforeach; ?>
        <?php if ($seesPay): ?><td class="right num"><b><?= e(money($s['net_pay'])) ?></b></td><?php endif; ?>
        <td class="actions"><a class="btn btn-sm" href="<?= e(url('/payslips/' . $s['id'])) ?>"><?= icon('print') ?> <?= e(__('View')) ?></a></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
