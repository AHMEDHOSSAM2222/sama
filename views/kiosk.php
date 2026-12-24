<?php use App\Core\Lang; use App\Core\Settings; ?>
<!doctype html>
<html lang="<?= e(Lang::current()) ?>" dir="<?= e(Lang::dir()) ?>"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<?= theme_script() ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(rtrim(url('/'), '/')) ?>">
<title><?= e(__('Attendance kiosk')) ?> · <?= e(Settings::get('company_name')) ?></title>
<?= brand_head() ?>
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body class="kiosk">
  <div class="kiosk-wrap">
    <div class="kiosk-company"><?= logo_img('kiosk-logo', 'dark') ?></div>
    <div class="clock" data-clock data-tz="<?= e(Settings::get('timezone')) ?>" data-now="<?= time() * 1000 ?>" data-date-target="kiosk-date"><?= e(time12(date('H:i:s'), true)) ?></div>
    <div class="clock-date" id="kiosk-date"></div>
    <button type="button" class="fp-button" data-kiosk-punch aria-label="<?= e(__('Punch with fingerprint')) ?>"><?= icon('fingerprint') ?></button>
    <div class="kiosk-hint"><?= e(__('Tap, then touch the fingerprint sensor')) ?></div>
    <div class="kiosk-result" data-kiosk-result aria-live="polite"></div>
  </div>
<?= js_i18n_tag() ?>
<script src="<?= asset('js/app.js') ?>" defer></script>
<script src="<?= asset('js/fingerprint.js') ?>" defer></script>
</body>
</html>
