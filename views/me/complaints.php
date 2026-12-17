<?php use App\Services\Complaint; ?>
<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('My complaints and requests')) ?></h2></div>
    <?php if (!$rows): ?><div class="empty-state"><?= e(__('Nothing yet. To write to HR, use the form.')) ?></div><?php else: ?>
    <div class="list">
    <?php foreach ($rows as $c): ?>
      <a class="list-item<?= $c['employee_unread'] ? ' unread' : '' ?>" href="<?= e(url('/me/complaints/' . $c['id'])) ?>">
        <span class="list-icon"><?= icon('chat') ?></span>
        <span class="list-main"><b><?= e($c['subject']) ?></b><br>
          <small class="muted"><?= e(__(Complaint::KINDS[$c['kind']])) ?> · <bdi><?= e(fmt_date(substr($c['last_message_at'], 0, 10))) ?> <?= e(substr($c['last_message_at'], 11, 5)) ?></bdi></small></span>
        <?php if ($c['employee_unread']): ?><span class="badge badge-pending"><?= e(__('New')) ?></span><?php endif; ?>
        <?= status_badge($c['status']) ?>
      </a>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <form class="card" method="post" action="<?= e(url('/me/complaints')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Write to HR')) ?></h2></div>
    <div class="card-body stack" style="gap:10px">
      <div class="field"><label><?= e(__('Type')) ?></label>
        <select name="kind"><?php foreach (Complaint::KINDS as $k => $label): ?><option value="<?= e($k) ?>"<?= selected($old['kind'] ?? 'complaint', $k) ?>><?= e(__($label)) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label><?= e(__('Subject')) ?></label><input type="text" name="subject" maxlength="<?= Complaint::MAX_SUBJECT ?>" value="<?= e($old['subject'] ?? '') ?>" required></div>
      <div class="field"><label><?= e(__('Message')) ?></label><textarea name="body" rows="6" maxlength="<?= Complaint::MAX_BODY ?>" required><?= e($old['body'] ?? '') ?></textarea></div>
      <button class="btn btn-primary"><?= e(__('Send')) ?></button>
      <p class="hint" style="margin:0"><?= e(__('Only HR, the admin and the CEO can read it. Your team leader and manager cannot.')) ?></p>
    </div>
  </form>
</div>
