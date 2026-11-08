<?php push_script('js/fingerprint.js'); ?>
<div class="grid grid-2">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Registered devices')) ?></h2></div>
    <?php if (!$passkeys): ?>
      <div class="card-body muted"><?= e(__('No fingerprint registered yet.')) ?></div>
    <?php else: ?>
      <ul class="timeline card-body">
      <?php foreach ($passkeys as $p): ?>
        <li><?= icon('fingerprint') ?><div style="flex:1"><b><?= e($p['label']) ?></b><br><small class="muted"><?= e(__('Added')) ?> <?= e(fmt_date($p['created_at'])) ?><?= $p['last_used_at'] ? ' · ' . e(__('last used')) . ' ' . e(substr($p['last_used_at'], 0, 16)) : '' ?></small></div>
          <form method="post" action="<?= e(url('/fingerprints/' . $p['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this fingerprint device?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Remove')) ?></button></form></li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Register this device')) ?></h2></div>
    <div class="card-body stack" style="gap:12px">
      <?php if (!$secure): ?><div class="alert alert-warn" style="margin:0"><?= e(__('Browser fingerprint needs HTTPS. It works on http://localhost for testing, but other devices must open the site over https://.')) ?></div><?php endif; ?>
      <div class="alert alert-warn hidden" data-fp-unsupported style="margin:0"><?= e(__('Fingerprint needs HTTPS (or localhost).')) ?></div>
      <p style="margin:0"><?= e(__('Use the fingerprint sensor of this phone or laptop to punch in and out. Your fingerprint never leaves the device — the device only proves to the server that it recognised you.')) ?></p>
      <button type="button" class="btn btn-primary" data-fp-enroll><?= icon('fingerprint') ?> <?= e(__('Register fingerprint on this device')) ?></button>
      <div class="punch-result" data-fp-result></div>
    </div>
  </div>
</div>
