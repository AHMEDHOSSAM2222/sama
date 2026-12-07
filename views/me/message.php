<div class="toolbar"><a class="btn" href="<?= e(url('/me/messages')) ?>">← <?= e(__('My messages')) ?></a></div>
<div class="card" style="max-width:760px">
  <div class="card-header"><h2><?= e($message['subject']) ?></h2></div>
  <div class="card-body">
    <p class="muted" style="margin-top:0"><?= str_replace(':name', '<bdi>' . e(trim((string) $message['sender']) ?: 'HR') . '</bdi>', e(__('From :name'))) ?> · <bdi><?= e(fmt_date(substr($message['created_at'], 0, 10))) ?> <?= e(substr($message['created_at'], 11, 5)) ?></bdi></p>
    <div class="message-body"><?= nl2br(e($body)) ?></div>
    <?php if ($message['attachment_name']): ?>
      <p><a class="btn btn-sm" href="<?= e(url('/me/messages/' . $message['id'] . '/attachment')) ?>"><?= icon('clip') ?> <?= e($message['attachment_name']) ?></a></p>
    <?php endif; ?>
  </div>
</div>
