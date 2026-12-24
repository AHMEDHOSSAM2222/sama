<?php
use App\Core\Auth;
use App\Services\LoginRole;

$v = static fn (string $k) => e($emp[$k] ?? '');
$err = static fn (string $k) => isset($errors[$k]) ? '<span class="error-text">' . e($errors[$k]) . '</span>' : '';
$cls = static fn (string $k) => 'field' . (isset($errors[$k]) ? ' has-error' : '');
$isNew = !isset($emp['id']);
?>
<form method="post" action="<?= e(url($isNew ? '/employees' : '/employees/' . $emp['id'])) ?>" class="card">
  <?= csrf_field() ?>
  <div class="card-body">
    <?php if ($errors): ?><div class="alert alert-error"><?= e(__('Please fix the highlighted fields.')) ?></div><?php endif; ?>

    <fieldset>
      <legend><?= e(__('Personal details')) ?></legend>
      <div class="form-grid">
        <div class="<?= $cls('code') ?>"><label><?= e(__('Employee code')) ?> *</label><input type="text" name="code" value="<?= $v('code') ?>" required maxlength="30"><?= $err('code') ?></div>
        <div class="<?= $cls('first_name') ?>"><label><?= e(__('First name')) ?> *</label><input type="text" name="first_name" value="<?= $v('first_name') ?>" required maxlength="80"><?= $err('first_name') ?></div>
        <div class="field"><label><?= e(__('Last name')) ?></label><input type="text" name="last_name" value="<?= $v('last_name') ?>" maxlength="80"></div>
        <div class="<?= $cls('email') ?>"><label><?= e(__('Email')) ?></label><input type="email" name="email" value="<?= $v('email') ?>" maxlength="160"><?= $err('email') ?></div>
        <div class="field"><label><?= e(__('Phone')) ?></label><input type="tel" name="phone" value="<?= $v('phone') ?>" maxlength="40"></div>
        <div class="field"><label><?= e(__('National ID')) ?></label><input type="text" name="national_id" value="<?= $v('national_id') ?>" maxlength="40"></div>
        <div class="<?= $cls('birth_date') ?>"><label><?= e(__('Birth date')) ?> <span class="hint"><?= e(__('empty = from the national ID')) ?></span></label><input type="date" name="birth_date" value="<?= $v('birth_date') ?>"><?= $err('birth_date') ?></div>
        <div class="field"><label><?= e(__('Reference number')) ?></label><input type="text" name="reference_number" value="<?= $v('reference_number') ?>" maxlength="60"></div>
        <div class="field full"><label><?= e(__('Address')) ?></label><input type="text" name="address" value="<?= $v('address') ?>" maxlength="255"></div>
      </div>
    </fieldset>

    <fieldset>
      <legend><?= e(__('Job')) ?></legend>
      <div class="form-grid">
        <div class="field"><label><?= e(__('Job title')) ?></label><input type="text" name="job_title" value="<?= $v('job_title') ?>" maxlength="120"></div>
        <div class="<?= $cls('department_id') ?>"><label><?= e(__('Department')) ?></label>
          <select name="department_id"><option value="">—</option>
            <?php foreach ($departments as $d): $set = LoginRole::fromRow($d); ?><option value="<?= (int) $d['id'] ?>"<?= selected($emp['department_id'] ?? '', $d['id']) ?><?= $set ? ' data-login="' . e(LoginRole::label($set)) . '"' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?>
          </select><?= $err('department_id') ?></div>
        <div class="<?= $cls('company_id') ?>"><label><?= e(__('Client')) ?> <span class="hint"><?= e(__('empty = our own staff')) ?></span></label>
          <select name="company_id" data-company-select><option value="">—</option><?= company_options($companies, $emp['company_id'] ?? '') ?></select><?= $err('company_id') ?>
          <?php if (!$companies): ?><small class="hint"><a href="<?= e(url('/companies')) ?>"><?= e(__('Add clients')) ?></a></small><?php endif; ?></div>
        <div class="<?= $cls('team_id') ?>"><label><?= e(__('Team')) ?> <span class="hint"><?= e(__('inside the client, e.g. Active')) ?></span></label>
          <select name="team_id" data-follows-company><option value="">—</option><?= team_options($teams, $emp['team_id'] ?? '') ?></select><?= $err('team_id') ?>
          <?php if (!$teams): ?><small class="hint"><a href="<?= e(url('/teams')) ?>"><?= e(__('Add teams')) ?></a></small><?php endif; ?></div>
        <div class="<?= $cls('branch_id') ?>"><label><?= e(__('Branch')) ?> <span class="hint"><?= e(__('the office where they work')) ?></span></label>
          <select name="branch_id" data-follows-company data-own-always><option value="">—</option><?= branch_options($branches, $emp['branch_id'] ?? '') ?></select><?= $err('branch_id') ?>
          <?php if (!$branches): ?><small class="hint"><a href="<?= e(url('/branches')) ?>"><?= e(__('Add branches first')) ?></a></small><?php endif; ?></div>
        <div class="<?= $cls('shift_id') ?>"><label><?= e(__('Shift')) ?></label>
          <select name="shift_id"><option value=""><?= e(__('Default shift')) ?></option>
            <?php foreach ($shifts as $s): ?><option value="<?= (int) $s['id'] ?>"<?= selected($emp['shift_id'] ?? '', $s['id']) ?>><?= e($s['name']) ?> (<?= e(time_range($s['start_time'], $s['end_time'])) ?>)</option><?php endforeach; ?>
          </select><?= $err('shift_id') ?></div>
        <div class="<?= $cls('team_leader_id') ?>"><label><?= e(__('Team leader')) ?> <span class="hint"><?= e(__('empty = the team\'s, else the department\'s team leader')) ?></span></label>
          <select name="team_leader_id"><option value=""><?= e(__('Team\'s or department\'s team leader')) ?></option>
            <?php foreach ($leaders as $l): ?><option value="<?= (int) $l['id'] ?>"<?= selected($emp['team_leader_id'] ?? '', $l['id']) ?>><?= e(full_name($l)) ?> (<?= e($l['code']) ?>)</option><?php endforeach; ?>
          </select><?= $err('team_leader_id') ?></div>
        <div class="<?= $cls('hire_date') ?>"><label><?= e(__('Hire date')) ?></label><input type="date" name="hire_date" value="<?= $v('hire_date') ?>"><?= $err('hire_date') ?></div>
        <div class="<?= $cls('base_salary') ?>"><label><?= e(__('Monthly base salary')) ?></label><input type="number" name="base_salary" step="0.01" min="0" value="<?= $v('base_salary') ?>"><?= $err('base_salary') ?></div>
        <div class="<?= $cls('allowances') ?>"><label><?= e(__('Monthly allowances')) ?></label><input type="number" name="allowances" step="0.01" min="0" value="<?= $v('allowances') ?>"><?= $err('allowances') ?></div>
        <div class="field"><label><?= e(__('Status')) ?></label>
          <select name="status" data-switch="status"><option value="active"<?= selected($emp['status'] ?? 'active', 'active') ?>><?= e(__('Active')) ?></option><option value="inactive"<?= selected($emp['status'] ?? '', 'inactive') ?>><?= e(__('Left the company')) ?></option></select></div>
        <div class="<?= $cls('left_on') ?>" data-case="status:inactive"><label><?= e(__('Last working day')) ?></label>
          <input type="date" name="left_on" value="<?= e(($emp['left_on'] ?? '') ?: (($emp['status'] ?? 'active') === 'active' ? today() : '')) ?>"><?= $err('left_on') ?></div>
        <div class="field" data-case="status:inactive"><label><?= e(__('Reason for leaving')) ?></label>
          <select name="left_reason"><option value="">—</option>
            <?php foreach (App\Controllers\EmployeeController::LEFT_REASONS as $k => $label): ?><option value="<?= e($k) ?>"<?= selected($emp['left_reason'] ?? '', $k) ?>><?= e(__($label)) ?></option><?php endforeach; ?>
          </select></div>
        <div class="field" data-case="status:inactive"><label><?= e(__('Note')) ?></label><input type="text" name="left_note" value="<?= $v('left_note') ?>" maxlength="255"></div>
      </div>
      <p class="hint" data-case="status:inactive"><?= e(__('From the day after the last working day they are not counted absent, payroll pays only the days they worked, their login stops working and their number is removed from the terminals. They still show in reports for the months they worked.')) ?></p>
    </fieldset>

    <fieldset>
      <legend><?= e(__('Fingerprint terminal')) ?></legend>
      <div class="form-grid">
        <div class="<?= $cls('device_pin') ?>"><label><?= e(__('Device PIN / user ID')) ?> <span class="hint"><?= e(__('The number this person has on the fingerprint terminals. Empty = their employee code.')) ?></span></label>
          <input type="text" name="device_pin" value="<?= $v('device_pin') ?>" maxlength="24" pattern="[A-Za-z0-9]+"><?= $err('device_pin') ?></div>
        <div class="field"><label><?= e(__('Card number')) ?> <span class="hint"><?= e(__('Optional RFID card')) ?></span></label><input type="text" name="card_number" value="<?= $v('card_number') ?>" maxlength="40"></div>
      </div>
    </fieldset>

    <?php if ($isNew): ?>
    <fieldset>
      <legend><?= e(__('Login account (optional)')) ?></legend>
      <div class="form-grid">
        <div class="<?= $cls('username') ?>"><label><?= e(__('Username')) ?> <span class="hint"><?= e(__('empty = their employee code')) ?></span></label><input type="text" name="username" value="<?= $v('username') ?>" autocomplete="off" dir="ltr"><?= $err('username') ?></div>
        <div class="<?= $cls('password') ?>"><label><?= e(__('Password')) ?></label><input type="password" name="password" autocomplete="new-password"><?= $err('password') ?></div>
        <?php if ($roles = \App\Services\LoginRole::choices()): ?>
        <div class="field"><label><?= e(__('Role')) ?><?php if (!Auth::isAdmin()): ?> <span class="hint"><?= e(__('later only the admin changes an office role')) ?></span><?php endif; ?></label>
          <select name="role">
            <option value="dept"<?= selected($emp['role'] ?? 'dept', 'dept') ?>><?= e(__('From their department')) ?></option>
            <?php foreach ($roles as $r): ?><option value="<?= $r ?>"<?= selected($emp['role'] ?? 'dept', $r) ?>><?= e(role_label($r, true)) ?></option><?php endforeach; ?>
          </select></div>
        <?php endif; ?>
      </div>
      <p class="hint"><?= e(\App\Controllers\FingerprintController::enabled() ? __('With a login the employee can punch with their phone fingerprint, request leave and see payslips.') : __('With a login the employee can see their attendance, request leave and see payslips.')) ?> <?= e(__('Type a password to make one: the username is their employee code unless you type another.')) ?></p>
      <p class="hint" data-dept-login data-none="<?= e(__('Their department gives no pages: an employee login (the admin can add pages on the Users page).')) ?>" data-some="<?= e(__('From their department, the login opens: :pages')) ?>"></p>
    </fieldset>
    <?php endif; ?>

    <div class="form-actions">
      <a class="btn btn-ghost" href="<?= e(url($isNew ? '/employees' : '/employees/' . $emp['id'])) ?>"><?= e(__('Cancel')) ?></a>
      <button class="btn btn-primary" type="submit"><?= e(__('Save')) ?></button>
    </div>
  </div>
</form>
