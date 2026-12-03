<?php use App\Services\DeviceService; ?>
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
      <?php foreach ($devices as $d): $online = DeviceService::isOnline($d['last_seen_at']); ?>
        <tr>
          <td><a href="<?= e(url('/devices/' . $d['id'])) ?>"><b><?= e($d['name']) ?></b></a><br><small class="mono muted"><?= e($d['serial_number']) ?></small><?= $d['location'] || $d['branch'] ? '<br><small class="muted">' . ($d['branch'] ? icon('pin') . ' ' . e($d['branch']) . ($d['location'] ? ' · ' : '') : '') . e($d['location'] ?? '') . '</small>' : '' ?></td>
          <td>
            <?php if (!$d['approved']): ?><span class="badge badge-pending"><?= e(__('Pending approval')) ?></span>
            <?php else: ?><span class="badge <?= $online ? 'badge-online' : 'badge-offline' ?>"><span class="dot"></span> <?= e(__($online ? 'Online' : 'Offline')) ?></span><?php endif; ?>
            <?php if ($d['pending_cmds']): ?><br><small class="muted"><?= e(__(':n commands queued', [':n' => (int) $d['pending_cmds']])) ?></small><?php endif; ?>
          </td>
          <td class="nowrap"><small><?= e($d['last_seen_at'] ?? '—') ?><?= $d['last_ip'] ? '<br><span class="mono">' . e($d['last_ip']) . '</span>' : '' ?></small></td>
          <td class="right num"><?= e($d['user_count'] ?? '—') ?></td>
          <td class="right num"><?= e($d['fp_count'] ?? '—') ?></td>
          <td class="nowrap"><small><?= e($d['last_punch'] ?? '—') ?></small></td>
          <td class="actions">
            <?php if (!$d['approved']): ?>
              <form method="post" action="<?= e(url('/devices/' . $d['id'] . '/approve')) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><?= e(__('Approve')) ?></button></form>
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

  <div class="card">
    <div class="card-header"><h2><?= e(__('Connect a terminal')) ?></h2></div>
    <div class="card-body">
      <p style="margin-top:0"><?= e(__('Works with ZKTeco and compatible terminals that support the ADMS / Cloud server (push) protocol.')) ?></p>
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
</div>

<dialog id="device-dialog">
  <form method="post" action="<?= e(url('/devices')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Add terminal')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Serial number')) ?> <span class="hint"><?= e(__('Menu → System Info → Device Info')) ?></span></label><input type="text" name="serial_number" required maxlength="64" pattern="[A-Za-z0-9_\-]+"></div>
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120" placeholder="<?= e(__('Main entrance')) ?>"></div>
      <div class="field"><label><?= e(__('Location')) ?></label><input type="text" name="location" maxlength="120"></div>
      <?php if ($branches): ?><div class="field"><label><?= e(__('Branch')) ?></label><select name="branch_id"><option value="">—</option><?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>"<?= selected('', $b['id']) ?>><?= e($b['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
