<div class="card empty-state">
  <div class="error-code"><?= e($status) ?></div>
  <p><?= e($message ?: __('Something went wrong.')) ?></p>
  <a class="btn btn-primary" href="<?= e(url('/')) ?>"><?= e(__('Go to start page')) ?></a>
</div>
