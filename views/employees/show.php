<?php
use App\Core\Auth;
use App\Services\DeviceService;

push_script('js/fingerprint.js');
?>
<div class="toolbar">
  <div class="person">
    <span class="avatar" style="width:44px;height:44px;font-size:15px"><?= e(mb_strtoupper(mb_substr($emp['first_name'], 0, 1) . mb_substr($emp['last_name'], 0, 1))) ?></span>
    <div><h2><?= e(full_name($emp)) ?> <?= status_badge($emp['status']) ?></h2><small><?= e($emp['code']) ?> · <?= e($emp['job_title'] ?: '—') ?> · <?= e($emp['department'] ?: '—') ?></small></div>
  </div>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url('/attendance/employee/' . $emp['id'])) ?>"><?= icon('calendar') ?> <?= e(__('Attendance')) ?></a>
  <a class="btn" href="<?= e(url('/employees/' . $emp['id'] . '/edit')) ?>"><?= e(__('Edit')) ?></a>
  <form method="post" action="<?= e(url('/employees/' . $emp['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this employee and all their attendance? This cannot be undone.')) ?>">
    <?= csrf_field() ?><button class="btn btn-danger"><?= e(__('Delete')) ?></button>
  </form>
</div>

<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Profile')) ?></h2></div>
      <div class="card-body grid grid-2">
        <dl class="dl">
          <dt><?= e(__('Email')) ?></dt><dd><?= e($emp['email'] ?: '—') ?></dd>
          <dt><?= e(__('Phone')) ?></dt><dd><?= e($emp['phone'] ?: '—') ?></dd>
          <dt><?= e(__('National ID')) ?></dt><dd><?= e($emp['national_id'] ?: '—') ?></dd>
          <dt><?= e(__('Hire date')) ?></dt><dd><?= e(fmt_date($emp['hire_date'])) ?></dd>
        </dl>
        <dl class="dl">
          <dt><?= e(__('Shift')) ?></dt><dd><?= e($shift['name'] ?? '') ?> <small class="muted"><?= e($shift['label'] ?? '') ?></small></dd>
          <dt><?= e(__('Base salary')) ?></dt><dd><?= e(money($emp['base_salary'])) ?></dd>
          <dt><?= e(__('Allowances')) ?></dt><dd><?= e(money($emp['allowances'])) ?></dd>
          <dt><?= e(__('Device PIN')) ?></dt><dd class="mono"><?= e($emp['device_pin'] ?: '—') ?></dd>
        </dl>
      </div>
    </div>

    <?php if ($summary): ?>
    <div class="card">
      <div class="card-header"><h2><?= e(__('This month')) ?></h2><a class="btn btn-sm" href="<?= e(url('/attendance/employee/' . $emp['id'])) ?>"><?= e(__('Details')) ?></a></div>
      <div class="card-body">
        <div class="stats" style="margin:0">
          <div class="stat"><div class="stat-label"><?= e(__('Present')) ?></div><div class="stat-value"><?= $summary['present'] ?><small class="muted">/<?= $summary['scheduled'] ?></small></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Late days')) ?></div><div class="stat-value"><?= $summary['late_days'] ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Absent')) ?></div><div class="stat-value"><?= $summary['absent'] ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Worked hours')) ?></div><div class="stat-value"><?= e(fmt_minutes($summary['worked'])) ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Overtime')) ?></div><div class="stat-value"><?= e(fmt_minutes($summary['overtime'])) ?></div></div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Leave balance')) ?> <?= date('Y') ?></h2></div>
      <div class="table-wrap"><table class="table-compact">
        <thead><tr><th><?= e(__('Type')) ?></th><th class="right"><?= e(__('Entitled')) ?></th><th class="right"><?= e(__('Used')) ?></th><th class="right"><?= e(__('Pending')) ?></th><th class="right"><?= e(__('Remaining')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($balances as $b): ?>
          <tr><td><span class="dot" style="color:<?= e($b['type']['color']) ?>"></span> <?= e($b['type']['name']) ?></td>
            <td class="right num"><?= $b['entitled'] === null ? '∞' : e((float) $b['entitled']) ?></td>
            <td class="right num"><?= e((float) $b['used']) ?></td>
            <td class="right num"><?= e((float) $b['pending']) ?></td>
            <td class="right num"><b><?= $b['remaining'] === null ? '∞' : e((float) $b['remaining']) ?></b></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if ($leaves): ?>
      <div class="table-wrap"><table class="table-compact">
        <thead><tr><th><?= e(__('Leave')) ?></th><th><?= e(__('Dates')) ?></th><th><?= e(__('Days')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($leaves as $l): ?>
          <tr><td><?= e($l['type_name']) ?></td><td class="nowrap"><?= e(fmt_date($l['start_date'])) ?> → <?= e(fmt_date($l['end_date'])) ?></td><td class="num"><?= e((float) $l['days']) ?></td><td><?= status_badge($l['status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>

  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= icon('device') ?> <?= e(__('Terminal fingerprints')) ?></h2></div>
      <div class="card-body stack">
        <?php if (!$templates): ?>
          <p class="muted" style="margin:0"><?= e(__('No fingerprints stored yet. Enrol on a terminal below — the template is copied to all your terminals automatically.')) ?></p>
        <?php else: ?>
          <ul class="timeline">
          <?php foreach ($templates as $t): ?>
            <li><?= icon('fingerprint') ?><div style="flex:1"><b><?= e(DeviceService::fingerName((int) $t['finger_index'])) ?></b><br>
              <small><?= e($t['device_name'] ?? '—') ?> · <?= e(fmt_date($t['updated_at'])) ?></small></div>
              <form method="post" action="<?= e(url('/employees/' . $emp['id'] . '/templates/' . $t['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this fingerprint from all terminals?')) ?>">
                <?= csrf_field() ?><button class="link-btn danger"><?= e(__('Remove')) ?></button></form></li>
          <?php endforeach; ?>
          </ul>
        <?php endif; ?>

        <?php if ($devices && $emp['status'] === 'active'): ?>
        <form method="post" action="<?= e(url('/employees/' . $emp['id'] . '/enroll')) ?>" class="stack" style="gap:10px">
          <?= csrf_field() ?>
          <div class="field"><label><?= e(__('Enrol on terminal')) ?></label>
            <select name="device_id"><?php foreach ($devices as $d): ?><option value="<?= (int) $d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label><?= e(__('Finger')) ?></label>
            <select name="finger"><?php for ($i = 0; $i < 10; $i++): ?><option value="<?= $i ?>"<?= selected($i, 6) ?>><?= e(DeviceService::fingerName($i)) ?></option><?php endfor; ?></select></div>
          <button class="btn btn-primary"><?= icon('fingerprint') ?> <?= e(__('Start enrolment on terminal')) ?></button>
        </form>
        <form method="post" action="<?= e(url('/employees/' . $emp['id'] . '/sync')) ?>"><?= csrf_field() ?>
          <button class="btn" style="width:100%"><?= icon('sync') ?> <?= e(__('Send to all terminals')) ?></button></form>
        <?php elseif (!$devices): ?>
          <p class="hint"><a href="<?= e(url('/devices')) ?>"><?= e(__('Connect a fingerprint terminal')) ?></a> <?= e(__('to enrol fingerprints on it.')) ?></p>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= icon('fingerprint') ?> <?= e(__('Phone / laptop fingerprints')) ?></h2></div>
      <div class="card-body stack">
        <?php if (!$passkeys): ?>
          <p class="muted" style="margin:0"><?= e(__('None registered.')) ?></p>
        <?php else: ?>
          <ul class="timeline">
          <?php foreach ($passkeys as $p): ?>
            <li><?= icon('fingerprint') ?><div style="flex:1"><b><?= e($p['label']) ?></b><br><small><?= e(__('Added')) ?> <?= e(fmt_date($p['created_at'])) ?><?= $p['last_used_at'] ? ' · ' . e(__('last used')) . ' ' . e(fmt_date($p['last_used_at'])) : '' ?></small></div>
              <form method="post" action="<?= e(url('/fingerprints/' . $p['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this fingerprint device?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Remove')) ?></button></form></li>
          <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($emp['status'] === 'active'): ?>
          <button type="button" class="btn" data-fp-enroll data-employee-id="<?= (int) $emp['id'] ?>"><?= icon('plus') ?> <?= e(__('Enrol on this device (kiosk)')) ?></button>
          <div class="punch-result" data-fp-result></div>
          <p class="hint" style="margin:0"><?= e(__('Use this on the kiosk tablet/laptop: the employee touches its fingerprint sensor once to register.')) ?></p>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= icon('user') ?> <?= e(__('Login account')) ?></h2></div>
      <form class="card-body stack" method="post" action="<?= e(url('/employees/' . $emp['id'] . '/account')) ?>" style="gap:10px">
        <?= csrf_field() ?>
        <div class="field"><label><?= e(__('Username')) ?></label><input type="text" name="username" value="<?= e($user['username'] ?? '') ?>" autocomplete="off" required></div>
        <div class="field"><label><?= e(__('Password')) ?> <?php if ($user): ?><span class="hint"><?= e(__('leave empty to keep')) ?></span><?php endif; ?></label><input type="password" name="password" autocomplete="new-password" <?= $user ? '' : 'required' ?>></div>
        <div class="field"><label><?= e(__('Role')) ?></label>
          <select name="role">
            <option value="employee"<?= selected($user['role'] ?? '', 'employee') ?>><?= e(__('Employee')) ?></option>
            <option value="hr"<?= selected($user['role'] ?? '', 'hr') ?>><?= e(__('Hr')) ?></option>
            <?php if (Auth::is('admin')): ?><option value="admin"<?= selected($user['role'] ?? '', 'admin') ?>><?= e(__('Admin')) ?></option><?php endif; ?>
          </select></div>
        <?php if ($user): ?><label class="check"><input type="checkbox" name="active" value="1"<?= checked($user['active']) ?>> <?= e(__('Account active')) ?></label><?php endif; ?>
        <button class="btn btn-primary"><?= e($user ? __('Update login') : __('Create login')) ?></button>
      </form>
    </div>
  </div>
</div>
