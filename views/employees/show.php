<?php
use App\Core\Auth;
use App\Core\Settings;
use App\Services\DeviceService;
use App\Services\LoginRole;

$eid = (int) $emp['id'];
$tabUrl = static fn (string $t, array $q = []) => url('/employees/' . $eid, ['tab' => $t === 'overview' ? null : $t] + $q);
$tabs = [
    'overview' => __('Overview'), 'attendance' => __('Attendance'), 'leaves' => __('Leaves'), 'permissions' => __('Permissions'),
    'missions' => __('Missions'), 'payroll' => __('Payroll'), 'documents' => __('Documents'), 'access' => __('Fingerprint & login'),
];
$badge = ['leaves' => $counts['leaves'], 'permissions' => $counts['permissions'], 'missions' => $counts['missions']];
$manager = $emp['manager_name'] ?: (Settings::get('admin_manager_id') === App\Services\Workflow::ANY_HEAD ? __('Heads of collection (any of them approves)')
    : (Settings::get('admin_manager_id') ? App\Core\DB::val("SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE id = ?", [Settings::get('admin_manager_id')]) : null));
$self = [['id' => $eid, 'code' => $emp['code'], 'first_name' => $emp['first_name'], 'last_name' => $emp['last_name']]];
if ($tab === 'access') {
    push_script('js/fingerprint.js');
}
?>
<div class="toolbar">
  <div class="person">
    <span class="avatar" style="width:44px;height:44px;font-size:15px"><?= e(mb_strtoupper(mb_substr($emp['first_name'], 0, 1) . mb_substr($emp['last_name'], 0, 1))) ?></span>
    <div><h2><?= e(full_name($emp)) ?> <?= status_badge($emp['status'] === 'active' ? 'active' : 'left') ?></h2><small><?= e($emp['code']) ?> · <?= e($emp['job_title'] ?: '—') ?> · <?= e($emp['department'] ?: '—') ?><?= $emp['company'] || $emp['team'] || $emp['branch'] ? ' · ' . e(org_label($emp['company'], $emp['branch'], $emp['team'])) : '' ?></small></div>
  </div>
  <span class="spacer"></span>
  <?php if (App\Core\Auth::can('messages') && $emp['status'] === 'active'): ?><a class="btn" href="<?= e(url('/messages/new?employee=' . $eid)) ?>"><?= icon('mail') ?> <?= e(__('Send a message')) ?></a><?php endif; ?>
  <a class="btn" href="<?= e(url('/employees/' . $eid . '/export')) ?>"><?= icon('download') ?> <?= e(__('Full record (Excel)')) ?></a>
  <a class="btn" href="<?= e(url('/employees/' . $eid . '/edit')) ?>"><?= e(__('Edit')) ?></a>
  <?php if ($emp['status'] === 'active'): ?>
  <button type="button" class="btn" data-open="left-dialog"><?= icon('logout') ?> <?= e(__('Left the company')) ?></button>
  <?php else: ?>
  <form method="post" action="<?= e(url('/employees/' . $eid . '/rejoin')) ?>" data-confirm="<?= e(__('Mark :name as back at work? Their login works again and their number goes back on the terminals.', [':name' => full_name($emp)])) ?>">
    <?= csrf_field() ?><button class="btn"><?= e(__('Back to work')) ?></button>
  </form>
  <?php endif; ?>
  <form method="post" action="<?= e(url('/employees/' . $eid . '/delete')) ?>" data-confirm="<?= e(__('Delete this employee and all their attendance? This cannot be undone.')) ?>">
    <?= csrf_field() ?><button class="btn btn-danger"><?= e(__('Delete')) ?></button>
  </form>
</div>

<?php if ($emp['status'] !== 'active'): ?>
<div class="alert alert-warn"><?= e($emp['left_on'] ? __('Left the company on :date.', [':date' => fmt_date($emp['left_on'])]) : __('Left the company.')) ?>
  <?= $emp['left_reason'] ? '<b>' . e(__(App\Controllers\EmployeeController::LEFT_REASONS[$emp['left_reason']] ?? $emp['left_reason'])) . '</b>' : '' ?>
  <?= $emp['left_note'] ? '· ' . e($emp['left_note']) : '' ?></div>
<?php else: ?>
<dialog id="left-dialog">
  <form method="post" action="<?= e(url('/employees/' . $eid . '/left')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('Left the company')) ?> — <?= e(full_name($emp)) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field"><label><?= e(__('Last working day')) ?></label><input type="date" name="left_on" value="<?= e(today()) ?>" min="<?= e((string) $emp['hire_date']) ?>" required></div>
      <div class="field"><label><?= e(__('Reason for leaving')) ?></label>
        <select name="left_reason"><option value="">—</option>
          <?php foreach (App\Controllers\EmployeeController::LEFT_REASONS as $k => $label): ?><option value="<?= e($k) ?>"><?= e(__($label)) ?></option><?php endforeach; ?>
        </select></div>
      <div class="field full"><label><?= e(__('Note')) ?></label><input type="text" name="left_note" maxlength="255"></div>
      <p class="hint full"><?= e(__('From the day after the last working day they are not counted absent, payroll pays only the days they worked, their login stops working and their number is removed from the terminals. They still show in reports for the months they worked.')) ?></p>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>

<nav class="tabs">
  <?php foreach ($tabs as $key => $label): ?>
    <a href="<?= e($tabUrl($key)) ?>" class="<?= $tab === $key ? 'active' : '' ?>"><?= e($label) ?><?= !empty($badge[$key]) ? '<span class="count">' . $badge[$key] . '</span>' : '' ?><?= $key === 'documents' && $counts['documents'] ? ' <small class="muted">(' . $counts['documents'] . ')</small>' : '' ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'overview'): ?>
<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-header"><h2><?= e(__('Profile')) ?></h2></div>
      <div class="card-body grid grid-2">
        <dl class="dl">
          <dt><?= e(__('Email')) ?></dt><dd><bdi><?= e($emp['email'] ?: '—') ?></bdi></dd>
          <dt><?= e(__('Phone')) ?></dt><dd><?= e($emp['phone'] ?: '—') ?></dd>
          <dt><?= e(__('National ID')) ?></dt><dd><?= e($emp['national_id'] ?: '—') ?></dd>
          <dt><?= e(__('Birth date')) ?></dt><dd><?php if ($born = birth_date($emp)): ?><?= e(fmt_date($born)) ?> <small class="muted">(<?= e(__(':n years old', [':n' => date_diff(date_create($born), date_create(today()))->y])) ?><?= $emp['birth_date'] ? '' : e(' · ' . __('from the national ID')) ?>)</small><?php else: ?>—<?php endif; ?></dd>
          <dt><?= e(__('Reference number')) ?></dt><dd><bdi><?= e($emp['reference_number'] ?: '—') ?></bdi></dd>
          <dt><?= e(__('Address')) ?></dt><dd><bdi><?= e($emp['address'] ?: '—') ?></bdi></dd>
          <dt><?= e(__('Hire date')) ?></dt><dd><?= e(fmt_date($emp['hire_date'])) ?></dd>
          <dt><?= e(__('Client')) ?></dt><dd><?= e($emp['company'] ?: __('Our own staff')) ?></dd>
          <dt><?= e(__('Team')) ?></dt><dd><?= e($emp['team'] ? ($emp['parent_team'] ? $emp['parent_team'] . ' / ' : '') . $emp['team'] : '—') ?></dd>
          <dt><?= e(__('Branch')) ?></dt><dd><?= e($emp['branch'] ?: '—') ?></dd>
          <dt><?= e(__('Team leader')) ?></dt><dd><?= $emp['team_leader_name'] ? '<a href="' . e(url('/employees/' . $emp['effective_team_leader_id'])) . '">' . e($emp['team_leader_name']) . '</a>' . ($emp['team_leader_id'] ? '' : ' <small class="muted">(' . e(__('department')) . ')</small>') : '—' ?></dd>
          <dt><?= e(__('Administrative manager')) ?></dt><dd><?= e($manager ?: '—') ?></dd>
        </dl>
        <dl class="dl">
          <dt><?= e(__('Shift')) ?></dt><dd><?= e($shift['name'] ?? '') ?> <small class="muted"><?= e($shift['label'] ?? '') ?></small></dd>
          <dt><?= e(__('Base salary')) ?></dt><dd><?= e(money($emp['base_salary'])) ?></dd>
          <dt><?= e(__('Allowances')) ?></dt><dd><?= e(money($emp['allowances'])) ?></dd>
          <dt><?= e(__('Device PIN')) ?></dt><dd><span class="mono"><?= e($emp['device_pin'] ?: '—') ?></span>
            <?php foreach ($onTerminals as $t): ?><br><small class="muted"><?= e(__('On :device: :name', [':device' => $t['device'], ':name' => $t['name'] ?: '—'])) ?></small><?php endforeach; ?>
            <?php if ($emp['device_pin'] && Auth::can('devices')): ?><br><a href="<?= e(url('/devices/link', ['q' => $emp['device_pin']])) ?>"><small><?= e(__('Link terminal numbers')) ?></small></a><?php endif; ?></dd>
          <dt><?= e(__('Card number')) ?></dt><dd><?= e($emp['card_number'] ?: '—') ?></dd>
        </dl>
      </div>
    </div>
    <?php if ($summary): ?>
    <div class="card">
      <div class="card-header"><h2><?= e(__('This month')) ?></h2><a class="btn btn-sm" href="<?= e($tabUrl('attendance')) ?>"><?= e(__('Details')) ?></a></div>
      <div class="card-body">
        <div class="stats" style="margin:0">
          <div class="stat"><div class="stat-label"><?= e(__('Present')) ?></div><div class="stat-value"><?= $summary['present'] ?><small class="muted">/<?= $summary['scheduled'] ?></small></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Late days')) ?></div><div class="stat-value"><?= $summary['late_days'] ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Absent')) ?></div><div class="stat-value"><?= $summary['absent'] ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Missions')) ?></div><div class="stat-value"><?= $summary['mission'] ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Permissions')) ?></div><div class="stat-value"><?= e(fmt_minutes($summary['permission'])) ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(__('Worked hours')) ?></div><div class="stat-value"><?= e(fmt_minutes($summary['worked'])) ?></div></div>
          <div class="stat"><div class="stat-label"><?= e(overtime_label()) ?></div><div class="stat-value"><?= e(overtime_text($summary)) ?></div></div>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Leave balance')) ?></h2><a class="btn btn-sm" href="<?= e($tabUrl('leaves')) ?>"><?= e(__('Leaves')) ?></a></div>
    <?= render('employees/_balances', ['balances' => $balances, 'absent' => $absent]) ?>
  </div>
</div>

<?php elseif ($tab === 'attendance'): ?>
  <?= render('attendance/employee', [
      'month' => $month, 'emp' => $emp + ['shift' => $shift], 'days' => $days, 'total' => $summary,
      'punches' => $punches, 'adjust' => $adjust, 'backUrl' => null, 'monthUrl' => '/employees/' . $eid, 'extraQuery' => ['tab' => 'attendance'],
  ]) ?>

<?php elseif ($tab === 'leaves'): ?>
<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Leave requests')) ?></h2><button type="button" class="btn btn-primary btn-sm" data-open="leave-dialog"><?= icon('plus') ?> <?= e(__('New leave')) ?></button></div>
    <?php if (!$leaves): ?><div class="empty-state"><?= e(__('No leave requests.')) ?></div><?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr><th><?= e(__('Type')) ?></th><th><?= e(__('Dates')) ?></th><th class="right"><?= e(__('Days')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($leaves as $l): ?>
        <tr><td><span class="dot" style="color:<?= e($l['color']) ?>"></span> <?= e($l['type_name']) ?><?= leave_attachment($l) ?><?= $l['reason'] ? '<br><small class="muted">' . e($l['reason']) . '</small>' : '' ?></td>
          <td class="nowrap"><?= e(fmt_date($l['start_date'])) ?> → <?= e(fmt_date($l['end_date'])) ?></td>
          <td class="right num"><?= e((float) $l['days']) ?></td>
          <td><?= request_status($l, $steps[(int) $l['id']] ?? []) ?><?= approval_steps($steps[(int) $l['id']] ?? []) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card-header"><h2><?= e(__('Leave balance')) ?></h2></div>
    <?= render('employees/_balances', ['balances' => $balances, 'absent' => $absent]) ?>
  </div>
</div>
<dialog id="leave-dialog">
  <form method="post" action="<?= e(url('/leaves')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="employee_id" value="<?= $eid ?>">
    <div class="card-header"><h2><?= e(__('New leave')) ?> — <?= e(full_name($emp)) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body form-grid">
      <div class="field full"><label><?= e(__('Leave type')) ?></label>
        <select name="leave_type_id" required><?= leave_type_options($types) ?></select></div>
      <div class="field"><label><?= e(__('From')) ?></label><input type="date" name="start_date" value="<?= e(today()) ?>" required></div>
      <div class="field"><label><?= e(__('To')) ?></label><input type="date" name="end_date" value="<?= e(today()) ?>" required></div>
      <div class="field full"><label><?= e(__('Reason')) ?></label><textarea name="reason" maxlength="500"></textarea></div>
      <?= render('leaves/_attachment_field', ['required' => false]) ?>
      <label class="check full"><input type="checkbox" name="approve" value="1" checked> <?= e(__('Approve immediately (skip the approval chain)')) ?></label>
    </div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>

<?php elseif ($tab === 'permissions'): ?>
<div class="card">
  <div class="card-header"><h2><?= e(__('Permissions')) ?></h2>
    <small class="muted"><?= e(__('This month')) ?>: <?= $usage['count'] ?><?= $usage['max_count'] ? '/' . $usage['max_count'] : '' ?> · <?= e(fmt_used($usage['minutes'])) ?><?= $usage['max_minutes'] ? ' / ' . e(fmt_minutes($usage['max_minutes'])) : '' ?></small>
    <button type="button" class="btn btn-primary btn-sm" data-open="perm-dialog"><?= icon('plus') ?> <?= e(__('New permission')) ?></button></div>
  <?php if (!$permissions): ?><div class="empty-state"><?= e(__('No permissions.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Date')) ?></th><th><?= e(__('Time')) ?></th><th><?= e(__('Type')) ?></th><th><?= e(__('Reason')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($permissions as $r): ?>
      <tr><td class="nowrap"><?= e(fmt_date($r['permission_date'])) ?></td>
        <td class="num nowrap"><?= e(time_range($r['from_time'], $r['to_time'])) ?> <small class="muted">(<?= e(fmt_minutes((int) $r['minutes'])) ?>)</small></td>
        <td><?= e(permission_kind($r['kind'])) ?></td><td><?= e($r['reason'] ?? '') ?></td>
        <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<dialog id="perm-dialog">
  <form method="post" action="<?= e(url('/permissions')) ?>">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('New permission')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body"><?= render('requests/_permission_form', ['employees' => $self, 'selected' => $eid]) ?></div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>

<?php elseif ($tab === 'missions'): ?>
<div class="card">
  <div class="card-header"><h2><?= e(__('Missions')) ?></h2><button type="button" class="btn btn-primary btn-sm" data-open="mission-dialog"><?= icon('plus') ?> <?= e(__('New mission')) ?></button></div>
  <?php if (!$missions): ?><div class="empty-state"><?= e(__('No missions.')) ?></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th><?= e(__('Destination')) ?></th><th><?= e(__('Dates')) ?></th><th><?= e(__('Time')) ?></th><th><?= e(__('Purpose')) ?></th><th><?= e(__('Status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($missions as $r): ?>
      <tr><td><b><?= e($r['destination']) ?></b><?= leave_attachment($r, 'mission') ?></td>
        <td class="nowrap"><?= e(fmt_date($r['start_date'])) ?><?= $r['end_date'] !== $r['start_date'] ? ' → ' . e(fmt_date($r['end_date'])) : '' ?></td>
        <td class="num nowrap"><?= $r['from_time'] ? e(time_range($r['from_time'], $r['to_time'])) : e(__('Whole day')) ?></td>
        <td><?= e($r['purpose'] ?? '') ?></td>
        <td><?= request_status($r, $steps[(int) $r['id']] ?? []) ?><?= approval_steps($steps[(int) $r['id']] ?? []) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<dialog id="mission-dialog">
  <form method="post" action="<?= e(url('/missions')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="card-header"><h2><?= e(__('New mission')) ?></h2><button type="button" class="icon-btn" data-close><?= icon('x') ?></button></div>
    <div class="card-body"><?= render('requests/_mission_form', ['employees' => $self, 'selected' => $eid]) ?></div>
    <div class="card-footer form-actions" style="margin:0"><button type="button" class="btn btn-ghost" data-close><?= e(__('Cancel')) ?></button><button class="btn btn-primary"><?= e(__('Save')) ?></button></div>
  </form>
</dialog>

<?php elseif ($tab === 'payroll'): ?>
<div class="card">
  <div class="card-header"><h2><?= e(__('Salary history')) ?></h2></div>
  <?php if (!$slips): ?><div class="empty-state"><?= e(__('No payslips yet.')) ?></div><?php else: ?>
  <?php /* Net pay and what was taken off it; the full payslip (earnings too) opens from the print button.
           Net pay, money amounts and the payslip are shown only to HR and Finance (the Payroll or Approve payroll page). */ ?>
  <?php /* HR and Finance see the deductions in money; everyone else in days of pay */
        $deduction = $seesPay
          ? static fn (array $p, string $f) => (float) $p[$f] > 0 ? e(money($p[$f], false)) : '<span class="muted">0.00</span>'
          : static fn (array $p, string $f) => days_html(deduction_days($p, $f)); ?>
  <div class="table-wrap"><table class="salary-history">
    <thead>
      <tr><th rowspan="2"><?= e(__('Month')) ?></th><th rowspan="2"><?= e(__('Status')) ?></th><?php if ($seesPay): ?><th rowspan="2" class="right"><?= e(__('Net pay')) ?></th><?php endif; ?>
        <th colspan="4" class="th-group"><?= $seesPay ? e(__('Deductions')) . ' (' . e(\App\Core\Settings::get('currency')) . ')' : e(__('Deductions (days)')) ?></th><?php if ($seesPay): ?><th rowspan="2"></th><?php endif; ?></tr>
      <tr><th class="right"><?= e(__('Absence')) ?></th><th class="right"><?= e(__('Lateness and violations')) ?></th><th class="right"><?= e(__('Unpaid leave')) ?></th><th class="right"><?= e(__('Other deductions')) ?></th></tr>
    </thead>
    <tbody>
    <?php foreach ($slips as $p): ?>
      <tr><td class="nowrap"><b><?= e($p['period']) ?></b></td><td><?= status_badge($p['run_status']) ?></td>
        <?php if ($seesPay): ?><td class="right num nowrap"><b><?= e(money($p['net_pay'])) ?></b></td><?php endif; ?>
        <td class="right num"><?= $deduction($p, 'absence_deduction') ?><?php if ($seesPay && ($why = absence_text($p))): ?><br><small class="muted nowrap"><?= e($why) ?></small><?php endif; ?></td><td class="right num"><?= $deduction($p, 'late_deduction') ?></td>
        <td class="right num"><?= $deduction($p, 'unpaid_leave_deduction') ?></td><td class="right num"><?= $deduction($p, 'other_deductions') ?></td>
        <?php if ($seesPay): ?><td class="actions"><a class="btn btn-sm" href="<?= e(url('/payslips/' . $p['id'])) ?>" title="<?= e(__('Payslip')) ?>" aria-label="<?= e(__('Payslip')) ?>"><?= icon('print') ?></a></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'documents'): ?>
<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-header"><h2><?= e(__('Documents')) ?></h2></div>
    <?= render('documents/_list', ['documents' => $documents, 'canDelete' => true]) ?>
  </div>
  <?= render('documents/_upload', ['action' => url('/employees/' . $eid . '/documents')]) ?>
</div>

<?php elseif ($tab === 'access'): ?>
<div class="grid grid-3">
  <div class="card">
    <div class="card-header"><h2><?= icon('device') ?> <?= e(__('Terminal fingerprints')) ?></h2></div>
    <div class="card-body stack">
      <?php if (!$templates): ?>
        <p class="muted" style="margin:0"><?= e(__('No fingerprints stored yet. Enrol on a terminal below — the template is copied to all your terminals automatically.')) ?></p>
      <?php else: ?>
        <ul class="timeline">
        <?php foreach ($templates as $t): ?>
          <li><?= icon('fingerprint') ?><div style="flex:1"><b><?= e(DeviceService::fingerName((int) $t['finger_index'])) ?></b><br>
            <small><?= e($t['device_name'] ?? '—') ?> · <?= e(fmt_date($t['updated_at'])) ?></small></div>
            <form method="post" action="<?= e(url('/employees/' . $eid . '/templates/' . $t['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this fingerprint from all terminals?')) ?>">
              <?= csrf_field() ?><button class="link-btn danger"><?= e(__('Remove')) ?></button></form></li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($devices && $emp['status'] === 'active'): ?>
      <form method="post" action="<?= e(url('/employees/' . $eid . '/enroll')) ?>" class="stack" style="gap:10px">
        <?= csrf_field() ?>
        <div class="field"><label><?= e(__('Enrol on terminal')) ?></label>
          <select name="device_id"><?php foreach ($devices as $d): ?><option value="<?= (int) $d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label><?= e(__('Finger')) ?></label>
          <select name="finger"><?php for ($i = 0; $i < 10; $i++): ?><option value="<?= $i ?>"<?= selected($i, 6) ?>><?= e(DeviceService::fingerName($i)) ?></option><?php endfor; ?></select></div>
        <button class="btn btn-primary"><?= icon('fingerprint') ?> <?= e(__('Start enrolment on terminal')) ?></button>
      </form>
      <form method="post" action="<?= e(url('/employees/' . $eid . '/sync')) ?>"><?= csrf_field() ?>
        <button class="btn" style="width:100%"><?= icon('sync') ?> <?= e(__('Send to all terminals')) ?></button></form>
      <?php elseif (!$devices): ?>
        <p class="hint"><a href="<?= e(url('/devices')) ?>"><?= e(__('Connect a fingerprint terminal')) ?></a> <?= e(__('to enrol fingerprints on it.')) ?></p>
      <?php endif; ?>
    </div>
  </div>

  <?php if (\App\Controllers\FingerprintController::enabled()): ?>
  <div class="card">
    <div class="card-header"><h2><?= icon('fingerprint') ?> <?= e(__('Phone / laptop fingerprints')) ?></h2></div>
    <div class="card-body stack">
      <?php if (!$passkeys): ?>
        <p class="muted" style="margin:0"><?= e(__('None registered.')) ?></p>
      <?php else: ?>
        <ul class="timeline">
        <?php foreach ($passkeys as $p): ?>
          <li><?= icon('fingerprint') ?><div style="flex:1"><b><?= e($p['label']) ?></b><br><small><?= e(__('Added')) ?> <?= e(fmt_date($p['created_at'])) ?><?= $p['last_used_at'] ? ' · ' . e(__('last used')) . ' ' . e(fmt_date($p['last_used_at'])) : '' ?></small></div>
            <form method="post" action="<?= e(url('/fingerprints/' . $p['id'] . '/delete')) ?>" data-confirm="<?= e(__('Remove this fingerprint device?')) ?>"><?= csrf_field() ?><button class="link-btn danger"><?= e(__('Remove')) ?></button></form></li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($emp['status'] === 'active'): ?>
        <button type="button" class="btn" data-fp-enroll data-employee-id="<?= $eid ?>"><?= icon('plus') ?> <?= e(__('Enrol on this device (kiosk)')) ?></button>
        <div class="punch-result" data-fp-result></div>
        <p class="hint" style="margin:0"><?= e(__('Use this on the kiosk tablet/laptop: the employee touches its fingerprint sensor once to register.')) ?></p>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header"><h2><?= icon('user') ?> <?= e(__('Login account')) ?></h2></div>
    <form class="card-body stack" method="post" action="<?= e(url('/employees/' . $eid . '/account')) ?>" style="gap:10px">
      <?= csrf_field() ?>
      <div class="field"><label><?= e(__('Username')) ?><?php if (!$user): ?> <span class="hint"><?= e(__('their employee code')) ?></span><?php endif; ?></label><input type="text" name="username" value="<?= e($user['username'] ?? \App\Services\Username::forEmployee($emp)) ?>" autocomplete="off" dir="ltr"<?= $user ? ' required' : '' ?>></div>
      <div class="field"><label><?= e(__('Password')) ?> <?php if ($user): ?><span class="hint"><?= e(__('leave empty to keep')) ?></span><?php endif; ?></label><input type="password" name="password" autocomplete="new-password" <?= $user ? '' : 'required' ?>></div>
      <?php $roles = Auth::isAdmin() || !$user || !Auth::isStaff($user) ? LoginRole::choices($user['role'] ?? null) : []; ?>
      <?php if ($roles): ?>
      <div class="field"><label><?= e(__('Role')) ?><?php if (!Auth::isAdmin()): ?> <span class="hint"><?= e(__('later only the admin changes an office role')) ?></span><?php endif; ?></label>
        <select name="role">
          <option value="dept"<?= $user ? '' : ' selected' ?>><?= e(__('From their department')) ?><?= $deptLogin ? ' — ' . e(LoginRole::label($deptLogin)) : '' ?></option>
          <?php foreach ($roles as $r): ?><option value="<?= $r ?>"<?= $user ? selected($user['role'], $r) : '' ?>><?= e(role_label($r, true)) ?></option><?php endforeach; ?>
        </select>
        <?php if ($user && $user['role'] !== 'admin' && Auth::isAdmin()): ?><span class="hint"><a href="<?= e(url('/users')) ?>"><?= e(__('Choose the pages this user can open on the Users page.')) ?></a></span><?php endif; ?></div>
      <?php elseif ($user): ?>
      <p class="hint" style="margin:0"><?= e(__('This login opens')) ?>: <b><?= e(LoginRole::label($user)) ?></b> · <?= e(__('The admin chooses roles and pages on the Users page.')) ?></p>
      <?php else: ?>
      <p class="hint" style="margin:0"><?= $deptLogin
          ? e(__('From their department, the login opens: :pages', [':pages' => LoginRole::label($deptLogin)]))
          : e(__('Their department gives no pages: an employee login (the admin can add pages on the Users page).')) ?></p>
      <?php endif; ?>
      <?php if ($user): ?><label class="check"><input type="checkbox" name="active" value="1"<?= checked($user['active']) ?>> <?= e(__('Account active')) ?></label><?php endif; ?>
      <button class="btn btn-primary"><?= e($user ? __('Update login') : __('Create login')) ?></button>
      <p class="hint" style="margin:0"><?= e(__('Team leaders and managers need a login to approve requests.')) ?></p>
    </form>
    <?php if ($user && $deptLogin && $user['role'] !== 'admin' && !LoginRole::matches($user, $deptLogin)): ?>
    <form class="card-body stack" method="post" action="<?= e(url('/employees/' . $eid . '/login-from-department')) ?>" style="gap:8px;border-top:1px solid var(--border)">
      <?= csrf_field() ?>
      <p style="margin:0"><?= e(__('The :dept department gives its logins: :pages', [':dept' => $emp['department'], ':pages' => LoginRole::label($deptLogin)])) ?></p>
      <button class="btn"><?= e(__('Give this login the pages of its department')) ?></button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
