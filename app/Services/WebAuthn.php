<?php
declare(strict_types=1);

namespace App\Services;

/**
 * WebAuthn (FIDO2 / passkeys) relying-party implementation, no external dependencies.
 *
 * Used to punch attendance with the fingerprint sensor built into phones and laptops
 * (Touch ID, Windows Hello, Android biometrics) or with USB fingerprint security keys.
 * "userVerification: required" makes the device verify the person (fingerprint, face or
 * device PIN) before it signs; the server checks that the UV flag is set.
 *
 * Supported algorithms: ES256 (-7) and RS256 (-257). Attestation is not requested ("none").
 */
final class WebAuthn
{
    private const FLAG_UP = 0x01;
    private const FLAG_UV = 0x04;
    private const FLAG_AT = 0x40;

    /** @param list<string> $origins */
    public function __construct(
        private readonly string $rpId,
        private readonly string $rpName,
        private readonly array $origins,
    ) {
    }

    public static function newChallenge(): string
    {
        return base64url_encode(random_bytes(32));
    }

    /**
     * @param array{id:string,name:string,displayName:string} $user  id = binary user handle
     * @param list<array{credential_id:string,transports:?string}> $exclude
     */
    public function registrationOptions(string $challenge, array $user, array $exclude, string $attachment = 'platform'): array
    {
        $selection = [
            'residentKey'        => 'required',
            'requireResidentKey' => true,
            'userVerification'   => 'required',
        ];
        if ($attachment === 'platform') {
            $selection['authenticatorAttachment'] = 'platform';
        }
        return [
            'challenge' => $challenge,
            'rp'        => ['name' => $this->rpName, 'id' => $this->rpId],
            'user'      => [
                'id'          => base64url_encode($user['id']),
                'name'        => $user['name'],
                'displayName' => $user['displayName'],
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257],
            ],
            'timeout'                => 90000,
            'attestation'            => 'none',
            'excludeCredentials'     => array_map(self::descriptor(...), $exclude),
            'authenticatorSelection' => $selection,
            'hints'                  => $attachment === 'platform' ? ['client-device'] : [],
        ];
    }

    /** @param list<array{credential_id:string,transports:?string}> $allow empty = discoverable (kiosk) */
    public function authenticationOptions(string $challenge, array $allow): array
    {
        return [
            'challenge'        => $challenge,
            'rpId'             => $this->rpId,
            'timeout'          => 90000,
            'userVerification' => 'required',
            'allowCredentials' => array_map(self::descriptor(...), $allow),
        ];
    }

    /**
     * Verifies navigator.credentials.create() output.
     *
     * @param array<string,mixed> $credential PublicKeyCredential serialised to JSON (base64url fields)
     * @return array{credential_id:string,public_key:string,sign_count:int,transports:string}
     */
    public function verifyRegistration(array $credential, string $expectedChallenge): array
    {
        $response = $credential['response'] ?? null;
        if (!is_array($response) || !isset($response['clientDataJSON'], $response['attestationObject'])) {
            throw new WebAuthnException('Malformed registration response.');
        }
        $clientDataJSON = $this->decode($response['clientDataJSON']);
        $this->checkClientData($clientDataJSON, 'webauthn.create', $expectedChallenge);

        try {
            $attestation = Cbor::decode($this->decode($response['attestationObject']));
        } catch (\RuntimeException $e) {
            throw new WebAuthnException('Invalid attestation object.');
        }
        if (!is_array($attestation) || !isset($attestation['authData']) || !is_string($attestation['authData'])) {
            throw new WebAuthnException('Attestation object has no authenticator data.');
        }

        $auth = $this->parseAuthData($attestation['authData']);
        if (!($auth['flags'] & self::FLAG_AT) || !isset($auth['credentialId'], $auth['cose'])) {
            throw new WebAuthnException('No credential data in the registration response.');
        }
        if (isset($credential['rawId']) && $this->decode((string) $credential['rawId']) !== $auth['credentialId']) {
            throw new WebAuthnException('Credential ID mismatch.');
        }

        $transports = array_values(array_intersect(
            (array) ($response['transports'] ?? []),
            ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card', 'cable']
        ));

        return [
            'credential_id' => base64url_encode($auth['credentialId']),
            'public_key'    => self::coseToPem($auth['cose']),
            'sign_count'    => $auth['signCount'],
            'transports'    => implode(',', $transports),
        ];
    }

    /**
     * Verifies navigator.credentials.get() output against a stored credential.
     *
     * @return array{sign_count:int,user_handle:?string}
     */
    public function verifyAuthentication(array $credential, string $expectedChallenge, string $publicKeyPem, int $storedSignCount): array
    {
        $response = $credential['response'] ?? null;
        if (!is_array($response) || !isset($response['clientDataJSON'], $response['authenticatorData'], $response['signature'])) {
            throw new WebAuthnException('Malformed authentication response.');
        }
        $clientDataJSON = $this->decode($response['clientDataJSON']);
        $this->checkClientData($clientDataJSON, 'webauthn.get', $expectedChallenge);

        $authData = $this->decode($response['authenticatorData']);
        $auth = $this->parseAuthData($authData);

        $signature = $this->decode($response['signature']);
        $ok = openssl_verify($authData . hash('sha256', $clientDataJSON, true), $signature, $publicKeyPem, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new WebAuthnException('Fingerprint signature is not valid.');
        }

        if (($auth['signCount'] > 0 || $storedSignCount > 0) && $auth['signCount'] <= $storedSignCount) {
            throw new WebAuthnException('Signature counter did not increase — the authenticator may be cloned.');
        }

        $userHandle = isset($response['userHandle']) && $response['userHandle'] !== ''
            ? $this->decode((string) $response['userHandle'])
            : null;

        return ['sign_count' => $auth['signCount'], 'user_handle' => $userHandle];
    }

    // ------------------------------------------------------------------ internals

    private function checkClientData(string $json, string $type, string $expectedChallenge): void
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new WebAuthnException('Invalid client data.');
        }
        if (($data['type'] ?? '') !== $type) {
            throw new WebAuthnException('Unexpected ceremony type.');
        }
        if (!is_string($data['challenge'] ?? null) || !hash_equals($expectedChallenge, $data['challenge'])) {
            throw new WebAuthnException('Challenge mismatch — please try again.');
        }
        if (!in_array($data['origin'] ?? '', $this->origins, true)) {
            throw new WebAuthnException('Origin mismatch (' . ($data['origin'] ?? '?') . '). Check APP_URL in config.');
        }
        if (!empty($data['crossOrigin'])) {
            throw new WebAuthnException('Cross-origin requests are not allowed.');
        }
    }

    /** @return array{flags:int,signCount:int,credentialId?:string,cose?:array} */
    private function parseAuthData(string $authData): array
    {
        if (strlen($authData) < 37) {
            throw new WebAuthnException('Authenticator data is too short.');
        }
        if (!hash_equals(hash('sha256', $this->rpId, true), substr($authData, 0, 32))) {
            throw new WebAuthnException('Relying party ID mismatch.');
        }
        $flags = ord($authData[32]);
        if (!($flags & self::FLAG_UP)) {
            throw new WebAuthnException('User presence was not confirmed.');
        }
        if (!($flags & self::FLAG_UV)) {
            throw new WebAuthnException('The device did not verify your fingerprint.');
        }
        $out = ['flags' => $flags, 'signCount' => unpack('N', substr($authData, 33, 4))[1]];

        if ($flags & self::FLAG_AT) {
            if (strlen($authData) < 55) {
                throw new WebAuthnException('Attested credential data is truncated.');
            }
            $idLength = unpack('n', substr($authData, 53, 2))[1];
            $credentialId = substr($authData, 55, $idLength);
            if (strlen($credentialId) !== $idLength) {
                throw new WebAuthnException('Credential ID is truncated.');
            }
            $offset = 55 + $idLength;
            try {
                $cose = Cbor::decodeItem($authData, $offset);
            } catch (\RuntimeException) {
                throw new WebAuthnException('Invalid credential public key.');
            }
            if (!is_array($cose)) {
                throw new WebAuthnException('Invalid credential public key.');
            }
            $out['credentialId'] = $credentialId;
            $out['cose'] = $cose;
        }
        return $out;
    }

    private function decode(mixed $value): string
    {
        if (!is_string($value)) {
            throw new WebAuthnException('Malformed WebAuthn data.');
        }
        try {
            return base64url_decode($value);
        } catch (\InvalidArgumentException) {
            throw new WebAuthnException('Malformed WebAuthn data.');
        }
    }

    private static function descriptor(array $row): array
    {
        $d = ['type' => 'public-key', 'id' => $row['credential_id']];
        if (!empty($row['transports'])) {
            $d['transports'] = explode(',', $row['transports']);
        }
        return $d;
    }

    /** Converts a COSE_Key (EC2 P-256 / RSA) to a PEM SubjectPublicKeyInfo. */
    public static function coseToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;

        if ($kty === 2) {
            $x = $cose[-2] ?? '';
            $y = $cose[-3] ?? '';
            if ($alg !== -7 || ($cose[-1] ?? null) !== 1 || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new WebAuthnException('Unsupported EC key (only P-256 / ES256).');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
        } elseif ($kty === 3) {
            $n = $cose[-1] ?? '';
            $e = $cose[-2] ?? '';
            if ($alg !== -257 || !is_string($n) || !is_string($e) || $n === '' || $e === '') {
                throw new WebAuthnException('Unsupported RSA key (only RS256).');
            }
            $rsa = self::derSequence(self::derInteger($n) . self::derInteger($e));
            $algorithm = self::derSequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
            $der = self::derSequence($algorithm . "\x03" . self::derLength(strlen($rsa) + 1) . "\x00" . $rsa);
        } else {
            throw new WebAuthnException('Unsupported key type.');
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new WebAuthnException('Invalid public key.');
        }
        return $pem;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derSequence(string $content): string
    {
        return "\x30" . self::derLength(strlen($content)) . $content;
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . self::derLength(strlen($bytes)) . $bytes;
    }
}
