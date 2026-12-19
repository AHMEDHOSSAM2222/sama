<?php /** IP-terminal connection fields (add dialog and details form). Shown when the "mode" select is "pull". */ ?>
<div class="field" data-case="mode:pull"><label><?= e(__('IP address')) ?> <span class="hint"><?= e(__('or host name')) ?></span></label>
  <input type="text" name="ip_address" value="<?= e($device['ip_address'] ?? '') ?>" required maxlength="255" pattern="[A-Za-z0-9.\-]+" placeholder="192.168.1.201" dir="ltr"></div>
<div class="field" data-case="mode:pull"><label><?= e(__('Port')) ?></label>
  <input type="number" name="port" value="<?= e($device['port'] ?: 4370) ?>" min="1" max="65535" dir="ltr"></div>
<div class="field" data-case="mode:pull"><label><?= e(__('Comm Key')) ?> <span class="hint"><?= e(__('0 = none')) ?></span></label>
  <input type="number" name="comm_key" value="<?= e((int) ($device['comm_key'] ?? 0)) ?>" min="0" max="999999" dir="ltr"></div>
<div class="field" data-case="mode:pull"><label><?= e(__('Protocol')) ?></label>
  <select name="transport">
    <?php foreach (['auto' => __('Automatic (TCP, then UDP)'), 'tcp' => 'TCP', 'udp' => __('UDP (older terminals)')] as $v => $label): ?>
      <option value="<?= $v ?>"<?= ($device['transport'] ?? 'auto') === $v ? ' selected' : '' ?>><?= e($label) ?></option>
    <?php endforeach; ?>
  </select></div>
<div data-case="mode:pull">
  <label class="check"><input type="checkbox" name="attendance_only" value="1"<?= checked($device['attendance_only'] ?? true) ?>>
    <b><?= e(__('Attendance only')) ?></b></label>
  <small class="muted"><?= e(__('Register fingers on the terminal. Download punches without sending commands or changing its clock. Pending commands stay paused.')) ?></small>
</div>
