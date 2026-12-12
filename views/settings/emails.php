<?php
use App\Core\Settings;
use App\Services\EmailTypes;

$hint = static function (string $type, array $t): string {
    if ($type === 'monthly') {
        return __('on the 1st of the month, from this time');
    }
    return $t[3] ? __('every day, about the day before') : __('empty = as soon as it happens');
};
?>
<?= render('settings/_tabs', ['active' => 'emails']) ?>

<?php if (!$enabled): ?>
  <div class="alert alert-warn"><?= e(__('Email is off or not set up yet: switch it on and fill in the mail server on the Email notifications tab. What you choose here applies once it works.')) ?></div>
<?php endif; ?>

<?php if ($held): ?>
<div class="card" id="held">
  <div class="card-header"><h2><?= icon('check') ?> <?= e(__('Emails waiting for your approval')) ?></h2>
    <span class="badge badge-late"><?= array_sum(array_map(static fn ($g) => count($g['emails']), $held)) ?></span></div>
  <div class="card-body stack" style="gap:14px">
  <?php foreach ($held as $g): $t = EmailTypes::TYPES[$g['type']] ?? null; $time = $t ? EmailTypes::time($g['type']) : ''; ?>
    <form method="post" action="<?= e(url('/settings/emails/held')) ?>" class="held-group">
      <?= csrf_field() ?>
      <div class="held-head">
        <div><b><?= e($t ? __($t[0]) : $g['type']) ?></b> · <?= e(fmt_date($g['day'])) ?> · <span class="muted"><?= e(__(':n email(s)', [':n' => count($g['emails'])])) ?></span><br>
          <small class="muted"><?= e($time !== '' && $t && !$t[3] ? __('Once you send them they go out at :time.', [':time' => $time]) : __('Once you send them they go out right away.')) ?></small></div>
        <div class="row">
          <button class="btn btn-primary btn-sm" name="action" value="send"><?= e(__('Send the ticked')) ?></button>
          <button class="btn btn-sm" name="action" value="discard" data-confirm-click="<?= e(__('The ticked emails will not be sent. Continue?')) ?>"><?= e(__('Don\'t send the ticked')) ?></button>
        </div>
      </div>
      <details>
        <summary><?= e(__('Show the emails (untick anyone who should not get it)')) ?></summary>
        <div class="table-wrap"><table class="table-compact">
          <thead><tr><th style="width:1%"><input type="checkbox" checked data-tick-all aria-label="<?= e(__('All')) ?>"></th><th><?= e(__('To')) ?></th><th><?= e(__('Subject')) ?></th><th></th></tr></thead>
          <tbody>
          <?php foreach ($g['emails'] as $m): ?>
            <tr><td><input type="checkbox" name="ids[]" value="<?= (int) $m['id'] ?>" checked aria-label="<?= e($m['to_email']) ?>"></td>
              <td><small><?= e($m['to_name'] ? $m['to_name'] . ' · ' : '') ?><?= e($m['to_email']) ?></small></td>
              <td><small><?= e($m['subject']) ?></small></td>
              <td><a class="link-btn" href="<?= e(url('/settings/emails/' . $m['id'])) ?>" target="_blank" rel="noopener"><?= e(__('View')) ?></a></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </details>
    </form>
  <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<form class="card" method="post" action="<?= e(url('/settings/emails')) ?>">
  <?= csrf_field() ?>
  <div class="card-header"><h2><?= e(__('What is emailed, when and to whom')) ?></h2></div>
  <div class="mail-types">
    <div class="mail-type mail-type-head" aria-hidden="true">
      <span><?= e(__('Email type')) ?></span><span><?= e(__('How it goes out')) ?></span><span><?= e(__('When')) ?></span><span><?= e(__('To whom')) ?></span>
    </div>
    <?php foreach (EmailTypes::TYPES as $type => $t): $mode = (string) Settings::get("mail_{$type}_mode", 'auto'); $to = EmailTypes::to($type); ?>
    <div class="mail-type">
      <div><b><?= e(__($t[0])) ?></b><br><small class="muted"><?= e(__($t[1])) ?></small></div>
      <label class="mail-field"><span class="mail-label"><?= e(__('How it goes out')) ?></span>
        <select name="mode[<?= $type ?>]">
          <option value="auto"<?= selected($mode, 'auto') ?>><?= e(__('Automatically')) ?></option>
          <?php if ($t[4]): ?><option value="approve"<?= selected($mode, 'approve') ?>><?= e(__('After HR approves it')) ?></option><?php endif; ?>
          <option value="off"<?= selected($mode, 'off') ?>><?= e(__('Don\'t send')) ?></option>
        </select></label>
      <label class="mail-field"><span class="mail-label"><?= e(__('When')) ?></span>
        <input type="time" name="time[<?= $type ?>]" value="<?= e(EmailTypes::time($type)) ?>"<?= $t[3] ? ' required' : '' ?>>
        <small class="hint"><?= e($hint($type, $t)) ?></small></label>
      <div class="mail-field"><span class="mail-label"><?= e(__('To whom')) ?></span>
        <?php if ($t[2] === ['approver']): ?>
          <small><?= e(__(EmailTypes::RECIPIENTS['approver'])) ?></small>
        <?php else: foreach ($t[2] as $r): ?>
          <label class="check"><input type="checkbox" name="to[<?= $type ?>][]" value="<?= $r ?>"<?= checked(in_array($r, $to, true)) ?>> <span><?= e(__(EmailTypes::RECIPIENTS[$r])) ?></span></label>
        <?php endforeach; endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <div class="card-footer stack" style="gap:8px">
    <p class="hint" style="margin:0"><?= e(__('After HR approves it: the emails wait here until someone with the Settings page sends them (they get a notice in the bell). Employees still see everything inside the system at once.')) ?></p>
    <p class="hint" style="margin:0"><?= e(__('HR gets the lists at:')) ?> <b><?= $hrEmails ? e(implode(', ', array_keys($hrEmails))) : e(__('nobody yet')) ?></b> · <a href="<?= e(url('/settings/email')) ?>"><?= e(__('change on the Email notifications tab')) ?></a></p>
    <div class="form-actions" style="margin:0"><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </div>
</form>

<?php if ($scheduled): ?>
<div class="card">
  <div class="card-header"><h2><?= e(__('Waiting for their time')) ?></h2></div>
  <div class="table-wrap"><table class="table-compact">
    <thead><tr><th><?= e(__('Email type')) ?></th><th><?= e(__('Goes out')) ?></th><th class="right"><?= e(__('Emails')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($scheduled as $q): $t = EmailTypes::TYPES[$q['kind']] ?? null; ?>
      <tr><td><?= e($t ? __($t[0]) : (string) $q['kind']) ?></td><td class="nowrap"><?= e(fmt_date(substr($q['send_after'], 0, 10)) . ' ' . substr($q['send_after'], 11, 5)) ?></td><td class="right num"><?= (int) $q['n'] ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
