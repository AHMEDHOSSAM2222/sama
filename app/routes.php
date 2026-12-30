<?php
declare(strict_types=1);

use App\Controllers as C;
use App\Core\Router;

$r = new Router();

// Fingerprint terminals (ZKTeco ADMS push protocol). ".aspx" variants are used by some firmware.
foreach (['', '.aspx'] as $x) {
    $r->any("/iclock/cdata$x", [C\IclockController::class, 'cdata']);
    $r->get("/iclock/getrequest$x", [C\IclockController::class, 'getrequest']);
    $r->post("/iclock/devicecmd$x", [C\IclockController::class, 'devicecmd']);
    $r->get("/iclock/ping$x", [C\IclockController::class, 'ping']);
}

// Auth
$r->get('/login', [C\AuthController::class, 'showLogin']);
$r->post('/login', [C\AuthController::class, 'login']);
$r->post('/setup', [C\AuthController::class, 'setup']);
$r->get('/register', [C\AuthController::class, 'showRegister']);
$r->post('/register', [C\AuthController::class, 'register']);
$r->post('/logout', [C\AuthController::class, 'logout']);
$r->get('/lang/{code}', [C\AuthController::class, 'lang']);
$r->get('/theme/{mode}', [C\AuthController::class, 'theme']);
$r->get('/account', [C\AuthController::class, 'account']);
$r->post('/account/password', [C\AuthController::class, 'changePassword']);

// Dashboard
$r->get('/', [C\DashboardController::class, 'index']);

// Employees
$r->get('/employees', [C\EmployeeController::class, 'index']);
$r->get('/employees/create', [C\EmployeeController::class, 'create']);
$r->get('/employees/core', [C\EmployeeController::class, 'core']);
$r->get('/employees/collectors', [C\EmployeeController::class, 'collectors']);
$r->post('/employees', [C\EmployeeController::class, 'store']);
$r->get('/employees/{id}', [C\EmployeeController::class, 'show']);
$r->get('/employees/{id}/edit', [C\EmployeeController::class, 'edit']);
$r->get('/employees/{id}/export', [C\EmployeeController::class, 'export']);
$r->post('/employees/{id}', [C\EmployeeController::class, 'update']);
$r->post('/employees/{id}/delete', [C\EmployeeController::class, 'destroy']);
$r->post('/employees/{id}/left', [C\EmployeeController::class, 'markLeft']);
$r->post('/employees/{id}/rejoin', [C\EmployeeController::class, 'rejoin']);
$r->post('/employees/{id}/account', [C\EmployeeController::class, 'account']);
$r->post('/employees/{id}/login-from-department', [C\EmployeeController::class, 'loginFromDepartment']);
$r->post('/employees/{id}/enroll', [C\EmployeeController::class, 'enrollOnDevice']);
$r->post('/employees/{id}/sync', [C\EmployeeController::class, 'syncToDevices']);
$r->post('/employees/{id}/templates/{tid}/delete', [C\EmployeeController::class, 'deleteTemplate']);

// Attendance
$r->get('/attendance', [C\AttendanceController::class, 'daily']);
$r->get('/attendance/logs', [C\AttendanceController::class, 'logs']);
$r->post('/attendance/logs', [C\AttendanceController::class, 'storeLog']);
$r->post('/attendance/logs/{id}/delete', [C\AttendanceController::class, 'deleteLog']);
$r->get('/attendance/monthly', [C\AttendanceController::class, 'monthly']);
$r->get('/attendance/employee/{id}', [C\AttendanceController::class, 'employee']);
$r->post('/attendance/employee/{id}/adjust', [C\AttendanceController::class, 'adjust']);
$r->post('/attendance/adjustments/{id}/cancel', [C\AttendanceController::class, 'cancelAdjustment']);

// Leaves
$r->get('/leaves', [C\LeaveController::class, 'index']);
$r->post('/leaves', [C\LeaveController::class, 'store']);
$r->get('/leaves/{id}/attachment', [C\LeaveController::class, 'attachment']);
$r->post('/leaves/{id}/approve', [C\LeaveController::class, 'approve']);
$r->post('/leaves/{id}/reject', [C\LeaveController::class, 'reject']);
$r->get('/leaves/balances', [C\LeaveController::class, 'balances']);
$r->get('/leave-types', [C\LeaveController::class, 'types']);
$r->post('/leave-types', [C\LeaveController::class, 'saveType']);
$r->post('/leave-types/{id}', [C\LeaveController::class, 'saveType']);
$r->post('/leave-types/{id}/delete', [C\LeaveController::class, 'deleteType']);

// Permissions, missions, approvals
$r->get('/permissions', [C\RequestController::class, 'permissions']);
$r->post('/permissions', [C\RequestController::class, 'storePermission']);
$r->get('/missions', [C\RequestController::class, 'missions']);
$r->post('/missions', [C\RequestController::class, 'storeMission']);
$r->get('/missions/{id}/attachment', [C\RequestController::class, 'missionAttachment']);
$r->get('/approvals', [C\ApprovalController::class, 'index']);
$r->post('/approvals/{type}/{id}/approve', [C\ApprovalController::class, 'approve']);
$r->post('/approvals/{type}/{id}/reject', [C\ApprovalController::class, 'reject']);

// Documents
$r->post('/employees/{id}/documents', [C\DocumentController::class, 'upload']);
$r->get('/documents/{id}', [C\DocumentController::class, 'show']);
$r->post('/documents/{id}/delete', [C\DocumentController::class, 'delete']);

// Excel import
$r->get('/import', [C\ImportController::class, 'index']);
$r->post('/import/{kind}', [C\ImportController::class, 'run']);
$r->get('/import/template/{kind}', [C\ImportController::class, 'template']);

// Payroll
// Messages from HR to employees
$r->get('/messages', [C\MessageController::class, 'index']);
$r->get('/messages/new', [C\MessageController::class, 'create']);
$r->get('/messages/count', [C\MessageController::class, 'count']);
$r->post('/messages', [C\MessageController::class, 'store']);
$r->get('/messages/{id}', [C\MessageController::class, 'show']);
$r->get('/messages/{id}/attachment', [C\MessageController::class, 'attachment']);

// Reports
$r->get('/reports', [C\ReportController::class, 'index']);
$r->get('/reports/{key}', [C\ReportController::class, 'show']);

$r->get('/payroll', [C\PayrollController::class, 'index']);
$r->post('/payroll', [C\PayrollController::class, 'generate']);
$r->get('/payroll/{id}', [C\PayrollController::class, 'show']);
$r->post('/payroll/{id}/recalculate', [C\PayrollController::class, 'recalculate']);
$r->post('/payroll/{id}/finalize', [C\PayrollController::class, 'finalize']);
$r->post('/payroll/{id}/submit', [C\PayrollController::class, 'submit']);
$r->post('/payroll/{id}/withdraw', [C\PayrollController::class, 'withdraw']);
$r->post('/payroll/{id}/approve', [C\PayrollController::class, 'approve']);
$r->post('/payroll/{id}/return', [C\PayrollController::class, 'sendBack']);
$r->post('/payroll/{id}/delete', [C\PayrollController::class, 'destroy']);
$r->get('/payroll/{id}/export', [C\PayrollController::class, 'export']);
$r->get('/payroll/{id}/payslips', [C\PayrollController::class, 'payslips']);
$r->get('/payslips/{id}', [C\PayrollController::class, 'payslip']);
$r->post('/payslips/{id}', [C\PayrollController::class, 'adjust']);

// Fingerprint terminals
$r->get('/devices', [C\DeviceController::class, 'index']);
$r->post('/devices', [C\DeviceController::class, 'store']);
$r->get('/devices/link', [C\DeviceLinkController::class, 'index']);
$r->post('/devices/link', [C\DeviceLinkController::class, 'save']);
$r->post('/devices/link/read', [C\DeviceLinkController::class, 'read']);
$r->get('/devices/{id}', [C\DeviceController::class, 'show']);
$r->post('/devices/{id}', [C\DeviceController::class, 'update']);
$r->post('/devices/{id}/approve', [C\DeviceController::class, 'approve']);
$r->post('/devices/{id}/delete', [C\DeviceController::class, 'destroy']);
$r->post('/devices/{id}/usb', [C\DeviceController::class, 'usb']);
$r->post('/devices/{id}/live', [C\DeviceController::class, 'live']);
$r->post('/devices/{id}/command', [C\DeviceController::class, 'command']);

// Organisation setup
$r->get('/teams', [C\SetupController::class, 'teams']);
$r->post('/teams', [C\SetupController::class, 'saveTeam']);
$r->post('/teams/{id}', [C\SetupController::class, 'saveTeam']);
$r->post('/teams/{id}/delete', [C\SetupController::class, 'deleteTeam']);
// Team hours: who works on a day, each team's weekly hours, special days
$r->get('/schedules', [C\ScheduleController::class, 'index']);
$r->post('/schedules/teams/{id}', [C\ScheduleController::class, 'saveTeam']);
$r->post('/schedules/days', [C\ScheduleController::class, 'addDay']);
$r->post('/schedules/days/{id}/delete', [C\ScheduleController::class, 'deleteDay']);
$r->get('/companies', [C\SetupController::class, 'companies']);
$r->post('/companies', [C\SetupController::class, 'saveCompany']);
$r->post('/companies/{id}', [C\SetupController::class, 'saveCompany']);
$r->post('/companies/{id}/delete', [C\SetupController::class, 'deleteCompany']);
$r->get('/branches', [C\SetupController::class, 'branches']);
$r->post('/branches', [C\SetupController::class, 'saveBranch']);
$r->post('/branches/{id}', [C\SetupController::class, 'saveBranch']);
$r->post('/branches/{id}/delete', [C\SetupController::class, 'deleteBranch']);
$r->get('/departments', [C\SetupController::class, 'departments']);
$r->post('/departments', [C\SetupController::class, 'saveDepartment']);
$r->post('/departments/{id}', [C\SetupController::class, 'saveDepartment']);
$r->post('/departments/{id}/delete', [C\SetupController::class, 'deleteDepartment']);
$r->get('/shifts', [C\SetupController::class, 'shifts']);
$r->post('/shifts', [C\SetupController::class, 'saveShift']);
$r->post('/shifts/{id}', [C\SetupController::class, 'saveShift']);
$r->post('/shifts/{id}/delete', [C\SetupController::class, 'deleteShift']);
$r->post('/shifts/{id}/assign', [C\SetupController::class, 'assignShift']);
$r->get('/holidays', [C\SetupController::class, 'holidays']);
$r->post('/holidays', [C\SetupController::class, 'saveHoliday']);
$r->post('/holidays/{id}', [C\SetupController::class, 'updateHoliday']);
$r->post('/holidays/{id}/delete', [C\SetupController::class, 'deleteHoliday']);

// Settings & users (admin)
$r->get('/settings', [C\SettingsController::class, 'index']);
$r->post('/settings', [C\SettingsController::class, 'save']);
$r->get('/settings/rules', [C\SettingsController::class, 'rules']);
$r->post('/settings/rules', [C\SettingsController::class, 'saveRules']);
$r->post('/settings/kiosk-key', [C\SettingsController::class, 'regenerateKioskKey']);
$r->get('/settings/email', [C\SettingsController::class, 'email']);
$r->post('/settings/email', [C\SettingsController::class, 'saveEmail']);
$r->post('/settings/email/test', [C\SettingsController::class, 'testEmail']);
$r->post('/settings/email/send', [C\SettingsController::class, 'processEmails']);
$r->get('/settings/emails', [C\SettingsController::class, 'emails']);
$r->post('/settings/emails', [C\SettingsController::class, 'saveEmailTypes']);
$r->post('/settings/emails/held', [C\SettingsController::class, 'decideEmails']);
$r->get('/settings/emails/{id}', [C\SettingsController::class, 'previewEmail']);
$r->get('/settings/backup', [C\BackupController::class, 'index']);
$r->post('/settings/backup', [C\BackupController::class, 'save']);
$r->post('/settings/backup/run', [C\BackupController::class, 'run']);
$r->get('/settings/backup/all', [C\BackupController::class, 'everything']);
$r->get('/settings/backup/{name}', [C\BackupController::class, 'download']);
$r->post('/settings/backup/{name}/restore', [C\BackupController::class, 'restore']);
$r->get('/settings/texts', [C\TextController::class, 'index']);
$r->post('/settings/texts', [C\TextController::class, 'save']);

// Notifications (the bell)
$r->get('/notifications', [C\NotificationController::class, 'index']);
$r->get('/notifications/poll', [C\NotificationController::class, 'poll']);
$r->post('/notifications/read-all', [C\NotificationController::class, 'readAll']);
$r->get('/notifications/{id}', [C\NotificationController::class, 'open']);
$r->get('/users', [C\SettingsController::class, 'users']);
$r->post('/users', [C\SettingsController::class, 'saveUser']);
$r->post('/users/use-codes', [C\SettingsController::class, 'useCodes']);
$r->post('/users/{id}', [C\SettingsController::class, 'saveUser']);
$r->post('/users/{id}/delete', [C\SettingsController::class, 'deleteUser']);

// My team (team leaders / administrative managers)
$r->get('/team', [C\TeamController::class, 'today']);
$r->get('/team/monthly', [C\TeamController::class, 'monthly']);
$r->get('/team/{id}', [C\TeamController::class, 'member']);

// Employee self-service
$r->get('/me', [C\MeController::class, 'today']);
$r->get('/me/attendance', [C\MeController::class, 'attendance']);
$r->get('/me/leaves', [C\MeController::class, 'leaves']);
$r->post('/me/leaves', [C\MeController::class, 'requestLeave']);
$r->post('/me/leaves/{id}/cancel', [C\MeController::class, 'cancelLeave']);
$r->get('/me/payslips', [C\MeController::class, 'payslips']);
$r->get('/me/messages', [C\MeController::class, 'messages']);
$r->get('/me/messages/{id}', [C\MeController::class, 'message']);
$r->get('/me/messages/{id}/attachment', [C\MeController::class, 'messageAttachment']);
// Complaints and private requests: the employee and HR (the admin and the CEO read them too)
$r->get('/me/complaints', [C\ComplaintController::class, 'mine']);
$r->post('/me/complaints', [C\ComplaintController::class, 'create']);
$r->get('/me/complaints/{id}', [C\ComplaintController::class, 'showMine']);
$r->post('/me/complaints/{id}', [C\ComplaintController::class, 'replyMine']);
$r->get('/complaints', [C\ComplaintController::class, 'index']);
$r->get('/complaints/{id}', [C\ComplaintController::class, 'show']);
$r->post('/complaints/{id}', [C\ComplaintController::class, 'reply']);
$r->post('/complaints/{id}/close', [C\ComplaintController::class, 'close']);
$r->post('/complaints/{id}/reopen', [C\ComplaintController::class, 'reopen']);
$r->get('/me/permissions', [C\MeController::class, 'permissions']);
$r->post('/me/permissions', [C\MeController::class, 'requestPermission']);
$r->post('/me/permissions/{id}/cancel', [C\MeController::class, 'cancelPermission']);
$r->get('/me/missions', [C\MeController::class, 'missions']);
$r->post('/me/missions', [C\MeController::class, 'requestMission']);
$r->post('/me/missions/{id}/cancel', [C\MeController::class, 'cancelMission']);
$r->get('/me/fingerprint', [C\MeController::class, 'fingerprint']);

// Browser fingerprint (WebAuthn) JSON API
$r->post('/api/fingerprint/register/options', [C\FingerprintController::class, 'registerOptions']);
$r->post('/api/fingerprint/register/verify', [C\FingerprintController::class, 'registerVerify']);
$r->post('/api/fingerprint/punch/options', [C\FingerprintController::class, 'punchOptions']);
$r->post('/api/fingerprint/punch/verify', [C\FingerprintController::class, 'punchVerify']);
$r->post('/fingerprints/{id}/delete', [C\FingerprintController::class, 'delete']);

// Shared fingerprint kiosk
$r->get('/kiosk', [C\KioskController::class, 'show']);
$r->post('/api/kiosk/options', [C\KioskController::class, 'options']);
$r->post('/api/kiosk/verify', [C\KioskController::class, 'verify']);

return $r;
