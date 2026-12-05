<?php
use App\Core\Lang;
use App\Core\Settings;
?>
<!doctype html>
<html lang="<?= e(Lang::current()) ?>" dir="<?= e(Lang::dir()) ?>"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<?= theme_script() ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title ?? '') ?> · <?= e(Settings::get('company_name')) ?></title>
<?= brand_head() ?>
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body class="guest">
  <div class="guest-wrap">
    <div class="guest-lang">
      <?= theme_toggle('icon-btn icon-btn-sm') ?>
      <?php if (Lang::current() === 'ar'): ?>
        <a href="<?= e(url('/lang/en')) ?>">English</a>
      <?php else: ?>
        <a href="<?= e(url('/lang/ar')) ?>" lang="ar">العربية</a>
      <?php endif; ?>
    </div>
    <?php foreach (take_flashes() as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
  </div>
</body>
</html>
