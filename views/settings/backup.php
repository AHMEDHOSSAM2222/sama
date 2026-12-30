<?php
$when = static fn (int $t): string => fmt_date(date('Y-m-d', $t)) . ' · ' . time12(date('H:i', $t));
$chosen = (string) ($s['backup_copy_to'] ?? '');
?>
<?php if ($problem !== null): ?>
  <div class="alert alert-error" role="alert"><b><?= e(__('The backup did not work')) ?>:</b> <?= e($problem) ?></div>
<?php elseif ($last && App\Core\Settings::get('backup_copy_to') === ''): ?>
  <div class="alert alert-warn"><?= e(__('The copies are on this computer only. If its disk breaks, they are lost with it: choose a second place below.')) ?></div>
<?php endif; ?>

<div class="grid grid-2">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Last backup')) ?></h2>
        <?php if ($last): ?><span class="badge badge-<?= $problem === null ? 'present' : 'late' ?>"><?= e($problem === null ? __('All good') : __('Look above')) ?></span><?php endif; ?></div>
      <div class="card-body stack" style="gap:14px">
        <?php if ($last): ?>
        <dl class="dl">
          <dt><?= e(__('Made')) ?></dt><dd><b><?= e($when($last['at'])) ?></b></dd>
          <dt><?= e(__('Database')) ?></dt><dd><bdi dir="ltr"><?= e(file_size_label((int) $last['size'])) ?></bdi></dd>
          <dt><?= e(__('Uploaded files')) ?></dt><dd><?= number_format((int) $last['files']) ?></dd>
          <dt><?= e(__('On this computer')) ?></dt><dd><bdi dir="ltr" class="path"><?= e($folder) ?></bdi></dd>
          <dt><?= e(__('Second place')) ?></dt><dd><?= $last['copy'] === true ? e(__('Copied')) : ($last['copy'] === false ? '<b class="text-danger">' . e(__('Not copied')) . '</b>' : e(__('Not chosen'))) ?></dd>
        </dl>
        <?php else: ?>
        <p class="muted" style="margin:0"><?= e(__('No backup yet. The first one is made by itself, or make it now.')) ?></p>
        <?php endif; ?>
        <div class="row">
          <form method="post" action="<?= e(url('/settings/backup/run')) ?>" data-wait="<?= e(__('Working, please wait…')) ?>"><?= csrf_field() ?><button class="btn btn-primary"><?= e(__('Back up now')) ?></button></form>
          <?php if ($copies): ?><a class="btn" href="<?= e(url('/settings/backup/all')) ?>"><?= icon('download') ?> <?= e(__('Download everything')) ?></a><?php endif; ?>
        </div>
      </div>
      <div class="card-footer hint"><?= e(__('A copy holds salaries, national IDs and employees\' papers. Keep the downloads and the second place private.')) ?></div>
    </div>

    <div class="card">
      <div class="card-header"><h2><?= e(__('Copies')) ?></h2><span class="muted"><?= count($copies) ?></span></div>
      <?php if (!$copies): ?><div class="card-body muted"><?= e(__('No copies in the folder.')) ?></div><?php else: ?>
      <div class="table-wrap scroll-list"><table class="backup-copies">
        <thead><tr><th><?= e(__('Date')) ?></th><th class="num"><?= e(__('Size')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($copies as $c): ?>
          <tr><td><?= e($when($c['at'])) ?><?php if ($c['before']): ?> <span class="badge"><?= e(__('before a restore')) ?></span><?php endif; ?></td>
            <td class="num"><bdi dir="ltr"><?= e(file_size_label($c['size'])) ?></bdi></td>
            <td class="actions"><a class="btn btn-sm" href="<?= e(url('/settings/backup/' . $c['name'])) ?>"><?= icon('download') ?> <?= e(__('Download')) ?></a>
              <button type="button" class="btn btn-sm" data-open="restore-dialog" data-action="<?= e(url('/settings/backup/' . $c['name'] . '/restore')) ?>" data-title="<?= e(__('Go back to :when', [':when' => $when($c['at'])])) ?>"><?= e(__('Restore')) ?></button></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>

  <form class="card" method="post" action="<?= e(url('/settings/backup')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('When and where')) ?></h2></div>
    <div class="card-body stack" style="gap:16px">
      <label class="check"><input type="checkbox" name="backup_auto" value="1"<?= checked($s['backup_auto'] === '1') ?>>
        <span><b><?= e(__('Every day by itself')) ?></b><br><small class="muted"><?= e(__('With the first page anyone opens after this time. If the computer was off, when it is on again.')) ?></small></span></label>
      <div class="form-grid">
        <div class="field"><label><?= e(__('After (time)')) ?></label><input type="time" name="backup_time" value="<?= e($s['backup_time']) ?>" required></div>
        <div class="field"><label><?= e(__('Keep each copy for (days)')) ?></label><input type="number" name="backup_keep_days" value="<?= e($s['backup_keep_days']) ?>" min="7" max="3650" required></div>
      </div>
      <div class="field"><label><?= e(__('Folder on this computer')) ?></label>
        <input type="text" name="backup_folder" value="<?= e($s['backup_folder'] ?: $folder) ?>" dir="ltr" maxlength="250" spellcheck="false"></div>
      <div class="field"><label><?= e(__('Second place outside this computer')) ?></label>
        <input type="text" name="backup_copy_to" value="<?= e($chosen) ?>" dir="ltr" maxlength="250" spellcheck="false" placeholder="E:\sama-backup">
        <p class="hint" style="margin:6px 0 0"><?= e(__('An external drive (E:\\sama-backup), a shared folder on another computer (\\\\SERVER\\backup), or the folder of Google Drive on this computer. The system tries to write there when you save.')) ?></p></div>
      <div class="form-actions" style="margin:0"><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
    </div>
    <div class="card-footer hint"><?= e(__('If this computer is lost: install XAMPP and the system on another one, then double-click scripts\\restore-backup.bat and give it the backup folder.')) ?></div>
  </form>
</div>

<dialog id="restore-dialog">
  <form method="post" action="" data-wait="<?= e(__('Working, please wait…')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('Restore')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <p style="margin:0"><?= e(__('The whole system goes back to that moment, for everyone. What was entered after it (punches, requests, employees) is replaced.')) ?></p>
      <p class="muted" style="margin:0"><?= e(__('A copy of what is there now is made first, so you can come back to it. Pages stop for a minute or two.')) ?></p>
      <div class="field"><label><?= e(__('Your password')) ?></label><input type="password" name="password" required autocomplete="current-password"></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-danger"><?= e(__('Restore')) ?></button></div>
  </form>
</dialog>
