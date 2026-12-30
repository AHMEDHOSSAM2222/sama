<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('My permissions')) ?></h2><?= export_buttons('/me/permissions', [], true) ?></div>
    <?php if (!$rows): ?><div class="empty-state"><?= e(__('No permissions.')) ?></div><?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Date')) ?></th><th><?= e(__('Time')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Status')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="nowrap"><?= e(fmt_date($r['permission_date'])) ?></td>
          <td class="num nowrap"><?= e(time_range($r['from_time'], $r['to_time'])) ?><br><small class="muted"><?= e(fmt_minutes((int) $r['minutes'])) ?></small></td>
          <td><?= e(permission_kind($r['kind'])) ?><?= $r['reason'] ? '<br><small class="muted">' . e($r['reason']) . '</small>' : '' ?></td>
          <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td>
          <td class="actions"><?php if ($r['status'] === 'pending'): ?><form method="post" action="<?= e(url('/me/permissions/' . $r['id'] . '/cancel')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Cancel')) ?></button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <form class="card" method="post" action="<?= e(url('/me/permissions')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Request permission')) ?></h2></div>
    <div class="card-body stack" style="gap:12px">
      <?= render('requests/_permission_form') ?>
      <?php if ($usage['max_count'] || $usage['max_minutes'] || $usage['max_each']): ?>
        <p class="hint" style="margin:0"><?= e(__('This month')) ?>:
          <?= implode(' · ', array_filter([
              $usage['max_count'] ? e(__(':n of :max permissions', [':n' => $usage['count'], ':max' => $usage['max_count']])) : '',
              $usage['max_minutes'] ? e(__(':used of :max hours', [':used' => fmt_used($usage['minutes']), ':max' => fmt_minutes($usage['max_minutes'])])) : '',
              $usage['max_each'] ? e(__('one permission is :t hours at most', [':t' => fmt_minutes($usage['max_each'])])) : '',
          ])) ?></p>
      <?php endif; ?>
      <button class="btn btn-primary"><?= e(__('Send request')) ?></button>
      <?= render('me/_route', ['route' => $route]) ?>
    </div>
  </form>
</div>
