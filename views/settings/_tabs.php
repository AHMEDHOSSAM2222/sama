<nav class="tabs">
  <a href="<?= e(url('/settings')) ?>" class="<?= ($active ?? '') === 'general' ? 'active' : '' ?>"><?= e(__('General')) ?></a>
  <a href="<?= e(url('/settings/rules')) ?>" class="<?= ($active ?? '') === 'rules' ? 'active' : '' ?>"><?= e(__('Attendance and pay rules')) ?></a>
  <a href="<?= e(url('/settings/email')) ?>" class="<?= ($active ?? '') === 'email' ? 'active' : '' ?>"><?= e(__('Email notifications')) ?></a>
  <?php $heldCount = (int) \App\Core\DB::val("SELECT COUNT(*) FROM email_queue WHERE status = 'held'"); ?>
  <a href="<?= e(url('/settings/emails')) ?>" class="<?= ($active ?? '') === 'emails' ? 'active' : '' ?>"><?= e(__('Emails: when and to whom')) ?><?= $heldCount ? ' <span class="badge badge-late">' . $heldCount . '</span>' : '' ?></a>
</nav>
