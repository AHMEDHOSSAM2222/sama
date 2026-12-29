<?php $letters = ['present' => 'P', 'late' => 'L', 'absent' => 'A', 'leave' => 'V', 'holiday' => 'H', 'company_off' => 'C', 'mission' => 'M', 'weekend' => '', 'pending' => '', 'upcoming' => '', 'not_hired' => '']; ?>
<form class="toolbar" method="get" action="<?= e(url('/attendance/monthly')) ?>">
  <input type="month" name="month" value="<?= e($month) ?>" data-autosubmit>
  <select name="department_id" data-autosubmit>
    <option value=""><?= e(__('All departments')) ?></option>
    <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($filters['department_id'], $d['id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?>
  </select>
  <?= render('setup/_org_filter', ['companies' => $companies, 'branches' => $branches, 'filter' => $filters]) ?>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url('/attendance/monthly', ['month' => $month, 'export' => 'xlsx'] + $filters)) ?>"><?= icon('download') ?> Excel</a>
</form>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><?= e(__('Summary')) ?></h2></div>
  <div class="table-wrap"><table>
    <thead><tr>
      <th><?= e(__('Employee')) ?></th><th class="right"><?= e(__('Working days')) ?></th><th class="right"><?= e(__('Present')) ?></th><th class="right"><?= e(__('Late days')) ?></th>
      <th class="right"><?= e(__('Absent')) ?></th><th class="right"><?= e(__('Leave')) ?></th><th class="right"><?= e(__('Worked')) ?></th><th class="right"><?= e(__('Late')) ?></th>
      <th class="right"><?= e(__('Early leave')) ?></th><th class="right"><?= e(overtime_label()) ?></th><th class="right"><?= e(__('Missing check-out')) ?></th><th class="right"><?= e(__('Lateness and violations (days)')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $t = $r['total']; ?>
      <tr>
        <td><a href="<?= e(url('/attendance/employee/' . $r['employee']['id'], ['month' => $month])) ?>"><?= e(full_name($r['employee'])) ?></a> <small class="muted"><?= e($r['employee']['code']) ?></small></td>
        <td class="right num"><?= $t['scheduled'] ?></td><td class="right num"><?= $t['present'] ?></td><td class="right num"><?= $t['late_days'] ?></td>
        <td class="right num"><?= $t['absent'] ? '<b style="color:var(--danger)">' . $t['absent'] . '</b>' : 0 ?><?= taken_off($t['absent'], $t['removed']['absent']) ?><?= absence_cost($t) ?></td>
        <td class="right num"><?= $t['paid_leave'] + $t['unpaid_leave'] ?></td>
        <td class="right num"><?= e(fmt_minutes($t['worked'])) ?></td><td class="right num"><?= e(fmt_minutes($t['late'])) ?></td>
        <td class="right num"><?= e(fmt_minutes($t['early'])) ?></td><td class="right num"><?= e(overtime_text($t)) ?><?= overtime_taken_off($t) ?></td>
        <td class="right num"><?= $t['incomplete'] ?: '—' ?></td><td class="right num"><?= ($c = late_cut_text($t)) !== '0' ? '<b style="color:var(--danger)" dir="ltr">' . e($c) . '</b>' : '0' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= $pager ? pager($pager) : '' ?>
</div>

<div class="card">
  <div class="card-header"><h2><?= e(__('Day by day')) ?></h2>
    <div class="legend" style="margin:0">
      <span><i class="heat heat-present">P</i><?= e(__('Present')) ?></span><span><i class="heat heat-late">L</i><?= e(__('Late')) ?></span>
      <span><i class="heat heat-absent">A</i><?= e(__('Absent')) ?></span><span><i class="heat heat-leave">V</i><?= e(__('Leave')) ?></span><span><i class="heat heat-holiday">H</i><?= e(__('Holiday')) ?></span><span><i class="heat heat-company_off">C</i><?= e(__('Company day off')) ?></span><span><i class="heat heat-mission">M</i><?= e(__('Mission')) ?></span>
    </div>
  </div>
  <div class="table-wrap"><table class="monthly-grid">
    <thead><tr><th><?= e(__('Employee')) ?></th><?php foreach ($dates as $d): ?><th><?= (int) substr($d, 8) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><?= e(full_name($r['employee'])) ?></td>
        <?php foreach ($r['days'] as $d): ?>
          <td><span class="heat heat-<?= e($d['status']) ?>" title="<?= e($d['date']) ?> · <?= e(__($d['status'] === 'company_off' ? 'Company day off' : ucfirst($d['status']))) ?><?= $d['in'] ? ' · ' . e(fmt_time($d['in'])) . ' – ' . e(fmt_time($d['out'])) : '' ?>"><?= e($letters[$d['status']] ?? '') ?></span></td>
        <?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= $pager ? pager($pager) : '' ?>
</div>
