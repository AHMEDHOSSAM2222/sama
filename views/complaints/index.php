<?php use App\Services\Complaint; ?>
<nav class="tabs">
  <?php foreach (['open' => 'Ongoing', 'closed' => 'Closed', 'all' => 'All'] as $k => $label): ?>
    <a href="<?= e(url('/complaints', ['status' => $k])) ?>" class="<?= $status === $k ? 'active' : '' ?>"><?= e(__($label)) ?><span class="count"><?= (int) $counts[$k] ?></span></a>
  <?php endforeach; ?>
</nav>
<div class="toolbar"><span class="hint"><?= e(__('Only HR people with the Complaints page, the system admin and the CEO see these. Team leaders and managers do not.')) ?></span>
  <span class="spacer"></span>
  <?= export_buttons('/complaints', ['status' => $status]) ?></div>
<div class="card">
  <?php if (!$rows): ?><div class="empty-state"><?= e($status === 'open' ? __('No open complaints or requests.') : __('Nothing here.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Employee')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Subject')) ?></th><th class="right"><?= e(__('Messages')) ?></th><th><?= e(__('Last message')) ?></th><th><?= e(__('Answered by')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c): $new = $c['hr_unread'] && $c['status'] === 'open'; ?>
      <tr<?= $new ? ' class="row-new"' : '' ?>>
        <td><b><?= e(full_name($c)) ?></b><br><small class="muted"><?= e($c['code']) ?><?= $c['department'] ? ' · ' . e($c['department']) : '' ?></small></td>
        <td><?= e(__(Complaint::KINDS[$c['kind']])) ?></td>
        <td><a href="<?= e(url('/complaints/' . $c['id'])) ?>"><b><?= e($c['subject']) ?></b></a><?php if ($new): ?> <span class="badge badge-pending"><?= e(__('New')) ?></span><?php endif; ?></td>
        <td class="right num"><?= (int) $c['message_count'] ?></td>
        <td class="nowrap"><small><bdi><?= e(fmt_moment($c['last_message_at'])) ?></bdi></small></td>
        <td><small><?= e(trim((string) $c['handler_name']) ?: ((string) $c['handler_username'] ?: '—')) ?></small></td>
        <td><?= status_badge($c['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div><?= pager($pager) ?>
  <?php endif; ?>
</div>
