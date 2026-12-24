<?php
push_script('js/devices-link.js');
$chip = static function (string $key, string $label) use ($show, $q, $counts): string {
    $href = url('/devices/link', array_filter(['show' => $key === 'all' ? null : $key, 'q' => $q !== '' ? $q : null]));
    return '<a class="chip' . ($show === $key ? ' active' : '') . '" href="' . e($href) . '">' . e(__($label)) . ' <b>' . (int) $counts[$key] . '</b></a>';
};
$who = static fn (array $e): string => full_name($e) . ($e['team'] ? ' · ' . $e['team'] : '') . ($e['status'] !== 'active' ? ' (' . __('Inactive') . ')' : '');
$badge = static function (array $r) use ($stateLabel): string {
    $class = match ($r['state']) {
        'linked' => 'badge-present',
        'suggested' => 'badge-info',
        'code' => 'badge-late',
        'mismatch' => 'badge-late',
        default => $r['punches'] + $r['unknown'] > 0 ? 'badge-absent' : 'badge-neutral',
    };
    return '<span class="badge ' . $class . '">' . e(__($stateLabel($r['state']))) . '</span>';
};
?>
<div class="toolbar">
  <a class="btn btn-ghost" href="<?= e(url('/devices')) ?>">← <?= e(__('Fingerprint terminals')) ?></a>
  <form method="get" action="<?= e(url('/devices/link')) ?>">
    <?php if ($show !== 'all'): ?><input type="hidden" name="show" value="<?= e($show) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(__('Number, name or code')) ?>">
  </form>
  <span class="spacer"></span>
  <?php if ($pullDevices): ?>
    <form method="post" action="<?= e(url('/devices/link/read')) ?>"><?= csrf_field() ?><button class="btn"><?= icon('sync') ?> <?= e(__('Read names from the terminals')) ?></button></form>
  <?php endif; ?>
  <a class="btn" href="<?= e(url('/devices/link', array_filter(['show' => $show === 'all' ? null : $show, 'q' => $q !== '' ? $q : null]) + ['export' => 1])) ?>"><?= icon('download') ?> Excel</a>
</div>

<div class="stats">
  <a class="stat" href="<?= e(url('/devices/link')) ?>"><div class="stat-label"><?= icon('fingerprint') ?> <?= e(__('Numbers on the terminals')) ?></div><div class="stat-value"><?= (int) $counts['all'] ?></div></a>
  <a class="stat" href="<?= e(url('/devices/link', ['show' => 'linked'])) ?>"><div class="stat-label"><span class="stat-dot" style="background:var(--ok)"></span> <?= e(__('Linked')) ?></div><div class="stat-value"><?= (int) $counts['linked'] ?></div></a>
  <a class="stat" href="<?= e(url('/devices/link', ['show' => 'unlinked'])) ?>"><div class="stat-label"><span class="stat-dot" style="background:var(--danger)"></span> <?= e(__('Not linked')) ?></div><div class="stat-value"><?= (int) $counts['unlinked'] ?></div></a>
  <div class="stat"><div class="stat-label"><span class="stat-dot" style="background:var(--warn)"></span> <?= e(__('Punches of unlinked numbers')) ?></div><div class="stat-value"><?= (int) $unknown ?></div></div>
</div>

<?php if (!$read): ?>
  <div class="alert alert-warn"><?= e(__('The list of people on the terminals has not been read yet, so only numbers that already punched are shown, without their names.')) ?>
    <?= e($pullDevices ? __('Click "Read names from the terminals".') : __('Push terminals send a person\'s name when they are added or changed on the terminal.')) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <h2><?= e(__('Link terminal numbers')) ?></h2>
    <div class="chips">
      <?= $chip('all', 'All') ?><?= $chip('unlinked', 'Not linked') ?><?= $chip('suggested', 'Suggestion') ?><?= $chip('code', 'Needs your check') ?><?= $chip('mismatch', 'Different name') ?><?= $chip('linked', 'Linked') ?>
    </div>
    <?php if ($counts['suggested']): ?>
      <form method="post" action="<?= e(url('/devices/link')) ?>" data-confirm="<?= e(__('Link the :n suggested numbers to their employees? Check the list first: each one uses the same name or the same code.', [':n' => $counts['suggested']])) ?>">
        <?= csrf_field() ?><input type="hidden" name="accept" value="all">
        <button class="btn btn-primary btn-sm"><?= icon('check') ?> <?= e(__('Accept all suggestions (:n)', [':n' => $counts['suggested']])) ?></button>
      </form>
    <?php endif; ?>
  </div>
  <p class="card-body hint" style="margin:0;padding-bottom:0"><b><?= e(__('A number that is an employee\'s code (30 = code 30) is linked by itself, with its punches. This page is for the others.')) ?></b> <?= e(__('For each number on the terminal, type or pick the employee\'s code. The number\'s punches move to that employee (from their hire date), and from now on its punches go to them. Nothing is deleted from the terminals and fingerprints stay as they are.')) ?></p>
  <?php if ($counts['code']): ?>
    <div class="alert alert-warn row" style="justify-content:space-between;gap:12px;margin:12px 16px"><span><?= e(__(':n numbers that are an employee\'s code need your check: another employee punches with the number, the employee punches with another one, or a terminal has someone else\'s name for it.', [':n' => $counts['code']])) ?>
      <?php if ($show !== 'code'): ?><a href="<?= e(url('/devices/link', ['show' => 'code'])) ?>"><?= e(__('Show them')) ?></a><?php endif; ?></span>
      <?php if ($show === 'code' && $byCode): ?>
        <form method="post" action="<?= e(url('/devices/link')) ?>" data-confirm="<?= e(__('Give these numbers to the employees with the same code? Their punches move to them too. Check the names first. Numbers that are two different people on two terminals are left out.')) ?>">
          <?= csrf_field() ?><input type="hidden" name="accept" value="codes">
          <button class="btn btn-sm"><?= icon('check') ?> <?= e(__('Link them all by code')) ?></button></form>
      <?php endif; ?></div>
  <?php endif; ?>
  <?php if (!$rows): ?>
    <div class="empty-state"><?= e($counts['all'] ? __('Nothing matches.') : __('No numbers yet. Add a terminal and download from it, or read the names from it.')) ?></div>
  <?php else: ?>
  <form method="post" action="<?= e(url('/devices/link')) ?>" id="same-person"><?= csrf_field() ?></form>
  <form method="post" action="<?= e(url('/devices/link')) ?>" data-link-form>
    <?= csrf_field() ?>
    <div class="table-wrap"><table class="link-table">
      <thead><tr><th><?= e(__('Number')) ?></th><th><?= e(__('Name on the terminal')) ?></th><th><?= e(__('Punches (90 days)')) ?></th><th><?= e(__('Employee')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $pin = (string) $r['pin']; $cur = $r['employee']; $code = $cur ? (string) $cur['code'] : ''; ?>
        <tr>
          <td class="mono"><b><?= e($pin) ?></b></td>
          <td>
            <?= $r['names'] ? '<bdi>' . implode('</bdi> / <bdi>', array_map('e', $r['names'])) . '</bdi>' : '<span class="muted">—</span>' ?>
            <?php if ($r['admin']): ?> <span class="badge badge-neutral"><?= e(__('Terminal admin')) ?></span><?php endif; ?>
            <?php if ($r['conflict']): ?> <span class="badge badge-late" title="<?= e(__('The same number has different names on two terminals: each person needs their own number on every terminal.')) ?>"><?= e(__('Different names on the terminals')) ?></span><?php endif; ?>
            <br><small class="muted"><?= $r['devices'] ? e(implode(', ', array_unique($r['devices']))) : e(__('Only in punches')) ?></small>
          </td>
          <td class="nowrap" data-label="<?= e(__('Punches (90 days)')) ?>">
            <span class="num"><?= (int) $r['punches'] ?></span>
            <?php if ($r['last']): ?><br><small class="muted"><?= e(__('Last: :d', [':d' => fmt_stamp($r['last'])])) ?></small><?php endif; ?>
            <?php if ($r['unknown']): ?><br><span class="badge badge-late"><?= e(__(':n with no employee', [':n' => $r['unknown']])) ?></span><?php endif; ?>
          </td>
          <td class="pick-cell">
            <input type="hidden" name="was[<?= e($pin) ?>]" value="<?= e($code) ?>">
            <input type="text" name="pin[<?= e($pin) ?>]" value="<?= e($code) ?>" list="emp-codes" data-emp-pick data-was="<?= e($code) ?>" autocomplete="off"
                   placeholder="<?= e(__('Code or name')) ?>" aria-label="<?= e(__('Employee for number :pin', [':pin' => $pin])) ?>"<?= $r['linkable'] ? '' : ' disabled title="' . e(__('Numbers may contain only letters and digits.')) . '"' ?>>
            <small class="muted" data-emp-name><?= $cur ? e($who($cur)) : '' ?></small>
            <?php if (!empty($r['by_code'])): ?><small class="muted"><?= e(__('Matched by employee code')) ?></small><?php endif; ?>
            <?php if ($r['mismatch'] && !$r['why']): ?><small class="error-text"><?= e(__('The name on the terminal is different.')) ?></small><?php endif; ?>
            <?php if ($r['why'] === 'two'): ?>
              <small class="error-text"><?= e(__('A terminal has someone else\'s name for this number. If they are two people, give one of them another number on the terminal.')) ?></small>
              <button class="btn btn-sm" form="same-person" name="same" value="<?= e($pin) ?>"><?= icon('check') ?> <?= e(__('Same person')) ?></button>
            <?php endif; ?>
            <?php if ($r['suggest']): $s = $r['suggest']; ?>
              <button type="button" class="btn btn-sm suggest-btn" data-use="<?= e((string) $s['code']) ?>">
                <?= icon('check') ?> <?= e($r['mismatch'] ? __('Maybe: :name', [':name' => full_name($s)]) : full_name($s)) ?> <span class="mono muted"><?= e((string) $s['code']) ?></span>
              </button>
              <small class="muted"><?= e(__($r['reason'] === 'name' ? 'same name' : 'same number as the code')) ?></small>
              <?php if ($r['why']): ?><small class="error-text"><?= e(match ($r['why']) {
                  'held' => __('Another employee already punches with this number.'),
                  'other' => __('This employee already punches with number :pin.', [':pin' => $s['device_pin']]),
                  default => __('The name on the terminal is different.'),
              }) ?></small><?php endif; ?>
            <?php endif; ?>
          </td>
          <td><?= $badge($r) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-footer link-save">
      <small class="muted" data-changed></small>
      <button class="btn btn-primary"><?= icon('check') ?> <?= e(__('Save links')) ?></button>
    </div>
  </form>
  <?= pager($pager) ?>
  <?php endif; ?>
</div>

<?php if ($missing): ?>
<div class="card" style="margin-top:16px">
  <div class="card-header"><h2><?= e(__('Employees not on any terminal')) ?> <small class="muted">(<?= count($missing) ?>)</small></h2></div>
  <p class="card-body hint" style="margin:0;padding-bottom:0"><?= e(__('Active employees whose number is not on the list of any terminal, so they cannot punch on one. Link their number above, or enrol them on the terminal with the number in their profile.')) ?></p>
  <div class="table-wrap"><table class="table-compact">
    <thead><tr><th><?= e(__('Code')) ?></th><th><?= e(__('Name')) ?></th><th><?= e(__('Team')) ?></th><th><?= e(__('Device PIN')) ?></th></tr></thead>
    <tbody>
    <?php foreach (array_slice($missing, 0, 300) as $m): ?>
      <tr><td class="mono"><?= e($m['code']) ?></td><td><a href="<?= e(url('/employees/' . $m['id'])) ?>"><?= e(full_name($m)) ?></a></td>
        <td><?= e(org_label($m['company'], $m['team'])) ?></td><td class="mono"><?= e($m['device_pin'] ?: '—') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (count($missing) > 300): ?><p class="card-body hint" style="margin:0"><?= e(__('and :n more.', [':n' => count($missing) - 300])) ?></p><?php endif; ?>
</div>
<?php endif; ?>

<datalist id="emp-codes">
  <?php foreach ($employees as $e): ?><option value="<?= e((string) $e['code']) ?>" label="<?= e($who($e)) ?>"></option><?php endforeach; ?>
</datalist>
