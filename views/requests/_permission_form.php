<?php $staffForm = isset($employees); ?>
<div class="form-grid">
  <?php if ($staffForm): ?>
  <div class="field full"><label><?= e(__('Employee')) ?></label>
    <select name="employee_id" required><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($selected ?? '', $emp['id']) ?>><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
  <?php endif; ?>
  <div class="field"><label><?= e(__('Date')) ?></label><input type="date" name="date" value="<?= e(today()) ?>" required></div>
  <div class="field"><label><?= e(__('Type')) ?></label>
    <select name="kind"><?php foreach (App\Services\RequestService::PERMISSION_KINDS as $k => $label): ?><option value="<?= e($k) ?>"><?= e(__($label)) ?></option><?php endforeach; ?></select></div>
  <div class="field"><label><?= e(__('From')) ?></label><input type="time" name="from_time" required></div>
  <div class="field"><label><?= e(__('To')) ?></label><input type="time" name="to_time" required></div>
  <div class="field full"><label><?= e(__('Reason')) ?></label><textarea name="reason" maxlength="500"></textarea></div>
  <?php if ($staffForm): ?><label class="check full"><input type="checkbox" name="approve" value="1"> <?= e(__('Approve immediately (skip the approval chain)')) ?></label><?php endif; ?>
</div>
