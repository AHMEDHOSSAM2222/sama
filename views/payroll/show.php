<?php
$draft = $run['status'] === 'draft';
$submitted = $run['status'] === 'submitted';
$edit = $draft && $canPrepare;
[, $periodEnd] = month_bounds($run['period']);
$base = '/payroll/' . $run['id'];
$filtered = array_filter($filter, static fn ($v) => $v !== null);
$whole = $filtered ? ' ' . __('It goes for everyone in the month, not only the people shown here.') : '';
$branchLink = static fn (int|string|null $id): string => url($base, array_filter(['branch_id' => $id] + $filter));
$everyone = array_sum(array_column($groups, 'people'));
$noBranch = array_values(array_filter($groups, static fn ($g) => $g['id'] === 'none'))[0]['people'] ?? 0;
$withBranch = $groups && $noBranch < $everyone;
?>
<div class="toolbar">
  <a class="btn btn-ghost" href="<?= e(url('/payroll')) ?>">← <?= e(__('Payroll')) ?></a>
  <?= status_badge($run['status']) ?>
  <?php if ($branches || $companies): ?>
  <form class="toolbar" style="margin:0" method="get" action="<?= e(url($base)) ?>">
    <?= render('setup/_org_filter', ['companies' => $companies, 'branches' => $branches, 'filter' => $filter, 'none' => true]) ?>
  </form>
  <?php endif; ?>
  <span class="spacer"></span>
  <?php if ($edit): ?>
    <form method="post" action="<?= e(url($base . '/recalculate')) ?>"><?= csrf_field() ?><button class="btn"><?= icon('sync') ?> <?= e(__('Recalculate')) ?></button></form>
    <form method="post" action="<?= e(url($base . '/delete')) ?>" data-confirm="<?= e(__('Delete this draft payroll?')) ?>"><?= csrf_field() ?><button class="btn btn-danger"><?= e(__('Delete')) ?></button></form>
    <?php if ($financeApproval): ?>
      <form method="post" action="<?= e(url($base . '/submit')) ?>" data-confirm="<?= e(__('Send this payroll to Finance? You cannot change it while Finance reviews it.') . $whole) ?>"><?= csrf_field() ?><button class="btn btn-primary"><?= icon('check') ?> <?= e(__('Send to Finance')) ?></button></form>
    <?php else: ?>
      <form method="post" action="<?= e(url($base . '/finalize')) ?>" data-confirm="<?= e(__('Finalize payroll? It will be locked and employees will see their payslips.') . $whole) ?>"><?= csrf_field() ?><button class="btn btn-primary"><?= icon('check') ?> <?= e(__('Finalize')) ?></button></form>
    <?php endif; ?>
  <?php elseif ($submitted && $canPrepare): ?>
    <form method="post" action="<?= e(url($base . '/withdraw')) ?>" data-confirm="<?= e(__('Take this payroll back from Finance to change it?')) ?>"><?= csrf_field() ?><button class="btn"><?= e(__('Take back')) ?></button></form>
  <?php endif; ?>
  <a class="btn" href="<?= e(url($base . '/payslips', array_filter($filter))) ?>" download><?= icon('download') ?> <?= e(__('All payslips (PDF)')) ?></a>
  <?= export_buttons($base . '/export', $filter) ?>
</div>

<?php if ($draft && $run['finance_note']): ?>
  <div class="alert alert-warn"><b><?= e(__('Finance returned this payroll:')) ?></b> “<?= e($run['finance_note']) ?>”</div>
<?php endif; ?>
<?php if ($edit && $financeApproval && !$financeUsers): ?>
  <div class="alert alert-info"><?= e(__('Nobody approves payroll yet. On the Users page give someone the page "Approve payroll" (for example the role "Finance"); until then an admin approves it.')) ?>
    <?php if (App\Core\Auth::isAdmin()): ?><a href="<?= e(url('/users')) ?>"><?= e(__('Users and permissions')) ?></a><?php endif; ?></div>
<?php endif; ?>
<?php if ($submitted): ?>
  <div class="card finance-card">
    <div class="card-body">
      <p style="margin:0 0 10px"><?= icon('clock') ?> <b><?= e(__('Waiting for Finance approval')) ?><?= $approverNames ? ': ' . e(implode('، ', $approverNames)) : '' ?></b>
        <?php if (!$financeUsers): ?><small class="muted">(<?= e(__('nobody has the page "Approve payroll", so an admin approves')) ?>)</small><?php endif; ?>
        <br><small class="muted"><?= e(__('Sent by :user (HR) on :date', [':user' => $run['submitted_by_name'] ?? '—', ':date' => fmt_date($run['submitted_at'])])) ?></small></p>
      <?php if ($canApprove): ?>
      <form method="post" action="<?= e(url($base . '/approve')) ?>" class="stack" style="gap:10px">
        <?= csrf_field() ?>
        <textarea name="note" maxlength="500" rows="2" placeholder="<?= e(__('Note (required when returning it to HR)')) ?>"></textarea>
        <div class="form-actions" style="margin:0">
          <button class="btn btn-primary" data-confirm-click="<?= e(__('Approve this payroll? Employees will see their payslips.') . $whole) ?>"><?= icon('check') ?> <?= e(__('Approve payroll')) ?></button>
          <button class="btn" formaction="<?= e(url($base . '/return')) ?>"><?= icon('x') ?> <?= e(__('Return to HR')) ?></button>
        </div>
      </form>
      <?php else: ?>
      <p class="hint" style="margin:0"><?= e(__('You can still take it back to change it. Employees see their payslips only after Finance approves.')) ?></p>
      <?php endif; ?>
    </div>
  </div>
<?php elseif ($run['status'] === 'finalized' && !empty($run['approved_by_name'])): ?>
  <div class="alert alert-success"><?= e(__('Approved by :user on :date.', [':user' => $run['approved_by_name'], ':date' => fmt_date($run['finalized_at'])])) ?>
    <?= $run['finance_note'] ? ' “' . e($run['finance_note']) . '”' : '' ?></div>
<?php endif; ?>
<?php if ($edit && $periodEnd >= today()): ?>
  <div class="alert alert-warn"><?= e(__('This month is not over yet — absences are only counted up to today.')) ?></div>
<?php endif; ?>

<?php if ($edit && $withBranch && $noBranch): ?>
  <div class="alert alert-warn"><?= e(__('Employees without a branch: :n. Choose their branch before you close the month.', [':n' => $noBranch])) ?>
    <?php if ($filter['branch_id'] !== 'none'): ?><a href="<?= e($branchLink('none')) ?>"><?= e(__('Show them')) ?></a><?php endif; ?></div>
<?php endif; ?>

<?php if ($withBranch): // the branches of the month side by side; one of them filters the page and the files ?>
<nav class="branch-tiles" aria-label="<?= e(__('Branches')) ?>">
  <a class="branch-tile" href="<?= e($branchLink(null)) ?>"<?= $filter['branch_id'] === null ? ' aria-current="true"' : '' ?>><b><?= e(__('All branches')) ?></b>
    <span class="num"><?= e(money(array_sum(array_map(static fn ($g) => $g['sum']['net_pay'], $groups)), false)) ?></span><small><?= e(__('Employees')) ?>: <?= $everyone ?></small></a>
  <?php foreach ($groups as $g): $tag = $g['id'] === null ? 'div' : 'a'; ?>
  <<?= $tag ?> class="branch-tile<?= $g['id'] === 'none' ? ' is-none' : '' ?>"<?= $g['id'] === null ? '' : ' href="' . e($branchLink($g['id'])) . '"' ?><?= $g['id'] !== null && $filter['branch_id'] === $g['id'] ? ' aria-current="true"' : '' ?>><b><?= e($g['label']) ?></b>
    <span class="num"><?= e(money($g['sum']['net_pay'], false)) ?></span><small><?= e(__('Employees')) ?>: <?= $g['people'] ?></small></<?= $tag ?>>
  <?php endforeach; ?>
</nav>
<?php endif; ?>

<div class="stats stats-money">
  <div class="stat"><div class="stat-label"><?= e(__('Employees')) ?></div><div class="stat-value"><?= (int) $count ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Base + allowances')) ?></div><div class="stat-value" style="font-size:20px"><?= e(money($totals['earned_base'] + $totals['allowances'], false)) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Overtime & bonus')) ?></div><div class="stat-value" style="font-size:20px;color:var(--ok)">+<?= e(money($totals['overtime_pay'] + $totals['bonus'], false)) ?></div></div>
  <?php foreach (['absence_deduction' => 'Absence', 'late_deduction' => 'Lateness and violations', 'unpaid_leave_deduction' => 'Unpaid leave', 'other_deductions' => 'Other deductions'] as $f => $label): if ($totals[$f] > 0): // each on its own, no total of them ?>
  <div class="stat"><div class="stat-label"><?= e(__($label)) ?></div><div class="stat-value" style="font-size:20px;color:var(--danger)"><span dir="ltr">−<?= e(money($totals[$f], false)) ?></span></div></div>
  <?php endif; endforeach; ?>
  <div class="stat"><div class="stat-label"><?= e(__('Net pay')) ?></div><div class="stat-value" style="font-size:20px"><?= e(money($totals['net_pay'])) ?></div></div>
</div>

<div class="card"><div class="table-wrap"><table class="table-tight">
  <thead><tr>
    <th class="col-name"><?= e(__('Employee')) ?></th><?php if ($withBranch): ?><th><?= e(__('Branch')) ?></th><?php endif; ?><th class="right"><?= e(__('Base')) ?></th><th class="right"><?= e(__('Allowances')) ?></th>
    <th class="right"><?= e(__('Days')) ?></th><th class="right"><?= e(__('Overtime')) ?></th><th class="right"><?= e(__('Bonus')) ?></th>
    <th class="right"><?= e(__('Absence')) ?></th><th class="right"><?= e(__('Lateness and violations')) ?></th><th class="right"><?= e(__('Unpaid leave')) ?></th><th class="right"><?= e(__('Other')) ?></th>
    <th class="right"><?= e(__('Net pay')) ?></th><th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($slips as $s): ?>
    <tr>
      <td><b><?= e(full_name($s)) ?></b><br><small class="muted"><?= e($s['code']) ?><?= $s['department'] ? ' · ' . e($s['department']) : '' ?></small>
        <?php foreach ($adjusted[(int) $s['employee_id']] ?? [] as $a): ?><br><small class="adjusted" title="<?= e($a['reason']) ?>"><?= e(__('HR change')) ?>: <?= e(App\Services\MonthAdjustment::text($a)) ?></small><?php endforeach; ?></td>
      <?php if ($withBranch): ?><td><?php if ($s['branch'] !== null): ?><?= e($s['branch']) ?><?php elseif ($edit && $editsEmployees): ?><a class="no-branch" href="<?= e(url('/employees/' . $s['employee_id'] . '/edit')) ?>" title="<?= e(__('Choose the branch')) ?>"><?= e(__('No branch')) ?></a><?php else: ?><span class="no-branch"><?= e(__('No branch')) ?></span><?php endif; ?></td><?php endif; ?>
      <td class="right num"><?= e(money($s['earned_base'], false)) ?></td>
      <td class="right num"><?= e(money($s['allowances'], false)) ?></td>
      <td class="right num nowrap" title="<?= e(__('Present')) ?> / <?= e(__('Working days')) ?> · <?= e(__('Absent')) ?>"><?= (int) $s['present_days'] ?>/<?= (int) $s['working_days'] ?><?= (float) $s['absent_days'] ? ' <small style="color:var(--danger)">−' . (float) $s['absent_days'] . '</small>' : '' ?></td>
      <td class="right num"><?= e(money($s['overtime_pay'], false)) ?><?php if (($ot = fmt_ot($s['overtime_days'], $s['overtime_minutes'], true)) !== '—'): ?><br><small class="muted"><?= e($ot) ?></small><?php endif; ?></td>
      <td class="right num"><?= e(money($s['bonus'], false)) ?></td>
      <td class="right num"><?= e(money($s['absence_deduction'], false)) ?><?php if ($why = absence_text($s)): ?><br><small class="muted nowrap"><?= str_replace(' · ', '<br>', e($why)) /* narrow: the net pay stays on the screen */ ?></small><?php endif; ?></td>
      <td class="right num"><?= e(money($s['late_deduction'], false)) ?><br><small class="muted"><?= e(cuts_text($s['cuts']) ?: fmt_minutes((int) $s['late_minutes'] + (int) $s['early_leave_minutes'])) ?></small></td>
      <td class="right num"><?= e(money($s['unpaid_leave_deduction'], false)) ?></td>
      <td class="right num"><?= e(money($s['other_deductions'], false)) ?></td>
      <td class="right num"><b><?= e(money($s['net_pay'], false)) ?></b></td>
      <td class="actions">
        <?php if ($edit): ?><button type="button" class="link-btn" data-open="adjust-dialog" data-action="<?= e(url('/payslips/' . $s['id'])) ?>" data-title="<?= e(full_name($s)) ?>"
          data-values="<?= e(json_encode(['bonus' => (float) $s['bonus'], 'other_deductions' => (float) $s['other_deductions'], 'note' => $s['note'] ?? ''])) ?>"><?= e(__('Adjust')) ?></button> &nbsp;<?php endif; ?>
        <?php if ($seesAttendance): ?><a href="<?= e(url('/attendance/employee/' . $s['employee_id'], ['month' => $run['period']])) ?>"><?= e(__('Attendance')) ?></a> &nbsp;<?php endif; ?>
        <a href="<?= e(url('/payslips/' . $s['id'])) ?>"><?= e(__('Payslip')) ?></a>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot><tr><td<?= $withBranch ? ' colspan="2"' : '' ?>><?= e(__('Total')) ?><?= $branchName !== '' ? ' · ' . e($branchName) : '' ?></td><td class="right num"><?= e(money($totals['earned_base'], false)) ?></td><td class="right num"><?= e(money($totals['allowances'], false)) ?></td><td></td>
    <td class="right num"><?= e(money($totals['overtime_pay'], false)) ?></td><td class="right num"><?= e(money($totals['bonus'], false)) ?></td><?php foreach (['absence_deduction', 'late_deduction', 'unpaid_leave_deduction', 'other_deductions'] as $f): ?><td class="right num"><?= e(money($totals[$f], false)) ?></td><?php endforeach; ?>
    <td class="right num"><?= e(money($totals['net_pay'], false)) ?></td><td></td></tr></tfoot>
</table></div><?= pager($pager) ?></div>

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
