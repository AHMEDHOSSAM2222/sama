<?php $chk = static fn (string $k) => checked(($s[$k] ?? '0') === '1'); ?>
<?= render('settings/_tabs', ['active' => 'general']) ?>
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
          <div class="field full"><label><?= e(__('Default shift')) ?></label>
            <select name="default_shift_id"><option value="">—</option><?php foreach ($shifts as $sh): ?><option value="<?= (int) $sh['id'] ?>"<?= selected($s['default_shift_id'], $sh['id']) ?>><?= e($sh['name']) ?></option><?php endforeach; ?></select></div>
        </div></div>

      <div class="card"><div class="card-header"><h2><?= icon('user') ?> <?= e(__('Accounts')) ?></h2></div>
        <div class="card-body stack" style="gap:12px">
          <label class="check"><input type="checkbox" name="allow_registration" value="1"<?= $chk('allow_registration') ?>> <span><?= e(__('Let employees create their own account (employee code + national ID)')) ?></span></label>
          <p class="hint" style="margin:0"><?= e(__('New accounts are employee accounts. To make someone HR, change their role on the Users page.')) ?></p>
        </div></div>

      <div class="card"><div class="card-header"><h2><?= icon('calendar') ?> <?= e(__('Absence alerts')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field full"><label><?= e(__('Days absent in a row that count as an absence streak')) ?></label>
            <input type="number" name="absence_streak_days" value="<?= e((int) $s['absence_streak_days']) ?>" min="2" max="60" step="1">
            <span class="hint"><?= e(__('Working days only: weekends and holidays are skipped; a day at work, on leave or on a mission ends the streak. The dashboard lists these employees.')) ?></span></div>
        </div></div>

      <div class="card"><div class="card-header"><h2><?= e(__('Payroll rules')) ?></h2></div>
        <div class="card-body form-grid">
          <div class="field"><label><?= e(__('Day divisor')) ?> <span class="hint"><?= e(__('daily rate = salary ÷ this')) ?></span></label><input type="number" name="day_divisor" value="<?= e($s['day_divisor']) ?>" min="1" max="31" step="1"></div>
          <div class="field"><label><?= e(__('Overtime rate')) ?> <span class="hint"><?= e(__('× daily rate, for each day worked on a day off or a holiday')) ?></span></label><input type="number" name="overtime_rate" value="<?= e($s['overtime_rate']) ?>" min="0" max="10" step="0.05"></div>
          <div class="field"><label><?= e(__('Least work on a day off to count (min)')) ?></label><input type="number" name="overtime_min_minutes" value="<?= e($s['overtime_min_minutes']) ?>" min="0" max="600"></div>
          <div class="field"><label><?= e(__('Lateness deduction rate')) ?> <span class="hint"><?= e(__('× minute rate, 0 = off')) ?></span></label><input type="number" name="late_deduction_rate" value="<?= e($s['late_deduction_rate']) ?>" min="0" max="10" step="0.05"></div>
          <div class="field"><label><?= e(__('Absence deduction rate')) ?> <span class="hint"><?= e(__('× daily rate, 0 = off')) ?></span></label><input type="number" name="absence_deduction_rate" value="<?= e($s['absence_deduction_rate']) ?>" min="0" max="10" step="0.05"></div>
          <label class="check full"><input type="checkbox" name="payroll_finance_approval" value="1"<?= $chk('payroll_finance_approval') ?>> <span><?= e(__('Finance approves the payroll before payslips are released')) ?>
            <small class="hint"><?= e(__('HR sends the month to Finance. Users with the page "Approve payroll" (Users page) approve it or return it with a note.')) ?></small></span></label>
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
          <div class="form-grid">
            <div class="field"><label><?= e(__('Max permissions per month')) ?> <span class="hint"><?= e(__('0 = no limit')) ?></span></label><input type="number" name="permission_max_per_month" value="<?= e($s['permission_max_per_month']) ?>" min="0" max="31"></div>
            <div class="field"><label><?= e(__('Max permission hours per month')) ?> <span class="hint"><?= e(__('0 = no limit')) ?></span></label><input type="number" name="permission_max_hours_month" value="<?= e($s['permission_max_hours_month']) ?>" min="0" max="200" step="0.5"></div>
          </div>
          <label class="check"><input type="checkbox" name="mission_requires_attachment" value="1"<?= $chk('mission_requires_attachment') ?>> <span><?= e(__('Missions need an attachment: the employee sends a photo of the mission with the request')) ?></span></label>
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
          <label class="check"><input type="checkbox" name="device_auto_pull" value="1"<?= $chk('device_auto_pull') ?>> <span><?= e(__('Download punches from IP terminals every 5 minutes while the system is in use')) ?></span></label>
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
