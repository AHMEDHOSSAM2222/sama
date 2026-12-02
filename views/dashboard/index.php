<?php
use App\Services\DeviceService;

$stat = static fn (string $label, int $value, string $color, string $href) =>
    '<a class="stat" href="' . e($href) . '"><div class="stat-label"><span class="stat-dot" style="background:' . $color . '"></span>'
    . e(__($label)) . '</div><div class="stat-value">' . $value . '</div></a>';
$day = url('/attendance', ['date' => today()]);
$maxScheduled = max([1, ...array_column($week, 'scheduled')]);
?>
<div class="stats">
  <?= $stat('Employees', $counts['total'], 'var(--muted)', url('/employees')) ?>
  <?= $stat('Present', $counts['present'], 'var(--ok)', url('/attendance', ['date' => today(), 'status' => 'present'])) ?>
  <?= $stat('Late', $counts['late'], 'var(--warn)', url('/attendance', ['date' => today(), 'status' => 'late'])) ?>
  <?= $stat('Absent', $counts['absent'], 'var(--danger)', url('/attendance', ['date' => today(), 'status' => 'absent'])) ?>
  <?= $stat('On leave', $counts['leave'], 'var(--info)', url('/attendance', ['date' => today(), 'status' => 'leave'])) ?>
  <?= $stat('Not yet in', $counts['pending'], 'var(--faint)', url('/attendance', ['date' => today(), 'status' => 'pending'])) ?>
  <?= $stat('At work now', $inside, 'var(--primary)', $day) ?>
</div>

<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Last 7 days')) ?></h2><a class="btn btn-sm" href="<?= e(url('/attendance/monthly')) ?>"><?= e(__('Monthly report')) ?></a></div>
      <div class="card-body">
        <div class="bars">
          <?php foreach ($week as $date => $w): $h = static fn ($n) => round($n / $maxScheduled * 100, 1); ?>
            <div class="bar-col" title="<?= e($date) ?>: <?= e(__('Present')) ?> <?= $w['present'] ?>, <?= e(__('Late')) ?> <?= $w['late'] ?>, <?= e(__('Absent')) ?> <?= $w['absent'] ?>">
              <div class="bar-stack">
                <div class="bar-seg" style="height:<?= $h($w['present']) ?>%;background:var(--ok)"></div>
                <div class="bar-seg" style="height:<?= $h($w['late']) ?>%;background:var(--warn)"></div>
                <div class="bar-seg" style="height:<?= $h($w['absent']) ?>%;background:var(--danger)"></div>
              </div>
              <div class="bar-label"><?= e(day_name((int) gmdate('w', wall_ts($date . ' 00:00:00')))) ?> <?= e(substr($date, 8, 2)) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="legend">
          <span><i class="stat-dot" style="background:var(--ok)"></i><?= e(__('Present')) ?></span>
          <span><i class="stat-dot" style="background:var(--warn)"></i><?= e(__('Late')) ?></span>
          <span><i class="stat-dot" style="background:var(--danger)"></i><?= e(__('Absent')) ?></span>
        </div>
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
      <?php endif; ?>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Requests waiting for HR')) ?></h2>
        <small class="muted"><?= e(__(':n waiting in total', [':n' => $pendingTotal])) ?></small>
        <a class="btn btn-sm" href="<?= e(url('/approvals')) ?>"><?= e(__('Approvals')) ?></a></div>
      <?php if (!$requests): ?>
        <div class="card-body muted"><?= e(__('No pending requests.')) ?></div>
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
