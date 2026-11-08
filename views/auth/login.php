<?php use App\Core\Settings; ?>
<div class="card auth-card">
  <div class="auth-logo">
    <span class="brand-mark"><?= icon('fingerprint') ?></span>
    <div><h1><?= e(Settings::get('company_name')) ?></h1><small><?= e(__('HR & fingerprint attendance')) ?></small></div>
  </div>
  <form method="post" action="<?= e(url('/login')) ?>">
    <?= csrf_field() ?>
    <div class="field">
      <label for="username"><?= e(__('Username')) ?></label>
      <input type="text" id="username" name="username" value="<?= e(old('username')) ?>" autocomplete="username" required autofocus>
    </div>
    <div class="field">
      <label for="password"><?= e(__('Password')) ?></label>
      <input type="password" id="password" name="password" autocomplete="current-password" required>
    </div>
    <button class="btn btn-primary" type="submit"><?= e(__('Sign in')) ?></button>
  </form>
</div>
