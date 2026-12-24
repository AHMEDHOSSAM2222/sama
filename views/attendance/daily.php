<?= render('attendance/_tabs', ['active' => 'daily']) ?>
<?php
$chips = ['' => 'All', 'present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'mission' => 'Mission', 'pending' => 'Not yet', 'weekend' => 'Weekend', 'holiday' => 'Holiday'];
$total = array_sum($counts);
?>
<form class="toolbar" method="get" action="<?= e(url('/attendance')) ?>">
  <a class="btn btn-sm" href="<?= e(url('/attendance', ['date' => add_days($date, -1)] + $filters)) ?>">‹</a>
  <input type="date" name="date" value="<?= e($date) ?>" data-autosubmit>
  <a class="btn btn-sm" href="<?= e(url('/attendance', ['date' => add_days($date, 1)] + $filters)) ?>">›</a>
  <select name="department_id" data-autosubmit>
    <option value=""><?= e(__('All departments')) ?></option>
    <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($filters['department_id'], $d['id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?>
  </select>
  <?= render('setup/_org_filter', ['companies' => $companies, 'branches' => $branches, 'filter' => $filters]) ?>
  <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
  <span class="spacer"></span>
  <?php if (App\Core\Auth::can('attendance')): ?><button type="button" class="btn" data-open="punch-dialog"><?= icon('plus') ?> <?= e(__('Add punch')) ?></button><?php endif; ?>
  <a class="btn" href="<?= e(url('/attendance', ['date' => $date, 'export' => 'xlsx'] + $filters)) ?>"><?= icon('download') ?> Excel</a>
</form>

<?php if ($liveDevices): push_script('js/live-attendance.js'); ?>
<div class="toolbar" data-live-attendance data-error="<?= e(__('Download failed. Check the terminal page.')) ?>" data-loading="<?= e(__('Reading punches…')) ?>">
  <?= csrf_field() ?>
  <label><?= e(__('Live attendance')) ?>
    <select data-live-device>
      <option value=""><?= e(__('Off')) ?></option>
      <?php foreach ($liveDevices as $terminal): ?>
      <option value="<?= e(url('/devices/' . $terminal['id'] . '/live')) ?>"><?= e($terminal['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <small class="muted"><?= e(__('Punches show here as they happen. First punch in, last punch out.')) ?></small>
  <span role="status" data-live-status></span>
  <a href="<?= e(url('/devices/link', ['show' => 'unlinked'])) ?>"><?= e(__('Link terminal numbers')) ?></a>
</div>
<?php endif; ?>
<div data-live-results>
<div class="chips" style="margin-bottom:14px">
  <?php foreach ($chips as $key => $label): $n = $key === '' ? $total : ($counts[$key] ?? 0); if ($key !== '' && !$n) continue; ?>
    <a class="chip<?= $filters['status'] === $key ? ' active' : '' ?>" href="<?= e(url('/attendance', ['date' => $date, 'department_id' => $filters['department_id'], 'company_id' => $filters['company_id'], 'team_id' => $filters['team_id'], 'branch_id' => $filters['branch_id'], 'status' => $key])) ?>"><?= e(__($label)) ?> <b><?= $n ?></b></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <?php if (!$rows): ?>
    <div class="empty-state"><?= e(__('No records.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th><?= e(__('Employee')) ?></th><th><?= e(__('Hours')) ?></th><th><?= e(__('Check in')) ?></th><th><?= e(__('Check out')) ?></th>
      <th class="right"><?= e(__('Worked')) ?></th><th class="right"><?= e(__('Late')) ?></th><th class="right"><?= e(__('Early leave')) ?></th><th class="right"><?= e(overtime_label()) ?></th><th><?= e(__('Status')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $d = $r['day']; $emp = $r['employee']; ?>
      <tr>
        <td><a href="<?= e(url('/attendance/employee/' . $emp['id'], ['month' => substr($date, 0, 7)])) ?>"><b><?= e(full_name($emp)) ?></b></a><br><small class="muted"><?= e($emp['code']) ?><?= $emp['department'] ? ' · ' . e($emp['department']) : '' ?></small></td>
        <td class="nowrap num" title="<?= e($emp['shift']['name']) ?>"><?= e(day_hours($d)) ?><?= $d['special'] ? ' <span class="badge badge-info">' . e(__('Special day')) . '</span>' : '' ?></td>
        <td class="num"><?= e(fmt_time($d['in'])) ?></td>
        <td class="num"><?= $d['open'] ? '<span class="badge badge-info">' . e(__('At work')) . '</span>' : ($d['incomplete'] ? '<span class="badge badge-late">' . e(__('Missing')) . '</span>' : e(fmt_time($d['out']))) ?></td>
        <td class="right num"><?= e(fmt_minutes($d['worked'])) ?></td>
        <td class="right num"><?= $d['late'] ? '<span style="color:var(--warn)">' . e(fmt_minutes($d['late'])) . '</span>' : '—' ?></td>
        <td class="right num"><?= e(fmt_minutes($d['early'])) ?></td>
        <td class="right num"><?= e(overtime_text($d)) ?></td>
        <td><?= status_badge($d['status']) ?><?php if ($d['late_free'] && !array_sum($d['cut'])): ?> <small class="muted"><?= e(__('No deduction')) ?></small><?php endif; ?><?php if ($c = array_sum($d['cut'])): ?> <small style="color:var(--danger)"><?= e(__('Deduction')) ?>: <?= e(day_part($c)) ?></small><?php endif; ?><?php if ($d['leave'] && $d['status'] === 'leave'): ?> <small class="muted"><?= e($d['leave']['name']) ?></small><?php endif; ?><?php if ($d['holiday']): ?> <small class="muted"><?= e($d['holiday']) ?></small><?php endif; ?><?php if ($d['mission']): ?> <small class="muted"><?= e($d['mission']) ?></small><?php endif; ?><?php if ($d['permission']): ?><br><small class="muted"><?= e(__('Permission')) ?> <?= e(fmt_minutes($d['permission'])) ?></small><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= pager($pager) ?>
  <?php endif; ?>
</div>

</div>
<?php if (App\Core\Auth::can('attendance')): ?><?= render('attendance/_punch_dialog', ['employees' => $employees, 'date' => $date]) ?><?php endif; ?>
