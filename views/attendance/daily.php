<?php
$chips = ['' => 'All', 'present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'leave' => 'On leave', 'mission' => 'Mission', 'pending' => 'Not yet', 'weekend' => 'Weekend', 'company_off' => 'Company day off', 'holiday' => 'Holiday'];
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

<?php if (!$rows): ?>
<div class="empty-state"><?= e(__('No records.')) ?></div>
<?php else: $group = null; ?>
<div class="table-wrap"><table class="day-table">
  <thead><tr>
    <th><?= e(__('Employee')) ?></th><th><?= e(__('Status')) ?></th><th><?= e(__('Hours')) ?></th><th><?= e(__('Check in')) ?></th><th><?= e(__('Check out')) ?></th>
    <th><?= e(__('Worked')) ?></th><th><?= e(__('Late')) ?></th><th><?= e(__('Early leave')) ?></th><th><?= e(overtime_label()) ?></th><th><?= e(__('Deduction and notes')) ?></th>
  </tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $d = $r['day']; $emp = $r['employee']; $key = App\Controllers\AttendanceController::groupOf($emp);
      if ($key !== $group): $group = $key; $g = $groups[$key] ?? null; if ($g): ?>
    <tr class="team-row"><td colspan="10"><div class="team-head">
      <?= ring([[$g['present'], '--c-present'], [$g['late'], '--c-late'], [$g['absent'], '--c-absent'], [$g['leave'], '--c-leave'], [$g['pending'], '--c-pending'], [$g['off'], '--c-off']], '<b>' . $g['came'] . '</b>', 'ring-tiny') ?>
      <b><?= e($g['label']) ?></b><?php if ($g['leader']): ?><small><?= e(__('Team leader')) ?> <?= e($g['leader']) ?></small><?php endif; ?>
      <small class="came"><?= e(__(':came of :n came in', [':came' => $g['came'], ':n' => $g['total']])) ?></small></div></td></tr>
  <?php endif; endif;
      $notes = array_filter([
          $d['status'] === 'leave' && $d['leave'] ? e($d['leave']['name']) : '', e((string) $d['holiday']), e((string) $d['mission']),
          $d['late_free'] && !array_sum($d['cut']) ? e(__('No deduction')) : '',
          $d['permission'] ? e(__('Permission')) . ' ' . e(fmt_minutes($d['permission'])) : '',
          e(special_note($d)),
      ]); ?>
    <tr>
      <td><div class="person"><span class="avatar" aria-hidden="true"><?= e(mb_substr($emp['first_name'], 0, 1)) ?></span><span><a href="<?= e(url('/attendance/employee/' . $emp['id'], ['month' => substr($date, 0, 7)])) ?>"><b><?= e(full_name($emp)) ?></b></a> <small style="display:inline"><?= e($emp['code']) ?></small></span></div></td>
      <td><?= day_state($d) ?></td>
      <td class="nowrap num muted day-hours" title="<?= e($emp['shift']['name']) ?>"><?= e(day_hours($d)) ?></td>
      <td class="nowrap num" data-label="<?= e(__('Check in')) ?>"><?= $d['in'] ? e(fmt_time($d['in'])) : '' ?></td>
      <td class="nowrap num" data-label="<?= e(__('Check out')) ?>"><?= $d['open'] ? '<span class="badge badge-info">' . e(__('At work')) . '</span>' : ($d['incomplete'] ? '<span class="badge badge-late">' . e(__('Missing')) . '</span>' : ($d['out'] ? e(fmt_time($d['out'])) : '')) ?></td>
      <td class="num" data-label="<?= e(__('Worked')) ?>"><?= $d['worked'] ? e(fmt_minutes($d['worked'])) : '' ?></td>
      <td class="num" data-label="<?= e(__('Late')) ?>"><?= $d['late'] ? '<span class="text-warn">' . e(fmt_minutes($d['late'])) . '</span>' : '' ?></td>
      <td class="num" data-label="<?= e(__('Early leave')) ?>"><?= $d['early'] ? e(fmt_minutes($d['early'])) : '' ?></td>
      <td class="nowrap num" data-label="<?= e(overtime_label()) ?>"><?= $d['overtime'] || $d['overtime_off'] || $d['overtime_after'] ? e(overtime_text($d)) : '' ?></td>
      <td><?php if ($c = array_sum($d['cut'])): ?><span class="cost"><?= e(__('Deduction')) ?>: <?= e(day_part($c)) ?></span><?= $notes ? '<br>' : '' ?><?php endif; ?><?= $notes ? '<small>' . implode(e(__(', ')), $notes) . '</small>' : '' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?= pager($pager) ?>
<?php endif; ?>

</div>
<?php if (App\Core\Auth::can('attendance')): ?><?= render('attendance/_punch_dialog', ['employees' => $employees, 'date' => $date]) ?><?php endif; ?>
