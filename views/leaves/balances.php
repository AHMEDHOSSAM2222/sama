<form class="toolbar" method="get" action="<?= e(url('/leaves/balances')) ?>">
  <select name="year" data-autosubmit aria-label="<?= e(__('Leave balances')) ?>"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 4; $y--): ?><option value="<?= $y ?>"<?= selected($year, $y) ?>><?= e($y === (int) date('Y') ? __('Today') : __('End of :year', [':year' => $y])) ?></option><?php endfor; ?></select>
  <span class="hint"><?= e(__('Each employee\'s balance starts again on the date they were hired.')) ?></span>
  <span class="spacer"></span>
  <?= export_buttons('/leaves/balances', ['year' => $year]) ?>
</form>
<?php if ($noHireDate): ?><div class="alert alert-warn"><?= e(__('Employees without a hire date: :n. Their leave year starts on 1 January with the days of the second year, until HR adds the date.', [':n' => $noHireDate])) ?></div><?php endif; ?>
<?php if ($noAge): ?><details class="alert alert-warn"><summary><?= e(__('Employees whose age is not known: :n. The leave of those over :a is not worked out for them until HR adds their national ID (14 digits) or date of birth.', [':n' => count($noAge), ':a' => (int) \App\Core\Settings::get('leave_senior_age')])) ?></summary>
  <p style="margin:8px 0 0"><?php foreach (array_slice($noAge, 0, 60) as $i => $emp): ?><?= $i ? ' · ' : '' ?><a href="<?= e(employee_url($emp['id'])) ?>"><?= e(full_name($emp)) ?></a><?php endforeach; ?><?= count($noAge) > 60 ? ' …' : '' ?></p></details><?php endif; ?>
<div class="card"><div class="table-wrap"><table>
  <?php $columns = $rows ? \App\Services\LeaveService::display($rows[0]['balances']) : []; // the total balance first, then its parts ?>
  <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Leave year')) ?></th><?php foreach ($columns as $c): ?><?php if ($p = $c['pool']): ?><th class="right"><?= e(__('Total balance')) ?></th><?php else: ?><th class="right"><span class="dot" style="color:<?= e($c['balance']['type']['color']) ?>"></span> <?= e($c['balance']['type']['name']) ?></th><?php endif; ?><?php endforeach; ?><th class="right" title="<?= e(__('Working days with no punch, no leave and no mission, up to today')) ?>"><span class="dot" style="color:var(--c-absent)"></span> <?= e(__('Absent days')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><a href="<?= e(employee_url($r['employee']['id'])) ?>"><?= e(full_name($r['employee'])) ?></a></td>
      <td class="nowrap"><?php if ($y = $r['balances'][0]['year'] ?? null): ?><small><?= e(fmt_date($y['from'])) ?> – <?= e(fmt_date($y['to'])) ?></small><?= $y['senior'] ? '<br><span class="badge badge-info">' . e(leave_senior_label($y['senior'])) . '</span>' : '' ?><?= $y['number'] === 1 && !$y['senior'] ? '<br><span class="badge badge-info">' . e(__('first year')) . '</span>' : '' ?><?= $y['number'] === 0 ? '<br><span class="badge badge-late">' . e(__('no hire date')) . '</span>' : '' ?><?php endif; ?></td>
      <?php foreach (\App\Services\LeaveService::display($r['balances']) as $c): $b = $c['pool'] ?? $c['balance']; ?>
        <td class="right num<?= $c['pool'] ? ' cell-total' : '' ?>" title="<?= e(__('Used')) ?> <?= e((float) $b['used']) ?> · <?= e(__('Pending')) ?> <?= e((float) $b['pending']) ?>">
          <?php if ($b['entitled'] === null): ?><?= e((float) $b['used']) ?> <small class="muted"><?= e(__('used')) ?></small>
          <?php else: ?><b><?= e((float) $b['remaining']) ?></b><small class="muted">/<?= e((float) $b['entitled']) ?></small><?php endif; ?>
        </td>
      <?php endforeach; ?>
      <td class="right num"><a href="<?= e(url('/attendance/employee/' . $r['employee']['id'], ['month' => $year === (int) date('Y') ? date('Y-m') : $year . '-12'])) ?>"<?= $r['absent'] ? ' class="text-danger"' : '' ?>><b><?= e($r['absent']) ?></b></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div><?= pager($pager) ?></div>
<p class="hint"><?= e(__('Absent days: working days in :year with no punch, no leave and no mission, up to today. Days before the first punch in the system are not counted.', [':year' => $year])) ?></p>
