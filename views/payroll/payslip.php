<?php use App\Core\Settings; $m = static fn ($v) => e(money($v, false)); ?>
<div class="payslip">
  <div class="payslip-head">
    <div class="payslip-brand"><?= logo_img('payslip-logo', 'light') ?><div><h1><?= e(Settings::get('company_name')) ?></h1><div><?= e(__('Payslip')) ?> — <?= e($slip['period']) ?></div></div></div>
    <div style="text-align:end"><b><?= e(full_name($slip)) ?></b><br><?= e($slip['code']) ?><br><?= e($slip['job_title'] ?? '') ?><?= $slip['department'] ? ' · ' . e($slip['department']) : '' ?></div>
  </div>
  <dl class="dl" style="margin-bottom:18px">
    <dt><?= e(__('Working days')) ?></dt><dd><?= (int) $slip['working_days'] ?> · <?= e(__('Present')) ?> <?= (int) $slip['present_days'] ?> · <?= e(__('Absent')) ?> <?= (int) $slip['absent_days'] ?></dd>
    <dt><?= e(__('Leave')) ?></dt><dd><?= e(__('Paid')) ?> <?= e((float) $slip['paid_leave_days']) ?> · <?= e(__('Unpaid')) ?> <?= e((float) $slip['unpaid_leave_days']) ?></dd>
    <dt><?= e(__('Late / early leave')) ?></dt><dd><?= e(fmt_minutes((int) $slip['late_minutes'])) ?> / <?= e(fmt_minutes((int) $slip['early_leave_minutes'])) ?></dd>
    <dt><?= e(__('Overtime')) ?></dt><dd><?= e(fmt_minutes((int) $slip['overtime_minutes'])) ?></dd>
  </dl>
  <div class="<?= $seesPay ? 'grid grid-2' : '' ?>">
    <?php if ($seesPay): ?>
    <table>
      <thead><tr><th><?= e(__('Earnings')) ?></th><th class="right"><?= e(Settings::get('currency')) ?></th></tr></thead>
      <tbody>
        <tr><td><?= e(__('Base salary')) ?><?= (float) $slip['earned_base'] < (float) $slip['base_salary'] ? ' <small>(' . e(__('pro-rated')) . ')</small>' : '' ?></td><td class="right num"><?= $m($slip['earned_base']) ?></td></tr>
        <tr><td><?= e(__('Allowances')) ?></td><td class="right num"><?= $m($slip['allowances']) ?></td></tr>
        <tr><td><?= e(__('Overtime')) ?></td><td class="right num"><?= $m($slip['overtime_pay']) ?></td></tr>
        <tr><td><?= e(__('Bonus')) ?></td><td class="right num"><?= $m($slip['bonus']) ?></td></tr>
        <tr><td><b><?= e(__('Gross pay')) ?></b></td><td class="right num"><b><?= $m($slip['gross_pay']) ?></b></td></tr>
      </tbody>
    </table>
    <?php endif; ?>
    <table>
      <thead><tr><th><?= e(__('Deductions')) ?></th><th class="right"><?= e(Settings::get('currency')) ?></th></tr></thead>
      <tbody>
        <tr><td><?= e(__('Absence')) ?></td><td class="right num"><?= $m($slip['absence_deduction']) ?></td></tr>
        <tr><td><?= e(__('Lateness')) ?></td><td class="right num"><?= $m($slip['late_deduction']) ?></td></tr>
        <tr><td><?= e(__('Unpaid leave')) ?></td><td class="right num"><?= $m($slip['unpaid_leave_deduction']) ?></td></tr>
        <tr><td><?= e(__('Other deductions')) ?></td><td class="right num"><?= $m($slip['other_deductions']) ?></td></tr>
        <tr><td><b><?= e(__('Total deductions')) ?></b></td><td class="right num"><b><?= $m($slip['total_deductions']) ?></b></td></tr>
      </tbody>
    </table>
  </div>
  <?php if ($slip['note']): ?><p><small><?= e($slip['note']) ?></small></p><?php endif; ?>
  <?php if ($seesPay): ?><div class="net"><?= e(__('Net pay')) ?>: <?= e(money($slip['net_pay'])) ?></div><?php endif; ?>
</div>
