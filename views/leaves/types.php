<?= render('leaves/_tabs', ['active' => 'types']) ?>
<div class="toolbar"><span class="spacer"></span>
  <button type="button" class="btn btn-primary" data-open="type-dialog" data-action="<?= e(url('/leave-types')) ?>" data-title="<?= e(__('New leave type')) ?>"><?= icon('plus') ?> <?= e(__('New leave type')) ?></button></div>
<?php // the total balances: first type id => the types that add up to it (annual 14 + casual 7 = 21)
$parts = [];
foreach (\App\Services\LeaveService::sharedBalances($types) as $child => $first) {
    $parts[$first] ??= [$first];
    $parts[$first][] = $child;
}
$typeById = array_column($types, null, 'id');
$totalOf = [];
foreach ($parts as $ids) {
    $label = implode(' + ', array_map(static fn ($i) => $typeById[$i]['name'], $ids)) . ' = ' . (float) array_sum(array_map(static fn ($i) => $typeById[$i]['days_per_year'], $ids));
    foreach ($ids as $i) {
        $totalOf[$i] = $label;
    }
}
?>
<div class="card"><div class="table-wrap"><table>
  <thead><tr><th><?= e(__('Name')) ?></th><th class="right"><?= e(__('Days per year')) ?></th><th><?= e(__('Total balance')) ?></th><th><?= e(__('Available after')) ?></th><th><?= e(__('Paid')) ?></th><th><?= e(__('Attachment')) ?></th><th class="right"><?= e(__('Requests')) ?></th><th></th></tr></thead>
  <tbody>
  <?php foreach ($types as $t): ?>
    <tr>
      <td><span class="dot" style="color:<?= e($t['color']) ?>"></span> <?= e($t['name']) ?></td>
      <td class="right num"><?= $t['days_per_year'] === null ? e(__('Unlimited')) : e((float) $t['days_per_year']) ?></td>
      <td><?= isset($totalOf[(int) $t['id']]) ? e($totalOf[(int) $t['id']]) : '<span class="muted">—</span>' ?></td>
      <td><?= (int) $t['waiting_months'] ? e(__(':n months of service', [':n' => (int) $t['waiting_months']])) : e(__('From hire date')) ?></td>
      <td><?= $t['paid'] ? status_badge('active') : '<span class="badge">' . e(__('Unpaid')) . '</span>' ?></td>
      <td><?= $t['requires_attachment'] ? icon('clip') . ' ' . e(__('Required')) : '<span class="muted">—</span>' ?></td>
      <td class="right num"><?= (int) $t['used'] ?></td>
      <td class="actions">
        <button type="button" class="link-btn" data-open="type-dialog" data-title="<?= e(__('Edit leave type')) ?>" data-action="<?= e(url('/leave-types/' . $t['id'])) ?>"
          data-values="<?= e(json_encode(['name' => $t['name'], 'days_per_year' => $t['days_per_year'] === null ? '' : (float) $t['days_per_year'], 'counts_from_id' => (string) ($t['counts_from_id'] ?? ''), 'paid' => (int) $t['paid'], 'color' => $t['color'], 'waiting_months' => (int) $t['waiting_months'], 'requires_attachment' => (int) $t['requires_attachment']])) ?>"><?= e(__('Edit')) ?></button>
        &nbsp;<form method="post" action="<?= e(url('/leave-types/' . $t['id'] . '/delete')) ?>" data-confirm="<?= e(__('Delete this leave type?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>

<dialog id="type-dialog">
  <form method="post" action="<?= e(url('/leave-types')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('New leave type')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="80"></div>
      <div class="field"><label><?= e(__('Days per year')) ?> <span class="hint"><?= e(__('empty = unlimited')) ?></span></label><input type="number" name="days_per_year" step="0.5" min="0"></div>
      <div class="field full"><label><?= e(__('Part of the total balance of')) ?> <span class="hint"><?= e(__('e.g. annual 14 + casual 7 = a total balance of 21 days')) ?></span></label>
        <select name="counts_from_id"><option value="">— <?= e(__('on its own')) ?></option><?php foreach ($types as $p): if ($p['days_per_year'] === null || $p['counts_from_id']) continue; ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?> (<?= e((float) $p['days_per_year']) ?>)</option><?php endforeach; ?></select></div>
      <div class="field"><label><?= e(__('Available after (months of service)')) ?> <span class="hint"><?= e(__('0 = from hire date')) ?></span></label><input type="number" name="waiting_months" min="0" max="24" value="3"></div>
      <div class="field"><label><?= e(__('Color')) ?></label><input type="color" name="color" value="#2563eb" style="height:38px;width:100%"></div>
      <label class="check full"><input type="checkbox" name="paid" value="1" checked> <?= e(__('Paid leave (no salary deduction)')) ?></label>
      <label class="check full"><input type="checkbox" name="requires_attachment" value="1"> <?= e(__('Employees must attach a photo or PDF (e.g. the medical report of a sick leave)')) ?></label>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
