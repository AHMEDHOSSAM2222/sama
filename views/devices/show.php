<?php use App\Services\DeviceService; $pull = $device['mode'] === 'pull'; ?>
<div class="toolbar">
  <a class="btn btn-ghost" href="<?= e(url('/devices')) ?>">← <?= e(__('Fingerprint terminals')) ?></a>
  <?php if (!$device['approved']): ?><span class="badge badge-pending"><?= e(__('Pending approval')) ?></span>
  <?php else: ?><span data-live-badge><?= DeviceService::badge($device) ?></span><?php endif; ?>
  <span class="badge"><?= e($pull ? __('By IP address (pull)') : __('Cloud server (push)')) ?></span>
  <span class="spacer"></span>
  <?php if (!$device['approved']): ?>
    <form method="post" action="<?= e(url('/devices/' . $device['id'] . '/approve')) ?>"><?= csrf_field() ?><button class="btn btn-primary"><?= e(__('Approve')) ?></button></form>
  <?php endif; ?>
  <form method="post" action="<?= e(url('/devices/' . $device['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this terminal? Its punches are kept.')) ?>"><?= csrf_field() ?><button class="btn btn-danger"><?= e(__('Remove')) ?></button></form>
</div>

<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Latest punches')) ?></h2></div>
      <?php if ($pull && $device['approved'] && App\Core\Auth::can(App\Core\Auth::SEE_ATTENDANCE)): push_script('js/live-attendance.js'); ?>
      <div class="card-body live-panel" data-live-attendance data-live-url="<?= e(url('/devices/' . $device['id'] . '/live')) ?>" data-error="<?= e(__('No answer from the server. Trying again.')) ?>" data-loading="<?= e(__('Connecting to the terminal…')) ?>">
        <?= csrf_field() ?>
        <span class="dot"></span> <span role="status" data-live-status></span>
      </div>
      <?php endif; ?>
      <div class="table-wrap" data-live-results><table class="table-compact">
        <tbody>
        <?php if (!$punches): ?><tr><td class="muted"><?= e(__('No punches yet')) ?></td></tr><?php endif; ?>
        <?php foreach ($punches as $p): ?>
          <tr><td class="num nowrap"><?= e(fmt_stamp($p['punch_time'], true)) ?></td>
            <td><span class="mono"><?= e($p['device_pin']) ?></span> · <?= $p['employee_id'] ? e(full_name($p)) . ' <small class="muted">' . e($p['code']) . '</small>' : '<a class="badge badge-late" href="' . e(url('/devices/link', ['q' => $p['device_pin']])) . '" title="' . e(__('Link terminal numbers')) . '">' . e(__('Unknown PIN')) . ' ' . e($p['device_pin']) . '</a>' ?></td>
            <td><?= e(__(ucfirst((string) $p['verify_mode']))) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
    <div class="card">
      <div class="card-header"><h2><?= e(__('Command queue')) ?></h2><?php if ($pull): ?><small class="muted"><?= e(__('sent at the next download')) ?></small><?php endif; ?>
        <form method="post" action="<?= e(url('/devices/' . $device['id'] . '/command')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="clear_pending"><button class="btn btn-sm"><?= e(__('Clear pending')) ?></button></form></div>
      <div class="table-wrap"><table class="table-compact">
        <thead><tr><th>#</th><th><?= e(__('Command')) ?></th><th><?= e(__('Status')) ?></th><th><?= e(__('Created')) ?></th></tr></thead>
        <tbody>
        <?php if (!$commands): ?><tr><td colspan="4" class="muted"><?= e(__('No commands.')) ?></td></tr><?php endif; ?>
        <?php foreach ($commands as $c): ?>
          <tr><td class="num"><?= (int) $c['id'] ?></td>
            <td class="mono" style="max-width:420px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e(mb_substr($c['command'], 0, 300)) ?>"><?= e(mb_substr(str_replace("\t", ' ', $c['command']), 0, 90)) ?></td>
            <td><?= status_badge($c['status']) ?><?= $c['return_code'] !== null && $c['return_code'] !== '' ? ' <small class="muted">(' . e(match ($c['return_code']) { '-1002' => __('not possible by IP'), '-1003' => __('someone else has this number on the terminal'), default => $c['return_code'] }) . ')</small>' : '' ?></td>
            <td><small><?= e(fmt_stamp($c['created_at'], true)) ?></small></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>

  <div class="stack">
    <form class="card" method="post" action="<?= e(url('/devices/' . $device['id'])) ?>">
      <?= csrf_field() ?>
      <div class="card-header"><h2><?= e(__('Details')) ?></h2></div>
      <div class="card-body stack" style="gap:10px">
        <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" value="<?= e($device['name']) ?>" required></div>
        <div class="field"><label><?= e(__('Location')) ?></label><input type="text" name="location" value="<?= e($device['location']) ?>"></div>
        <?php if ($branches): ?><div class="field"><label><?= e(__('Branch')) ?></label><select name="branch_id"><option value="">—</option><?= branch_options($branches, $device['branch_id'] ?? '') ?></select></div><?php endif; ?>
        <div class="field"><label><?= e(__('How does it connect?')) ?></label>
          <select name="mode" data-switch="mode">
            <option value="push"<?= $pull ? '' : ' selected' ?>><?= e(__('Cloud server (push)')) ?></option>
            <option value="pull"<?= $pull ? ' selected' : '' ?>><?= e(__('By IP address (pull)')) ?></option>
          </select></div>
        <?= render('devices/connection', ['device' => $device]) ?>
        <?php if ($pull && $device['last_error'] && App\Services\DeviceLive::active($device)): ?>
          <div class="alert alert-warn" style="margin:0" title="<?= e($device['last_error']) ?>"><?= e(__('Punches arrive as they happen. Only the ones stored in the terminal\'s memory could not be read (:time); that is tried again by itself.', [':time' => fmt_stamp($device['last_pull_at'])])) ?></div>
        <?php elseif ($pull && $device['last_error']): ?>
          <div class="alert alert-error" style="margin:0" title="<?= e($device['last_error']) ?>"><?= e(__('Last try :time failed: :e', [':time' => fmt_stamp($device['last_pull_at']), ':e' => App\Services\DevicePull::explain($device['last_error'], $device)])) ?></div>
        <?php endif; ?>
        <dl class="dl">
          <dt><?= e(__('Serial number')) ?></dt><dd class="mono"><?= e($device['serial_number']) ?></dd>
          <dt><?= e(__('Firmware')) ?></dt><dd><?= e($device['firmware'] ?? '—') ?></dd>
          <dt><?= e(__($pull ? 'Protocol' : 'Push version')) ?></dt><dd><?= e($device['push_version'] ?? '—') ?></dd>
          <?php if (!$pull): ?><dt><?= e(__('IP address')) ?></dt><dd class="mono"><?= e($device['last_ip'] ?? '—') ?></dd><?php endif; ?>
          <dt><?= e(__($pull ? 'Last successful download' : 'Last seen')) ?></dt><dd><?= e(fmt_stamp($device['last_seen_at'])) ?></dd>
          <?php if ($pull): ?>
            <dt><?= e(__('Background task')) ?></dt>
            <dd><?= e(App\Services\DevicePull::workerActive() ? __('On: every punch arrives as it happens') : __('Off: punches arrive as they happen only while this page or Attendance is open. On Windows it starts by itself within a minute; if it stays off, right-click scripts\\windows-attendance.bat → Run as administrator, once.')) ?></dd>
          <?php endif; ?>
          <?php if ($pull): ?><dt><?= e(__('Last time it answered')) ?></dt><dd><?= e(fmt_stamp($device['last_contact_at'])) ?></dd><?php endif; ?>
          <?php if ($pull && $device['att_since'] === null && $device['log_count'] !== null && ($got = App\Services\DevicePull::downloaded($device)) < (int) $device['log_count']): ?>
          <dt><?= e(__('Punches downloaded')) ?></dt><dd data-download-progress><b><?= e(number_format($got)) ?></b> / <?= e(number_format((int) $device['log_count'])) ?>
            <br><small class="muted"><?= e(__($device['att_gap_to'] !== null ? 'The latest punches are here. The older ones follow by themselves, a part in every download.' : 'The next download carries on from there, by itself.')) ?></small></dd>
          <?php endif; ?>
          <?php if ($pull && $device['att_since']): ?><dt><?= e(__('Punches since')) ?></dt><dd><?= e($device['att_since']) ?><br><small class="muted"><?= e(__('Older ones stay on the terminal. To get some of them, use "Older punches" below.')) ?></small></dd><?php endif; ?>
          <dt><?= e(__('System version')) ?></dt><dd class="mono" data-version><?= e(app_version()) ?></dd>
          <dt><?= e(__('People read from it')) ?></dt><dd><?= (int) $people ?><?php if ($pull && !$people && (int) $device['log_count'] > 0): ?>
            <br><small class="error-text"><?= e(__('The terminal has punches but has not sent its list of people yet, so nothing is written to it. Its names can also come with a USB drive (see below).')) ?></small><?php endif; ?></dd>
          <dt><?= e(__('Users / fingerprints / logs')) ?></dt><dd><?= e($device['user_count'] ?? '—') ?> / <?= e($device['fp_count'] ?? '—') ?> / <?= e($device['log_count'] ?? '—') ?></dd>
        </dl>
        <?php if ($pull): ?>
        <details><summary class="muted"><?= e(__('Technical details')) ?></summary>
          <pre class="mono" dir="ltr" data-diagnosis style="white-space:pre-wrap;word-break:break-all;font-size:11px;margin:8px 0 0"><?= e($technical) ?></pre></details>
        <?php endif; ?>
        <button class="btn btn-primary"><?= e(__('Save')) ?></button>
      </div>
    </form>
    <?php if ($pull): ?>
    <form class="card" method="post" enctype="multipart/form-data" action="<?= e(url('/devices/' . $device['id'] . '/usb')) ?>">
      <?= csrf_field() ?>
      <div class="card-header"><h2><?= e(__('Copy with a USB drive')) ?></h2></div>
      <div class="card-body stack" style="gap:8px">
        <small class="muted"><?= e(__('Brings everything at once, without the network. Put a USB drive in the terminal: Menu → USB / PenDrive → Download → Attendance data, then User data. Then choose the two files here (attlog.dat and user.dat). Punches already here are not repeated, and nothing changes on the terminal.')) ?></small>
        <input type="file" name="files[]" multiple required accept=".dat,.txt">
        <button class="btn"><?= e(__('Upload the files')) ?></button>
      </div>
    </form>
    <?php endif; ?>
    <?php if ($device['approved']): ?>
    <div class="card">
      <div class="card-header"><h2><?= e(__('Actions')) ?></h2></div>
      <div class="card-body stack" style="gap:8px">
        <?php $cmd = static fn (string $action, string $label, string $confirm = '') => '<form method="post" action="' . e(url('/devices/' . $device['id'] . '/command')) . '"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . $action . '"><button class="btn" style="width:100%">' . e($label) . '</button></form>'; ?>
        <?php if ($pull): ?>
          <?php if (App\Core\Auth::can(App\Core\Auth::SEE_ATTENDANCE)): ?>
          <a class="btn btn-primary" href="<?= e(url('/attendance')) ?>"><?= e(__('Live attendance')) ?></a>
          <?php endif; ?>
          <?= $cmd('test', __('Test connection')) ?>
          <?= $cmd('download', __('Download punches now')) ?>
          <?php if (!$device['attendance_only']): ?><?= $cmd('sync', __('Upload all employees')) ?><?php endif; ?>
        <?php else: ?>
          <?= $cmd('sync', __('Upload all employees & fingerprints')) ?>
        <?php endif; ?>
        <?php ob_start(); ?>
        <form method="post" action="<?= e(url('/devices/' . $device['id'] . '/command')) ?>" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="pull">
          <input type="date" name="from" value="<?= e(today()) ?>" max="<?= e(today()) ?>" required style="flex:1"><button class="btn"><?= e(__('Re-download punches')) ?></button></form>
        <?php $again = ob_get_clean(); ?>
        <?php if (!$pull): ?><?= $again ?><?= $cmd('info', __('Refresh device info')) ?><?php endif; ?>
        <?php if ($pull): ?><?= $cmd('start_over', __('Delete unlinked punches and start from today'), __('Delete the punches of this terminal that belong to no employee, and go on with today\'s punches? Everything stays on the terminal, and the punches linked to employees stay here.')) ?><?php endif; ?>
        <?php if (!$device['attendance_only']): ?>
        <?= $cmd('reboot', __('Reboot terminal'), __('Reboot the terminal now?')) ?>
        <?= $cmd('clear_log', __('Clear punches stored on terminal'), __('Delete all punches stored in the terminal memory? Make sure they were uploaded first.')) ?>
        <?php endif; ?>
        <?php if ($pull): ?>
        <details><summary class="muted"><?= e(__('Older punches')) ?></summary>
          <small class="muted" style="display:block;margin:8px 0"><?= e(__('Today\'s punches come by themselves. Only for older ones: downloads the punches stored on the terminal from this day on.')) ?></small>
          <?= $again ?></details>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
