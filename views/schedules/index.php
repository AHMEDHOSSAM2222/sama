<?php
use App\Services\AttendanceEngine;

$week = AttendanceEngine::WEEK;
$dow = (int) gmdate('w', wall_ts($date . ' 00:00:00'));
$past = $date <= today();
$isToday = $date === today();
$now = now();
$filter = $branch ? ['branch_id' => (string) $branch['id']] : ($company === null ? [] : ['company_id' => (string) $company]);
$back = '<input type="hidden" name="back_date" value="' . e($date) . '"><input type="hidden" name="back_company" value="' . e((string) ($company ?? '')) . '">'
    . ($branch ? '<input type="hidden" name="back_branch" value="' . (int) $branch['id'] . '">' : '');
$name = static fn (array $t) => ($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name'];
$fullName = static fn (array $t) => ($t['company'] ? $t['company'] . ' · ' : '') . $name($t);
$working = array_values(array_filter($teams, static fn ($t) => $day[(int) $t['id']]['working'] > 0));
$off = array_values(array_filter($teams, static fn ($t) => $day[(int) $t['id']]['working'] === 0 && $day[(int) $t['id']]['members'] > 0));
$totals = ['working' => $noTeam['working'], 'in' => $noTeam['in']];
foreach ($teams as $t) {
    $totals['working'] += $day[(int) $t['id']]['working'];
    $totals['in'] += $day[(int) $t['id']]['in'];
}
$attendance = static fn (array $t) => url('/attendance', ['date' => $date, 'team_id' => $t['id']] + ($t['company_id'] ? ['company_id' => $t['company_id']] : []) + ($branch ? ['branch_id' => $branch['id']] : []));
// "Working now", "Starts 10:00" or "Finished" for today's teams
$now_badge = static function (array $d) use ($isToday, $now): string {
    if (!$isToday || !$d['start']) {
        return '';
    }
    return match (true) {
        $now < $d['start'] => '<span class="badge badge-neutral">' . e(__('Starts :t', [':t' => fmt_time($d['start'])])) . '</span>',
        $now <= $d['end'] => '<span class="badge badge-present"><span class="stat-dot" style="background:currentColor"></span> ' . e(__('Working now')) . '</span>',
        default => '<span class="badge badge-neutral">' . e(__('Finished')) . '</span>',
    };
};
$hours = static function (array $d): string {
    $list = $d['hours'];
    if (count($list) <= 1) {
        return e((string) array_key_first($list));
    }
    return implode('<br>', array_map(static fn ($h, $n) => e($h) . ' <small class="muted">(' . e(__(':n employees', [':n' => $n])) . ')</small>', array_keys($list), $list));
};
// one row of "Working on …": the team's hours, how many work, and (today or before) how many came in
$row = static function (string $team, array $d) use ($hours, $now_badge, $past, $isToday): string {
    $n = static fn (int $v, string $badge = '') => $v ? ($badge ? '<span class="badge ' . $badge . '">' . $v . '</span>' : (string) $v) : '<span class="muted">0</span>';
    $html = '<tr><td>' . $team . '</td><td class="nowrap num">' . $hours($d)
        . ($d['special'] ? ' <span class="badge badge-info">' . e($d['extra'] ? __('Overtime') : __('Special day')) . '</span>' : '')
        . ($d['extra'] && $past ? '<br><small class="muted">' . e(__('Overtime done by :a of :n', [':a' => $d['extra_done'], ':n' => $d['extra']])) . '</small>' : '') . '</td>'
        . '<td class="right num">' . $d['working'] . ($d['off'] ? ' <small class="muted">/ ' . $d['members'] . '</small>' : '') . '</td>';
    if ($past) {
        $html .= '<td class="right num"><b>' . $d['in'] . '</b></td><td class="right num">' . $n($d['late'], 'badge-late') . '</td>'
            . '<td class="right num">' . $n($d['absent'], 'badge-absent') . '</td><td class="right num">' . $n($d['leave']) . '</td>'
            . ($isToday ? '<td class="right num">' . $n($d['pending']) . '</td>' : '');
    }
    return $html . '<td class="nowrap">' . $now_badge($d) . '</td></tr>';
};
// the hours dialog starts from what the team works today: its own hours, else the outer team's or its members' shift
$dialogValues = static function (array $t): array {
    $w = $t['week'];
    $days = $w['days'] ?: array_fill_keys([0, 1, 2, 3, 4], [540, 1020]);
    $values = ['uses' => $w['source'] === 'own' ? 'own' : 'shifts', 'on' => array_map('strval', array_keys($days)), 'schedule_grace' => $w['grace'] ?? 15];
    $usual = reset($days);
    foreach (range(0, 6) as $d) {
        $h = $days[$d] ?? $usual;
        $values['from_' . $d] = AttendanceEngine::clock($h[0]);
        $values['to_' . $d] = AttendanceEngine::clock($h[1]);
    }
    return $values;
};
?>
<form class="toolbar" method="get" action="<?= e(url('/schedules')) ?>">
  <a class="btn btn-sm" href="<?= e(url('/schedules', ['date' => add_days($date, -1)] + $filter)) ?>" aria-label="<?= e(__('Previous day')) ?>">‹</a>
  <input type="date" name="date" value="<?= e($date) ?>" data-autosubmit aria-label="<?= e(__('Date')) ?>">
  <a class="btn btn-sm" href="<?= e(url('/schedules', ['date' => add_days($date, 1)] + $filter)) ?>" aria-label="<?= e(__('Next day')) ?>">›</a>
  <?php if (!$isToday): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('/schedules', $filter)) ?>"><?= e(__('Today')) ?></a><?php endif; ?>
  <?php if ($branches): ?>
  <select name="branch_id" data-autosubmit aria-label="<?= e(__('Branch')) ?>">
    <option value=""><?= e(__('All branches')) ?></option><?= branch_options($branches, $branch['id'] ?? '') ?>
  </select>
  <?php endif; ?>
  <?php if ($companies && !$branch): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Client')) ?>">
    <option value=""><?= e(__('All clients')) ?></option><?= company_options($companies, $company) ?>
    <option value="none"<?= selected($company, 'none') ?>><?= e(__('Our own staff (no client)')) ?></option>
  </select>
  <?php endif; ?>
  <span class="spacer"></span>
  <?php if ($canEdit): ?>
  <button type="button" class="btn btn-primary" data-open="day-dialog" data-values="<?= e(json_encode(['date' => $date, 'kind' => 'work', 'from_time' => '10:00', 'to_time' => '16:00', 'extra' => 1, 'notify' => 1])) ?>"><?= icon('plus') ?> <?= e(__('Special day')) ?></button>
  <?php endif; ?>
  <?= export_buttons('/schedules', ['date' => $date] + $filter) ?>
</form>

<?php if ($branch): ?>
<div class="alert alert-info"><?= e(__('Branch :branch: the teams with people working there, and only those people in the counts. Hours you change apply to the whole team.', [':branch' => ($branch['company'] ? $branch['company'] . ' · ' : '') . $branch['name']])) ?>
  <a href="<?= e(url('/branches')) ?>"><?= e(__('All branches')) ?></a></div>
<?php endif; ?>
<div class="stats">
  <div class="stat"><div class="stat-label"><?= e(__('Teams working')) ?></div><div class="stat-value"><?= count($working) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Teams off')) ?></div><div class="stat-value"><?= count($off) ?></div></div>
  <div class="stat"><div class="stat-label"><?= e(__('Employees working')) ?></div><div class="stat-value"><?= (int) $totals['working'] ?></div></div>
  <?php if ($past): ?><div class="stat"><div class="stat-label"><?= e(__('Came in')) ?></div><div class="stat-value"><?= (int) $totals['in'] ?></div></div><?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><?= e(__('Working on :day', [':day' => day_name($dow, false) . ' ' . fmt_date($date)])) ?></h2></div>
  <?php if (!$working && !$noTeam['working']): ?>
    <div class="empty-state"><?= e(__('No team works on this day.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Team')) ?></th><th><?= e(__('Hours')) ?></th><th class="right"><?= e(__('Working')) ?></th>
      <?php if ($past): ?><th class="right"><?= e(__('Came in')) ?></th><th class="right"><?= e(__('Late')) ?></th><th class="right"><?= e(__('Absent')) ?></th><th class="right"><?= e(__('On leave')) ?></th><?php if ($isToday): ?><th class="right"><?= e(__('Not yet')) ?></th><?php endif; ?><?php endif; ?>
      <th></th></tr></thead>
    <tbody>
    <?php foreach ($working as $t): ?>
      <?= $row('<a href="' . e($attendance($t)) . '"><b>' . e($name($t)) . '</b></a>' . ($t['company'] && !is_int($company) ? '<br><small class="muted">' . e($t['company']) . '</small>' : ''), $day[(int) $t['id']]) ?>
    <?php endforeach; ?>
    <?php if ($noTeam['working']): ?><?= $row('<span class="muted">' . e(__('Without a team')) . '</span>', $noTeam) ?><?php endif; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php if ($off): ?>
  <div class="card-footer">
    <div class="off-teams"><span class="hint"><?= e(__('Off on this day')) ?>:</span>
      <?php foreach ($off as $t): $d = $day[(int) $t['id']]; ?>
        <span class="off-team"><b><?= e($name($t)) ?></b>
          <small class="muted"><?= e($d['holiday'] ?? ($d['gift'] ? __('Company day off') : __('Day off'))) ?><?= $d['in'] ? ' · ' . e(__(':n came in', [':n' => $d['in']])) : '' ?></small>
          <?php if ($canEdit): ?><button type="button" class="link-btn" data-open="day-dialog" data-values="<?= e(json_encode(['date' => $date, 'team_ids' => [(string) $t['id']], 'kind' => 'work', 'from_time' => '10:00', 'to_time' => '16:00', 'extra' => 1, 'notify' => 1])) ?>"><?= e(__('Works this day')) ?></button><?php endif; ?>
        </span>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px" id="week">
  <div class="card-header"><h2 class="nowrap"><?= e(__('Weekly hours')) ?></h2><span class="hint"><?= e(__('Each team\'s days and hours. A team with its own hours overrides its members\' shifts; a team inside a team follows the outer team unless it has its own.')) ?></span></div>
  <?php if (!$teams): ?><div class="empty-state"><?= e($branch ? __('No team has people in this branch. Choose the branch and team on each employee\'s page.') : __('No teams yet. Add the first one, e.g. "Active" in CIB, and choose its team leader.')) ?></div><?php else: ?>
  <div class="table-wrap"><table class="week-table table-compact">
    <thead><tr><th><?= e(__('Team')) ?></th>
      <?php foreach ($week as $wd): ?><th class="<?= $wd === $dow ? 'col-today' : '' ?>"><?= e(day_name($wd)) ?></th><?php endforeach; ?>
      <th class="right"><?= e(__('Grace')) ?></th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($teams as $t): $w = $t['week']; ?>
      <tr<?= $t['parent_id'] ? ' class="subteam-row"' : '' ?>><td<?= $t['parent_id'] ? ' class="subteam"' : '' ?>>
          <?php if ($t['parent_id']): ?><span class="subteam-mark" aria-hidden="true"></span><?php endif; ?>
          <b><?= e($t['name']) ?></b><?php if ($t['company'] && !is_int($company)): ?> <small class="muted"><?= e($t['company']) ?></small><?php endif; ?><br>
          <small class="muted"><?= e(match ($w['source']) {
              'own' => __('Team hours'),
              'outer' => __('Same as :team', [':team' => $t['parent']]),
              'shift' => __('Members\' shift: :name', [':name' => $w['shift']]),
              default => __('Members have different shifts'),
          }) ?> · <?= e(__(':n employees', [':n' => (int) $t['members']])) ?><?php if ($t['elsewhere'] > 0): ?> · <span class="text-warn"><?= e(__('+:n in other branches', [':n' => (int) $t['elsewhere']])) ?></span><?php endif; ?></small></td>
        <?php if ($w['source'] === 'mixed'): ?>
          <td colspan="7" class="muted"><?= e(__(':n different shifts: see each employee\'s shift, or give the team its own hours.', [':n' => $w['shifts']])) ?></td>
        <?php else: foreach ($week as $wd): $h = $w['days'][$wd] ?? null; ?>
          <td class="nowrap num<?= $wd === $dow ? ' col-today' : '' ?>"><?= $h ? e(hours_label($h)) : '<span class="day-off">' . e(__('Day off')) . '</span>' ?></td>
        <?php endforeach; endif; ?>
        <td class="right num nowrap"><?= $w['grace'] !== null ? e(__(':n min', [':n' => $w['grace']])) : '' ?></td>
        <?php if ($canEdit): ?><td class="actions"><button type="button" class="link-btn" data-open="hours-dialog" data-action="<?= e(url('/schedules/teams/' . $t['id'])) ?>"
          data-title="<?= e(__('Hours of :team', [':team' => $fullName($t)])) ?>" data-values="<?= e(json_encode($dialogValues($t))) ?>"><?= e(__('Edit')) ?></button></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<div class="card" id="special">
  <div class="card-header"><h2 class="nowrap"><?= e(__('Special days')) ?></h2><span class="hint"><?= e(__('A team stays longer, works on its day off or at other hours, or gets a day off from the company, on that date only.')) ?></span></div>
  <?php if (!$special): ?>
    <div class="empty-state"><?= e(__('No special days coming up.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Date')) ?></th><th><?= e(__('Team')) ?></th><th><?= e(__('Hours')) ?></th><th><?= e(__('Note')) ?></th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($special as $s): ?>
      <tr<?= $s['work_date'] === $date ? ' class="row-current"' : '' ?>><td class="nowrap"><a href="<?= e(url('/schedules', ['date' => $s['work_date']] + $filter)) ?>"><?= e(day_name((int) gmdate('w', wall_ts($s['work_date'] . ' 00:00:00')), false)) ?> <?= e(fmt_date($s['work_date'])) ?></a></td>
        <td><?= e($fullName($s)) ?></td>
        <td class="nowrap num"><?= $s['start_time'] !== null ? e(time_range($s['start_time'], $s['end_time'])) . ($s['extra'] ? ' <span class="badge badge-info">' . e(__('Overtime')) . '</span>' : '') : '<span class="badge badge-neutral">' . e(__('Company day off')) . '</span>' ?></td>
        <td><?= e((string) $s['note']) ?></td>
        <?php if ($canEdit): ?><td class="actions"><form method="post" action="<?= e(url('/schedules/days/' . $s['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this special day? The team goes back to its usual hours that day.')) ?>"><?= csrf_field() ?><?= $back ?><button class="link-btn danger"><?= e(__('Remove')) ?></button></form></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<dialog id="hours-dialog">
  <form method="post" action="">
    <?= csrf_field() ?><?= $back ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('Team hours')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label><?= e(__('The team works')) ?></label>
        <select name="uses" data-switch="uses">
          <option value="own"><?= e(__('Its own days and hours')) ?></option>
          <option value="shifts"><?= e(__('No hours of its own: each member\'s shift (or the outer team\'s hours)')) ?></option>
        </select></div>
      <div data-case="uses:own" class="stack" style="gap:12px">
        <table class="table-compact hours-table">
          <thead><tr><th><?= e(__('Day')) ?></th><th><?= e(__('From')) ?></th><th><?= e(__('To')) ?></th></tr></thead>
          <tbody>
          <?php foreach ($week as $wd): ?>
            <tr><td><label class="check"><input type="checkbox" name="on[]" value="<?= $wd ?>"> <?= e(day_name($wd, false)) ?></label></td>
              <td><input type="time" name="from_<?= $wd ?>" aria-label="<?= e(day_name($wd, false) . ' · ' . __('From')) ?>"></td>
              <td><input type="time" name="to_<?= $wd ?>" aria-label="<?= e(day_name($wd, false) . ' · ' . __('To')) ?>"></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="field"><label><?= e(__('Grace (minutes)')) ?> <span class="hint"><?= e(__('late arrivals within this are not counted late')) ?></span></label>
          <input type="number" name="schedule_grace" min="0" max="240" style="max-width:140px"></div>
        <p class="hint" style="margin:0"><?= e(__('Unticked days are days off. An end time before the start time ends the next morning (night work).')) ?></p>
      </div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>

<dialog id="day-dialog">
  <form method="post" action="<?= e(url('/schedules/days')) ?>">
    <?= csrf_field() ?><?= $back ?>
    <div class="card-header"><h2><?= e(__('Special day')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <div class="form-grid">
        <div class="field"><label><?= e(__('Date')) ?></label><input type="date" name="date" required></div>
        <div class="field"><label><?= e(__('To')) ?> <span class="hint"><?= e(__('optional, for a few days in a row')) ?></span></label><input type="date" name="to_date"></div>
      </div>
      <div class="field"><label><?= e(__('Teams')) ?> <span class="hint"><?= e(__('a team includes the teams inside it')) ?></span></label>
        <?php if (!$teams): ?><p class="hint" style="margin:0"><?= e(__('No teams yet.')) ?></p><?php else: ?>
        <div class="check-grid"><?php foreach ($teams as $t): ?><label class="check"><input type="checkbox" name="team_ids[]" value="<?= (int) $t['id'] ?>"> <?= e($fullName($t)) ?></label><?php endforeach; ?></div>
        <?php endif; ?></div>
      <div class="field"><label><?= e(__('That day the team')) ?></label>
        <select name="kind" data-switch="kind"><option value="work"><?= e(__('Works these hours')) ?></option><option value="off"><?= e(__('Is off: a day off from the company')) ?></option></select></div>
      <div class="form-grid" data-case="kind:work">
        <div class="field"><label><?= e(__('From')) ?></label><input type="time" name="from_time" required></div>
        <div class="field"><label><?= e(__('To')) ?></label><input type="time" name="to_time" required></div>
        <label class="check full"><input type="checkbox" name="extra" value="1" checked> <span><?= e(__('The time beyond the team\'s usual hours is overtime')) ?>
          <small class="hint"><?= e(__('Until 7 instead of 5: the two hours are overtime. On their day off: the whole day is. Nothing is taken off for not staying or not coming. Untick it when this day replaces another working day.')) ?></small>
          <?php if (!$afterShift): ?><small class="text-warn"><?= e(__('Your Settings do not count the time after the shift as overtime, so staying until 7 adds nothing until that is changed under Attendance and pay rules → Overtime.')) ?></small><?php endif; ?></span></label>
      </div>
      <p class="hint" data-case="kind:off" style="margin:0"><?= e(__('No absence and no deduction, and it is not taken from anyone\'s leave balance. Whoever comes anyway gets overtime.')) ?></p>
      <div class="field"><label><?= e(__('Note')) ?> <span class="hint"><?= e(__('optional')) ?></span></label><input type="text" name="note" maxlength="160" placeholder="<?= e(__('e.g. the bank asked for Friday collections')) ?>"></div>
      <label class="check"><input type="checkbox" name="notify" value="1"> <?= e(__('Tell the team\'s employees (the bell, and email when it is on)')) ?></label>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
