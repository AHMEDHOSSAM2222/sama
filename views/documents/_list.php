<?php /** @var array $documents  @var bool $canDelete */ ?>
<?php if (!$documents): ?>
  <div class="empty-state"><?= e(__('No documents uploaded yet.')) ?></div>
<?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Document')) ?></th><th><?= e(__('Category')) ?></th><th><?= e(__('Uploaded')) ?></th><th><?= e(__('Expires')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($documents as $d): $expired = $d['expires_on'] && $d['expires_on'] < today(); ?>
      <tr>
        <td><div class="person"><span class="doc-icon<?= $d['mime'] === 'application/pdf' ? '' : ' img' ?>"><?= $d['mime'] === 'application/pdf' ? 'PDF' : 'IMG' ?></span>
          <div><a href="<?= e(url('/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><b><?= e($d['title']) ?></b></a>
            <small><?= e($d['original_name']) ?> · <?= e(file_size_label((int) $d['size'])) ?></small></div></div></td>
        <td><?= $d['category'] ? e(__($d['category'])) : '—' ?></td>
        <td class="nowrap"><small><?= e(fmt_date($d['created_at'])) ?><?= !empty($d['username']) ? '<br>' . e($d['username']) : '' ?></small></td>
        <td class="nowrap"><?= $d['expires_on'] ? ($expired ? '<span class="badge badge-absent">' . e(__('Expired')) . ' ' . e(fmt_date($d['expires_on'])) . '</span>' : e(fmt_date($d['expires_on']))) : '—' ?></td>
        <td class="actions">
          <a class="btn btn-sm" href="<?= e(url('/documents/' . $d['id'])) ?>" target="_blank" rel="noopener"><?= e(__('View')) ?></a>
          <a class="btn btn-sm" href="<?= e(url('/documents/' . $d['id'], ['download' => 1])) ?>"><?= icon('download') ?></a>
          <?php if (!empty($canDelete)): ?><form method="post" action="<?= e(url('/documents/' . $d['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this document?')) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-danger"><?= icon('x') ?></button></form><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php endif; ?>
