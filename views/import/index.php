<?php if ($result !== null): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><?= e($kind === 'employees' ? __('Employees import result') : __('Attendance import result')) ?></h2><small class="muted"><?= e($fileName) ?></small></div>
  <div class="card-body">
    <div class="stats" style="margin:0 0 12px">
      <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--ok)"></span><?= e($kind === 'employees' ? __('Added') : __('Punches added')) ?></div><div class="stat-value"><?= (int) $result['created'] ?></div></div>
      <?php if ($kind === 'employees'): ?><div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--info)"></span><?= e(__('Updated')) ?></div><div class="stat-value"><?= (int) $result['updated'] ?></div></div><?php endif; ?>
      <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--faint)"></span><?= e(__('Skipped')) ?></div><div class="stat-value"><?= (int) $result['skipped'] ?></div></div>
      <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--warn)"></span><?= e(__('Warnings')) ?></div><div class="stat-value"><?= count($result['errors']) ?></div></div>
    </div>
    <?php if ($result['errors']): ?>
      <div class="table-wrap"><table class="table-compact">
        <thead><tr><th><?= e(__('Row')) ?></th><th><?= e(__('Message')) ?></th></tr></thead>
        <tbody><?php foreach (array_slice($result['errors'], 0, 300) as $err): ?><tr><td class="num"><?= (int) $err['row'] ?></td><td><?= e($err['message']) ?></td></tr><?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!$xlsx): ?><div class="alert alert-warn"><?= e(__('The PHP zip extension is off, so only CSV files can be read and exports are CSV. Enable extension=zip in php.ini for Excel files.')) ?></div><?php endif; ?>

<div class="grid grid-2">
  <form class="card" method="post" action="<?= e(url('/import/employees')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= icon('users') ?> <?= e(__('Import employees')) ?></h2><a class="btn btn-sm" href="<?= e(url('/import/template/employees')) ?>"><?= icon('download') ?> <?= e(__('Template')) ?></a></div>
    <div class="card-body stack" style="gap:12px">
      <p style="margin:0"><?= e(__('Adds new employees and updates existing ones (matched by employee code). Clients, branches and departments that don\'t exist are created.')) ?></p>
      <p class="hint" style="margin:0"><?= e(__('Columns (any order, English or Arabic titles): Code, Name, Client, Team, Branch, Department, Job title, Hire date, Base salary, Allowances, Phone, Email, National ID, Birth date, Reference number, Address, Device PIN, Shift, Team leader code, Status.')) ?></p>
      <input type="file" name="file" accept=".xlsx,.csv" required>
      <button class="btn btn-primary"><?= e(__('Import employees')) ?></button>
    </div>
  </form>
  <form class="card" method="post" action="<?= e(url('/import/attendance')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= icon('clock') ?> <?= e(__('Import attendance')) ?></h2><a class="btn btn-sm" href="<?= e(url('/import/template/attendance')) ?>"><?= icon('download') ?> <?= e(__('Template')) ?></a></div>
    <div class="card-body stack" style="gap:12px">
      <p style="margin:0"><?= e(__('Adds punches from another system or an old fingerprint machine export. Punches that already exist are skipped.')) ?></p>
      <p class="hint" style="margin:0"><?= e(__('Columns: Code (or Device PIN) + Date + Check in / Check out — or one row per punch with Date + Time, or a single Date-time column.')) ?></p>
      <input type="file" name="file" accept=".xlsx,.csv" required>
      <button class="btn btn-primary"><?= e(__('Import attendance')) ?></button>
    </div>
  </form>
</div>
<p class="hint" style="margin-top:14px"><?= e(__('Dates can be YYYY-MM-DD or DD/MM/YYYY. Old .xls files must be saved as .xlsx first.')) ?></p>
