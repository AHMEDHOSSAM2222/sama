<?php use App\Core\Settings; $m = static fn ($v) => e(money($v, false)); ?>
<div class="payslip">
  <div class="payslip-head">
    <div class="payslip-brand"><?= logo_img('payslip-logo', 'light') ?><div><h1><?= e(Settings::get('company_name')) ?></h1><div><?= e(__('Payslip')) ?> — <?= e($slip['period']) ?></div></div></div>
    <div style="text-align:end"><b><?= e(full_name($slip)) ?></b><br><?= e($slip['code']) ?><br><?= e($slip['job_title'] ?? '') ?><?= $slip['department'] ? ' · ' . e($slip['department']) : '' ?><?= $slip['branch'] !== null ? '<br>' . e(__('Branch')) . ': ' . e($slip['branch']) : '' ?></div>
  </div>
  <dl class="dl" style="margin-bottom:18px">
    <dt><?= e(__('Working days')) ?></dt><dd><?= (int) $slip['working_days'] ?> · <?= e(__('Present')) ?> <?= (int) $slip['present_days'] ?> · <?= e(__('Absent')) ?> <?= e((float) $slip['absent_days']) ?></dd>
    <dt><?= e(__('Leave')) ?></dt><dd><?= e(__('Paid')) ?> <?= e((float) $slip['paid_leave_days']) ?> · <?= e(__('Unpaid')) ?> <?= e((float) $slip['unpaid_leave_days']) ?></dd>
    <dt><?= e(__('Late / early leave')) ?></dt><dd><?= e(fmt_minutes((int) $slip['late_minutes'])) ?> / <?= e(fmt_minutes((int) $slip['early_leave_minutes'])) ?></dd>
    <dt><?= e(__('Overtime')) ?></dt><dd><?= e(fmt_ot($slip['overtime_days'], $slip['overtime_minutes'], true)) ?><?php if ((int) $slip['overtime_minutes'] && ($d = deduction_days($slip, 'overtime_pay'))): ?> <small>= <?= e(__(':n days of pay', [':n' => $d])) ?></small><?php endif; ?></dd>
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
    <?php /* days of pay taken off for everyone; the amount only for HR and Finance */ ?>
    <table>
      <thead><tr><th><?= e(__('Deductions')) ?></th><th class="right"><?= e(__('Days')) ?></th><?php if ($seesPay): ?><th class="right"><?= e(Settings::get('currency')) ?></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach (['absence_deduction' => 'Absence', 'late_deduction' => 'Lateness and violations', 'unpaid_leave_deduction' => 'Unpaid leave', 'other_deductions' => 'Other deductions'] as $f => $label): ?>
        <tr><td><?= e(__($label)) ?><?php if ($why = match ($f) { 'absence_deduction' => absence_text($slip, $seesPay), 'late_deduction' => cuts_text($slip['cuts']), default => '' }): ?><br><small><?= e($why) ?></small><?php endif; ?></td><td class="right num"><?= days_html(deduction_days($slip, $f)) ?></td><?php if ($seesPay): ?><td class="right num"><?= $m($slip[$f]) ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
        <tr><td><b><?= e(__('Total deductions')) ?></b></td><td class="right num"><?= days_html(deduction_days($slip, 'total_deductions'), true) ?></td><?php if ($seesPay): ?><td class="right num"><b><?= $m($slip['total_deductions']) ?></b></td><?php endif; ?></tr>
      </tbody>
    </table>
  </div>
  <?php if ($adjustments): ?>
  <div class="payslip-adjust"><b><?= e(__('HR changes to this month')) ?></b>
    <ul><?php foreach ($adjustments as $a): ?><li><?= e(App\Services\MonthAdjustment::text($a)) ?> <small>— <?= e($a['reason']) ?></small></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <?php if ($slip['note']): ?><p><small><?= e($slip['note']) ?></small></p><?php endif; ?>
  <?php if ($seesPay): ?><div class="net"><?= e(__('Net pay')) ?>: <?= e(money($slip['net_pay'])) ?></div><?php endif; ?>
</div>
