<?php $u = App\Core\Auth::user(); ?>
<div class="grid grid-2">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Account')) ?></h2></div>
    <div class="card-body">
      <dl class="dl">
        <dt><?= e(__('Username')) ?></dt><dd><?= e($u['username']) ?></dd>
        <dt><?= e(__('Role')) ?></dt><dd><?= e(__(ucfirst($u['role']))) ?></dd>
        <?php if ($u['employee_id']): ?>
        <dt><?= e(__('Employee')) ?></dt><dd><?= e(full_name($u)) ?> · <?= e($u['employee_code']) ?></dd>
        <?php endif; ?>
      </dl>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Change password')) ?></h2></div>
    <form class="card-body" method="post" action="<?= e(url('/account/password')) ?>">
      <?= csrf_field() ?>
      <div class="stack">
        <div class="field"><label><?= e(__('Current password')) ?></label><input type="password" name="current_password" autocomplete="current-password" required></div>
        <div class="field"><label><?= e(__('New password')) ?></label><input type="password" name="new_password" minlength="8" autocomplete="new-password" required></div>
        <div class="field"><label><?= e(__('Confirm password')) ?></label><input type="password" name="confirm_password" minlength="8" autocomplete="new-password" required></div>
      </div>
      <div class="form-actions"><button class="btn btn-primary"><?= e(__('Change password')) ?></button></div>
    </form>
  </div>
</div>
