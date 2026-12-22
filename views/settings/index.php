<?php $chk = static fn (string $k) => checked(($s[$k] ?? '0') === '1'); ?>
<?= render('settings/_tabs', ['active' => 'general']) ?>
<p class="hint"><?= e(__('Overtime, hours, lateness, pay, permissions and missions are on')) ?> <a href="<?= e(url('/settings/rules')) ?>"><b><?= e(__('Attendance and pay rules')) ?></b></a>.</p>
<form method="post" action="<?= e(url('/settings')) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-2">
    <div class="stack">
      <div class="card"><div class="card-header"><h2><?= e(__('Company')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field full"><label><?= e(__('Company name')) ?></label><input type="text" name="company_name" value="<?= e($s['company_name']) ?>" maxlength="120"></div>
          <div class="field"><label><?= e(__('Time zone')) ?></label>
            <select name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $tz): ?><option<?= selected($s['timezone'], $tz) ?>><?= e($tz) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label><?= e(__('Currency')) ?></label><input type="text" name="currency" value="<?= e($s['currency']) ?>" maxlength="10"></div>
        </div></div>

      <div class="card"><div class="card-header"><h2><?= icon('user') ?> <?= e(__('Accounts')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <label class="check"><input type="checkbox" name="allow_registration" value="1"<?= $chk('allow_registration') ?>> <span><?= e(__('Let employees create their own account (employee code + national ID)')) ?></span></label>
          <p class="hint" style="margin:0"><?= e(__('New accounts are employee accounts. To make someone HR, change their role on the Users page.')) ?></p>
        </div></div>
    </div>

    <div class="stack">
      <div class="card"><div class="card-header"><h2><?= icon('check') ?> <?= e(__('Approval chain')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <p class="hint" style="margin:0"><?= e(__('Leaves, permissions and missions are approved in this order. Steps without a person are skipped automatically.')) ?></p>
          <label class="check"><input type="checkbox" name="approval_team_leader" value="1"<?= $chk('approval_team_leader') ?>> <span>1. <?= e(__('Team leader (set on each employee)')) ?></span></label>
          <label class="check"><input type="checkbox" name="approval_head" value="1"<?= $chk('approval_head') ?>> <span>2. <?= e(__('Head of collection (set on each team)')) ?></span></label>
          <label class="check"><input type="checkbox" name="approval_manager" value="1"<?= $chk('approval_manager') ?>> <span>2. <?= e(__('Administrative manager (set on each department), for employees whose team has no head of collection')) ?></span></label>
          <div class="field"><label><?= e(__('Company-wide administrative manager')) ?> <span class="hint"><?= e(__('used for departments without a manager')) ?></span></label>
            <select name="admin_manager_id"><option value="">—</option><option value="<?= e(App\Services\Workflow::ANY_HEAD) ?>"<?= selected($s['admin_manager_id'], App\Services\Workflow::ANY_HEAD) ?>><?= e(__('Heads of collection (any of them approves)')) ?></option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($s['admin_manager_id'], $emp['id']) ?>><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select>
            <p class="hint" style="margin:4px 0 0"><?= e(__('A head of collection\'s own requests go straight to HR.')) ?></p></div>
          <label class="check"><input type="checkbox" name="approval_hr" value="1"<?= $chk('approval_hr') ?>> <span>3. <?= e(__('HR (final approval)')) ?></span></label>
          <div class="field"><label><?= e(__('CEO')) ?></label>
            <p style="margin:0" data-ceo><?php if ($ceo): ?><a href="<?= e(url('/employees/' . $ceo['id'], ['tab' => 'access'])) ?>"><b><?= e(full_name($ceo)) ?></b></a> <span class="muted"><?= e($ceo['code']) ?></span><?php else: ?><span class="muted"><?= e(__('Nobody yet')) ?></span><?php endif; ?></p>
            <p class="hint" style="margin:4px 0 0"><?= e(__('Collectors (employees in a team): team leader → head of collection → HR. Core staff (no team) and heads of collection: HR decides; the CEO is told and sees them on the Approvals page.')) ?>
              <?= e(__('To make the CEO, give their login the role "CEO": employee page → Fingerprint & login, or the Users page.')) ?></p></div>
        </div></div>

      <div class="card"><div class="card-header"><h2><?= icon('fingerprint') ?> <?= e(__('Phone / laptop fingerprint')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <label class="check"><input type="checkbox" name="browser_fingerprint" value="1" data-reveals="browser-fp"<?= $chk('browser_fingerprint') ?><?= $isAdmin ? '' : ' disabled' ?>> <span><?= e(__('Also punch with the fingerprint of a phone or laptop')) ?>
            <small class="hint"><?= e(__('Off: attendance comes from the fingerprint terminals only. On: employees can also punch with their phone or laptop fingerprint, and a tablet or laptop at the entrance can be a kiosk.')) ?></small>
            <?php if (!$isAdmin): ?><small class="hint"><?= e(__('Only the admin turns this on or off.')) ?></small><?php endif; ?></span></label>
          <div class="stack<?= $browserPunch ? '' : ' hidden' ?>" style="gap:12px" data-revealed-by="browser-fp">
          <?php if (!$secure): ?><div class="alert alert-warn" style="margin:0"><?= e(__('Browser fingerprint needs HTTPS. It works on http://localhost for testing, but other devices must open the site over https://.')) ?></div><?php endif; ?>
          <label class="check"><input type="checkbox" name="allow_self_punch" value="1"<?= $chk('allow_self_punch') ?>> <span><?= e(__('Allow employees to punch with their own phone / laptop fingerprint')) ?></span></label>
          <div class="field"><label><?= e(__('Only allow punching from these networks')) ?> <span class="hint"><?= e(__('IPs or ranges, e.g. 192.168.1.0/24 — empty = anywhere')) ?></span></label>
            <input type="text" name="punch_allowed_ips" value="<?= e($s['punch_allowed_ips']) ?>" placeholder="192.168.1.0/24"></div>
          <div class="field"><label><?= e(__('Minimum minutes between two punches')) ?></label><input type="number" name="min_punch_interval" value="<?= e($s['min_punch_interval']) ?>" min="0" max="120"></div>
          <div class="field"><label><?= e(__('Allowed authenticators')) ?></label>
            <select name="webauthn_attachment">
              <option value="platform"<?= selected($s['webauthn_attachment'], 'platform') ?>><?= e(__('Built-in sensor only (Touch ID, Windows Hello, Android)')) ?></option>
              <option value="any"<?= selected($s['webauthn_attachment'], 'any') ?>><?= e(__('Also USB fingerprint keys and other phones')) ?></option>
            </select></div>
          </div>
        </div></div>

      <div class="card"><div class="card-header"><h2><?= icon('device') ?> <?= e(__('Fingerprint terminals')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <label class="check"><input type="checkbox" name="auto_register_devices" value="1"<?= $chk('auto_register_devices') ?>> <span><?= e(__('Show unknown terminals as "pending approval"')) ?></span></label>
          <label class="check"><input type="checkbox" name="auto_sync_devices" value="1"<?= $chk('auto_sync_devices') ?>> <span><?= e(__('Send new / changed employees to terminals automatically')) ?></span></label>
          <label class="check"><input type="checkbox" name="sync_fingerprints" value="1"<?= $chk('sync_fingerprints') ?>> <span><?= e(__('Copy fingerprints enrolled on one terminal to all other terminals')) ?></span></label>
          <label class="check"><input type="checkbox" name="device_auto_pull" value="1"<?= $chk('device_auto_pull') ?>> <span><?= e(__('Receive punches from IP terminals by itself, the moment they happen')) ?></span></label>
          <label class="check"><input type="checkbox" name="device_use_punch_state" value="1"<?= $chk('device_use_punch_state') ?>> <span><?= e(__('Record the in/out key pressed on the terminal (calculation always uses first in / last out)')) ?></span></label>
        </div></div>
    </div>
  </div>
  <div class="form-actions"><button class="btn btn-primary"><?= e(__('Save settings')) ?></button></div>
  <p class="hint" style="text-align:end;margin:8px 0 0" data-version><?= e(__('System version')) ?>: <span class="mono"><?= e(app_version()) ?></span></p>
</form>

<?php if ($browserPunch): ?>
<div class="card" style="margin-top:16px">
  <div class="card-header"><h2><?= e(__('Fingerprint kiosk')) ?></h2>
    <form method="post" action="<?= e(url('/settings/kiosk-key')) ?>" data-confirm="<?= e(__('Create a new link? Kiosks using the old link stop working.')) ?>"><?= csrf_field() ?><button class="btn btn-sm"><?= e(__('New link')) ?></button></form></div>
  <div class="card-body">
    <p style="margin-top:0"><?= e(__('Open this link once on the tablet or laptop at the entrance. Then enrol each employee on it (Employee → "Enrol on this device") and they can punch by touching the fingerprint sensor.')) ?></p>
    <input type="text" readonly value="<?= e($kioskUrl) ?>" onclick="this.select()" class="mono">
  </div>
</div>
<?php endif; ?>
