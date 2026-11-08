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
$r->post('/logout', [C\AuthController::class, 'logout']);
$r->get('/lang/{code}', [C\AuthController::class, 'lang']);
$r->get('/account', [C\AuthController::class, 'account']);
$r->post('/account/password', [C\AuthController::class, 'changePassword']);

// Dashboard
$r->get('/', [C\DashboardController::class, 'index']);
$r->get('/dashboard/live', [C\DashboardController::class, 'live']);

// Employees
$r->get('/employees', [C\EmployeeController::class, 'index']);
$r->get('/employees/create', [C\EmployeeController::class, 'create']);
$r->post('/employees', [C\EmployeeController::class, 'store']);
$r->get('/employees/{id}', [C\EmployeeController::class, 'show']);
$r->get('/employees/{id}/edit', [C\EmployeeController::class, 'edit']);
$r->post('/employees/{id}', [C\EmployeeController::class, 'update']);
$r->post('/employees/{id}/delete', [C\EmployeeController::class, 'destroy']);
$r->post('/employees/{id}/account', [C\EmployeeController::class, 'account']);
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

// Leaves
$r->get('/leaves', [C\LeaveController::class, 'index']);
$r->post('/leaves', [C\LeaveController::class, 'store']);
$r->post('/leaves/{id}/approve', [C\LeaveController::class, 'approve']);
$r->post('/leaves/{id}/reject', [C\LeaveController::class, 'reject']);
$r->get('/leaves/balances', [C\LeaveController::class, 'balances']);
$r->get('/leave-types', [C\LeaveController::class, 'types']);
$r->post('/leave-types', [C\LeaveController::class, 'saveType']);
$r->post('/leave-types/{id}', [C\LeaveController::class, 'saveType']);
$r->post('/leave-types/{id}/delete', [C\LeaveController::class, 'deleteType']);

// Payroll
$r->get('/payroll', [C\PayrollController::class, 'index']);
$r->post('/payroll', [C\PayrollController::class, 'generate']);
$r->get('/payroll/{id}', [C\PayrollController::class, 'show']);
$r->post('/payroll/{id}/recalculate', [C\PayrollController::class, 'recalculate']);
$r->post('/payroll/{id}/finalize', [C\PayrollController::class, 'finalize']);
$r->post('/payroll/{id}/delete', [C\PayrollController::class, 'destroy']);
$r->get('/payroll/{id}/export', [C\PayrollController::class, 'export']);
$r->get('/payslips/{id}', [C\PayrollController::class, 'payslip']);
$r->post('/payslips/{id}', [C\PayrollController::class, 'adjust']);

// Fingerprint terminals
$r->get('/devices', [C\DeviceController::class, 'index']);
$r->post('/devices', [C\DeviceController::class, 'store']);
$r->get('/devices/{id}', [C\DeviceController::class, 'show']);
$r->post('/devices/{id}', [C\DeviceController::class, 'update']);
$r->post('/devices/{id}/approve', [C\DeviceController::class, 'approve']);
$r->post('/devices/{id}/delete', [C\DeviceController::class, 'destroy']);
$r->post('/devices/{id}/command', [C\DeviceController::class, 'command']);

// Organisation setup
$r->get('/departments', [C\SetupController::class, 'departments']);
$r->post('/departments', [C\SetupController::class, 'saveDepartment']);
$r->post('/departments/{id}', [C\SetupController::class, 'saveDepartment']);
$r->post('/departments/{id}/delete', [C\SetupController::class, 'deleteDepartment']);
$r->get('/shifts', [C\SetupController::class, 'shifts']);
$r->post('/shifts', [C\SetupController::class, 'saveShift']);
$r->post('/shifts/{id}', [C\SetupController::class, 'saveShift']);
$r->post('/shifts/{id}/delete', [C\SetupController::class, 'deleteShift']);
$r->get('/holidays', [C\SetupController::class, 'holidays']);
$r->post('/holidays', [C\SetupController::class, 'saveHoliday']);
$r->post('/holidays/{id}/delete', [C\SetupController::class, 'deleteHoliday']);

// Settings & users (admin)
$r->get('/settings', [C\SettingsController::class, 'index']);
$r->post('/settings', [C\SettingsController::class, 'save']);
$r->post('/settings/kiosk-key', [C\SettingsController::class, 'regenerateKioskKey']);
$r->get('/users', [C\SettingsController::class, 'users']);
$r->post('/users', [C\SettingsController::class, 'saveUser']);
$r->post('/users/{id}', [C\SettingsController::class, 'saveUser']);
$r->post('/users/{id}/delete', [C\SettingsController::class, 'deleteUser']);

// Employee self-service
$r->get('/me', [C\MeController::class, 'today']);
$r->get('/me/attendance', [C\MeController::class, 'attendance']);
$r->get('/me/leaves', [C\MeController::class, 'leaves']);
$r->post('/me/leaves', [C\MeController::class, 'requestLeave']);
$r->post('/me/leaves/{id}/cancel', [C\MeController::class, 'cancelLeave']);
$r->get('/me/payslips', [C\MeController::class, 'payslips']);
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
