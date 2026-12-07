<div class="card">
  <?php if (!$rows): ?><div class="empty-state"><?= e(__('No messages from HR yet.')) ?></div><?php else: ?>
  <div class="list">
  <?php foreach ($rows as $m): ?>
    <a class="list-item<?= $m['read_at'] ? '' : ' unread' ?>" href="<?= e(url('/me/messages/' . $m['id'])) ?>">
      <span class="list-icon"><?= icon('mail') ?></span>
      <span class="list-main"><b><?= e($m['subject']) ?></b><?= $m['attachment_name'] ? ' ' . icon('clip') : '' ?><br>
        <small class="muted"><?= e(fmt_date(substr($m['created_at'], 0, 10))) ?> <?= e(substr($m['created_at'], 11, 5)) ?></small></span>
      <?php if (!$m['read_at']): ?><span class="badge badge-pending"><?= e(__('New')) ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
