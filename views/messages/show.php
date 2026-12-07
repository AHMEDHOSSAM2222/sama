<?php $read = count(array_filter($recipients, static fn ($r) => $r['read_at'] !== null)); ?>
<div class="toolbar"><a class="btn" href="<?= e(url('/messages')) ?>">← <?= e(__('Messages to employees')) ?></a>
  <a class="btn btn-primary" href="<?= e(url('/messages/new')) ?>"><?= icon('plus') ?> <?= e(__('New message')) ?></a></div>
<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e($message['subject']) ?></h2></div>
    <div class="card-body">
      <p class="muted" style="margin-top:0"><?= e(__('To')) ?>: <bdi><?= e($message['audience']) ?></bdi> · <bdi><?= e(fmt_date(substr($message['created_at'], 0, 10))) ?> <?= e(substr($message['created_at'], 11, 5)) ?></bdi> · <bdi><?= e(trim((string) $message['sender']) ?: (string) $message['username']) ?></bdi></p>
      <div class="message-body"><?= nl2br(e($message['body'])) ?></div>
      <?php if ($message['attachment_name']): ?>
        <p><a class="btn btn-sm" href="<?= e(url('/messages/' . $message['id'] . '/attachment')) ?>"><?= icon('clip') ?> <?= e($message['attachment_name']) ?></a></p>
      <?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Employees')) ?></h2><small class="muted"><?= e(__('Read')) ?>: <?= $read ?> / <?= count($recipients) ?> · <?= e(__('By email')) ?>: <?= (int) $message['emailed'] ?></small></div>
    <div class="table-wrap"><table class="table-compact">
      <tbody>
      <?php foreach ($recipients as $r): ?>
        <tr><td><?= e(full_name($r)) ?> <small class="muted"><?= e($r['code']) ?></small><?= $r['email'] ? '<br><small class="muted">' . icon('mail') . ' ' . e($r['email']) . '</small>' : '' ?></td>
          <td class="right"><?= $r['read_at'] ? '<span class="badge badge-done">' . e(__('Read')) . '</span>' : '<span class="badge">' . e(__('Not read yet')) . '</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-footer hint"><?= e(__('Emails waiting or failed are listed under Settings → Email notifications.')) ?></div>
  </div>
</div>
