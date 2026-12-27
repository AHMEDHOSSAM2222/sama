<?php
use App\Core\Auth;
use App\Core\Lang;
use App\Core\Settings;

$u = Auth::user();
$current = '/' . trim(substr(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), strlen(App\Core\App::basePath())), '/');
$sections = $u ? \App\Services\Nav::sections($u, $current) : [];
$open = array_values(array_filter($sections, static fn ($s) => $s['active']))[0] ?? null; // its pages are the tabs above the page
$onPhone = array_slice($sections, 0, 4); // the bottom bar; "More" opens the rest
$hidden = array_sum(array_column(array_slice($sections, 4), 'badge'));
$badge = static fn (int $n): string => $n > 0 ? '<em class="nav-badge">' . $n . '</em>' : '';
$initials = $u ? mb_strtoupper(mb_substr($u['first_name'] ?: $u['username'], 0, 1) . mb_substr($u['last_name'] ?? '', 0, 1)) : '';
?>
<!doctype html>
<html lang="<?= e(Lang::current()) ?>" dir="<?= e(Lang::dir()) ?>"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<?= theme_script() ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(rtrim(url('/'), '/')) ?>">
<title><?= e($title ?? '') ?> · <?= e(Settings::get('company_name')) ?></title>
<?= brand_head() ?>
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<div class="app">
  <aside class="sidebar" id="sidebar">
    <a class="brand" href="<?= e(url('/')) ?>"><img src="<?= asset('img/mark-light.png') ?>" alt="<?= e(Settings::get('company_name')) ?>" width="190" height="180"></a>
    <nav class="nav" aria-label="<?= e(__('Menu')) ?>">
      <?php foreach ($sections as $s): $many = count($s['items']) > 1; ?>
      <div class="nav-group<?= $s['active'] ? ' active' : '' ?>">
        <a class="nav-link" href="<?= e(url($s['href'])) ?>"<?= $s['active'] ? ' aria-current="true"' : '' ?>><?= icon($s['icon']) ?><span><?= e(__($s['label'])) ?></span><?= $badge($s['badge']) ?></a>
        <?php if ($many): ?>
        <div class="nav-pages">
          <?php foreach ($s['items'] as $i): ?><a href="<?= e(url($i['href'])) ?>"<?= $i['active'] ? ' class="active"' : '' ?>><?= e(__($i['label'])) ?><?= $badge($i['badge']) ?></a><?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </nav>
  </aside>
  <div class="sidebar-backdrop" data-toggle-sidebar></div>

  <div class="main">
    <header class="topbar">
      <a class="topbar-mark" href="<?= e(url('/')) ?>" tabindex="-1" aria-hidden="true"><img src="<?= asset('img/mark-light.png') ?>" alt="" width="190" height="180"></a>
      <h1 class="page-title"><?= e($title ?? '') ?></h1>
      <div class="topbar-actions">
        <?php if ($u && Auth::can('employees')): ?>
        <form class="top-search" action="<?= e(url('/employees')) ?>" role="search"><?= icon('search') ?><input type="search" name="q" placeholder="<?= e(__('Employee name or code')) ?>" aria-label="<?= e(__('Employee name or code')) ?>"></form>
        <?php endif; ?>
        <?php if ($u): $unread = \App\Services\Notifier::unreadCount((int) $u['id']); $latestNotifications = \App\Services\Notifier::latest((int) $u['id'], 8); ?>
        <details class="notif-menu" data-notifications="<?= e(url('/notifications/poll')) ?>" data-last="<?= (int) ($latestNotifications[0]['id'] ?? 0) ?>">
          <summary class="icon-btn" aria-label="<?= e(__('Notifications')) ?>" title="<?= e(__('Notifications')) ?>"><?= icon('bell') ?><span class="notif-count"<?= $unread ? '' : ' hidden' ?>><?= $unread ?></span></summary>
          <div class="menu notif-panel">
            <div class="menu-head notif-head"><span><?= e(__('Notifications')) ?></span>
              <form method="post" action="<?= e(url('/notifications/read-all')) ?>"><?= csrf_field() ?><button class="link-btn"><?= e(__('Mark all as read')) ?></button></form></div>
            <div data-notif-items>
              <?php if (!$latestNotifications): ?><div class="notif-empty"><?= e(__('No notifications yet.')) ?></div><?php endif; ?>
              <?php foreach ($latestNotifications as $n): ?>
                <a class="notif-item<?= $n['read_at'] === null ? ' unread' : '' ?>" href="<?= e(url('/notifications/' . $n['id'])) ?>">
                  <b><?= e($n['title']) ?></b><span><?= e($n['body']) ?></span><small><?= e($n['ago']) ?></small></a>
              <?php endforeach; ?>
            </div>
            <a class="notif-all" href="<?= e(url('/notifications')) ?>"><?= e(__('View all')) ?></a>
          </div>
        </details>
        <details class="user-menu">
          <summary aria-label="<?= e(__('My account')) ?>" title="<?= e($u['username']) ?>"><span class="avatar"><?= e($initials) ?></span></summary>
          <div class="menu">
            <div class="menu-head"><?= e(full_name($u) ?: $u['username']) ?><small><?= e(role_label($u['role'])) ?></small></div>
            <a href="<?= e(url('/account')) ?>"><?= icon('user') ?> <?= e(__('My account')) ?></a>
            <?= theme_toggle('', true) ?>
            <?php if (Lang::current() === 'ar'): ?>
              <a href="<?= e(url('/lang/en')) ?>" lang="en"><?= icon('globe') ?> English</a>
            <?php else: ?>
              <a href="<?= e(url('/lang/ar')) ?>" lang="ar"><?= icon('globe') ?> العربية</a>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?>
              <button type="submit"><?= icon('logout') ?> <?= e(__('Sign out')) ?></button>
            </form>
          </div>
        </details>
        <?php endif; ?>
      </div>
    </header>

    <main class="content">
      <?php foreach (take_flashes() as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>" role="status"><?= e($f['message']) ?></div>
      <?php endforeach; ?>
      <?php if ($open && count($open['items']) > 1): ?>
      <nav class="section-nav" aria-label="<?= e(__($open['label'])) ?>">
        <?php foreach ($open['items'] as $i): ?><a href="<?= e(url($i['href'])) ?>"<?= $i['active'] ? ' class="active" aria-current="page"' : '' ?>><?= e(__($i['label'])) ?><?= $badge($i['badge']) ?></a><?php endforeach; ?>
      </nav>
      <?php endif; ?>
      <?= $content ?>
    </main>
  </div>
  <nav class="tabbar" aria-label="<?= e(__('Menu')) ?>">
    <?php foreach ($onPhone as $s): ?><a href="<?= e(url($s['href'])) ?>"<?= $s['active'] ? ' class="active"' : '' ?>><?= icon($s['icon']) ?><span><?= e(__($s['label'])) ?></span><?= $badge($s['badge']) ?></a><?php endforeach; ?>
    <button type="button" data-toggle-sidebar aria-controls="sidebar"<?= $open && !in_array($open, $onPhone, true) ? ' class="active"' : '' ?>><?= icon('menu') ?><span><?= e(__('More')) ?></span><?= $badge($hidden) ?></button>
  </nav>
</div>
<?= js_i18n_tag() ?>
<script src="<?= asset('js/app.js') ?>" defer></script>
<?php foreach (push_script() as $s): ?>
<script src="<?= asset($s) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
