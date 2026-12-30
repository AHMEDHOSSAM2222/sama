<?php
/** @var array $report, $f (its filters), $query, $info, $sheet, $columns (the ones shown), $statuses … from ReportController::show() */
use App\Services\ReportFile;
$path = '/reports/' . $report['key'];
$has = static fn (string $filter): bool => in_array($filter, $report['filters'], true);
$keep = array_diff_key($query, ['from' => 1, 'to' => 1]);
$monthStart = date('Y-m-01');
$lastMonth = month_bounds(gmdate('Y-m', strtotime($monthStart . ' -1 day UTC')));
$quick = array_filter([
    'Today' => [today(), today()], 'Yesterday' => [add_days(today(), -1), add_days(today(), -1)], 'Last 7 days' => [add_days(today(), -6), today()],
    'This month' => [$monthStart, today()], 'Last month' => $lastMonth, 'This year' => [date('Y-01-01'), today()],
], static fn ($p) => $p[0] === $p[1] || wall_ts($p[1] . ' 00:00:00') - wall_ts($p[0] . ' 00:00:00') < ($report['max'] ?? 366) * 86400);
$align = [];
foreach ($columns as $c) {
    $align[$c] = ReportFile::kind(array_column($sheet['rows'], $c)) === 'text' ? '' : ' class="right num"';
}
$colours = ReportFile::colours($sheet);
?>
<form class="toolbar" method="get" action="<?= e(url($path)) ?>">
  <a class="btn btn-ghost" href="<?= e(url('/reports')) ?>"><?= e(__('All reports')) ?></a>
  <?php if ($has('period')): ?>
    <label class="inline-field"><?= e(__('From')) ?> <input type="date" name="from" value="<?= e($f['from']) ?>" data-autosubmit></label>
    <label class="inline-field"><?= e(__('To')) ?> <input type="date" name="to" value="<?= e($f['to']) ?>" data-autosubmit></label>
  <?php elseif ($has('month')): ?>
    <input type="month" name="month" value="<?= e($f['month']) ?>" aria-label="<?= e(__('Month')) ?>" data-autosubmit>
  <?php elseif ($has('year')): ?>
    <select name="year" data-autosubmit aria-label="<?= e(__('Year')) ?>"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 5; $y--): ?><option value="<?= $y ?>"<?= selected($f['year'], $y) ?>><?= $y ?></option><?php endfor; ?></select>
  <?php endif; ?>
  <?php if ($departments): ?>
  <select name="department_id" data-autosubmit aria-label="<?= e(__('Department')) ?>">
    <option value=""><?= e(__('All departments')) ?></option>
    <?php foreach ($departments as $d): ?><option value="<?= (int) $d['id'] ?>"<?= selected($f['department_id'], $d['id']) ?>><?= e($d['name']) ?></option><?php endforeach; ?>
  </select>
  <?php endif; ?>
  <?php if ($has('people') && !$report['only']): ?>
    <?= render('setup/_org_filter', ['companies' => $companies, 'branches' => $branches, 'teams' => $teams, 'filter' => $f]) ?>
  <?php elseif ($teams): ?>
    <select name="team_id" data-autosubmit aria-label="<?= e(__('Team')) ?>"><option value=""><?= e(__('All teams')) ?></option><?= team_options($teams, $f['team_id'] ?? null) ?></select>
  <?php endif; ?>
  <?php if ($employees): ?>
  <select name="employee_id" data-autosubmit aria-label="<?= e(__('Employee')) ?>">
    <option value=""><?= e(__($report['only'] ? 'My whole team' : 'All employees')) ?></option>
    <?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($f['employee_id'], $emp['id']) ?>><?= e(full_name($emp)) ?> · <?= e($emp['code']) ?><?= $emp['status'] === 'inactive' ? ' (' . e(__('Left')) . ')' : '' ?></option><?php endforeach; ?>
  </select>
  <?php endif; ?>
  <?php if ($statuses): ?>
  <select name="status" data-autosubmit aria-label="<?= e(__('Status')) ?>">
    <?php foreach ($statuses as $value => $label): ?><option value="<?= e($value) ?>"<?= selected($f['status'], $value) ?>><?= e($label) ?></option><?php endforeach; ?>
  </select>
  <?php endif; ?>
  <span class="spacer"></span>
  <?= export_buttons($path, $query) ?>
</form>
<?php if ($has('period')): ?>
<div class="chips" style="margin-bottom:14px">
  <?php foreach ($quick as $label => [$from, $to]): ?><a class="chip<?= $f['from'] === $from && $f['to'] === $to ? ' active' : '' ?>" href="<?= e(url($path, ['from' => $from, 'to' => $to] + $keep)) ?>"><?= e(__($label)) ?></a><?php endforeach; ?>
</div>
<?php endif; ?>
<?php if (!empty($f['cut'])): ?><div class="alert alert-warn"><?= e(__('This report shows up to :n days at a time, so it stops on :date.', [':n' => $report['max'], ':date' => fmt_date($f['to'])])) ?></div><?php endif; ?>

<div class="card">
  <div class="card-header"><h2><?= e(implode(' · ', array_diff_key($info, ['Letters' => 1])) ?: $report['title']) ?></h2><small class="muted"><?= e(__('Rows: :n', [':n' => number_format($total)])) ?></small></div>
  <?php if (!$sheet['rows']): ?>
    <div class="empty-state"><?= e($sheet['empty'] ?? __('Nothing to show.')) ?></div>
  <?php else: ?>
  <?php if (isset($info['Letters'])): ?><p class="hint" style="padding:0 18px"><?= e($info['Letters']) ?></p><?php endif; ?>
  <div class="table-wrap"><table class="report-table">
    <thead><tr><?php foreach ($columns as $c): ?><th<?= $align[$c] ?>><?= e(__($sheet['headers'][$c])) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($sheet['rows'] as $row): ?>
      <tr><?php foreach ($columns as $c): $text = ReportFile::cell($row[$c] ?? null); ?><td<?= $align[$c] ?>><?= isset($colours[$text]) ? '<span style="color:var(--c-' . $colours[$text][1] . ')">' . e($text) . '</span>' : e($text) ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
    <?php if (!empty($sheet['totals']) && $total > 1): ?>
    <tfoot><tr><?php foreach ($columns as $c): ?><td<?= $align[$c] ?>><b><?= e(ReportFile::cell($sheet['totals'][$c] ?? null)) ?></b></td><?php endforeach; ?></tr></tfoot>
    <?php endif; ?>
  </table></div>
  <?= pager($pager) ?>
  <?php endif; ?>
</div>
<?php if (!empty($sheet['excel_only'])): ?><p class="hint"><?= e(__('The Excel file has more columns: :list.', [':list' => implode(App\Core\Lang::current() === 'ar' ? '، ' : ', ', array_unique(array_map('__', $sheet['excel_only'])))])) ?></p><?php endif; ?>
