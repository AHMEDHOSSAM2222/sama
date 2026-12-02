<div class="toolbar"><span class="spacer"></span>
  <form method="post" action="<?= e(url('/notifications/read-all')) ?>"><?= csrf_field() ?><button class="btn"><?= icon('check') ?> <?= e(__('Mark all as read')) ?></button></form></div>
<div class="card notif-page">
  <?php if (!$items): ?>
    <div class="empty-state"><?= e(__('No notifications yet.')) ?></div>
  <?php else: ?>
    <?php foreach ($items as $n): ?>
      <a class="notif-item<?= $n['read_at'] === null ? ' unread' : '' ?>" href="<?= e(url('/notifications/' . $n['id'])) ?>">
        <b><?= e($n['title']) ?></b><span><?= e($n['body']) ?></span><small><?= e($n['ago']) ?> · <?= e(substr($n['created_at'], 0, 16)) ?></small></a>
    <?php endforeach; ?>
  <?php endif; ?>
</div>
