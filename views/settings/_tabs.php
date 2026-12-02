<?php if (App\Services\Mailer::available()): ?>
<nav class="tabs">
  <a href="<?= e(url('/settings')) ?>" class="<?= ($active ?? '') === 'general' ? 'active' : '' ?>"><?= e(__('General')) ?></a>
  <a href="<?= e(url('/settings/email')) ?>" class="<?= ($active ?? '') === 'email' ? 'active' : '' ?>"><?= e(__('Email notifications')) ?></a>
</nav>
<?php endif; ?>
