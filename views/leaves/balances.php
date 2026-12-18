<?= render('leaves/_tabs', ['active' => 'balances']) ?>
<form class="toolbar" method="get" action="<?= e(url('/leaves/balances')) ?>">
  <select name="year" data-autosubmit><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 4; $y--): ?><option<?= selected($year, $y) ?>><?= $y ?></option><?php endfor; ?></select>
</form>
<div class="card"><div class="table-wrap"><table>
  <thead><tr><th><?= e(__('Employee')) ?></th><?php foreach ($types as $t): ?><th class="right"><span class="dot" style="color:<?= e($t['color']) ?>"></span> <?= e($t['name']) ?></th><?php endforeach; ?><?php $pools = $rows ? \App\Services\LeaveService::pools($rows[0]['balances']) : []; foreach ($pools as $p): ?><th class="right" title="<?= e(implode(' + ', $p['names'])) ?>"><?= e(__('Total balance')) ?><br><small class="muted"><?= e(implode(' + ', $p['names'])) ?></small></th><?php endforeach; ?><th class="right" title="<?= e(__('Working days with no punch, no leave and no mission, up to today')) ?>"><span class="dot" style="color:var(--c-absent)"></span> <?= e(__('Absent days')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><a href="<?= e(url('/employees/' . $r['employee']['id'])) ?>"><?= e(full_name($r['employee'])) ?></a></td>
      <?php foreach ($r['balances'] as $b): ?>
        <td class="right num" title="<?= e(__('Used')) ?> <?= e((float) $b['used']) ?> · <?= e(__('Pending')) ?> <?= e((float) $b['pending']) ?>">
          <?php if ($b['entitled'] === null): ?><?= e((float) $b['used']) ?> <small class="muted"><?= e(__('used')) ?></small>
          <?php else: ?><b><?= e((float) $b['remaining']) ?></b><small class="muted">/<?= e((float) $b['entitled']) ?></small><?php endif; ?>
        </td>
      <?php endforeach; ?>
      <?php foreach (\App\Services\LeaveService::pools($r['balances']) as $p): ?>
        <td class="right num" title="<?= e(__('Used')) ?> <?= e((float) $p['used']) ?> · <?= e(__('Pending')) ?> <?= e((float) $p['pending']) ?>"><b><?= e((float) $p['remaining']) ?></b><small class="muted">/<?= e((float) $p['entitled']) ?></small></td>
      <?php endforeach; ?>
      <td class="right num"><a href="<?= e(url('/attendance/employee/' . $r['employee']['id'], ['month' => $year === (int) date('Y') ? date('Y-m') : $year . '-12'])) ?>"<?= $r['absent'] ? ' class="text-danger"' : '' ?>><b><?= (int) $r['absent'] ?></b></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div><?= pager($pager) ?></div>
<p class="hint"><?= e(__('Absent days: working days in :year with no punch, no leave and no mission, up to today. Days before the first punch in the system are not counted.', [':year' => $year])) ?></p>
