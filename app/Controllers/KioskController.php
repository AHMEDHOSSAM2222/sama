<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DB;
use App\Core\Settings;
use App\Services\WebAuthn;

/**
 * Shared fingerprint kiosk: a tablet / laptop with a fingerprint sensor at the entrance.
 * HR enrols each employee's finger on the kiosk device (Employee → "Enroll on this device"),
 * then employees punch by touching the sensor — no login needed.
 */
final class KioskController
{
    public function show(): void
    {
        FingerprintController::requireEnabled();
        $key = (string) ($_GET['key'] ?? '');
        $current = (string) Settings::get('kiosk_key');
        if ($key !== '' && $current !== '' && hash_equals($current, $key)) {
            $_SESSION['kiosk'] = hash('sha256', $current);
            redirect('/kiosk');
        }
        if (!$this->authorized()) {
            abort(403, __('Open the kiosk link from Settings on this device.'));
        }
        view('kiosk', ['title' => __('Attendance kiosk')], null);
    }

    public function options(): void
    {
        $this->guard();
        $challenge = WebAuthn::newChallenge();
        $_SESSION['webauthn_kiosk'] = ['challenge' => $challenge, 'expires' => time() + 300];
        json_response(FingerprintController::webauthn()->authenticationOptions($challenge, []));
    }

    public function verify(): void
    {
        $this->guard();
        $ctx = $_SESSION['webauthn_kiosk'] ?? null;
        unset($_SESSION['webauthn_kiosk']);
        if (!$ctx || $ctx['expires'] < time()) {
            abort(400, __('The fingerprint request expired. Please try again.'));
        }
        $credential = input('credential');
        $cred = is_array($credential) && is_string($credential['id'] ?? null)
            ? DB::one('SELECT * FROM webauthn_credentials WHERE credential_id = ?', [$credential['id']])
            : null;
        if (!$cred) {
            abort(404, __('Fingerprint not recognised. Ask HR to enrol you on this kiosk.'));
        }
        json_response(['ok' => true] + FingerprintController::verifyAndPunch($cred, $credential, $ctx['challenge'], 'kiosk'));
    }

    private function authorized(): bool
    {
        $current = (string) Settings::get('kiosk_key');
        return $current !== '' && isset($_SESSION['kiosk']) && hash_equals(hash('sha256', $current), (string) $_SESSION['kiosk']);
    }

    private function guard(): void
    {
        if (!$this->authorized()) {
            abort(403, __('This kiosk is not authorised. Open the kiosk link from Settings again.'));
        }
        FingerprintController::checkPunchAllowed(true);
    }
}
