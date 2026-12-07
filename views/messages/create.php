<?php
push_script('js/messages.js');
$draft = $_SESSION['message_draft'] ?? ['subject' => '', 'body' => ''];
unset($_SESSION['message_draft']);
$sel = static fn (string $t) => $target === $t ? $selected : null;
?>
<?php if (!$emailOn): ?>
  <div class="alert alert-warn"><?= e(__('Email is off: employees will see the message under My messages and in the bell only.')) ?>
    <?php if (App\Core\Auth::can('settings')): ?><a href="<?= e(url('/settings/email')) ?>"><?= e(__('Set up email')) ?></a><?php endif; ?></div>
<?php endif; ?>
<form class="card" method="post" action="<?= e(url('/messages')) ?>" enctype="multipart/form-data" style="max-width:860px" data-message-form data-count-url="<?= e(url('/messages/count')) ?>">
  <?= csrf_field() ?>
  <div class="card-header"><h2><?= icon('mail') ?> <?= e(__('New message')) ?></h2></div>
  <div class="card-body stack" style="gap:14px">
    <div class="field"><label><?= e(__('To')) ?></label>
      <select name="target" data-switch="target">
        <option value="all"<?= selected($target, 'all') ?>><?= e(__('All employees')) ?></option>
        <option value="company"<?= selected($target, 'company') ?>><?= e(__('A company or bank')) ?></option>
        <option value="branch"<?= selected($target, 'branch') ?>><?= e(__('A branch')) ?></option>
        <option value="department"<?= selected($target, 'department') ?>><?= e(__('A department')) ?></option>
        <option value="team"<?= selected($target, 'team') ?>><?= e(__('A team')) ?></option>
        <option value="employees"<?= selected($target, 'employees') ?>><?= e(__('Chosen employees')) ?></option>
      </select></div>
    <div class="field" data-case="target:company"><label><?= e(__('Companies and banks')) ?> <span class="hint"><?= e(__('Ctrl + click to choose more than one')) ?></span></label>
      <select name="company_ids[]" multiple required><?= company_options($companies, $sel('company')) ?></select></div>
    <div class="field" data-case="target:branch"><label><?= e(__('Branches')) ?> <span class="hint"><?= e(__('Ctrl + click to choose more than one')) ?></span></label>
      <select name="branch_ids[]" multiple required><?= branch_options($branches, $sel('branch')) ?></select></div>
    <div class="field" data-case="target:department"><label><?= e(__('Departments')) ?> <span class="hint"><?= e(__('Ctrl + click to choose more than one')) ?></span></label>
      <select name="department_ids[]" multiple required><?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($sel('department'), $d['id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="field" data-case="target:team"><label><?= e(__('Teams')) ?> <span class="hint"><?= e(__('a team includes the teams inside it')) ?></span></label>
      <select name="team_ids[]" multiple required><?= team_options($teams, $sel('team')) ?></select></div>
    <div class="field" data-case="target:employees"><label><?= e(__('Employees')) ?> <span class="hint"><?= e(__('Ctrl + click to choose more than one')) ?></span></label>
      <input type="search" placeholder="<?= e(__('Search by name or code')) ?>" data-filter-options="employees_ids">
      <select name="employees_ids[]" multiple required>
        <?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($sel('employees'), $emp['id']) ?>><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)<?= $emp['email'] ? '' : ' — ' . e(__('no email')) ?></option><?php endforeach; ?>
      </select></div>
    <p class="recipient-count" data-recipient-count aria-live="polite"></p>

    <div class="field"><label><?= e(__('Subject')) ?></label><input type="text" name="subject" maxlength="200" required value="<?= e($draft['subject']) ?>"></div>
    <div class="field"><label><?= e(__('Message')) ?> <span class="hint"><?= e(__('{name} is replaced with each employee\'s name')) ?></span></label>
      <textarea name="body" rows="10" maxlength="20000" required placeholder="<?= e(__('Dear {name},')) ?>"><?= e($draft['body']) ?></textarea></div>
    <div class="field"><label><?= e(__('Attachment')) ?> <span class="hint"><?= e(__('optional · PDF, JPG, PNG, Word, Excel or PowerPoint · up to :n MB', [':n' => $maxMb])) ?></span></label>
      <input type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.docx,.xlsx,.pptx"></div>
    <div class="form-actions" style="margin:0"><button class="btn btn-primary"><?= icon('mail') ?> <?= e(__('Send')) ?></button></div>
    <?php if ($emailOn && $withoutEmail): ?><p class="hint" style="margin:0"><?= e(__(':n active employees have no email address: they see the message in the system only. Add emails on their employee page.', [':n' => $withoutEmail])) ?></p><?php endif; ?>
  </div>
</form>
