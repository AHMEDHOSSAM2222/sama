<div class="toolbar">
  <span class="muted"><?= e(__('Messages go to the employees\' "My messages" page and the bell, and by email to those with an email address.')) ?></span>
  <span class="spacer"></span>
  <?= export_buttons('/messages') ?>
  <a class="btn btn-primary" href="<?= e(url('/messages/new')) ?>"><?= icon('plus') ?> <?= e(__('New message')) ?></a>
</div>
<div class="card">
  <?php if (!$rows): ?><div class="empty-state"><?= e(__('No messages yet.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Subject')) ?></th><th><?= e(__('To')) ?></th><th class="right"><?= e(__('Employees')) ?></th><th class="right"><?= e(__('By email')) ?></th><th class="right"><?= e(__('Read')) ?></th><th><?= e(__('Sent')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $m): ?>
      <tr><td><a href="<?= e(url('/messages/' . $m['id'])) ?>"><b><?= e($m['subject']) ?></b></a><?= $m['attachment_name'] ? ' ' . icon('clip') : '' ?></td>
        <td><small><?= e($m['audience']) ?></small></td>
        <td class="right num"><?= (int) $m['recipients'] ?></td><td class="right num"><?= (int) $m['emailed'] ?></td>
        <td class="right num"><?= (int) $m['read_count'] ?></td>
        <td class="nowrap"><small><bdi><?= e(fmt_moment($m['created_at'])) ?></bdi> · <bdi><?= e(trim((string) $m['sender']) ?: (string) $m['username']) ?></bdi></small></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div><?= pager($pager) ?>
  <?php endif; ?>
</div>
