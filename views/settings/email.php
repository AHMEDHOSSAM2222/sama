<?php $chk = static fn (string $k) => checked(($s[$k] ?? '0') === '1'); ?>
<?= render('settings/_tabs', ['active' => 'email']) ?>

<?php if ($s['mail_enabled'] === '1' && !$enabled): ?>
  <div class="alert alert-warn"><?= e(__('Email is switched on but not set up yet: fill in the mail server and the sender address.')) ?></div>
<?php endif; ?>

<div class="grid grid-2">
  <form class="card" method="post" action="<?= e(url('/settings/email')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Email notifications')) ?></h2><?= $enabled ? status_badge('active') : '<span class="badge">' . e(__('Off')) . '</span>' ?></div>
    <div class="card-body stack" style="gap:12px">
      <label class="check"><input type="checkbox" name="mail_enabled" value="1"<?= $chk('mail_enabled') ?>>
        <span><b><?= e(__('Send emails')) ?></b><br>
        <small class="muted"><?= e(__('Approvers get an email when a request reaches them (team leader, head of collection, HR). Everything below needs this switch.')) ?></small></span></label>
      <fieldset style="margin:0">
        <legend><?= e(__('Emails to employees')) ?></legend>
        <div class="stack" style="gap:8px">
          <label class="check"><input type="checkbox" name="notify_employee_decisions" value="1"<?= $chk('notify_employee_decisions') ?>>
            <span><?= e(__('When their leave, permission or mission is approved or rejected')) ?></span></label>
          <label class="check"><input type="checkbox" name="email_payslips" value="1"<?= $chk('email_payslips') ?>>
            <span><?= e(__('When their payslip is ready')) ?><br><small class="muted"><?= e(__('Days worked and days deducted, like the payslip they see in the system (no amounts).')) ?></small></span></label>
          <label class="check"><input type="checkbox" name="email_late" value="1"<?= $chk('email_late') ?>>
            <span><?= e(__('When they were late: every morning, about the day before')) ?></span></label>
          <label class="check"><input type="checkbox" name="email_absent" value="1"<?= $chk('email_absent') ?>>
            <span><?= e(__('When they were absent: every morning, about the day before')) ?></span></label>
          <label class="check"><input type="checkbox" name="email_monthly" value="1"<?= $chk('email_monthly') ?>>
            <span><?= e(__('Their attendance summary for last month, on the 1st')) ?></span></label>
          <p class="hint" style="margin:0"><?= e(__('Messages that HR writes (Messages to employees) are always emailed too. Employees also see all of these in the system (the bell).')) ?></p>
        </div>
      </fieldset>
      <div class="field"><label><?= e(__('HR notification emails')) ?> <span class="hint"><?= e(__('comma separated — empty = the emails of HR users\' employee records')) ?></span></label>
        <input type="text" name="hr_notify_emails" value="<?= e($s['hr_notify_emails']) ?>" placeholder="hr@company.com, manager@company.com"></div>
      <div class="field"><label><?= e(__('Email language')) ?></label>
        <select name="mail_language"><option value="ar"<?= selected($s['mail_language'], 'ar') ?>>العربية</option><option value="en"<?= selected($s['mail_language'], 'en') ?>>English</option></select></div>

      <fieldset style="margin:4px 0 0">
        <legend><?= e(__('Mail server')) ?></legend>
        <div class="form-grid">
          <div class="field"><label><?= e(__('Send with')) ?></label>
            <select name="mail_driver">
              <option value="smtp"<?= selected($s['mail_driver'], 'smtp') ?>><?= e(__('SMTP server (recommended)')) ?></option>
              <option value="mail"<?= selected($s['mail_driver'], 'mail') ?>><?= e(__('PHP mail() of the server')) ?></option>
              <option value="log"<?= selected($s['mail_driver'], 'log') ?>><?= e(__('Don\'t send — write to storage/logs/mail.log (testing)')) ?></option>
            </select></div>
          <div class="field"><label><?= e(__('SMTP server')) ?></label><input type="text" name="smtp_host" value="<?= e($s['smtp_host']) ?>" placeholder="smtp.gmail.com"></div>
          <div class="field"><label><?= e(__('Port')) ?></label><input type="number" name="smtp_port" value="<?= e($s['smtp_port']) ?>" min="1" max="65535"></div>
          <div class="field"><label><?= e(__('Security')) ?></label>
            <select name="smtp_encryption">
              <option value="tls"<?= selected($s['smtp_encryption'], 'tls') ?>>STARTTLS (587)</option>
              <option value="ssl"<?= selected($s['smtp_encryption'], 'ssl') ?>>SSL/TLS (465)</option>
              <option value="none"<?= selected($s['smtp_encryption'], 'none') ?>><?= e(__('None (25)')) ?></option>
            </select></div>
          <div class="field"><label><?= e(__('Username')) ?></label><input type="text" name="smtp_username" value="<?= e($s['smtp_username']) ?>" autocomplete="off" placeholder="hr@company.com"></div>
          <div class="field"><label><?= e(__('Password')) ?> <?php if ($s['smtp_password'] !== ''): ?><span class="hint"><?= e(__('saved — leave empty to keep')) ?></span><?php endif; ?></label>
            <input type="password" name="smtp_password" autocomplete="new-password"></div>
          <div class="field"><label><?= e(__('Sender email')) ?></label><input type="email" name="mail_from_address" value="<?= e($s['mail_from_address']) ?>" placeholder="hr@company.com"></div>
          <div class="field"><label><?= e(__('Sender name')) ?></label><input type="text" name="mail_from_name" value="<?= e($s['mail_from_name']) ?>" placeholder="<?= e($s['company_name']) ?> HR"></div>
        </div>
        <?php if ($s['smtp_password'] !== ''): ?><label class="check" style="margin-top:10px"><input type="checkbox" name="clear_password" value="1"> <?= e(__('Remove the saved password')) ?></label><?php endif; ?>
        <p class="hint" style="margin:10px 0 0"><?= e(__('Gmail: smtp.gmail.com, port 587, STARTTLS, and an App Password (Google account → Security → App passwords). Outlook / Microsoft 365: smtp.office365.com, port 587, STARTTLS.')) ?></p>
      </fieldset>
      <div class="form-actions" style="margin:0"><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
    </div>
  </form>

  <div class="stack">
    <form class="card" method="post" action="<?= e(url('/settings/email/test')) ?>">
      <?= csrf_field() ?>
      <div class="card-header"><h2><?= e(__('Send a test email')) ?></h2></div>
      <div class="card-body row">
        <input type="email" name="test_to" required placeholder="you@company.com" style="flex:1;min-width:200px">
        <button class="btn"><?= e(__('Send test')) ?></button>
      </div>
      <div class="card-footer hint"><?= e(__('Save the settings first. The test is sent immediately, so you see any error right away.')) ?></div>
    </form>

    <?php if ($noEmailCount): ?>
    <div class="card">
      <div class="card-header"><h2><?= e(__('Employees without an email')) ?></h2><span class="badge badge-late"><?= $noEmailCount ?></span></div>
      <div class="card-body">
        <p style="margin-top:0" class="muted"><?= e(__('They get everything in the system only. Add an email on their employee page (Edit → Email).')) ?></p>
        <?php foreach ($noEmail as $m): ?><a class="chip" href="<?= e(url('/employees/' . $m['id'] . '/edit')) ?>"><?= e(full_name($m)) ?></a> <?php endforeach; ?>
        <?php if ($noEmailCount > count($noEmail)): ?><span class="muted">+<?= $noEmailCount - count($noEmail) ?></span><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($missing): ?>
    <div class="card">
      <div class="card-header"><h2><?= e(__('Approvers without an email')) ?></h2><span class="badge badge-late"><?= count($missing) ?></span></div>
      <div class="card-body">
        <p style="margin-top:0" class="muted"><?= e(__('These team leaders / managers will not get emails until you add an email on their employee profile:')) ?></p>
        <?php foreach ($missing as $m): ?><a class="chip" href="<?= e(url('/employees/' . $m['id'] . '/edit')) ?>"><?= e(full_name($m)) ?></a> <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Sent emails')) ?></h2>
        <small class="muted"><?= e(__('Waiting')) ?>: <?= (int) ($counts['pending'] ?? 0) ?> · <?= e(__('Failed')) ?>: <?= (int) ($counts['failed'] ?? 0) ?></small>
        <form method="post" action="<?= e(url('/settings/email/send')) ?>"><?= csrf_field() ?><button class="btn btn-sm"><?= icon('sync') ?> <?= e(__('Send waiting emails now')) ?></button></form></div>
      <?php if (!$queue): ?><div class="empty-state"><?= e(__('No emails yet.')) ?></div><?php else: ?>
      <div class="table-wrap"><table class="table-compact">
        <thead><tr><th><?= e(__('Time')) ?></th><th><?= e(__('To')) ?></th><th><?= e(__('Subject')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($queue as $q): ?>
          <tr><td class="nowrap"><small><?= e(substr($q['sent_at'] ?? $q['created_at'], 5, 11)) ?></small></td>
            <td><small><?= e($q['to_name'] ? $q['to_name'] . ' · ' : '') ?><?= e($q['to_email']) ?></small></td>
            <td><small><?= e($q['subject']) ?></small></td>
            <td><?= $q['status'] === 'sent' ? '<span class="badge badge-done">' . e(__('Sent')) . '</span>' : status_badge($q['status'] === 'sending' ? 'pending' : $q['status']) ?><?= $q['last_error'] && $q['status'] !== 'sent' ? '<br><small style="color:var(--danger)">' . e(mb_substr($q['last_error'], 0, 160)) . '</small>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
      <div class="card-footer hint"><?= e(__('Emails are sent right after they are created (messages to many employees: for up to a minute). Schedule "php scripts/send-emails.php" every 5 minutes (cron or Windows Task Scheduler) to send the rest, retry failures and send the morning attendance emails on time.')) ?></div>
    </div>
  </div>
</div>
