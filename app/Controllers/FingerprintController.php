<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Services\AttendanceEngine;
use App\Services\WebAuthn;
use App\Services\WebAuthnException;

/**
 * Browser fingerprint (WebAuthn) — enrol the fingerprint sensor of a phone / laptop /
 * kiosk tablet for an employee, then punch attendance with it.
 */
final class FingerprintController
{
    private const TTL = 300;

    public static function webauthn(): WebAuthn
    {
        return new WebAuthn(App::rpId(), (string) Settings::get('company_name'), [App::origin()]);
    }

    /** Phone / laptop fingerprint and the kiosk are an extra the admin turns on in Settings; normally attendance comes from the terminals only. */
    public static function enabled(): bool
    {
        return Settings::bool('browser_fingerprint');
    }

    public static function requireEnabled(): void
    {
        if (!self::enabled()) {
            abort(403, __('Phone and laptop fingerprint is turned off. Attendance comes from the fingerprint terminals.'));
        }
    }

    public function registerOptions(): void
    {
        $user = Auth::requireLogin();
        self::requireEnabled();
        $employeeId = input_int('employee_id') ?? Auth::employeeId();
        if (!$employeeId) {
            abort(400, __('Your account is not linked to an employee record.'));
        }
        if ($employeeId !== Auth::employeeId() && !Auth::can('employees')) {
            abort(403);
        }
        $emp = DB::one("SELECT * FROM employees WHERE id = ? AND status = 'active'", [$employeeId]);
        if (!$emp) {
            abort(404, __('Employee not found.'));
        }
        if (!$emp['webauthn_user_id']) {
            $emp['webauthn_user_id'] = base64url_encode(random_bytes(16));
            DB::update('employees', ['webauthn_user_id' => $emp['webauthn_user_id']], 'id = ?', [$emp['id']]);
        }
        $challenge = WebAuthn::newChallenge();
        $_SESSION['webauthn_register'] = ['challenge' => $challenge, 'employee_id' => (int) $emp['id'], 'expires' => time() + self::TTL];

        json_response(self::webauthn()->registrationOptions(
            $challenge,
            [
                'id' => base64url_decode($emp['webauthn_user_id']),
                'name' => $emp['code'] . ' — ' . full_name($emp),
                'displayName' => full_name($emp),
            ],
            DB::all('SELECT credential_id, transports FROM webauthn_credentials WHERE employee_id = ?', [$emp['id']]),
            (string) Settings::get('webauthn_attachment', 'platform')
        ));
    }

    public function registerVerify(): void
    {
        Auth::requireLogin();
        self::requireEnabled();
        $ctx = $_SESSION['webauthn_register'] ?? null;
        unset($_SESSION['webauthn_register']);
        if (!$ctx || $ctx['expires'] < time()) {
            abort(400, __('The fingerprint request expired. Please try again.'));
        }
        if ($ctx['employee_id'] !== Auth::employeeId() && !Auth::can('employees')) {
            abort(403);
        }
        $credential = input('credential');
        if (!is_array($credential)) {
            abort(400, __('Missing fingerprint data.'));
        }
        try {
            $result = self::webauthn()->verifyRegistration($credential, $ctx['challenge']);
        } catch (WebAuthnException $e) {
            abort(400, $e->getMessage());
        }
        if (DB::val('SELECT id FROM webauthn_credentials WHERE credential_id = ?', [$result['credential_id']])) {
            abort(409, __('This fingerprint is already registered.'));
        }
        $label = mb_substr((string) input('label', ''), 0, 120) ?: __('Fingerprint device');
        DB::insert('webauthn_credentials', [
            'credential_id' => $result['credential_id'],
            'employee_id' => $ctx['employee_id'],
            'public_key' => $result['public_key'],
            'sign_count' => $result['sign_count'],
            'transports' => $result['transports'] ?: null,
            'label' => $label,
        ]);
        json_response(['ok' => true, 'message' => __('Fingerprint registered on ":label".', [':label' => $label])]);
    }

    public function punchOptions(): void
    {
        $user = Auth::requireEmployee();
        self::checkPunchAllowed();
        $creds = DB::all('SELECT credential_id, transports FROM webauthn_credentials WHERE employee_id = ?', [$user['employee_id']]);
        if (!$creds) {
            abort(400, __('Register your fingerprint on this device first.'));
        }
        $challenge = WebAuthn::newChallenge();
        $_SESSION['webauthn_punch'] = ['challenge' => $challenge, 'expires' => time() + self::TTL];
        json_response(self::webauthn()->authenticationOptions($challenge, $creds));
    }

    public function punchVerify(): void
    {
        $user = Auth::requireEmployee();
        self::checkPunchAllowed();
        $ctx = $_SESSION['webauthn_punch'] ?? null;
        unset($_SESSION['webauthn_punch']);
        if (!$ctx || $ctx['expires'] < time()) {
            abort(400, __('The fingerprint request expired. Please try again.'));
        }
        $credential = input('credential');
        $cred = is_array($credential) && is_string($credential['id'] ?? null)
            ? DB::one('SELECT * FROM webauthn_credentials WHERE credential_id = ? AND employee_id = ?', [$credential['id'], $user['employee_id']])
            : null;
        if (!$cred) {
            abort(400, __('This fingerprint is not registered for your account.'));
        }
        $punch = self::verifyAndPunch($cred, $credential, $ctx['challenge'], 'webauthn');
        json_response(['ok' => true] + $punch);
    }

    public function delete(string $id): void
    {
        Auth::requireLogin();
        $cred = DB::one('SELECT * FROM webauthn_credentials WHERE id = ?', [(int) $id]);
        if (!$cred || ((int) $cred['employee_id'] !== Auth::employeeId() && !Auth::can('employees'))) {
            abort(404);
        }
        DB::run('DELETE FROM webauthn_credentials WHERE id = ?', [$cred['id']]);
        flash('success', __('Fingerprint device removed.'));
        back('/me/fingerprint');
    }

    // ------------------------------------------------------------------ shared with the kiosk

    public static function checkPunchAllowed(bool $kiosk = false): void
    {
        self::requireEnabled();
        if (!$kiosk && !Settings::bool('allow_self_punch')) {
            abort(403, __('Punching from personal devices is disabled. Please use a fingerprint terminal.'));
        }
        if (!ip_allowed(App::clientIp(), (string) Settings::get('punch_allowed_ips'))) {
            abort(403, __('You can only punch from the office network.'));
        }
    }

    /** @return array{type:string,time:string,message:string,name:string} */
    public static function verifyAndPunch(array $cred, array $credential, string $challenge, string $source): array
    {
        $emp = DB::one('SELECT id, first_name, last_name, code, status, webauthn_user_id FROM employees WHERE id = ?', [$cred['employee_id']]);
        try {
            $result = self::webauthn()->verifyAuthentication($credential, $challenge, $cred['public_key'], (int) $cred['sign_count']);
        } catch (WebAuthnException $e) {
            abort(400, $e->getMessage());
        }
        if ($result['user_handle'] !== null && base64url_encode($result['user_handle']) !== $emp['webauthn_user_id']) {
            abort(400, __('Fingerprint does not belong to this employee.'));
        }
        DB::update('webauthn_credentials', ['sign_count' => $result['sign_count'], 'last_used_at' => now()], 'id = ?', [$cred['id']]);
        try {
            $punch = AttendanceEngine::recordPunch((int) $emp['id'], $source, 'fingerprint');
        } catch (\DomainException $e) {
            abort(409, $e->getMessage());
        }
        $name = full_name($emp);
        return $punch + [
            'name' => $name,
            'code' => $emp['code'],
            'message' => $punch['type'] === 'in'
                ? __('Checked in at :time', [':time' => fmt_time($punch['time'])])
                : __('Checked out at :time', [':time' => fmt_time($punch['time'])]),
        ];
    }
}
