<?php
$deptPicker = static function (array $departments, array $checked = []): string {
    if (!$departments) {
        return '<p class="hint" style="margin:0">' . e(__('No departments yet.')) . '</p>';
    }
    $html = '<div class="check-grid">';
    foreach ($departments as $d) {
        $html .= '<label class="check"><input type="checkbox" name="working_departments[]" value="' . (int) $d['id'] . '"'
            . checked(in_array((int) $d['id'], $checked, true)) . '> ' . e($d['name']) . '</label>';
    }
    return $html . '</div>';
};
// "CIB · Active", "CIB · Active / PIL Active": a team, then the teams inside it
$teamLabel = static fn (array $t) => ($t['company'] ? $t['company'] . ' · ' : '') . ($t['parent'] ? $t['parent'] . ' / ' : '') . $t['name'];
$teamPicker = static function (array $teams, array $checked = []) use ($teamLabel): string {
    if (!$teams) {
        return '<p class="hint" style="margin:0">' . e(__('No teams yet.')) . '</p>';
    }
    $html = '<div class="check-grid">';
    foreach ($teams as $t) {
        $html .= '<label class="check"><input type="checkbox" name="working_teams[]" value="' . (int) $t['id'] . '"'
            . checked(in_array((int) $t['id'], $checked, true)) . '> ' . e($teamLabel($t)) . '</label>';
    }
    return $html . '</div>';
};
$teamNames = array_column(array_map(static fn ($t) => ['id' => (int) $t['id'], 'label' => $teamLabel($t)], $teams), 'label', 'id');
?>
<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Public holidays')) ?></h2>
      <?= export_buttons('/reports/holidays', ['year' => $year], true) ?>
      <form method="get" action="<?= e(url('/holidays')) ?>"><select name="year" data-autosubmit><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 3; $y--): ?><option<?= selected($year, $y) ?>><?= $y ?></option><?php endfor; ?></select></form></div>
    <?php if (!$holidays): ?><div class="empty-state"><?= e(__('No holidays for this year.')) ?></div><?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Date')) ?></th><th><?= e(__('Day')) ?></th><th><?= e(__('Name')) ?></th><th><?= e(__('Applies to')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($holidays as $h):
          $working = $h['working_ids'] ? array_map('intval', explode(',', $h['working_ids'])) : [];
          $workingTeams = $h['working_team_ids'] ? array_map('intval', explode(',', $h['working_team_ids'])) : [];
          $except = array_filter([$h['working_names'], implode(', ', array_map(static fn ($id) => $teamNames[$id] ?? '', $workingTeams))]); ?>
        <tr><td class="num nowrap"><?= e($h['holiday_date']) ?></td><td><?= e(day_name((int) gmdate('w', wall_ts($h['holiday_date'] . ' 00:00:00')), false)) ?></td><td><?= e($h['name']) ?></td>
          <td><?= $except ? e(__('Everyone except')) . ': <b>' . e(implode(' · ', $except)) . '</b>' : '<span class="muted">' . e(__('Everyone')) . '</span>' ?></td>
          <td class="actions">
            <button type="button" class="link-btn" data-open="holiday-dialog" data-action="<?= e(url('/holidays/' . $h['id'])) ?>" data-title="<?= e($h['holiday_date']) ?>"
              data-values="<?= e(json_encode(['name' => $h['name'], 'working_departments' => array_map('strval', $working), 'working_teams' => array_map('strval', $workingTeams)])) ?>"><?= e(__('Edit')) ?></button>
            &nbsp;<form method="post" action="<?= e(url('/holidays/' . $h['id'] . '/delete')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Delete')) ?></button></form></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <form class="card" method="post" action="<?= e(url('/holidays')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Add holiday')) ?></h2></div>
    <div class="card-body stack" style="gap:10px">
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120" placeholder="<?= e(__('e.g. Eid al-Fitr')) ?>"></div>
      <div class="field"><label><?= e(__('From')) ?></label><input type="date" name="date" required></div>
      <div class="field"><label><?= e(__('To')) ?> <span class="hint"><?= e(__('optional, for multi-day holidays')) ?></span></label><input type="date" name="to_date"></div>
      <div class="field"><label><?= e(__('Departments that work normally on this day')) ?> <span class="hint"><?= e(__('leave all unchecked if the holiday is for everyone')) ?></span></label>
        <?= $deptPicker($departments) ?></div>
      <div class="field"><label><?= e(__('Teams that work normally on this day')) ?> <span class="hint"><?= e(__('a team includes the teams inside it')) ?></span></label>
        <?= $teamPicker($teams) ?></div>
      <button class="btn btn-primary"><?= e(__('Add')) ?></button>
      <p class="hint" style="margin:0"><?= e(__('Holidays are not counted as absence; working on a holiday counts as overtime. For departments and teams that work normally, the day is a regular working day.')) ?></p>
    </div>
  </form>
</div>

<dialog id="holiday-dialog">
  <form method="post" action="">
    <?= csrf_field() ?>
    <div class="card-header"><h2 data-dialog-title><?= e(__('Edit')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body stack" style="gap:12px">
      <div class="field"><label><?= e(__('Name')) ?></label><input type="text" name="name" required maxlength="120"></div>
      <div class="field"><label><?= e(__('Departments that work normally on this day')) ?></label><?= $deptPicker($departments) ?></div>
      <div class="field"><label><?= e(__('Teams that work normally on this day')) ?> <span class="hint"><?= e(__('a team includes the teams inside it')) ?></span></label><?= $teamPicker($teams) ?></div>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
