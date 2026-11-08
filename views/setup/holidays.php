<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Public holidays')) ?></h2>
      <form method="get" action="<?= e(url('/holidays')) ?>"><select name="year" data-autosubmit><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 3; $y--): ?><option<?= selected($year, $y) ?>><?= $y ?></option><?php endfor; ?></select></form></div>
    <?php if (!$holidays): ?><div class="empty-state"><?= e(__('No holidays for this year.')) ?></div><?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Date')) ?></th><th><?= e(__('Day')) ?></th><th><?= e(__('Name')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($holidays as $h): ?>
        <tr><td class="num"><?= e($h['holiday_date']) ?></td><td><?= e(day_name((int) gmdate('w', wall_ts($h['holiday_date'] . ' 00:00:00')), false)) ?></td><td><?= e($h['name']) ?></td>
          <td class="actions"><form method="post" action="<?= e(url('/holidays/' . $h['id'] . '/delete')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <form class="card" method="post" action="<?= e(url('/holidays')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Add holiday')) ?></h2></div>
    <div class="card-body stack" style="gap:10px">
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120" placeholder="<?= e(__('e.g. Eid al-Fitr')) ?>"></div>
      <div class="field"><label><?= e(__('From')) ?></label><input type="date" name="date" required></div>
      <div class="field"><label><?= e(__('To')) ?> <span class="hint"><?= e(__('optional, for multi-day holidays')) ?></span></label><input type="date" name="to_date"></div>
      <button class="btn btn-primary"><?= e(__('Add')) ?></button>
      <p class="hint" style="margin:0"><?= e(__('Holidays are not counted as absence; working on a holiday counts as overtime.')) ?></p>
    </div>
  </form>
</div>
