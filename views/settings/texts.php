<?php
use App\Core\Lang;
use App\Services\CustomTexts;

push_script('js/texts.js');
$langs = Lang::current() === 'ar' ? ['ar', 'en'] : ['en', 'ar'];
$langName = ['ar' => __('In Arabic'), 'en' => __('In English')];
$here = static fn (string $show) => url('/settings/texts', ['show' => $show === 'names' ? null : $show]);
$chips = ['names' => __('Main names'), 'changed' => __('Changed'), 'all' => __('All the texts')];
$cell = static function (array $t, string $lang) use ($wrong, $langName): string {
    $id = $t['id'];
    $bad = $wrong[$id][$lang] ?? null;
    [$original, $now] = [$t['original'][$lang], $t['now'][$lang]];
    $value = $bad['value'] ?? $t['new'][$lang] ?? $now;
    $parts = CustomTexts::parts($original);
    return '<td data-text>'
        . '<span class="text-lang">' . e($langName[$lang]) . '</span>'
        . '<input type="hidden" name="was[' . $lang . '][' . $id . ']" value="' . e($now) . '">'
        . '<textarea name="' . $lang . '[' . $id . ']" rows="1" lang="' . $lang . '" dir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '" maxlength="' . CustomTexts::MAX . '"'
        . ' data-was="' . e($now) . '" data-original="' . e($original) . '" aria-label="' . e($langName[$lang] . ': ' . $original) . '"' . ($bad ? ' aria-invalid="true"' : '') . '>' . e($value) . '</textarea>'
        . ($bad ? '<small class="error-text">' . e($bad['why']) . '</small>' : '')
        . (isset($t['new']) && $t['new'][$lang] !== $now && $now !== $original ? '<small class="muted">' . e(__('Now:')) . ' <bdi>' . e($now) . '</bdi></small>' : '')
        . ($parts ? '<small class="muted">' . e(__('The system fills in')) . ' <bdi class="mono" dir="ltr">' . e(implode(' ', $parts)) . '</bdi></small>' : '')
        . '<small class="muted text-original"' . ($value === $original ? ' hidden' : '') . '>' . e(__('Original:')) . ' <bdi>' . e($original) . '</bdi> · '
        . '<button type="button" class="link-btn" data-restore>' . e(__('Bring it back')) . '</button></small></td>';
};
?>
<p class="hint" style="margin-top:0"><?= e(__('Change any name or sentence of the system: menus, titles, buttons, messages and emails. A changed text changes for everyone, everywhere it is written.')) ?>
  <?= e(__('The names of your own things are on their pages:')) ?>
  <a href="<?= e(url('/settings')) ?>"><?= e(__('Company name')) ?></a> · <a href="<?= e(url('/departments')) ?>"><?= e(__('Departments')) ?></a> · <a href="<?= e(url('/branches')) ?>"><?= e(__('Branches')) ?></a> ·
  <a href="<?= e(url('/teams')) ?>"><?= e(__('Teams')) ?></a> · <a href="<?= e(url('/leave-types')) ?>"><?= e(__('Leave types')) ?></a> · <a href="<?= e(url('/shifts')) ?>"><?= e(__('Shifts')) ?></a></p>

<?php foreach ($more as $m): ?>
  <div class="alert alert-info row texts-more"><span><?= e(__('":a" is also written in :n other texts.', [':a' => $m['from'], ':n' => $m['count']])) ?></span>
    <a class="btn btn-sm" href="<?= e(url('/settings/texts', ['q' => $m['from'], 'with' => $m['to']])) ?>"><?= e(__('Change them to ":b" too', [':b' => $m['to']])) ?></a></div>
<?php endforeach; ?>
<form class="toolbar" method="get" action="<?= e(url('/settings/texts')) ?>">
  <input type="search" name="q" value="<?= e($q) ?>" class="texts-search" placeholder="<?= e(__('Write the word or sentence as you see it on the page')) ?>" aria-label="<?= e(__('Search')) ?>">
  <button class="btn"><?= e(__('Search')) ?></button>
</form>
<div class="chips" style="margin-bottom:14px">
  <?php foreach ($chips as $k => $label): ?><a class="chip<?= $show === $k ? ' active' : '' ?>" href="<?= e($here($k)) ?>"><?= e($label) ?> <b><?= (int) $counts[$k] ?></b></a>
  <?php endforeach; ?>
</div>

<?php if ($everywhere): ?>
<form class="card texts-everywhere" method="get" action="<?= e(url('/settings/texts')) ?>">
  <input type="hidden" name="q" value="<?= e($q) ?>">
  <div class="card-body">
    <label for="with"><b><?= e(__('Change ":w" everywhere to', [':w' => $q])) ?></b></label>
    <input type="text" id="with" name="with" value="<?= e($with) ?>" maxlength="200" required>
    <button class="btn"><?= e(__('Show what changes')) ?></button>
    <small class="hint"><?= e(__('Nothing is saved before you look at the list and click Save.')) ?></small>
  </div>
</form>
<?php endif; ?>

<div class="card">
<?php if (!$rows): ?>
  <div class="empty-state"><?= e(match (true) {
      $with !== '' => __('No text has ":w" any more.', [':w' => $q]),
      $q !== '' => __('No text has these words. Write one or two words of it, without names or numbers.'),
      default => __('Nothing is changed yet: every text is the original one.'),
  }) ?></div>
<?php else: ?>
  <?php if ($with !== ''): ?><p class="card-body" style="margin:0;padding-bottom:0"><b><?= e(__(':n texts would change. Look at them, correct any you like, then click Save.', [':n' => $total])) ?></b></p><?php endif; ?>
  <form method="post" action="<?= e(url('/settings/texts')) ?>" data-texts-form>
    <?= csrf_field() ?>
    <?php foreach (['q' => $q, 'with' => $with, 'show' => $show === 'names' ? '' : $show, 'page' => $pager['page'] > 1 ? $pager['page'] : ''] as $k => $v): if ((string) $v !== ''): ?>
      <input type="hidden" name="<?= $k ?>" value="<?= e((string) $v) ?>">
    <?php endif; endforeach; ?>
    <table class="texts-table">
      <thead><tr><?php foreach ($langs as $l): ?><th><?= e($langName[$l]) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($rows as $t): ?>
        <tr><?php foreach ($langs as $l) { echo $cell($t, $l); } ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="card-footer link-save">
      <small class="muted" data-changed></small>
      <button class="btn btn-primary"><?= icon('check') ?> <?= e(__('Save')) ?></button>
    </div>
  </form>
  <?= pager($pager) ?>
<?php endif; ?>
</div>
