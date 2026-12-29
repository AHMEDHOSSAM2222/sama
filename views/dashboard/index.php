<?php
/**
 * @var array $branches  ['all' => totals, 'list' => one row per branch] head count and today's attendance
 * @var list<array> $waiting  the first requests waiting for this user ($waitingCount: all of them)
 * @var list<array> $streaks  employees absent $minStreak+ working days in a row
 */
use App\Core\Auth;
use App\Services\Workflow;

// Today's parts, in the order they follow each other around the ring; colours are the chart tokens in app.css
$parts = [
    'present' => __('Present on time'),
    'late'    => __('Late'),
    'absent'  => __('Absent'),
    'leave'   => __('On leave or mission'),
    'pending' => __('Not yet in'),
    'off'     => __('Day off'),
];
$all = $branches['all'];
$list = $branches['list'];
$came = static fn (array $g) => $g['present'] + $g['late'];
$arcs = static fn (array $g, string $who = '') => array_map(static fn ($k, $label) => [$g[$k], '--c-' . $k, ($who !== '' ? $who . ' · ' : '') . $label], array_keys($parts), $parts);
$today = today();
$people = Auth::can('employees');
?>
<div class="home">
  <div class="home-main">
    <section class="day-now">
      <?= ring($arcs($all), '<b>' . number_format($came($all)) . '</b><span>' . e(__('of :n came in', [':n' => number_format($all['total'])])) . '</span>', '', __(':came of :n came in', [':came' => number_format($came($all)), ':n' => number_format($all['total'])])) ?>
      <ul class="day-rows">
        <?php foreach ($parts as $key => $label): if (!$all[$key] && in_array($key, ['pending', 'off'], true)) continue;
            $status = in_array($key, ['present', 'late', 'absent', 'pending'], true) ? url('/attendance', ['date' => $today, 'status' => $key]) : ''; $tag = $status ? 'a' : 'div'; ?>
          <li><<?= $tag ?><?= $status ? ' href="' . e($status) . '"' : '' ?>><i style="background:var(--c-<?= $key ?>)"></i><span><?= e($label) ?></span><b><?= number_format($all[$key]) ?></b></<?= $tag ?>></li>
        <?php endforeach; ?>
        <li class="total"><a href="<?= e(url($people ? '/employees' : '/attendance')) ?>"><span></span><span><?= e(__('Total employees')) ?></span><b><?= number_format($all['total']) ?></b></a></li>
      </ul>
    </section>

    <?php if ($list): ?>
    <section aria-label="<?= e(__('Employees in each branch')) ?>">
      <div class="branch-rings">
        <?php foreach ($list as $g): $href = $people ? $g['people'] : ($g['href'] ?: url('/attendance')); // who only sees attendance (the CEO): that branch's day ?>
          <a class="branch-ring" href="<?= e($href) ?>"><?= ring($arcs($g, $g['label']), '<b>' . number_format($came($g)) . '</b>', 'ring-small') ?>
            <span><b><?= e($g['label']) ?></b> <small><?= e(__(':came of :n came in', [':came' => number_format($came($g)), ':n' => number_format($g['total'])])) ?></small></span></a>
        <?php endforeach; ?>
      </div>
      <details class="viz-table">
        <summary><?= e(__('Show as a table')) ?></summary>
        <div class="table-wrap"><table>
          <thead><tr><th><?= e(__('Branch')) ?></th><th class="right"><?= e(__('Employees')) ?></th><?php foreach ($parts as $label): ?><th class="right"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
          <tbody>
            <?php foreach ($list as $g): ?>
              <tr><td><?= $g['href'] ? '<a href="' . e($g['href']) . '">' . e($g['label']) . '</a>' : e($g['label']) ?></td><td class="right num"><?= number_format($g['total']) ?></td><?php foreach (array_keys($parts) as $key): ?><td class="right num"><?= number_format($g[$key]) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot><tr><td><?= e(__('Total')) ?></td><td class="right num"><?= number_format($all['total']) ?></td><?php foreach (array_keys($parts) as $key): ?><td class="right num"><?= number_format($all[$key]) ?></td><?php endforeach; ?></tr></tfoot>
        </table></div>
      </details>
    </section>
    <?php endif; ?>

    <?php if ($teams || $teamsOff): $now = now(); ?>
    <section class="home-teams" id="teams-today">
      <div class="home-title"><h2><?= e(__('Teams working today')) ?></h2>
        <?php if ($teamsOff): ?><small><?= e(__(':n off today', [':n' => $teamsOff])) ?></small><?php endif; ?>
        <a href="<?= e(url('/schedules')) ?>"><?= e(__('Team hours')) ?></a></div>
      <?php if (!$teams): ?><p class="muted"><?= e(__('No team works today.')) ?></p><?php else: ?>
      <div class="table-wrap"><table class="plain-table">
        <thead><tr><th><?= e(__('Team')) ?></th><th><?= e(__('Client')) ?></th><th><?= e(__('Team leader')) ?></th><th><?= e(__('Hours')) ?></th><th><?= e(__('Came in')) ?></th><th><?= e(__('Late')) ?></th><th><?= e(__('Absent')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($teams as $t): $d = $t['day']; ?>
          <tr><td><a href="<?= e(url('/attendance', ['date' => $today, 'team_id' => $t['id']] + ($t['company_id'] ? ['company_id' => $t['company_id']] : []))) ?>"><b><?= e(($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name']) ?></b></a></td>
            <td><?= e($t['company'] ?? '') ?></td>
            <td><?= e($t['leader'] ?? '') ?></td>
            <td class="nowrap num"><?= e(implode(' · ', array_keys($d['hours']))) ?><?php if ($d['special']): ?> <span class="badge badge-info"><?= e($d['extra'] ? __('Overtime') : __('Special day')) ?></span><?php endif; ?><?php if ($now < $d['start']): ?> <small><?= e(__('Not started')) ?></small><?php endif; ?></td>
            <td class="nowrap num"><b><?= $d['in'] ?></b> <small><?= e(__('of :n', [':n' => $d['working']])) ?></small></td>
            <td class="num <?= $d['late'] ? 'text-warn' : 'zero' ?>"><?= $d['late'] ? '<b>' . $d['late'] . '</b>' : 0 ?></td>
            <td class="num <?= $d['absent'] ? 'text-danger' : 'zero' ?>"><?= $d['absent'] ? '<b>' . $d['absent'] . '</b>' : 0 ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>

  <aside class="home-side">
    <?php if ($waiting): ?>
    <section id="waiting">
      <div class="home-title"><h2><?= e(__('Requests waiting for you (:n)', [':n' => $waitingCount])) ?></h2>
        <a href="<?= e(url('/approvals')) ?>"><?= e(__('View all')) ?></a></div>
      <?php foreach ($waiting as $item): $r = $item['request']; $type = $item['request_type']; ?>
      <div class="ask-card"><b><?= e(full_name($item)) ?></b><?= e(__(', ')) ?><?= e(match ($type) { 'leave' => $r['type_name'], 'permission' => permission_kind($r['kind']), default => __('Mission') . ': ' . $r['destination'] }) ?>
        <small><?php if ($type === 'permission'): ?><?= e(fmt_day($r['permission_date'])) ?><?= e(__(', ')) ?><bdi><?= e(time_range($r['from_time'], $r['to_time'])) ?></bdi>
          <?php else: ?><?= e($r['end_date'] !== $r['start_date'] ? __(':from to :to', [':from' => fmt_day($r['start_date']), ':to' => fmt_day($r['end_date'])]) : fmt_day($r['start_date'])) ?><?= $type === 'leave' ? e(__(', ') . days_label($r['days'])) : '' ?><?php endif; ?></small>
        <?php foreach ($type === 'leave' ? $balances[$item['employee_id']] ?? [] : [] as $b): if ((int) $b['type']['id'] !== (int) $r['leave_type_id'] || $b['remaining'] === null) continue; ?>
          <small><?= e(__('Balance after approval')) ?>: <?= e(days_label($b['remaining'])) ?></small>
        <?php endforeach; ?>
        <?php if (!empty($r['attachment'])): ?><small><?= leave_attachment($r, $type) ?></small><?php endif; ?>
        <?php if (Workflow::canAct($item, Auth::user())): ?>
        <form method="post" action="<?= e(url("/approvals/$type/{$item['request_id']}/approve")) ?>"><?= csrf_field() ?>
          <button class="btn btn-primary"><?= e(__('Approve')) ?></button>
          <button class="btn" formaction="<?= e(url("/approvals/$type/{$item['request_id']}/reject")) ?>"><?= e(__('Reject')) ?></button></form>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section id="streaks">
      <div class="home-title"><h2><?= e(__('Absence streaks')) ?></h2></div>
      <?php if (!$streaks): ?>
        <p class="muted" style="margin:0"><?= e(__('Nobody has been absent :n working days in a row.', [':n' => $minStreak])) ?></p>
      <?php else: $every = input('streaks') === 'all'; ?>
        <p class="hint" style="margin:-8px 0 4px"><?= e(__('absent :n working days in a row or more', [':n' => $minStreak])) ?></p>
        <ul class="follow">
        <?php foreach ($every ? $streaks : array_slice($streaks, 0, $waiting ? 6 : 12) as $s): $emp = $s['employee']; $last = $lastSeen[$emp['id']] ?? null; ?>
          <li><span><a href="<?= e(employee_url($emp['id'])) ?>"><b><?= e(full_name($emp)) ?></b></a> <small style="display:inline"><?= e($emp['code']) ?></small>
              <small><span class="text-danger"><?= e(__($s['more'] ? 'over :n working days' : ':n working days', [':n' => $s['days']])) ?></span><?= $s['more'] ? '' : e(__(', ') . __('since :date', [':date' => fmt_day($s['since'])])) ?></small>
              <small><?= e(implode(__(', '), array_filter([$emp['branch'], org_label($emp['company'], null, $emp['team'])]))) ?></small>
              <small><?= e(__('Last attendance')) ?>: <?= e($last ? fmt_day($last) : __('Never')) ?></small></span>
            <a class="btn btn-sm" href="<?= e(url('/attendance/employee/' . $emp['id'])) ?>"><?= e(__('Attendance')) ?></a></li>
        <?php endforeach; ?>
        </ul>
        <?php if (!$every && count($streaks) > ($waiting ? 6 : 12)): ?><p><a href="<?= e(url('/', ['streaks' => 'all'])) ?>#streaks"><?= e(__('See all :n', [':n' => count($streaks)])) ?></a></p><?php endif; ?>
      <?php endif; ?>
    </section>
  </aside>
</div>
