<?php if ($teamless): $shown = array_slice($teamless, 0, 12); /* collectors in no team: HR has to choose one */ ?>
<div class="alert alert-warn" style="margin-bottom:14px"><b><?= e(__('In the Collection department without a team: :n', [':n' => count($teamless)])) ?></b>
  — <?= e(__('their requests go straight to HR, and no head of collection sees them. Open each one and choose the team:')) ?>
  <?php foreach ($shown as $i => $p): ?><?= $i ? ' · ' : '' ?><a href="<?= e(url('/employees/' . $p['id'] . '/edit')) ?>"><?= e(full_name($p)) ?> (<?= e($p['code']) ?>)</a><?php endforeach; ?><?= count($teamless) > count($shown) ? ' ' . e(__('and :n more', [':n' => count($teamless) - count($shown)])) : '' ?></div>
<?php endif; ?>
