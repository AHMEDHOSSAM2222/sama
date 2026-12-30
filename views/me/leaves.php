<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Leave balance')) ?></h2></div>
      <?= render('employees/_balances', ['balances' => $balances, 'absent' => $absent, 'compact' => false]) ?>
    </div>
    <div class="card">
      <div class="card-header"><h2><?= e(__('My requests')) ?></h2><?= export_buttons('/me/leaves', [], true) ?></div>
      <?php if (!$requests): ?><div class="card-body muted"><?= e(__('No leave requests.')) ?></div><?php else: ?>
      <div class="table-wrap"><table>
        <thead><tr><th><?= e(__('Type')) ?></th><th><?= e(__('Dates')) ?></th><th class="right"><?= e(__('Days')) ?></th><th><?= e(__('Status')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($requests as $r): ?>
          <tr><td><span class="dot" style="color:<?= e($r['color']) ?>"></span> <?= e($r['type_name']) ?><?= leave_attachment($r) ?></td>
            <td class="nowrap"><?= e(fmt_date($r['start_date'])) ?> → <?= e(fmt_date($r['end_date'])) ?></td>
            <td class="right num"><?= e((float) $r['days']) ?></td>
            <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td>
            <td class="actions"><?php if ($r['status'] === 'pending'): ?><form method="post" action="<?= e(url('/me/leaves/' . $r['id'] . '/cancel')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Cancel')) ?></button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>
  <form class="card" method="post" action="<?= e(url('/me/leaves')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Request leave')) ?></h2></div>
    <div class="card-body stack" style="gap:10px">
      <div class="field"><label><?= e(__('Leave type')) ?></label><select name="leave_type_id" required data-attachment-select><?= leave_type_options($types) ?></select></div>
      <div class="field"><label><?= e(__('From')) ?></label><input type="date" name="start_date" value="<?= e(today()) ?>" required></div>
      <div class="field"><label><?= e(__('To')) ?></label><input type="date" name="end_date" value="<?= e(today()) ?>" required></div>
      <div class="field"><label><?= e(__('Reason')) ?></label><textarea name="reason" maxlength="500"></textarea></div>
      <?= render('leaves/_attachment_field', ['required' => true]) ?>
      <button class="btn btn-primary"><?= e(__('Send request')) ?></button>
      <p class="hint" style="margin:0"><?= e(__('Weekends and public holidays are not counted.')) ?></p>
      <?= render('me/_route', ['route' => $route]) ?>
    </div>
  </form>
</div>
