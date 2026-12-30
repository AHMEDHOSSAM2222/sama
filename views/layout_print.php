<?php
use App\Core\Lang;
use App\Core\Settings;
?>
<!doctype html>
<html lang="<?= e(Lang::current()) ?>" dir="<?= e(Lang::dir()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? '') ?> · <?= e(Settings::get('company_name')) ?></title>
<?= brand_head() ?>
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body class="print-page">
  <div class="print-toolbar no-print">
    <a class="btn btn-ghost" href="javascript:history.back()">← <?= e(__('Back')) ?></a>
    <?= isset($export) ? export_buttons($export) : '' ?>
    <button class="btn btn-primary" onclick="window.print()"><?= icon('print') ?> <?= e(__('Print')) ?></button>
  </div>
  <?= $content ?>
</body>
</html>
