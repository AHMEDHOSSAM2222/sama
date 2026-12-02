<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('My documents')) ?></h2></div>
    <?= render('documents/_list', ['documents' => $documents, 'canDelete' => false]) ?>
  </div>
  <?= render('documents/_upload', ['action' => url('/me/documents')]) ?>
</div>
