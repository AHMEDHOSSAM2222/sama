<dialog id="punch-dialog">
  <form method="post" action="<?= e(url('/attendance/logs')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Add manual punch')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Employee')) ?></label>
        <select name="employee_id" required><option value="">—</option>
          <?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"<?= selected($selected ?? '', $e['id']) ?>><?= e(full_name($e)) ?> (<?= e($e['code']) ?>)</option><?php endforeach; ?>
        </select></div>
      <div class="field"><label><?= e(__('Date')) ?></label><input type="date" name="date" value="<?= e($date ?? today()) ?>" required></div>
      <div class="field"><label><?= e(__('Time')) ?></label><input type="time" name="time" value="<?= e(date('H:i')) ?>" required></div>
      <div class="field"><label><?= e(__('Type')) ?></label>
        <select name="punch_type"><option value="auto"><?= e(__('Auto (first in / last out)')) ?></option><option value="in"><?= e(__('Check in')) ?></option><option value="out"><?= e(__('Check out')) ?></option></select></div>
      <div class="field"><label><?= e(__('Note')) ?></label><input type="text" name="note" maxlength="255" placeholder="<?= e(__('e.g. forgot to punch')) ?>"></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
