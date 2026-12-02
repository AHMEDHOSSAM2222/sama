<?php use App\Services\DocumentService; ?>
<form class="card" method="post" action="<?= e($action) ?>" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <div class="card-header"><h2><?= e(__('Upload document')) ?></h2></div>
  <div class="card-body stack" style="gap:10px">
    <div class="field"><label><?= e(__('File')) ?> <span class="hint"><?= e(__('PDF, JPG or PNG — max :n MB', [':n' => DocumentService::MAX_BYTES / 1048576])) ?></span></label>
      <input type="file" name="file" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required></div>
    <div class="field"><label><?= e(__('Category')) ?></label>
      <input type="text" name="category" list="doc-categories" placeholder="<?= e(__('e.g. National ID copy')) ?>">
      <datalist id="doc-categories"><?php foreach (DocumentService::CATEGORIES as $c): ?><option value="<?= e(__($c)) ?>"><?php endforeach; ?></datalist></div>
    <div class="field"><label><?= e(__('Title')) ?> <span class="hint"><?= e(__('optional — the file name is used')) ?></span></label><input type="text" name="title" maxlength="160"></div>
    <div class="field"><label><?= e(__('Expiry date')) ?> <span class="hint"><?= e(__('optional, e.g. ID card or contract')) ?></span></label><input type="date" name="expires_on"></div>
    <button class="btn btn-primary"><?= icon('plus') ?> <?= e(__('Upload')) ?></button>
  </div>
</form>
