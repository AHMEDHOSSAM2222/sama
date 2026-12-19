<form class="toolbar" method="get" action="<?= e(url($base)) ?>">
  <div class="chips">
    <?php foreach (['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'] as $k => $label): ?>
      <a class="chip<?= $filters['status'] === $k ? ' active' : '' ?>" href="<?= e(url($base, ['status' => $k, 'month' => $filters['month']])) ?>"><?= e(__($label)) ?></a>
    <?php endforeach; ?>
  </div>
  <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
  <input type="month" name="month" value="<?= e($filters['month']) ?>" data-autosubmit>
  <span class="spacer"></span>
  <a class="btn" href="<?= e(url($base, $filters + ['export' => 'xlsx'])) ?>"><?= icon('download') ?> Excel</a>
  <?php if (App\Core\Auth::can('requests')): ?><button type="button" class="btn btn-primary" data-open="<?= e($dialog) ?>"><?= icon('plus') ?> <?= e($newLabel) ?></button><?php endif; ?>
</form>
