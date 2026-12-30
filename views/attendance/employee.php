<?php
use App\Services\AttendancePolicy;
$extraQuery = $extraQuery ?? [];
$rules = AttendancePolicy::rules();
$off = $total['removed'];
[$y, $m] = array_map('intval', explode('-', $month));
$prev = gmdate('Y-m', gmmktime(0, 0, 0, $m - 1, 1, $y));
$next = gmdate('Y-m', gmmktime(0, 0, 0, $m + 1, 1, $y));
$firstDow = (int) gmdate('w', wall_ts($month . '-01 00:00:00'));
?>
<div class="toolbar">
  <?php if ($backUrl): ?><a class="btn btn-ghost" href="<?= e($backUrl) ?>">← <?= e($backLabel ?? full_name($emp)) ?></a><?php endif; ?>
  <a class="btn btn-sm" href="<?= e(url($monthUrl, $extraQuery + ['month' => $prev])) ?>">‹</a>
  <form method="get" action="<?= e(url($monthUrl)) ?>"><?php foreach ($extraQuery as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?><input type="month" name="month" value="<?= e($month) ?>" data-autosubmit></form>
  <a class="btn btn-sm" href="<?= e(url($monthUrl, $extraQuery + ['month' => $next])) ?>">›</a>
  <span class="muted"><?= e(__('Shift')) ?>: <?= e($emp['shift']['name']) ?> (<?= e($emp['shift']['label']) ?>)</span>
  <span class="spacer"></span>
  <?= export_buttons($monthUrl, $extraQuery + ['month' => $month]) ?>
  <?php if ($adjust['can']): ?><span class="spacer"></span><button type="button" class="btn" data-open="add-violation"><?= icon('plus') ?> <?= e(__('Record a violation')) ?></button>
  <?php if ($total['absent'] || $total['overtime'] || $total['overtime_off'] || $total['overtime_after']): ?><button type="button" class="btn btn-primary" data-open="adjust-month"><?= icon('edit') ?> <?= e(__('Adjust the month')) ?></button><?php endif; ?><?php endif; ?>
</div>
<?php if ($adjust['locked']): ?><p class="hint" style="margin-top:-6px"><?= e($adjust['locked']) ?></p><?php endif; ?>

<div class="stats">
  <div class="stat"><div class="stat-label"><?= e(__('Working days')) ?></div><div class="stat-value"><?= $total['scheduled'] ?></div></div>
  <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--ok)"></span><?= e(__('Present')) ?></div><div class="stat-value"><?= $total['present'] ?></div></div>
  <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--warn)"></span><?= e(__('Late days')) ?></div><div class="stat-value"><?= $total['late_days'] ?><?= taken_off($total['late_days'], $off['late_days']) ?></div></div>
  <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--danger)"></span><?= e(__('Absent')) ?></div><div class="stat-value"><?= e($total['absent']) ?><?= taken_off($total['absent'], $off['absent']) ?><?= absence_cost($total) ?></div></div>
  <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--info)"></span><?= e(__('Leave')) ?></div><div class="stat-value"><?= $total['paid_leave'] + $total['unpaid_leave'] ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Missions')) ?></div><div class="stat-value"><?= $total['mission'] ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Worked hours')) ?></div><div class="stat-value"><?= e(fmt_minutes($total['worked'])) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(overtime_label()) ?></div><div class="stat-value"><?= e(overtime_text($total)) ?><?= overtime_taken_off($total) ?></div></div>
  <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--danger)"></span><?= e(__('Lateness and violations (days)')) ?></div><div class="stat-value"><span dir="ltr"><?= e(late_cut_text($total)) ?></span></div></div>
</div>

<?= render('attendance/_adjustments', ['adjust' => $adjust, 'emp' => $emp, 'month' => $month, 'total' => $total]) ?>

<div class="card card-body calendar-card">
  <div class="calendar">
    <?php for ($i = 0; $i < 7; $i++): ?><div class="cal-head"><?= e(day_name($i)) ?></div><?php endfor; ?>
    <?php for ($i = 0; $i < $firstDow; $i++): ?><div class="cal-day empty"></div><?php endfor; ?>
    <?php foreach ($days as $date => $d):
        $cut = $total['day_removed'][$date] ?? ['absent' => 0, 'late' => 0, 'early' => 0, 'set' => null, 'penalty' => 0.0];
        $costs = ($total['day_cuts'][$date] ?? 0) - $cut['penalty']; // what the rules or HR take for the day, without the violations
        $absent = $d['status'] === 'absent' && !$cut['absent'];
        $change = null; // what HR's dialog starts with: the deduction in days, or the minutes when lateness is by the minute
        if ($absent || $cut['set'] !== null || ($costs > 0 && $rules['table'])) {
            $change = ['cut_days' => round($absent && $costs <= 0 && $cut['set'] === null ? AttendancePolicy::absence(1, $rules) : $cut['set'] ?? $costs, 2)];
        } elseif (!$rules['table'] && $d['late'] - $cut['late'] + $d['early'] - $cut['early'] > 0) {
            $change = ['late_minutes' => $d['late'] - $cut['late'], 'early_minutes' => $d['early'] - $cut['early']];
        } elseif ($costs > 0) {
            $change = ['cut_days' => round($costs, 2)];
        }
    ?>
      <div class="cal-day<?= $date === today() ? ' today' : '' ?><?= $d['offday'] ? ' off' : '' ?>">
        <div class="row" style="justify-content:space-between"><span class="d"><?= (int) substr($date, 8) ?></span><?= in_array($d['status'], ['upcoming', 'not_hired'], true) ? '' : status_badge($d['status']) ?></div>
        <?php if ($d['in']): ?><span class="t"><span><?= e(fmt_time($d['in'])) ?></span> <i>–</i> <span><?= e($d['out'] ? fmt_time($d['out']) : ($d['open'] ? '…' : '?')) ?></span></span><?php endif; ?>
        <?php if ($d['late']): ?><small style="color:var(--warn)"><?= e(__('Late')) ?> <?= e(fmt_minutes($d['late'])) ?><?= $d['late_free'] ? ' · ' . e(__('No deduction')) : '' ?></small><?php endif; ?>
        <?php if ($cut['absent']): ?><small style="color:var(--ok)"><?= e(__('HR took the absence off')) ?></small><?php endif; ?>
        <?php if ($cut['late'] + $cut['early']): ?><small style="color:var(--ok)"><?= e(__('HR took off :time', [':time' => fmt_minutes($cut['late'] + $cut['early'])])) ?></small><?php endif; ?>
        <?php if ($d['early']): ?><small style="color:var(--warn)"><?= e(__('Early leave')) ?> <?= e(fmt_minutes($d['early'])) ?></small><?php endif; ?>
        <?php if ($d['incomplete']): ?><small style="color:var(--warn)"><?= e(__('One punch only')) ?></small><?php endif; ?>
        <?php if ($costs > 0 || $cut['set'] !== null): ?><small style="color:var(--danger)"><?= e(__('Deduction')) ?>: <?= e(day_part($costs)) ?><?= $cut['set'] !== null ? ' (' . e(__('by HR')) . ')' : '' ?></small><?php endif; ?>
        <?php if ($cut['penalty'] > 0): ?><small style="color:var(--danger)"><?= e(__('Violation')) ?>: <?= e(day_part($cut['penalty'])) ?></small><?php endif; ?>
        <?php if ($d['overtime']): ?><small style="color:var(--ok)"><?= e($d['overtime'] < 1 ? __('Half an overtime day') : __('Overtime day')) ?></small><?php endif; ?>
        <?php if ($ot = $d['overtime_off'] + $d['overtime_after']): ?><small style="color:var(--ok)"><?= e(__('Overtime')) ?> <?= e(fmt_minutes($ot)) ?></small><?php endif; ?>
        <?php if ($d['extra'] && ($note = special_note($d)) !== ''): ?><small class="muted"><?= e($note) ?></small><?php endif; ?>
        <?php if ($d['holiday']): ?><small class="muted"><?= e($d['holiday']) ?></small><?php elseif ($d['leave'] && !$d['punches']): ?><small class="muted"><?= e($d['leave']['name']) ?></small><?php endif; ?>
        <?php if ($d['mission']): ?><small style="color:var(--info)"><?= icon('globe') ?> <?= e($d['mission']) ?></small><?php endif; ?>
        <?php if ($d['permission']): ?><small class="muted"><?= e(__('Permission')) ?> <?= e(fmt_minutes($d['permission'])) ?></small><?php endif; ?>
        <?php if ($adjust['can'] && $change && (!$absent || $total['absent'] >= 1)): ?>
        <button type="button" class="link-btn cal-adjust" data-open="adjust-day" data-title="<?= e(__('Adjust :date', [':date' => fmt_date($date)])) ?>" data-values="<?= e(json_encode($change + ['date' => $date, 'cut_days' => '', 'late_minutes' => 0, 'early_minutes' => 0])) ?>"><?= e(__('Adjust')) ?></button>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <div class="card-header"><h2><?= e(__('All punches')) ?></h2></div>
  <div class="table-wrap"><table class="table-compact">
    <thead><tr><th><?= e(__('Date')) ?></th><th><?= e(__('Punches')) ?></th></tr></thead>
    <tbody>
    <?php $any = false; foreach ($punches as $date => $list): if ($date < $month . '-01' || $date > $month . '-31') continue; $any = true; ?>
      <tr><td class="nowrap"><?= e(day_name((int) gmdate('w', wall_ts($date . ' 00:00:00')))) ?> <?= e($date) ?></td>
        <td><?php foreach ($list as $p): ?><span class="badge" title="<?= e(source_label($p['source'])) ?><?= $p['device_name'] ? ' · ' . e($p['device_name']) : '' ?>"><?= e(fmt_time($p['punch_time'])) ?></span> <?php endforeach; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$any): ?><tr><td colspan="2" class="muted"><?= e(__('No punches in this period.')) ?></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
