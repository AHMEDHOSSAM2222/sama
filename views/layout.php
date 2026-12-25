<?php
use App\Core\Auth;
use App\Core\Lang;
use App\Core\Settings;

$u = Auth::user();
$staff = Auth::isStaff(); // opens at least one office page
$can = static fn (string ...$p): bool => Auth::can($p);
$current = '/' . trim(substr(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), strlen(App\Core\App::basePath())), '/');
$nav = static function (string $href, string $label, string $icon, bool $exact = false, int $badge = 0) use ($current): string {
    $active = $exact ? $current === $href : ($current === $href || str_starts_with($current, rtrim($href, '/') . '/'));
    return '<a href="' . e(url($href)) . '" class="nav-link' . ($active ? ' active' : '') . '">' . icon($icon) . '<span>' . e(__($label)) . '</span>'
        . ($badge > 0 ? '<span class="nav-badge">' . $badge . '</span>' : '') . '</a>';
};
$approvalCount = $u ? \App\Services\Workflow::inboxCount($u) : 0;
$payrollWaiting = $u && Auth::can('payroll_approve')
    ? (int) \App\Core\DB::val("SELECT COUNT(*) FROM payroll_runs WHERE status = 'submitted'") : 0; // waiting for Finance
$teamSize = $u && $u['employee_id'] ? \App\Services\Team::size((int) $u['employee_id']) : 0;
$isHead = $u && $u['employee_id'] && \App\Services\Team::isHead((int) $u['employee_id']);
$isApprover = $u && $u['employee_id'] && (
    (string) $u['employee_id'] === (string) Settings::get('admin_manager_id')
    || (string) $u['employee_id'] === (string) Settings::get('ceo_id')
    ||\App\Core\DB::val('SELECT 1 FROM employees WHERE team_leader_id = ? LIMIT 1', [$u['employee_id']])
    || \App\Core\DB::val('SELECT 1 FROM departments WHERE manager_id = ? OR team_leader_id = ? LIMIT 1', [$u['employee_id'], $u['employee_id']])
    || \App\Core\DB::val('SELECT 1 FROM teams WHERE team_leader_id = ? OR head_id = ? LIMIT 1', [$u['employee_id'], $u['employee_id']])
);
$showApprovals = $can('requests') || ($u && $u['employee_id'] && ($isApprover || $approvalCount));
$handlesComplaints = \App\Services\Complaint::handles($u);
$isCeo = \App\Services\Complaint::isCeo($u);
$complaintsNew = $handlesComplaints || $isCeo ? \App\Services\Complaint::unreadForHr() : 0;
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
    <a class="brand" href="<?= e(url('/')) ?>"><?= logo_img('brand-logo', 'dark') ?></a>
    <nav class="nav">
      <?php /* Each office page shows only for users who were given it (Users page); the admin sees everything. */ ?>
      <?php if ($can(...Auth::SEE_ATTENDANCE)): ?><?= $nav('/', 'Dashboard', 'dashboard', true) ?><?php endif; ?>
      <?php if ($can('employees')): $onGroup = in_array($current, ['/employees/core', '/employees/collectors'], true); ?>
        <?= $nav('/employees', 'Employees', 'users', $onGroup) ?>
        <?= str_replace('class="nav-link', 'class="nav-link nav-sub', $nav('/employees/core', 'Core staff', 'building')) ?>
        <?= str_replace('class="nav-link', 'class="nav-link nav-sub', $nav('/employees/collectors', 'Collectors', 'user')) ?>
      <?php endif; ?>
      <?php if ($can(...Auth::SEE_ATTENDANCE)): ?><?= $nav('/attendance', 'Attendance', 'clock') ?><?php endif; ?>
      <?php if ($can('attendance', 'attendance_view', 'organization')): ?><?= $nav('/schedules', 'Team hours', 'calendar') ?><?php endif; ?>
      <?php if ($staff && $showApprovals): ?><?= $nav('/approvals', 'Approvals', 'check', false, $approvalCount) ?><?php endif; ?>
      <?php if ($can(...Auth::SEE_PAYROLL)): ?><?= $nav('/payroll', 'Payroll', 'money', false, $payrollWaiting) ?><?php endif; ?>
      <?php if ($can('messages')): ?><?= $nav('/messages', 'Messages to employees', 'mail') ?><?php endif; ?>
      <?php if ($can('devices')): ?><?= $nav('/devices', 'Fingerprint terminals', 'device') ?><?php endif; ?>
      <?php if ($can('import')): ?><?= $nav('/import', 'Import from Excel', 'download') ?><?php endif; ?>
      <?php if ($can(...Auth::SEE_REQUESTS) || $handlesComplaints): ?>
        <div class="nav-section"><?= e(__('Requests')) ?></div>
        <?php if ($can(...Auth::SEE_REQUESTS)): ?>
          <?= $nav('/leaves', 'Leaves', 'leave') ?>
          <?= $nav('/permissions', 'Permissions', 'clock') ?>
          <?= $nav('/missions', 'Missions', 'globe') ?>
        <?php endif; ?>
        <?php if ($handlesComplaints): ?><?= $nav('/complaints', 'Complaints and requests', 'chat', false, $complaintsNew) ?><?php endif; ?>
      <?php endif; ?>
      <?php if ($can('organization', 'settings') || Auth::isAdmin()): ?>
        <div class="nav-section"><?= e(__('Organization')) ?></div>
        <?php if ($can('organization')): ?>
          <?= $nav('/companies', 'Clients', 'bank') ?>
          <?= $nav('/teams', 'Teams', 'users') ?>
          <?= $nav('/branches', 'Branches', 'pin') ?>
          <?= $nav('/departments', 'Departments', 'building') ?>
          <?= $nav('/shifts', 'Shifts', 'clock') ?>
          <?= $nav('/holidays', 'Public holidays', 'calendar') ?>
          <?= $nav('/leave-types', 'Leave types', 'leave') ?>
        <?php endif; ?>
        <?php if (Auth::isAdmin()): ?><?= $nav('/users', 'Users and permissions', 'user') ?><?php endif; ?>
        <?php if ($can('settings')): ?>
          <?= $nav('/settings', 'Settings', 'settings', $current === '/settings/rules') ?>
          <?= str_replace('class="nav-link', 'class="nav-link nav-sub', $nav('/settings/rules', 'Attendance and pay rules', 'money')) ?>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($u && $u['employee_id']): ?>
        <?php if ($staff): ?><div class="nav-section"><?= e(__('Me')) ?></div><?php endif; ?>
        <?= $nav('/me', 'My day', 'fingerprint', true) ?>
        <?php if ($teamSize || $isHead): ?><?= $nav('/team', $isHead ? 'My teams' : 'My team', 'users') ?><?php endif; ?>
        <?php if (!$staff && $showApprovals): ?><?= $nav('/approvals', 'Approvals', 'check', false, $approvalCount) ?><?php endif; ?>
        <?php if ($isCeo && !$handlesComplaints): ?><?= $nav('/complaints', 'Complaints and requests', 'chat', false, $complaintsNew) ?><?php endif; ?>
        <?= $nav('/me/attendance', 'My attendance', 'calendar') ?>
        <?= $nav('/me/leaves', 'My leaves', 'leave') ?>
        <?= $nav('/me/permissions', 'My permissions', 'clock') ?>
        <?= $nav('/me/missions', 'My missions', 'globe') ?>
        <?= $nav('/me/payslips', 'My payslips', 'money') ?>
        <?= $nav('/me/messages', 'My messages', 'mail', false, \App\Services\HrMessage::unread((int) $u['employee_id'])) ?>
        <?php if (!$handlesComplaints && !$isCeo): // HR, the admin and the CEO receive complaints, they don't send them ?><?= $nav('/me/complaints', 'My complaints and requests', 'chat', false, \App\Services\Complaint::unreadForEmployee((int) $u['employee_id'])) ?><?php endif; ?>
        <?php if (\App\Controllers\FingerprintController::enabled()): ?><?= $nav('/me/fingerprint', 'My fingerprint', 'fingerprint') ?><?php endif; ?>
      <?php endif; ?>
    </nav>
  </aside>
  <div class="sidebar-backdrop" data-toggle-sidebar></div>

  <div class="main">
    <header class="topbar">
      <button type="button" class="icon-btn menu-toggle" data-toggle-sidebar aria-label="Menu"><?= icon('menu') ?></button>
      <h1 class="page-title"><?= e($title ?? '') ?></h1>
      <div class="topbar-actions">
        <?= theme_toggle() ?>
        <?php if (Lang::current() === 'ar'): ?>
          <a class="lang-switch" href="<?= e(url('/lang/en')) ?>"><?= icon('globe') ?> English</a>
        <?php else: ?>
          <a class="lang-switch" href="<?= e(url('/lang/ar')) ?>" lang="ar"><?= icon('globe') ?> العربية</a>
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
          <summary><span class="avatar"><?= e($initials) ?></span><span class="user-name"><?= e($u['username']) ?></span></summary>
          <div class="menu">
            <div class="menu-head"><?= e(full_name($u) ?: $u['username']) ?><small><?= e(role_label($u['role'])) ?></small></div>
            <a href="<?= e(url('/account')) ?>"><?= icon('user') ?> <?= e(__('My account')) ?></a>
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
      <?= $content ?>
    </main>
  </div>
</div>
<?= js_i18n_tag() ?>
<script src="<?= asset('js/app.js') ?>" defer></script>
<?php foreach (push_script() as $s): ?>
<script src="<?= asset($s) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
