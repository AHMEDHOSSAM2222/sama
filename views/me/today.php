<?php
use App\Core\Settings;
if ($browserPunch) {
    push_script('js/fingerprint.js');
}
$next = count($punches) % 2 === 0 ? 'in' : 'out';
[$dayFrom, $dayTo] = $day['extra'] ? [$day['plan_start'], $day['plan_end']] : [$day['shift_start'], $day['shift_end']];
$needed = max(1, intdiv(wall_ts($dayTo) - wall_ts($dayFrom), 60));
$done = $day['open'] && $day['in'] ? max(0, intdiv(wall_ts(now()) - wall_ts($day['in']), 60)) : $day['worked']; // still at work: since they came in
$rest = ($day['offday'] && !$day['extra']) || in_array($day['status'], ['leave', 'mission'], true);
$canPunch = $selfPunch && $ipAllowed && $passkeys > 0 && $emp['status'] === 'active';
?>
<div class="my-day">
  <section class="day-hero">
    <?= ring([[min($done, $needed), '--primary'], [max(0, $needed - $done), '--ring-track']], $day['in'] || !$rest
        ? '<b>' . e(fmt_used($done)) . '</b><span>' . e(__('of :n hours', [':n' => fmt_used($needed)])) . '</span><small>' . e($day['in'] ? __('In at :t', [':t' => fmt_time($day['in'])]) : __('No punch yet')) . '</small>'
        : '<span>' . e(['leave' => __('On leave'), 'mission' => __('Mission'), 'holiday' => __('Holiday'), 'company_off' => __('Company day off')][$day['status']] ?? __('Day off')) . '</span>') ?>
    <?php if ($browserPunch): ?>
      <div class="clock" data-clock data-tz="<?= e(Settings::get('timezone')) ?>" data-now="<?= time() * 1000 ?>" data-date-target="clock-date"><?= e(time12(date('H:i:s'), true)) ?></div>
      <div class="clock-date" id="clock-date"><?= e(fmt_date(today())) ?></div>
      <button type="button" class="fp-button<?= $next === 'out' ? ' out' : '' ?>" data-fp-punch <?= $canPunch ? '' : 'disabled' ?> aria-label="<?= e(__('Punch with fingerprint')) ?>"><?= icon('fingerprint') ?></button>
      <div class="punch-label"><?= e($next === 'in' ? __('Touch to check in') : __('Touch to check out')) ?></div>
      <div class="punch-result" data-fp-result></div>
      <?php if (!$selfPunch): ?>
        <p><?= e(__('Punching from personal devices is disabled. Please use a fingerprint terminal.')) ?></p>
      <?php elseif (!$ipAllowed): ?>
        <p><?= e(__('You can only punch from the office network.')) ?></p>
      <?php elseif (!$passkeys): ?>
        <p><a class="btn btn-primary" href="<?= e(url('/me/fingerprint')) ?>"><?= icon('plus') ?> <?= e(__('Register your fingerprint first')) ?></a></p>
      <?php endif; ?>
      <div class="alert alert-warn hidden" data-fp-unsupported style="margin:12px 0 0"><?= e(__('Fingerprint needs HTTPS (or localhost).')) ?></div>
    <?php else: ?>
      <p data-terminal-only><?= e(__('Punch in and out at the fingerprint terminal. Your punches show here.')) ?></p>
    <?php endif; ?>
  </section>
  <section class="my-day-side">
    <nav class="quick" aria-label="<?= e(__('New request')) ?>">
      <a href="<?= e(url('/me/leaves')) ?>"><?= icon('leave') ?><?= e(__('Leave')) ?></a>
      <a href="<?= e(url('/me/permissions')) ?>"><?= icon('clock') ?><?= e(__('Permission')) ?></a>
      <a href="<?= e(url('/me/missions')) ?>"><?= icon('globe') ?><?= e(__('Mission')) ?></a>
    </nav>
    <ul class="lines">
      <?php foreach ($pending as $p): ?>
      <li><a href="<?= e(url($p['href'])) ?>"><?= e($p['label'] . __(', ') . fmt_day($p['date'])) ?></a><b class="text-warn"><?= e(__('Waiting for')) ?> <?= e($p['at']) ?></b></li>
      <?php endforeach; ?>
      <?php foreach ($balances as $b): if ($b['remaining'] === null || (float) $b['entitled'] <= 0) continue; ?>
      <li><span><?= e(__('Balance of :type', [':type' => $b['type']['name']])) ?></span><b><?= e(days_label($b['remaining'])) ?></b></li>
      <?php endforeach; ?>
      <?php if ($usage['max_minutes'] > 0): ?>
      <li><span><?= e(__('Permissions left this month')) ?></span><b><?= e(__(':n hours', [':n' => fmt_used(max(0, $usage['max_minutes'] - $usage['minutes']))])) ?></b></li>
      <?php endif; ?>
      <li><span><?= e(__('Late this month')) ?></span><b><?= $month['late_days'] ? e(days_label($month['late_days'])) : e(__('None')) ?></b></li>
      <li><span><?= e(__('Absent this month')) ?></span><b<?= $month['absent'] > 0 ? ' class="text-danger"' : '' ?>><?= $month['absent'] > 0 ? e(days_label($month['absent'])) : e(__('None')) ?></b></li>
    </ul>
  </section>
</div>

<div class="grid grid-2">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Today')) ?></h2><?= status_badge($day['status']) ?></div>
      <div class="card-body">
        <dl class="dl">
          <dt><?= e(__('Hours today')) ?></dt><dd><?= e(day_hours($day)) ?><?= ($note = special_note($day)) !== '' ? ' <span class="badge badge-info">' . e($note) . '</span>' : '' ?></dd>
          <dt><?= e(__('Shift')) ?></dt><dd><?= e($emp['shift']['name']) ?> · <small class="muted"><?= e($emp['shift']['label']) ?></small></dd>
          <dt><?= e(__('Check in')) ?></dt><dd><?= e(fmt_time($day['in'])) ?><?= $day['late'] ? ' <span class="badge badge-late">' . e(__('Late')) . ' ' . e(fmt_minutes($day['late'])) . '</span>' : '' ?><?= $day['late_free'] ? ' <small class="muted">' . e(__('No deduction')) . '</small>' : '' ?><?php if ($day['cut']['late'] > 0): ?> <small style="color:var(--danger)"><?= e(__('Deduction')) ?>: <?= e(day_part($day['cut']['late'])) ?></small><?php endif; ?></dd>
          <dt><?= e(__('Check out')) ?></dt><dd><?= e(fmt_time($day['out'])) ?></dd>
          <dt><?= e(__('Worked')) ?></dt><dd><?= e(fmt_minutes($day['worked'])) ?></dd>
        </dl>
        <?php if ($punches): ?>
          <h3 style="margin:16px 0 6px"><?= e(__('Punches')) ?></h3>
          <ul class="timeline">
          <?php foreach ($punches as $i => $p): ?>
            <li><span class="badge <?= $i % 2 === 0 ? 'badge-present' : 'badge-late' ?>"><?= e(fmt_time($p['punch_time'])) ?></span><span><?= e(source_label($p['source'])) ?><?= $p['device_name'] ? ' · ' . e($p['device_name']) : '' ?></span></li>
          <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= icon('users') ?> <?= e(__('My team')) ?></h2></div>
      <div class="card-body">
        <dl class="dl">
          <?php if ($org['company']): ?><dt><?= e(__('Client')) ?></dt><dd><?= e($org['company']) ?></dd><?php endif; ?>
          <dt><?= e(__('Team')) ?></dt><dd><b><?= e($org['team'] ? ($org['parent_team'] ? $org['parent_team'] . ' / ' : '') . $org['team'] : '—') ?></b></dd>
          <dt><?= e(__('Team leader')) ?></dt><dd><?= e($org['team_leader'] ?: '—') ?></dd>
          <?php if ($org['head']): ?><dt><?= e(__('Head of collection')) ?></dt><dd><?= e($org['head']) ?></dd><?php endif; ?>
          <dt><?= e(__('Department')) ?></dt><dd><?= e($org['department'] ?: '—') ?></dd>
          <?php if ($org['leads']): ?><dt><?= e(__('You are team leader of')) ?></dt><dd><?= e(implode(' · ', $org['leads'])) ?></dd><?php endif; ?>
          <?php if ($org['heads']): ?><dt><?= e(__('You are head of collection of')) ?></dt><dd><?= e(implode(' · ', $org['heads'])) ?></dd><?php endif; ?>
        </dl>
        <div style="margin-top:12px"><?= render('me/_route', ['route' => $org['route']]) ?></div>
      </div>
    </div>
    <?php if ($team): ?>
    <div class="card">
      <div class="card-header"><h2><?= icon('users') ?> <?= e(__('My team today')) ?></h2><a class="btn btn-sm" href="<?= e(url('/team')) ?>"><?= e(__('Details')) ?></a></div>
      <div class="card-body">
        <dl class="dl">
          <dt><span class="stat-dot" style="background:var(--ok)"></span> <?= e(__('Present')) ?></dt><dd><?= $team['present'] ?> / <?= $team['size'] ?></dd>
          <dt><span class="stat-dot" style="background:var(--warn)"></span> <?= e(__('Late')) ?></dt><dd><?= $team['late'] ?></dd>
          <dt><span class="stat-dot" style="background:var(--danger)"></span> <?= e(__('Absent')) ?></dt><dd><?= $team['absent'] ?></dd>
          <dt><span class="stat-dot" style="background:var(--info)"></span> <?= e(__('On leave')) ?> / <?= e(__('Mission')) ?></dt><dd><?= $team['leave'] ?> / <?= $team['mission'] ?></dd>
          <dt><span class="stat-dot" style="background:var(--faint)"></span> <?= e(__('Not yet in')) ?></dt><dd><?= $team['pending'] ?></dd>
        </dl>
      </div>
    </div>
    <?php endif; ?>
    <div class="card">
      <div class="card-header"><h2><?= e(__('This month')) ?></h2><a class="btn btn-sm" href="<?= e(url('/me/attendance')) ?>"><?= e(__('Details')) ?></a></div>
      <div class="card-body">
        <dl class="dl">
          <dt><?= e(__('Present')) ?></dt><dd><?= $month['present'] ?> / <?= $month['scheduled'] ?></dd>
          <dt><?= e(__('Late days')) ?></dt><dd><?= $month['late_days'] ?> (<?= e(fmt_minutes($month['late'])) ?>)</dd>
          <dt><?= e(__('Absent')) ?></dt><dd><?= $month['absent'] ?></dd>
          <dt><?= e(__('Worked hours')) ?></dt><dd><?= e(fmt_minutes($month['worked'])) ?></dd>
          <dt><?= e(overtime_label()) ?></dt><dd><?= e(overtime_text($month)) ?></dd>
        </dl>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><h2><?= e(__('Leave balance')) ?></h2><a class="btn btn-sm" href="<?= e(url('/me/leaves')) ?>"><?= e(__('Request leave')) ?></a></div>
      <div class="card-body">
        <?php if ($balances): ?><p class="hint leave-year"><?= e(__('Leave year')) ?>: <b><?= e(leave_year_text($balances[0]['year'])) ?></b></p><?php endif; ?>
        <dl class="dl">
        <?php foreach (\App\Services\LeaveService::display($balances) as $row): if ($p = $row['pool']): ?>
          <dt><b><?= e(__('Total balance')) ?></b></dt><dd><b><?= e((float) $p['remaining']) ?> / <?= e((float) $p['entitled']) ?></b></dd>
        <?php else: $b = $row['balance']; ?>
          <dt<?= $row['part'] ? ' class="part"' : '' ?>><span class="dot" style="color:<?= e($b['type']['color']) ?>"></span> <?= e($b['type']['name']) ?></dt>
          <dd><?= $b['entitled'] === null ? '<span class="muted">' . e(__('Unlimited')) . '</span>' : e((float) $b['remaining']) . ' / ' . e((float) $b['entitled']) ?></dd>
        <?php endif; endforeach; ?>
          <dt><span class="dot" style="color:var(--c-absent)"></span> <?= e(__('Absent days in :year', [':year' => date('Y')])) ?></dt><dd><b><?= e($absent) ?></b></dd>
        </dl>
      </div>
    </div>
  </div>
</div>
