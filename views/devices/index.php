<?php
use App\Services\DeviceService;

// IP terminals the automatic download has not reached for a while (scheduled task off, or the terminal unreachable)
$late = array_values(array_filter($devices, static fn ($d) => $d['approved'] && $d['mode'] === 'pull'
    && !App\Services\DeviceLive::active($d) && (!$d['last_pull_at'] || strtotime((string) $d['last_pull_at']) < time() - 20 * 60)));
?>
<div class="toolbar">
  <span class="spacer"></span>
  <?= export_buttons('/reports/terminals') ?>
  <a class="btn" href="<?= e(url('/devices/link')) ?>"><?= icon('users') ?> <?= e(__('Link terminal numbers')) ?></a>
</div>
<?php if ($toCheck): ?>
  <div class="alert alert-warn"><?= e(__(':n numbers on the terminals that are an employee\'s code need your check.', [':n' => $toCheck])) ?>
    <a href="<?= e(url('/devices/link', ['show' => 'code'])) ?>"><b><?= e(__('Check them')) ?></b></a></div>
<?php endif; ?>
<?php if ((int) $unlinked['pins'] > 0): ?>
  <div class="alert alert-warn"><?= e(__(':pins numbers on the terminals are not linked to an employee (:punches punches). Their punches are kept, but count for nobody until you link them.', [':pins' => (int) $unlinked['pins'], ':punches' => (int) $unlinked['punches']])) ?>
    <a href="<?= e(url('/devices/link', ['show' => 'unlinked'])) ?>"><b><?= e(__('Link them')) ?></b></a></div>
<?php endif; ?>
<?php foreach ($devices as $d): if ($d['mode'] === 'pull' && $d['last_error'] && $d['last_contact_at'] === null): // never connected: what really happened ?>
  <div class="alert alert-error"><a href="<?= e(url('/devices/' . $d['id'])) ?>"><b><?= e($d['name']) ?></b></a>: <?= e(App\Services\DevicePull::explain($d['last_error'], $d)) ?></div>
<?php endif; endforeach; ?>
<?php if ($late): ?>
  <div class="alert alert-warn"><?= e(__('Nothing received from :names in the last 20 minutes. Open its page to see why.', [':names' => implode(', ', array_column($late, 'name'))])) ?></div>
<?php endif; ?>
<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Fingerprint terminals')) ?></h2>
      <button type="button" class="btn btn-primary btn-sm" data-open="device-dialog"><?= icon('plus') ?> <?= e(__('Add terminal')) ?></button></div>
    <?php if (!$devices): ?>
      <div class="empty-state"><?= e(__('No terminals yet. Configure a terminal with the settings on the right — it will appear here automatically.')) ?></div>
    <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Terminal')) ?></th><th><?= e(__('Status')) ?></th><th><?= e(__('Last seen')) ?></th><th class="right"><?= e(__('Users')) ?></th><th class="right"><?= e(__('Fingerprints')) ?></th><th><?= e(__('Last punch')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($devices as $d): $pull = $d['mode'] === 'pull'; ?>
        <tr>
          <td><a href="<?= e(url('/devices/' . $d['id'])) ?>"><b><?= e($d['name']) ?></b></a><br><small class="mono muted"><?= e($d['serial_number']) ?></small>
            <br><span class="badge" title="<?= e(__($pull ? 'The server downloads punches from the terminal\'s IP address' : 'The terminal sends punches to the server')) ?>"><?= e($pull ? __('IP') . ' ' . $d['ip_address'] . ((int) $d['port'] !== 4370 ? ':' . $d['port'] : '') : __('Cloud server (push)')) ?></span><?= $d['location'] || $d['branch'] ? '<br><small class="muted">' . ($d['branch'] ? icon('pin') . ' ' . e(org_label($d['company'], $d['branch'])) . ($d['location'] ? ' · ' : '') : '') . e($d['location'] ?? '') . '</small>' : '' ?></td>
          <td>
            <?php if (!$d['approved']): ?><span class="badge badge-pending"><?= e(__('Pending approval')) ?></span>
            <?php else: ?><?= DeviceService::badge($d) ?><?php endif; ?>
            <?php if ($pull && $d['att_since'] === null && $d['log_count'] !== null && App\Services\DevicePull::downloaded($d) < (int) $d['log_count']): ?><br><small class="muted"><?= e(__(':done of :total punches downloaded', [':done' => number_format(App\Services\DevicePull::downloaded($d)), ':total' => number_format((int) $d['log_count'])])) ?></small><?php endif; ?>
            <?php if ($d['pending_cmds']): ?><br><small class="muted"><?= e(__(':n commands queued', [':n' => (int) $d['pending_cmds']])) ?></small><?php endif; ?>
          </td>
          <td><small class="nowrap"><?= e(fmt_stamp($d['last_seen_at'])) ?><?= !$pull && $d['last_ip'] ? '<br><span class="mono">' . e($d['last_ip']) . '</span>' : '' ?></small>
            <?php if ($pull && $d['last_error'] && !App\Services\DeviceLive::active($d)): ?><br><small class="error-text" title="<?= e($d['last_error']) ?>"><?= e(__('Last try :time failed', [':time' => fmt_time($d['last_pull_at'])])) ?></small><?php endif; ?></td>
          <td class="right num"><?= e((int) $d['people'] ?: ($pull && (int) $d['user_count'] === 0 && (int) $d['log_count'] > 0 ? '—' : ($d['user_count'] ?? '—'))) ?></td>
          <td class="right num"><?= e($d['fp_count'] ?? '—') ?></td>
          <td class="nowrap"><small><?= e(fmt_stamp($d['last_punch'])) ?></small></td>
          <td class="actions">
            <?php if (!$d['approved']): ?>
              <form method="post" action="<?= e(url('/devices/' . $d['id'] . '/approve')) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><?= e(__('Approve')) ?></button></form>
            <?php elseif ($pull): ?>
              <form method="post" action="<?= e(url('/devices/' . $d['id'] . '/command')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="download"><button class="btn btn-sm" title="<?= e(__('Download punches now')) ?>"><?= icon('sync') ?></button></form>
            <?php else: ?>
              <form method="post" action="<?= e(url('/devices/' . $d['id'] . '/command')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="sync"><button class="btn btn-sm" title="<?= e(__('Upload all employees and fingerprints')) ?>"><?= icon('sync') ?></button></form>
            <?php endif; ?>
            <a class="btn btn-sm" href="<?= e(url('/devices/' . $d['id'])) ?>"><?= e(__('Details')) ?></a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>

  <div class="stack">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Connect a terminal')) ?></h2></div>
    <div class="card-body">
      <p style="margin-top:0"><b>1. <?= e(__('Cloud server (push)')) ?></b> — <?= e(__('for terminals whose menu has "Cloud Server Setting" (ADMS), e.g. newer K14 / K40 / MB / SpeedFace.')) ?></p>
      <p><?= e(__('On the terminal open:')) ?> <b><?= e(__('Menu → Comm. → Cloud Server Setting')) ?></b></p>
      <dl class="dl">
        <dt><?= e(__('Server address')) ?></dt><dd class="mono"><?= e($serverHost) ?></dd>
        <dt><?= e(__('Server port')) ?></dt><dd class="mono"><?= e($serverPort) ?></dd>
        <dt><?= e(__('Enable domain name')) ?></dt><dd><?= e(__('ON if the address is a domain name')) ?></dd>
        <dt><?= e(__('HTTPS')) ?></dt><dd><?= e(__('OFF unless your server has a valid certificate')) ?></dd>
        <dt><?= e(__('Proxy server')) ?></dt><dd><?= e(__('OFF')) ?></dd>
      </dl>
      <p class="hint"><?= e(__('Use the server\'s LAN IP (not "localhost"). The terminal must reach this exact address and port, and the app must be served from the web root (no sub-folder) because terminals call /iclock/… directly.')) ?></p>
      <p class="hint"><?= e(__('New terminals appear as "Pending approval". After you approve one, all employees are uploaded to it, and fingerprints enrolled on any terminal are copied to the others.')) ?></p>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><h2>2. <?= e(__('By IP address (pull)')) ?></h2></div>
    <div class="card-body">
      <p style="margin-top:0"><?= e(__('For terminals without a Cloud server option, e.g. older TX628 / K14 / F18. The server stays connected to the terminal on port 4370, and the terminal sends every punch as it happens.')) ?></p>
      <ol class="hint" style="padding-inline-start:18px;margin:0 0 8px">
        <li><?= e(__('On the terminal: Menu → Comm. → Ethernet — give it a fixed IP address.')) ?></li>
        <li><?= e(__('Menu → Comm. → PC Connection — note the Comm Key (0 = none) and the port (4370).')) ?></li>
        <li><?= e(__('Click "Add terminal", choose "By IP address", then "Test connection".')) ?></li>
        <li><?= e(__('From then on every punch arrives the moment it happens. On Windows the system starts the program that receives them by itself; to have it run from the moment the computer starts, right-click scripts\\windows-attendance.bat → Run as administrator, once.')) ?></li>
        <li><?= e(__('Open "Link terminal numbers" and choose the employee of each number on the terminal.')) ?></li>
      </ol>
      <p class="hint"><?= e(__('The server must be able to reach the terminal\'s IP: same network, a VPN between the branches, or port 4370 forwarded on the branch router. For a terminal the server cannot reach, run scripts/zk-bridge.php on a PC in that branch.')) ?></p>
    </div>
  </div>
  </div>
</div>

<dialog id="device-dialog">
  <form method="post" action="<?= e(url('/devices')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Add terminal')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('How does it connect?')) ?></label>
        <select name="mode" data-switch="mode">
          <option value="push"><?= e(__('Cloud server (push): the terminal sends punches to this server')) ?></option>
          <option value="pull"><?= e(__('By IP address (pull): this server downloads from the terminal, port 4370')) ?></option>
        </select></div>
      <div class="field full" data-case="mode:push"><label><?= e(__('Serial number')) ?> <span class="hint"><?= e(__('Menu → System Info → Device Info')) ?></span></label><input type="text" name="serial_number" required maxlength="64" pattern="[A-Za-z0-9_\-]+"></div>
      <?= render('devices/connection', ['device' => ['ip_address' => '', 'port' => 4370, 'comm_key' => 0, 'transport' => 'auto']]) ?>
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120" placeholder="<?= e(__('Main entrance')) ?>"></div>
      <div class="field"><label><?= e(__('Location')) ?></label><input type="text" name="location" maxlength="120"></div>
      <?php if ($branches): ?><div class="field"><label><?= e(__('Branch')) ?></label><select name="branch_id"><option value="">—</option><?= branch_options($branches, '') ?></select></div><?php endif; ?>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
