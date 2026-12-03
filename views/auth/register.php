<div class="card auth-card">
  <div class="auth-logo">
    <?= logo_img('auth-logo-img') ?>
    <h1><?= e(__('Create an account')) ?></h1>
    <small><?= e(__('Enter the employee code and national ID that HR has on file for you.')) ?></small>
  </div>
  <?php if (!$open): ?>
    <div class="alert alert-warn"><?= e(__('Registration is closed. Ask HR to create your account.')) ?></div>
  <?php else: ?>
  <form method="post" action="<?= e(url('/register')) ?>">
    <?= csrf_field() ?>
    <div class="field">
      <label for="employee_code"><?= e(__('Employee code')) ?></label>
      <input type="text" id="employee_code" name="employee_code" value="<?= e(old('employee_code')) ?>" maxlength="30" autocomplete="off" required autofocus>
    </div>
    <div class="field">
      <label for="national_id"><?= e(__('National ID')) ?></label>
      <input type="text" id="national_id" name="national_id" inputmode="numeric" maxlength="40" autocomplete="off" required>
    </div>
    <div class="field">
      <label for="username"><?= e(__('Username')) ?> <span class="hint"><?= e(__('English letters and numbers')) ?></span></label>
      <input type="text" id="username" name="username" value="<?= e(old('username')) ?>" pattern="[A-Za-z0-9_.\-@]{3,60}" autocomplete="username" dir="ltr" required>
    </div>
    <div class="field">
      <label for="password"><?= e(__('Password')) ?> <span class="hint"><?= e(__('at least 8 characters')) ?></span></label>
      <input type="password" id="password" name="password" minlength="8" autocomplete="new-password" required>
    </div>
    <div class="field">
      <label for="confirm_password"><?= e(__('Confirm password')) ?></label>
      <input type="password" id="confirm_password" name="confirm_password" minlength="8" autocomplete="new-password" required>
    </div>
    <button class="btn btn-primary" type="submit"><?= e(__('Create an account')) ?></button>
  </form>
  <?php endif; ?>
  <p class="auth-switch"><?= e(__('Already have an account?')) ?> <a href="<?= e(url('/login')) ?>"><?= e(__('Sign in')) ?></a></p>
</div>
