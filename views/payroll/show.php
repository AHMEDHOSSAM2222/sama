<?php $draft = $run['status'] === 'draft'; [, $periodEnd] = month_bounds($run['period']); ?>
<div class="toolbar">
  <a class="btn btn-ghost" href="<?= e(url('/payroll')) ?>">← <?= e(__('Payroll')) ?></a>
  <?= status_badge($run['status']) ?>
  <?php if ($branches): ?>
  <form method="get" action="<?= e(url('/payroll/' . $run['id'])) ?>">
    <select name="branch_id" data-autosubmit>
      <option value=""><?= e(__('All branches')) ?></option>
      <?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>"<?= selected($branch, $b['id']) ?>><?= e($b['name']) ?></option><?php endforeach; ?>
    </select>
  </form>
  <?php endif; ?>
  <span class="spacer"></span>
  <?php if ($draft): ?>
    <form method="post" action="<?= e(url('/payroll/' . $run['id'] . '/recalculate')) ?>"><?= csrf_field() ?><button class="btn"><?= icon('sync') ?> <?= e(__('Recalculate')) ?></button></form>
    <form method="post" action="<?= e(url('/payroll/' . $run['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this draft payroll?')) ?>"><?= csrf_field() ?><button class="btn btn-danger"><?= e(__('Delete')) ?></button></form>
    <form method="post" action="<?= e(url('/payroll/' . $run['id'] . '/finalize')) ?>" data-confirm="<?= e(__('Finalize payroll? It will be locked and employees will see their payslips.')) ?>"><?= csrf_field() ?><button class="btn btn-primary"><?= icon('check') ?> <?= e(__('Finalize')) ?></button></form>
  <?php endif; ?>
  <a class="btn" href="<?= e(url('/payroll/' . $run['id'] . '/export', $branch ? ['branch_id' => $branch] : [])) ?>"><?= icon('download') ?> Excel</a>
</div>
<?php if ($draft && $periodEnd >= today()): ?>
  <div class="alert alert-warn"><?= e(__('This month is not over yet — absences are only counted up to today.')) ?></div>
<?php endif; ?>

<div class="stats">
  <div class="stat"><div class="stat-label"><?= e(__('Employees')) ?></div><div class="stat-value"><?= count($slips) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Base + allowances')) ?></div><div class="stat-value" style="font-size:20px"><?= e(money($totals['earned_base'] + $totals['allowances'], false)) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Overtime & bonus')) ?></div><div class="stat-value" style="font-size:20px;color:var(--ok)">+<?= e(money($totals['overtime_pay'] + $totals['bonus'], false)) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Deductions')) ?></div><div class="stat-value" style="font-size:20px;color:var(--danger)">−<?= e(money($totals['total_deductions'], false)) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Net pay')) ?></div><div class="stat-value" style="font-size:20px"><?= e(money($totals['net_pay'])) ?></div></div>
</div>

<div class="card"><div class="table-wrap"><table>
  <thead><tr>
    <th class="col-name"><?= e(__('Employee')) ?></th><th class="right"><?= e(__('Base')) ?></th><th class="right"><?= e(__('Allowances')) ?></th>
    <th class="right"><?= e(__('Days')) ?></th><th class="right"><?= e(__('Overtime')) ?></th><th class="right"><?= e(__('Bonus')) ?></th>
    <th class="right"><?= e(__('Absence')) ?></th><th class="right"><?= e(__('Lateness')) ?></th><th class="right"><?= e(__('Unpaid leave')) ?></th><th class="right"><?= e(__('Other')) ?></th>
    <th class="right"><?= e(__('Net pay')) ?></th><th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($slips as $s): ?>
    <tr>
      <td><b><?= e(full_name($s)) ?></b><br><small class="muted"><?= e($s['code']) ?><?= $s['department'] ? ' · ' . e($s['department']) : '' ?></small></td>
      <td class="right num"><?= e(money($s['earned_base'], false)) ?></td>
      <td class="right num"><?= e(money($s['allowances'], false)) ?></td>
      <td class="right num nowrap" title="<?= e(__('Present')) ?> / <?= e(__('Working days')) ?> · <?= e(__('Absent')) ?>"><?= (int) $s['present_days'] ?>/<?= (int) $s['working_days'] ?><?= $s['absent_days'] ? ' <small style="color:var(--danger)">−' . (int) $s['absent_days'] . '</small>' : '' ?></td>
      <td class="right num"><?= e(money($s['overtime_pay'], false)) ?><br><small class="muted"><?= e(fmt_minutes((int) $s['overtime_minutes'])) ?></small></td>
      <td class="right num"><?= e(money($s['bonus'], false)) ?></td>
      <td class="right num"><?= e(money($s['absence_deduction'], false)) ?></td>
      <td class="right num"><?= e(money($s['late_deduction'], false)) ?><br><small class="muted"><?= e(fmt_minutes((int) $s['late_minutes'] + (int) $s['early_leave_minutes'])) ?></small></td>
      <td class="right num"><?= e(money($s['unpaid_leave_deduction'], false)) ?></td>
      <td class="right num"><?= e(money($s['other_deductions'], false)) ?></td>
      <td class="right num"><b><?= e(money($s['net_pay'], false)) ?></b></td>
      <td class="actions">
        <?php if ($draft): ?><button type="button" class="link-btn" data-open="adjust-dialog" data-action="<?= e(url('/payslips/' . $s['id'])) ?>" data-title="<?= e(full_name($s)) ?>"
          data-values="<?= e(json_encode(['bonus' => (float) $s['bonus'], 'other_deductions' => (float) $s['other_deductions'], 'note' => $s['note'] ?? ''])) ?>"><?= e(__('Adjust')) ?></button> &nbsp;<?php endif; ?>
        <a href="<?= e(url('/payslips/' . $s['id'])) ?>"><?= e(__('Payslip')) ?></a>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot><tr><td><?= e(__('Total')) ?></td><td class="right num"><?= e(money($totals['earned_base'], false)) ?></td><td class="right num"><?= e(money($totals['allowances'], false)) ?></td><td></td>
    <td class="right num"><?= e(money($totals['overtime_pay'], false)) ?></td><td class="right num"><?= e(money($totals['bonus'], false)) ?></td><td colspan="4" class="right num">−<?= e(money($totals['total_deductions'], false)) ?></td>
    <td class="right num"><?= e(money($totals['net_pay'], false)) ?></td><td></td></tr></tfoot>
</table></div></div>

<dialog id="adjust-dialog">
  <form method="post" action="">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('Adjust payslip')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field"><label><?= e(__('Bonus')) ?></label><input type="number" name="bonus" step="0.01" min="0"></div>
      <div class="field"><label><?= e(__('Other deductions')) ?> <span class="hint"><?= e(__('loans, insurance, tax…')) ?></span></label><input type="number" name="other_deductions" step="0.01" min="0"></div>
      <div class="field full"><label><?= e(__('Note')) ?></label><input type="text" name="note" maxlength="255"></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
