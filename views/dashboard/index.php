<?php
use App\Services\DeviceService;

/**
 * @var array $counts  today's tiles
 * @var array $groups  head count and today's attendance: all / branch / company / department / team
 * @var array $week    last 7 days
 * @var list<array> $streaks  employees absent $minStreak+ working days in a row
 */
$stat = static fn (string $label, int $value, string $color, string $href, string $extra = '') =>
    '<a class="stat' . $extra . '" href="' . e($href) . '"><div class="stat-label"><span class="stat-dot" style="background:' . $color . '"></span>'
    . e($label) . '</div><div class="stat-value">' . number_format($value) . '</div></a>';
$day = url('/attendance', ['date' => today()]);

// Today's buckets, in the order they are stacked; colours are the chart tokens in app.css
$parts = [
    'present' => __('Present'),
    'late'    => __('Late'),
    'absent'  => __('Absent'),
    'leave'   => __('On leave or mission'),
    'pending' => __('Not yet in'),
    'off'     => __('Day off'),
];
$all = $groups['all'];
$came = $all['present'] + $all['late'];
$due = $came + $all['absent'];
$pct = static fn (int $n, int $of) => $of > 0 ? (int) round($n / $of * 100) : 0;

/** Legend for the stacked charts: a swatch, the name and (optionally) the count. */
$legend = static function (array $counts, bool $numbers = true) use ($parts): string {
    $out = '<div class="viz-legend">';
    foreach ($parts as $key => $label) {
        if (!$counts[$key]) {
            continue; // only what is drawn
        }
        $out .= '<span><i class="swatch" style="background:var(--c-' . $key . ')"></i>' . e($label)
            . ($numbers ? ' <b>' . number_format($counts[$key]) . '</b>' : '') . '</span>';
    }
    return $out . '</div>';
};

/** One horizontal bar per group (one colour), largest first, the count at the end. */
$hbars = static function (array $rows): string {
    if (!$rows) {
        return '<div class="card-body muted">' . e(__('Nothing to show yet.')) . '</div>';
    }
    $max = max(1, ...array_column($rows, 'total'));
    $out = '<ul class="hbars">';
    foreach ($rows as $r) {
        $tag = $r['href'] ? 'a href="' . e($r['href']) . '"' : 'div';
        $out .= '<li><' . $tag . ' class="hbar-row" data-tip="' . e(number_format($r['total'])) . '" data-tip-label="' . e($r['label']) . '">'
            . '<span class="hbar-label">' . e($r['label']) . '</span>'
            . '<span class="hbar-track"><span class="hbar-fill" style="width:' . round($r['total'] / $max * 100, 2) . '%"></span></span>'
            . '<span class="hbar-value">' . number_format($r['total']) . '</span></' . ($r['href'] ? 'a' : 'div') . '></li>';
    }
    return $out . '</ul>';
};
?>
<div class="stats stats-8">
  <?= $stat(__('Employees'), $counts['total'], 'var(--muted)', url('/employees')) ?>
  <?= $stat(__('Present'), $counts['present'] + $counts['late'], 'var(--c-present)', url('/attendance', ['date' => today()])) ?>
  <?= $stat(__('Late'), $counts['late'], 'var(--c-late)', url('/attendance', ['date' => today(), 'status' => 'late'])) ?>
  <?= $stat(__('Absent'), $counts['absent'], 'var(--c-absent)', url('/attendance', ['date' => today(), 'status' => 'absent'])) ?>
  <?= $stat(__('On leave'), $counts['leave'], 'var(--c-leave)', url('/attendance', ['date' => today(), 'status' => 'leave'])) ?>
  <?= $stat(__('Not yet in'), $counts['pending'], 'var(--c-pending)', url('/attendance', ['date' => today(), 'status' => 'pending'])) ?>
  <?= $stat(__('At work now'), $inside, 'var(--primary)', $day) ?>
  <?= $stat(__('Absence streaks'), count($streaks), 'var(--c-absent)', '#streaks', $streaks ? ' stat-alert' : '') ?>
</div>

<div class="grid grid-2">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Today\'s attendance')) ?></h2><a class="btn btn-sm" href="<?= e($day) ?>"><?= e(__('Daily report')) ?></a></div>
    <div class="card-body">
      <div class="viz-hero-row">
        <div class="viz-hero"><?= $due ? $pct($came, $due) . '%' : '—' ?></div>
        <p class="muted" style="margin:0"><?= $due
            ? e(__(':came of :due employees due so far came in', [':came' => number_format($came), ':due' => number_format($due)]))
            : e(__('Nobody was due at work yet today.')) ?></p>
      </div>
      <?php if ($all['total']): ?>
        <div class="seg-bar" role="img" aria-label="<?= e(implode(', ', array_map(static fn ($k) => $parts[$k] . ' ' . $all[$k], array_keys(array_filter($parts, static fn ($_, $k) => $all[$k] > 0, ARRAY_FILTER_USE_BOTH))))) ?>">
          <?php foreach ($parts as $key => $label): if (!$all[$key]) continue; $share = $all[$key] / $all['total']; ?>
            <span class="seg seg-<?= $key ?>" style="flex-grow:<?= $all[$key] ?>" tabindex="0"
                  data-tip="<?= e(number_format($all[$key]) . ' · ' . $pct($all[$key], $all['total']) . '%') ?>" data-tip-label="<?= e($label) ?>"><?= $share >= 0.12 ? $pct($all[$key], $all['total']) . '%' : '' ?></span>
          <?php endforeach; ?>
        </div>
        <?= $legend($all) ?>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2><?= e(__('Branches today')) ?></h2><small class="muted"><?= e(__('employees in each branch and who came in')) ?></small></div>
    <div class="card-body">
      <?php if (!$groups['branch']): ?>
        <p class="muted" style="margin:0"><?= e(__('Nothing to show yet.')) ?></p>
      <?php else: $max = max(1, ...array_column($groups['branch'], 'total')); ?>
        <ul class="hbars hbars-stacked">
          <?php foreach ($groups['branch'] as $g): $tag = $g['href'] ? 'a' : 'div'; ?>
            <li><<?= $tag ?> class="hbar-row"<?= $g['href'] ? ' href="' . e($g['href']) . '"' : '' ?>
                aria-label="<?= e($g['label'] . ': ' . __(':n employees', [':n' => $g['total']]) . ', ' . __('Present') . ' ' . ($g['present'] + $g['late']) . ', ' . __('Absent') . ' ' . $g['absent']) ?>">
              <span class="hbar-label"><?= e($g['label']) ?>
                <small><?= e(__(':came of :n came in', [':came' => number_format($g['present'] + $g['late']), ':n' => number_format($g['total'])])) ?></small></span>
              <span class="hbar-track" style="width:<?= round($g['total'] / $max * 100, 2) ?>%">
                <?php foreach ($parts as $key => $label): if (!$g[$key]) continue; ?>
                  <span class="seg seg-<?= $key ?>" style="flex-grow:<?= $g[$key] ?>" data-tip="<?= e(number_format($g[$key])) ?>" data-tip-label="<?= e($g['label'] . ' · ' . $label) ?>"></span>
                <?php endforeach; ?>
              </span>
              <span class="hbar-value"><?= number_format($g['total']) ?></span>
            </<?= $tag ?>></li>
          <?php endforeach; ?>
        </ul>
        <?= $legend(array_map(static fn ($k) => array_sum(array_column($groups['branch'], $k)), array_combine(array_keys($parts), array_keys($parts))), false) ?>
        <details class="viz-table">
          <summary><?= e(__('Show as a table')) ?></summary>
          <div class="table-wrap"><table>
            <thead><tr><th><?= e(__('Branch')) ?></th><th class="right"><?= e(__('Employees')) ?></th><?php foreach ($parts as $label): ?><th class="right"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($groups['branch'] as $g): ?>
              <tr><td><?= e($g['label']) ?></td><td class="right num"><?= number_format($g['total']) ?></td><?php foreach (array_keys($parts) as $key): ?><td class="right num"><?= number_format($g[$key]) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?></tbody>
          </table></div>
        </details>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="grid grid-3" style="margin-top:16px">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Employees by company / bank')) ?></h2></div>
    <div class="card-body"><?= $hbars($groups['company']) ?></div>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Employees by department')) ?></h2></div>
    <div class="card-body"><?= $hbars($groups['department']) ?></div>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Employees by team')) ?></h2><a class="btn btn-sm" href="<?= e(url('/teams')) ?>"><?= e(__('Teams')) ?></a></div>
    <div class="card-body"><?= $groups['team'] ? $hbars($groups['team']) : '<p class="muted" style="margin:0">' . e(__('No teams yet.')) . '</p>' ?></div>
  </div>
</div>

<div class="grid grid-sidebar" style="margin-top:16px">
  <div class="stack">
    <div class="card" id="streaks">
      <div class="card-header"><h2><?= e(__('Absence streaks')) ?></h2>
        <small class="muted"><?= e(__('absent :n working days in a row or more', [':n' => $minStreak])) ?></small>
        <?php if ($streaks): ?><span class="badge badge-absent"><?= count($streaks) ?></span><?php endif; ?></div>
      <?php if (!$streaks): ?>
        <div class="card-body muted"><?= e(__('Nobody has been absent :n working days in a row.', [':n' => $minStreak])) ?></div>
      <?php else: ?>
        <div class="table-wrap"><table>
          <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Absent for')) ?></th><th><?= e(__('Last attendance')) ?></th><th></th></tr></thead>
          <tbody>
          <?php $allStreaks = input('streaks') === 'all'; foreach ($allStreaks ? $streaks : array_slice($streaks, 0, 25) as $s): $emp = $s['employee']; $last = $lastSeen[$emp['id']] ?? null; ?>
            <tr>
              <td style="min-width:13rem"><a href="<?= e(url('/employees/' . $emp['id'])) ?>"><b><?= e(full_name($emp)) ?></b></a> <small class="muted"><?= e($emp['code']) ?></small>
                <?php if ($where = org_label($emp['company'], $emp['branch'], $emp['team'])): ?><br><small class="muted"><?= e($where) ?></small><?php endif; ?></td>
              <td><span class="badge badge-absent"><?= e(__($s['more'] ? 'over :n working days' : ':n working days', [':n' => $s['days']])) ?></span>
                <br><small class="muted nowrap"><?= $s['more'] ? e(__('more than 3 months')) : e(__('since :date', [':date' => fmt_date($s['since'])])) ?></small></td>
              <td class="nowrap"><?= $last ? e(fmt_date($last)) : '<span class="muted">' . e(__('Never')) . '</span>' ?></td>
              <td class="actions"><a class="btn btn-sm" href="<?= e(url('/attendance/employee/' . $emp['id'])) ?>"><?= e(__('Attendance')) ?></a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php if (!$allStreaks && count($streaks) > 25): ?><div class="card-footer"><a href="<?= e(url('/', ['streaks' => 'all'])) ?>#streaks"><?= e(__('See all :n', [':n' => count($streaks)])) ?></a></div><?php endif; ?>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Last 7 days')) ?></h2><a class="btn btn-sm" href="<?= e(url('/attendance/monthly')) ?>"><?= e(__('Monthly report')) ?></a></div>
      <div class="card-body">
        <?php $maxDue = max(1, ...array_values(array_map(static fn ($w) => $w['present'] + $w['late'] + $w['absent'], $week))); ?>
        <div class="cols" role="img" aria-label="<?= e(__('Last 7 days')) ?>">
          <?php foreach ($week as $date => $w): $wDue = $w['present'] + $w['late'] + $w['absent']; $h = static fn ($n) => round($n / $maxDue * 100, 2); ?>
            <div class="col">
              <span class="col-cap"><?= $wDue ? $pct($w['present'] + $w['late'], $wDue) . '%' : '' ?></span>
              <div class="col-plot">
                <div class="col-stack" style="height:<?= $h($wDue) ?>%">
                  <?php foreach (['absent', 'late', 'present'] as $key): if (!$w[$key]) continue; ?>
                    <span class="seg seg-<?= $key ?>" style="flex-grow:<?= $w[$key] ?>" data-tip="<?= e(number_format($w[$key])) ?>" data-tip-label="<?= e(fmt_date($date) . ' · ' . $parts[$key]) ?>"></span>
                  <?php endforeach; ?>
                </div>
              </div>
              <span class="col-label"><span><?= e(day_name((int) gmdate('w', wall_ts($date . ' 00:00:00')))) ?></span> <b><?= e(substr($date, 8, 2)) ?></b></span>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="viz-legend">
          <?php foreach (['present', 'late', 'absent'] as $key): ?><span><i class="swatch" style="background:var(--c-<?= $key ?>)"></i><?= e($parts[$key]) ?></span><?php endforeach; ?>
          <span class="muted"><?= e(__('% = came in out of those due')) ?></span>
        </div>
        <details class="viz-table">
          <summary><?= e(__('Show as a table')) ?></summary>
          <div class="table-wrap"><table>
            <thead><tr><th><?= e(__('Date')) ?></th><th class="right"><?= e(__('Present')) ?></th><th class="right"><?= e(__('Late')) ?></th><th class="right"><?= e(__('Absent')) ?></th></tr></thead>
            <tbody><?php foreach ($week as $date => $w): ?><tr><td><?= e(fmt_date($date)) ?></td><td class="right num"><?= $w['present'] ?></td><td class="right num"><?= $w['late'] ?></td><td class="right num"><?= $w['absent'] ?></td></tr><?php endforeach; ?></tbody>
          </table></div>
        </details>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Absent today')) ?></h2><span class="badge badge-absent"><?= count($absentees) ?></span></div>
      <?php if (!$absentees): ?>
        <div class="card-body muted"><?= e(__('Nobody is absent so far today.')) ?></div>
      <?php else: ?>
        <div class="table-wrap"><table>
          <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Department')) ?></th><th><?= e(__('Shift')) ?></th><th></th></tr></thead>
          <tbody>
          <?php foreach (array_slice($absentees, 0, 10) as $a): ?>
            <tr>
              <td><a href="<?= e(url('/employees/' . $a['id'])) ?>"><?= e(full_name($a)) ?></a> <small class="muted"><?= e($a['code']) ?></small></td>
              <td><?= e($a['department'] ?? '—') ?></td>
              <td class="nowrap"><?= e($a['shift']['label']) ?></td>
              <td class="actions"><a class="btn btn-sm" href="<?= e(url('/attendance/logs', ['employee_id' => $a['id']])) ?>"><?= e(__('Add punch')) ?></a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php if (count($absentees) > 10): ?><div class="card-footer"><a href="<?= e(url('/attendance', ['date' => today(), 'status' => 'absent'])) ?>"><?= e(__('See all :n', [':n' => count($absentees)])) ?></a></div><?php endif; ?>
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Requests waiting for HR')) ?></h2>
        <small class="muted"><?= e(__(':n waiting in total', [':n' => $pendingTotal])) ?></small>
        <a class="btn btn-sm" href="<?= e(url('/approvals')) ?>"><?= e(__('Approvals')) ?></a></div>
      <?php if (!$requests): ?>
        <div class="card-body muted"><?= e(__('Nothing is waiting for HR right now.')) ?></div>
      <?php else: ?>
        <div class="table-wrap"><table>
          <tbody>
          <?php foreach ($requests as $p): $r = $p['request']; ?>
            <tr>
              <td><span class="type-pill"><?= e(['leave' => __('Leave'), 'permission' => __('Permission'), 'mission' => __('Mission')][$p['request_type']]) ?></span><b><?= e(full_name($p)) ?></b></td>
              <td class="nowrap"><?php if ($p['request_type'] === 'leave'): ?><?= e($r['type_name']) ?> · <?= e(fmt_date($r['start_date'])) ?> · <?= e(days_label($r['days'])) ?>
                <?php elseif ($p['request_type'] === 'permission'): ?><?= e(fmt_date($r['permission_date'])) ?> · <?= e(substr($r['from_time'], 0, 5)) ?>–<?= e(substr($r['to_time'], 0, 5)) ?>
                <?php else: ?><?= e($r['destination']) ?> · <?= e(fmt_date($r['start_date'])) ?><?php endif; ?></td>
              <td class="actions">
                <form method="post" action="<?= e(url('/approvals/' . $p['request_type'] . '/' . $p['request_id'] . '/approve')) ?>"><?= csrf_field() ?><button class="btn btn-sm" title="<?= e(__('Approve')) ?>"><?= icon('check') ?></button></form>
                <form method="post" action="<?= e(url('/approvals/' . $p['request_type'] . '/' . $p['request_id'] . '/reject')) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-danger" title="<?= e(__('Reject')) ?>"><?= icon('x') ?></button></form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </div>
  </div>

  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Live punches')) ?></h2><a class="btn btn-sm" href="<?= e(url('/attendance/logs')) ?>"><?= e(__('Punch log')) ?></a></div>
      <ul class="feed" data-live-feed="<?= e(url('/dashboard/live')) ?>"
          data-first="<?= e($punches ? substr($punches[0]['punch_time'], 0, 10) . fmt_time($punches[0]['punch_time']) . full_name($punches[0]) : '') ?>">
        <?php if (!$punches): ?><li class="muted"><?= e(__('No punches yet')) ?></li><?php endif; ?>
        <?php foreach ($punches as $p): ?>
          <li>
            <span class="time"><?= e(fmt_time($p['punch_time'])) ?></span>
            <span class="who"><b><?= e(full_name($p)) ?></b><small><?= e(source_label($p['source'])) ?><?= $p['device_name'] ? ' · ' . e($p['device_name']) : '' ?></small></span>
            <small class="muted"><?= e(substr($p['punch_time'], 0, 10)) ?></small>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Fingerprint terminals')) ?></h2><a class="btn btn-sm" href="<?= e(url('/devices')) ?>"><?= e(__('Manage')) ?></a></div>
      <?php if (!$devices): ?>
        <div class="card-body muted"><?= e(__('No terminals yet. Point a ZKTeco terminal to this server and it will appear here.')) ?></div>
      <?php endif; ?>
      <?php foreach ($devices as $d): $online = DeviceService::isOnline($d['last_seen_at']); ?>
        <div class="device-row">
          <?= icon('device') ?>
          <div style="flex:1;min-width:0"><b><?= e($d['name']) ?></b><br><small class="mono"><?= e($d['serial_number']) ?></small></div>
          <?php if (!$d['approved']): ?>
            <span class="badge badge-pending"><?= e(__('Pending approval')) ?></span>
          <?php else: ?>
            <span class="badge <?= $online ? 'badge-online' : 'badge-offline' ?>" data-device-status="<?= (int) $d['id'] ?>"><span class="dot"></span> <?= e(__($online ? 'Online' : 'Offline')) ?></span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
