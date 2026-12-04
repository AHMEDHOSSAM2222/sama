<?php
/**
 * Company / bank, team and branch filter selects for a toolbar form.
 * @var array $companies  company_list()
 * @var array $branches   branch_list()
 * @var array $teams      team_list() (optional)
 * @var array $filter     org_filter()
 * @var bool  $none       offer "No company" / "No team" / "No branch"
 */
$none = !empty($none);
$teams ??= team_list();
$forCompany = static fn (array $rows, bool $ownAlways) => match (true) {
    is_int($filter['company_id']) => array_values(array_filter($rows, static fn ($r) => (int) $r['company_id'] === $filter['company_id'] || ($ownAlways && empty($r['company_id'])))),
    $filter['company_id'] === 'none' => array_values(array_filter($rows, static fn ($r) => empty($r['company_id']))),
    default => $rows,
};
$shownBranches = $forCompany($branches, true); // anyone can work in our own offices
$shownTeams = $forCompany($teams, false);      // a team belongs to one company
?>
<?php if ($companies): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Company / bank')) ?>">
    <option value=""><?= e(__('All companies and banks')) ?></option>
    <?= company_options($companies, $filter['company_id']) ?>
    <?php if ($none): ?><option value="none"<?= selected($filter['company_id'], 'none') ?>><?= e(__('Our own staff (no company)')) ?></option><?php endif; ?>
  </select>
<?php endif; ?>
<?php if ($shownTeams): ?>
  <select name="team_id" data-autosubmit aria-label="<?= e(__('Team')) ?>">
    <option value=""><?= e(__('All teams')) ?></option>
    <?= team_options($shownTeams, $filter['team_id'] ?? null) ?>
    <?php if ($none): ?><option value="none"<?= selected($filter['team_id'] ?? null, 'none') ?>><?= e(__('No team')) ?></option><?php endif; ?>
  </select>
<?php endif; ?>
<?php if ($shownBranches || ($none && $branches)): ?>
  <select name="branch_id" data-autosubmit aria-label="<?= e(__('Branch')) ?>">
    <option value=""><?= e(__('All branches')) ?></option>
    <?= branch_options($shownBranches, $filter['branch_id']) ?>
    <?php if ($none): ?><option value="none"<?= selected($filter['branch_id'], 'none') ?>><?= e(__('No branch')) ?></option><?php endif; ?>
  </select>
<?php endif; ?>
