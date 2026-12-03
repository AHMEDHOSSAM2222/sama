<?php
/**
 * Company / bank and branch filter selects for a toolbar form.
 * @var array $companies  company_list()
 * @var array $branches   branch_list()
 * @var array $filter     org_filter()
 * @var bool  $none       offer "No company" / "No branch"
 */
$none = !empty($none);
$shown = match (true) {
    is_int($filter['company_id']) => array_values(array_filter($branches, static fn ($b) => (int) $b['company_id'] === $filter['company_id'])),
    $filter['company_id'] === 'none' => array_values(array_filter($branches, static fn ($b) => empty($b['company_id']))),
    default => $branches,
};
?>
<?php if ($companies): ?>
  <select name="company_id" data-autosubmit aria-label="<?= e(__('Company / bank')) ?>">
    <option value=""><?= e(__('All companies and banks')) ?></option>
    <?= company_options($companies, $filter['company_id']) ?>
    <?php if ($none): ?><option value="none"<?= selected($filter['company_id'], 'none') ?>><?= e(__('Our own staff (no company)')) ?></option><?php endif; ?>
  </select>
<?php endif; ?>
<?php if ($shown || ($none && $branches)): ?>
  <select name="branch_id" data-autosubmit aria-label="<?= e(__('Branch')) ?>">
    <option value=""><?= e(__('All branches')) ?></option>
    <?= branch_options($shown, $filter['branch_id']) ?>
    <?php if ($none): ?><option value="none"<?= selected($filter['branch_id'], 'none') ?>><?= e(__('No branch')) ?></option><?php endif; ?>
  </select>
<?php endif; ?>
