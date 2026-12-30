<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('My missions')) ?></h2><?= export_buttons('/me/missions', [], true) ?></div>
    <?php if (!$rows): ?><div class="empty-state"><?= e(__('No missions.')) ?></div><?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Destination')) ?></th><th><?= e(__('Dates')) ?></th><th><?= e(__('Time')) ?></th><th><?= e(__('Status')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><b><?= e($r['destination']) ?></b><?= leave_attachment($r, 'mission') ?><?= $r['purpose'] ? '<br><small class="muted">' . e($r['purpose']) . '</small>' : '' ?></td>
          <td class="nowrap"><?= e(fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? '<br>→ ' . e(fmt_date($r['end_date'])) : '' ?></td>
          <td class="num nowrap"><?= $r['from_time'] ? e(time_range($r['from_time'], $r['to_time'])) : e(__('Whole day')) ?></td>
          <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td>
          <td class="actions"><?php if ($r['status'] === 'pending'): ?><form method="post" action="<?= e(url('/me/missions/' . $r['id'] . '/cancel')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Cancel')) ?></button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <form class="card" method="post" action="<?= e(url('/me/missions')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Request mission')) ?></h2></div>
    <div class="card-body stack" style="gap:12px">
      <?= render('requests/_mission_form') ?>
      <p class="hint" style="margin:0"><?= $limit ? e(__('This month')) . ': ' . e(__(':used of :max hours', [':used' => fmt_used($used), ':max' => fmt_minutes($limit)])) : e(__('Missions have no monthly limit.')) ?></p>
      <button class="btn btn-primary"><?= e(__('Send request')) ?></button>
      <?= render('me/_route', ['route' => $route]) ?>
    </div>
  </form>
</div>
