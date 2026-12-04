<?= render('leaves/_tabs', ['active' => 'balances']) ?>
<form class="toolbar" method="get" action="<?= e(url('/leaves/balances')) ?>">
  <select name="year" data-autosubmit><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 4; $y--): ?><option<?= selected($year, $y) ?>><?= $y ?></option><?php endfor; ?></select>
</form>
<div class="card"><div class="table-wrap"><table>
  <thead><tr><th><?= e(__('Employee')) ?></th><?php foreach ($types as $t): ?><th class="right"><span class="dot" style="color:<?= e($t['color']) ?>"></span> <?= e($t['name']) ?></th><?php endforeach; ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><a href="<?= e(url('/employees/' . $r['employee']['id'])) ?>"><?= e(full_name($r['employee'])) ?></a></td>
      <?php foreach ($r['balances'] as $b): ?>
        <td class="right num" title="<?= e(__('Used')) ?> <?= e((float) $b['used']) ?> · <?= e(__('Pending')) ?> <?= e((float) $b['pending']) ?>">
          <?php if ($b['entitled'] === null): ?><?= e((float) $b['used']) ?> <small class="muted"><?= e(__('used')) ?></small>
          <?php else: ?><b><?= e((float) $b['remaining']) ?></b><small class="muted">/<?= e((float) $b['entitled']) ?></small><?php endif; ?>
        </td>
      <?php endforeach; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div><?= pager($pager) ?></div>
