<?php $staffForm = isset($employees); ?>
<div class="form-grid">
  <?php if ($staffForm): ?>
  <div class="field full"><label><?= e(__('Employee')) ?></label>
    <select name="employee_id" required><option value="">—</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($selected ?? '', $emp['id']) ?>><?= e(full_name($emp)) ?> (<?= e($emp['code']) ?>)</option><?php endforeach; ?></select></div>
  <?php endif; ?>
  <div class="field full"><label><?= e(__('Destination')) ?></label><input type="text" name="destination" maxlength="160" required placeholder="<?= e(__('e.g. Client office — Nasr City')) ?>"></div>
  <div class="field"><label><?= e(__('From date')) ?></label><input type="date" name="start_date" value="<?= e(today()) ?>" required></div>
  <div class="field"><label><?= e(__('To date')) ?></label><input type="date" name="end_date" value="<?= e(today()) ?>" required></div>
  <div class="field"><label><?= e(__('From')) ?> <span class="hint"><?= e(__('optional')) ?></span></label><input type="time" name="from_time"></div>
  <div class="field"><label><?= e(__('To')) ?> <span class="hint"><?= e(__('optional')) ?></span></label><input type="time" name="to_time"></div>
  <p class="hint full" style="margin:0"><?= e(__('Leave the times empty for whole-day missions. With times, the mission is one day and covers lateness / early leave in that window.')) ?></p>
  <div class="field full"><label><?= e(__('Purpose')) ?></label><textarea name="purpose" maxlength="500"></textarea></div>
  <?php $needsFile = !$staffForm && \App\Core\Settings::get('mission_requires_attachment') === '1'; ?>
  <div class="field full"><label><?= e(__('Mission photo')) ?> <span class="hint"><?= e($needsFile ? __('required — JPG, PNG or PDF') : __('optional — JPG, PNG or PDF')) ?></span></label>
    <input type="file" name="attachment" accept="image/*,application/pdf" data-shrink-images<?= $needsFile ? ' required' : '' ?>></div>
  <?php if ($staffForm): ?><label class="check full"><input type="checkbox" name="approve" value="1"> <?= e(__('Approve immediately (skip the approval chain)')) ?></label><?php endif; ?>
</div>
