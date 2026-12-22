<?= render('attendance/employee', [
    'month' => $month, 'emp' => $emp, 'days' => $days, 'total' => $total, 'punches' => $punches, 'adjust' => $adjust,
    'backUrl' => url('/team'), 'backLabel' => __('My team'), 'monthUrl' => '/team/' . $emp['id'],
]) ?>
<div class="grid grid-2" style="margin-top:16px">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Leave balance')) ?> <?= date('Y') ?></h2></div>
    <?= render('employees/_balances', ['balances' => $balances, 'absent' => $absent]) ?>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Pending and upcoming requests')) ?></h2></div>
    <?php if (!$requests): ?><div class="empty-state"><?= e(__('No requests.')) ?></div><?php else: ?>
    <div class="table-wrap"><table>
      <tbody>
      <?php foreach ($requests as $q): ?>
        <tr><td><span class="type-pill"><?= e(['leave' => __('Leave'), 'permission' => __('Permission'), 'mission' => __('Mission')][$q['type']]) ?></span><?= e($q['label']) ?><br><small class="muted"><?= e($q['when']) ?></small></td>
          <td><?= request_status($q['row'], $q['steps']) ?><?= approval_steps($q['steps']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
</div>
