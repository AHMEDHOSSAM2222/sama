<?php if ($canPrepare): ?>
<form class="toolbar" method="post" action="<?= e(url('/payroll')) ?>">
  <?= csrf_field() ?>
  <label for="period"><?= e(__('Month')) ?></label>
  <input type="month" id="period" name="period" value="<?= e(date('Y-m', strtotime('first day of last month'))) ?>" required>
  <button class="btn btn-primary"><?= icon('money') ?> <?= e(__('Run payroll')) ?></button>
  <span class="hint"><?= e($financeApproval
      ? __('Calculated from attendance, leaves and salary settings. Adjust bonuses, then send it to Finance for approval.')
      : __('Calculated from attendance, leaves and salary settings. You can adjust bonuses before finalizing.')) ?></span>
</form>
<?php else: ?>
<p class="hint"><?= e(__('HR prepares each month\'s payroll and sends it to you. Open a payroll that is waiting for Finance to approve it or return it with a note.')) ?></p>
<?php endif; ?>

<div class="card">
  <?php if ($runs): ?><div class="card-header"><h2><?= e(__('Months')) ?></h2><?= export_buttons('/reports/payroll-months', ['year' => substr($runs[0]['period'], 0, 4)], true) ?></div><?php endif; ?>
  <?php if (!$runs): ?>
    <div class="empty-state"><?= e(__('No payroll runs yet.')) ?></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Month')) ?></th><th><?= e(__('Status')) ?></th><th class="right"><?= e(__('Employees')) ?></th><th class="right"><?= e(__('Gross')) ?></th><th class="right"><?= e(__('Net pay')) ?></th><th><?= e(__('Created')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($runs as $r): ?>
      <tr<?= $r['status'] === 'submitted' ? ' class="row-highlight"' : '' ?>>
        <td><a href="<?= e(url('/payroll/' . $r['id'])) ?>"><b><?= e($r['period']) ?></b></a></td>
        <td><?= status_badge($r['status']) ?></td>
        <td class="right num"><?= (int) $r['employees'] ?></td>
        <td class="right num"><?= e(money($r['total_gross'])) ?></td>
        <td class="right num"><b><?= e(money($r['total_net'])) ?></b></td>
        <td><small class="muted"><?= e(fmt_date($r['created_at'])) ?> · <?= e($r['username'] ?? '') ?></small></td>
        <td class="actions"><a class="btn btn-sm" href="<?= e(url('/payroll/' . $r['id'])) ?>"><?= e(__('Open')) ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
