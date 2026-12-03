<?php /** @var bool $required  employee form: shown and required only for leave types that need it; HR form: always shown, optional */ ?>
<div class="field full" data-attachment-field<?= !empty($required) ? ' data-required hidden' : '' ?>>
  <label><?= e(__('Attachment')) ?> <span class="hint"><?= e(!empty($required) ? __('photo of the medical report — JPG, PNG or PDF') : __('optional — JPG, PNG or PDF')) ?></span></label>
  <input type="file" name="attachment" accept="image/*,application/pdf" data-shrink-images>
</div>
