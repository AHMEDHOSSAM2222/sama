<div class="card auth-card">
  <div class="auth-logo">
    <span class="brand-mark"><?= icon('fingerprint') ?></span>
    <div><h1><?= e(__('Welcome to Sama HR')) ?></h1><small><?= e(__('Create the administrator account to finish installation.')) ?></small></div>
  </div>
  <form method="post" action="<?= e(url('/setup')) ?>">
    <?= csrf_field() ?>
    <div class="field">
      <label for="company_name"><?= e(__('Company name')) ?></label>
      <input type="text" id="company_name" name="company_name" value="Sama HR" required>
    </div>
    <div class="field">
      <label for="weekend"><?= e(__('Weekly days off')) ?></label>
      <select id="weekend" name="weekend">
        <option value="5,6"><?= e(__('Friday & Saturday')) ?></option>
        <option value="5"><?= e(__('Friday')) ?></option>
        <option value="6,0"><?= e(__('Saturday & Sunday')) ?></option>
        <option value="0"><?= e(__('Sunday')) ?></option>
      </select>
    </div>
    <div class="field">
      <label for="username"><?= e(__('Admin username')) ?></label>
      <input type="text" id="username" name="username" value="admin" autocomplete="username" required>
    </div>
    <div class="field">
      <label for="password"><?= e(__('Password')) ?> <span class="hint"><?= e(__('(at least 8 characters)')) ?></span></label>
      <input type="password" id="password" name="password" autocomplete="new-password" minlength="8" required>
    </div>
    <div class="field">
      <label for="confirm_password"><?= e(__('Confirm password')) ?></label>
      <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" minlength="8" required>
    </div>
    <button class="btn btn-primary" type="submit"><?= e(__('Install')) ?></button>
  </form>
</div>
