<?php
use App\Services\Complaint;

$staff = $side !== 'employee';
$who = static function (array $m) use ($side): string {
    $name = trim((string) $m['name']) ?: (string) $m['username'];
    return match ($m['side']) {
        'employee' => $side === 'employee' ? __('You') : $name,
        'ceo' => ($name !== '' ? $name . ' · ' : '') . __('CEO'),
        default => ($name !== '' ? $name . ' · ' : '') . __('HR'),
    };
};
?>
<div class="toolbar">
  <a class="btn" href="<?= e(url($back)) ?>">← <?= e($staff ? __('Complaints and requests') : __('My complaints and requests')) ?></a>
  <?php if ($staff): ?>
    <form method="post" action="<?= e(url('/complaints/' . $c['id'] . ($c['status'] === 'open' ? '/close' : '/reopen'))) ?>"><?= csrf_field() ?>
      <button class="btn"><?= icon($c['status'] === 'open' ? 'check' : 'sync') ?> <?= e($c['status'] === 'open' ? __('Close') : __('Reopen')) ?></button></form>
  <?php endif; ?>
</div>
<div class="card chat-card">
  <div class="card-header">
    <div>
      <h2><?= e($c['subject']) ?></h2>
      <small class="muted"><?= e(__(Complaint::KINDS[$c['kind']])) ?><?php if ($staff): ?> · <bdi><?= e(full_name($c)) ?></bdi> (<?= e($c['code']) ?>)<?= $c['department'] ? ' · ' . e($c['department']) : '' ?><?= $c['job_title'] ? ' · ' . e($c['job_title']) : '' ?><?php endif; ?></small>
    </div>
    <?= status_badge($c['status']) ?>
  </div>
  <div class="card-body chat">
    <?php foreach ($messages as $m): $mine = ($m['side'] === 'employee') === !$staff; ?>
      <div class="chat-msg<?= $mine ? ' mine' : '' ?> chat-<?= e($m['side']) ?>">
        <div class="chat-who"><b><bdi><?= e($who($m)) ?></bdi></b> <small class="muted"><bdi><?= e(fmt_date(substr($m['created_at'], 0, 10))) ?> <?= e(substr($m['created_at'], 11, 5)) ?></bdi></small></div>
        <div class="chat-text"><?= nl2br(e($m['body'])) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <form class="card-footer chat-form" id="reply" method="post" action="<?= e(url($action)) ?>">
    <?= csrf_field() ?>
    <textarea name="body" rows="3" maxlength="<?= Complaint::MAX_BODY ?>" required placeholder="<?= e(__('Write a message…')) ?>"></textarea>
    <button class="btn btn-primary"><?= e(__('Send')) ?></button>
  </form>
</div>
<p class="hint">
  <?php if ($c['status'] === 'closed'): ?><?= e($staff ? __('Closed. The employee can write again to reopen it.') : __('HR closed this. Writing again reopens it.')) ?> <?php endif; ?>
  <?= e(__('Only the employee, HR, the admin and the CEO can read this conversation.')) ?>
</p>
