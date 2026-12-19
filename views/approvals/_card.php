<?php
/** @var array $item  pending step + 'request' */
$r = $item['request'];
$type = $item['request_type'];
$typeLabel = ['leave' => __('Leave'), 'permission' => __('Permission'), 'mission' => __('Mission')][$type];
?>
<div class="approval-card">
  <div>
    <div><span class="type-pill"><?= e($typeLabel) ?></span><b><?= e(full_name($item)) ?></b> <small class="muted"><?= e($item['code']) ?><?= $item['department'] ? ' · ' . e($item['department']) : '' ?></small></div>
    <div class="meta">
      <?php if ($type === 'leave'): ?>
        <span><span class="dot" style="color:<?= e($r['color']) ?>"></span> <?= e($r['type_name']) ?><?= $r['paid'] ? '' : ' (' . e(__('unpaid')) . ')' ?></span>
        <span><?= e(fmt_date($r['start_date'])) ?> → <?= e(fmt_date($r['end_date'])) ?></span>
        <span><b><?= e(days_label($r['days'])) ?></b></span>
        <?php if (!empty($r['attachment'])): ?><span><?= leave_attachment($r) ?></span><?php endif; ?>
        <?php foreach (empty($readOnly) ? $balances[$item['employee_id']] ?? [] : [] as $b): if ((int) $b['type']['id'] !== (int) $r['leave_type_id'] || $b['remaining'] === null) continue; ?>
          <span><?= e(__('Balance after approval')) ?>: <b><?= e((float) $b['remaining']) ?></b></span>
        <?php endforeach; ?>
      <?php elseif ($type === 'permission'): ?>
        <span><?= e(permission_kind($r['kind'])) ?></span>
        <span><?= e(fmt_date($r['permission_date'])) ?></span>
        <span class="num"><b><?= e(substr($r['from_time'], 0, 5)) ?> → <?= e(substr($r['to_time'], 0, 5)) ?></b> (<?= e(fmt_minutes((int) $r['minutes'])) ?>)</span>
      <?php else: ?>
        <span><?= icon('globe') ?> <b><?= e($r['destination']) ?></b></span>
        <?php if (!empty($r['attachment'])): ?><span><?= leave_attachment($r, 'mission') ?></span><?php endif; ?>
        <span><?= e(fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' → ' . e(fmt_date($r['end_date'])) : '' ?></span>
        <span class="num"><?= $r['from_time'] ? e(substr($r['from_time'], 0, 5)) . ' → ' . e(substr($r['to_time'], 0, 5)) : e(__('Whole day')) ?></span>
      <?php endif; ?>
    </div>
    <?php $reason = $type === 'mission' ? $r['purpose'] : $r['reason']; if ($reason): ?><div style="margin-top:6px">“<?= e($reason) ?>”</div><?php endif; ?>
    <?= approval_steps($steps[$type][(int) $item['request_id']] ?? []) ?>
  </div>
  <?php if (!empty($readOnly)): ?>
  <div class="decide"><?= request_status(['status' => $item['status']]) ?><small class="muted"><?= e(__('Sent :date', [':date' => fmt_date(substr((string) $item['created_at'], 0, 10))])) ?></small></div>
  <?php elseif (!App\Services\Workflow::canAct($item, App\Core\Auth::user())): ?>
  <div class="decide"><small class="muted"><?= e(__('Waiting for')) ?>: <b><?= e(App\Services\Workflow::stepLabel($item)) ?></b></small>
    <small class="muted"><?= e(__('Only the CEO (or the admin) decides this step.')) ?></small></div>
  <?php else: ?>
  <form class="decide" method="post" action="<?= e(url("/approvals/$type/{$item['request_id']}/approve")) ?>">
    <?= csrf_field() ?>
    <input type="text" name="note" maxlength="255" placeholder="<?= e(__('Note (optional)')) ?>">
    <div class="row">
      <button class="btn btn-primary btn-sm" style="flex:1"><?= icon('check') ?> <?= e(__('Approve')) ?></button>
      <button class="btn btn-danger btn-sm" style="flex:1" formaction="<?= e(url("/approvals/$type/{$item['request_id']}/reject")) ?>"><?= icon('x') ?> <?= e(__('Reject')) ?></button>
    </div>
    <?php if (!empty($onBehalf)): ?><small class="muted"><?= e(__('Waiting for')) ?>: <?= e(App\Services\Workflow::stepLabel($item)) ?> — <?= e(__('you can decide on their behalf')) ?></small><?php endif; ?>
  </form>
  <?php endif; ?>
</div>
