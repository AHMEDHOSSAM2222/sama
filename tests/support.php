<?php
declare(strict_types=1);

// ---------------------------------------------------------------- tiny test framework

$GLOBALS['__tests'] = ['pass' => 0, 'fail' => 0];

function test(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__tests']['pass']++;
        echo "  \033[32m✔\033[0m $name\n";
    } catch (Throwable $e) {
        $GLOBALS['__tests']['fail']++;
        echo "  \033[31m✘ $name\033[0m\n      " . $e->getMessage() . "\n      at " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}

function assert_eq(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_true(bool $value, string $message = 'Expected true'): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function assert_throws(callable $fn, string $class, string $messageContains = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if (!$e instanceof $class) {
            throw new RuntimeException("Expected $class, got " . get_class($e) . ': ' . $e->getMessage());
        }
        if ($messageContains !== '' && stripos($e->getMessage(), $messageContains) === false) {
            throw new RuntimeException("Expected message containing '$messageContains', got: " . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException("Expected $class to be thrown");
}

function finish(): never
{
    ['pass' => $p, 'fail' => $f] = $GLOBALS['__tests'];
    echo "\n" . ($f ? "\033[31m$f failed\033[0m, " : '') . "$p passed\n";
    exit($f ? 1 : 0);
}

// ---------------------------------------------------------------- CBOR encoder (tests only)

final class Bytes
{
    public function __construct(public string $data)
    {
    }
}

final class CborMap
{
    /** @param list<array{0:int|string,1:mixed}> $pairs */
    public function __construct(public array $pairs)
    {
    }
}

function cbor_head(int $major, int $len): string
{
    return match (true) {
        $len < 24 => chr(($major << 5) | $len),
        $len < 256 => chr(($major << 5) | 24) . chr($len),
        $len < 65536 => chr(($major << 5) | 25) . pack('n', $len),
        default => chr(($major << 5) | 26) . pack('N', $len),
    };
}

function cbor_encode(mixed $v): string
{
    return match (true) {
        $v instanceof Bytes => cbor_head(2, strlen($v->data)) . $v->data,
        $v instanceof CborMap => cbor_head(5, count($v->pairs)) . implode('', array_map(fn ($p) => cbor_encode($p[0]) . cbor_encode($p[1]), $v->pairs)),
        is_int($v) && $v >= 0 => cbor_head(0, $v),
        is_int($v) => cbor_head(1, -1 - $v),
        is_string($v) => cbor_head(3, strlen($v)) . $v,
        is_array($v) => cbor_head(4, count($v)) . implode('', array_map('cbor_encode', $v)),
        $v === false => "\xf4",
        $v === true => "\xf5",
        $v === null => "\xf6",
    };
}

// ---------------------------------------------------------------- software authenticator

/** Behaves like a platform authenticator (Touch ID / Windows Hello) for WebAuthn tests. */
final class SoftAuthenticator
{
    public OpenSSLAsymmetricKey $key;
    public string $credentialId;
    public string $userHandle;
    public int $counter = 0;

    public function __construct(public string $rpId, public string $type = 'ec')
    {
        $this->key = $type === 'ec'
            ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->credentialId = random_bytes(32);
        $this->userHandle = random_bytes(16);
    }

    private function cose(): string
    {
        $d = openssl_pkey_get_details($this->key);
        if ($this->type === 'ec') {
            $pad = fn (string $b) => str_pad($b, 32, "\0", STR_PAD_LEFT);
            return cbor_encode(new CborMap([[1, 2], [3, -7], [-1, 1], [-2, new Bytes($pad($d['ec']['x']))], [-3, new Bytes($pad($d['ec']['y']))]]));
        }
        return cbor_encode(new CborMap([[1, 3], [3, -257], [-1, new Bytes($d['rsa']['n'])], [-2, new Bytes($d['rsa']['e'])]]));
    }

    /** @param int $flags 0x45 = user present + user verified + attested credential data */
    public function create(string $challenge, string $origin, int $flags = 0x45): array
    {
        $clientData = json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false]);
        $authData = hash('sha256', $this->rpId, true) . chr($flags) . pack('N', $this->counter)
            . str_repeat("\0", 16) . pack('n', strlen($this->credentialId)) . $this->credentialId . $this->cose();
        $attestation = cbor_encode(new CborMap([['fmt', 'none'], ['attStmt', new CborMap([])], ['authData', new Bytes($authData)]]));
        $id = base64url_encode($this->credentialId);
        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => [
            'clientDataJSON' => base64url_encode($clientData),
            'attestationObject' => base64url_encode($attestation),
            'transports' => ['internal'],
        ]];
    }

    /** @param int $flags 0x05 = user present + user verified */
    public function get(string $challenge, string $origin, int $flags = 0x05): array
    {
        $this->counter++;
        $clientData = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false]);
        $authData = hash('sha256', $this->rpId, true) . chr($flags) . pack('N', $this->counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        $id = base64url_encode($this->credentialId);
        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => [
            'clientDataJSON' => base64url_encode($clientData),
            'authenticatorData' => base64url_encode($authData),
            'signature' => base64url_encode($signature),
            'userHandle' => base64url_encode($this->userHandle),
        ]];
    }
}

// ---------------------------------------------------------------- HTTP helpers

function start_server(): array
{
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $root = dirname(__DIR__) . '/public';
    $env = array_merge(getenv(), ['DB_NAME' => getenv('DB_NAME')]);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, "$root/index.php"], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $env);
    for ($i = 0; $i < 50; $i++) {
        if ($c = @fsockopen('127.0.0.1', $port)) {
            fclose($c);
            break;
        }
        usleep(100000);
    }
    return ['proc' => $proc, 'url' => "http://127.0.0.1:$port"];
}

function free_port(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    return $port;
}

/** Starts tests/fake-smtp.php in the background. */
function start_fake_smtp(string $outFile, string $mechanisms): array
{
    $port = free_port();
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open([PHP_BINARY, __DIR__ . '/fake-smtp.php', (string) $port, $outFile, $mechanisms], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        if ($c = @fsockopen('127.0.0.1', $port)) {
            fclose($c); // the probe connection is accepted and closed by the server
            break;
        }
        usleep(100000);
    }
    return ['proc' => $proc, 'port' => $port];
}

/** Starts scripts/fake-zk-device.php (a ZKTeco terminal on port 4370 protocol) with the given memory. */
function start_fake_zk(string $stateFile, array $state): array
{
    file_put_contents($stateFile, json_encode($state));
    $port = free_port();
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/scripts/fake-zk-device.php', "--port=$port", "--state=$stateFile"], [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        try {
            (new App\Services\ZkClient('127.0.0.1', $port, (int) ($state['comm_key'] ?? 0), 'udp', 0.2))->connect()->disconnect();
            break;
        } catch (RuntimeException) {
            usleep(100000);
        }
    }
    return ['proc' => $proc, 'port' => $port, 'state' => $stateFile];
}

/** Reads / changes the fake terminal's memory (it re-reads the file before every command). */
function fake_zk_state(array $fake, ?callable $change = null): array
{
    $lock = fopen($fake['state'] . '.lock', 'c');   // the fake terminal holds it while it answers
    flock($lock, LOCK_EX);
    $s = json_decode((string) file_get_contents($fake['state']), true);
    if ($change) {
        $s = $change($s);
        file_put_contents($fake['state'], json_encode($s));
    }
    fclose($lock);
    return $s;
}

function stop_server(array $server): void
{
    proc_terminate($server['proc']);
    proc_close($server['proc']);
}

/** @return array{0:int,1:string,2:list<string>} */
function http(string $method, string $url, string $body = '', string $type = 'text/plain', array $headers = []): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'content' => $body, 'header' => "Content-Type: $type\r\n" . implode('', array_map(static fn ($h) => "$h\r\n", $headers)),
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
    ]]);
    $res = file_get_contents($url, false, $ctx);
    $headers = $http_response_header ?? [];
    preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), (string) $res, $headers];
}

/** Signs in through the login form and returns the session cookie header. */
function web_login(string $base, string $username, string $password): string
{
    $cookie = static function (array $headers, string $current): string {
        foreach ($headers as $h) {
            if (preg_match('/^Set-Cookie:\s*(sama_hr=[^;]+)/i', $h, $m)) {
                $current = 'Cookie: ' . $m[1];
            }
        }
        return $current;
    };
    [, $page, $headers] = http('GET', "$base/login");
    $jar = $cookie($headers, '');
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    [, , $headers] = http('POST', "$base/login", http_build_query(['_csrf' => $m[1] ?? '', 'username' => $username, 'password' => $password]), 'application/x-www-form-urlencoded', [$jar]);
    return $cookie($headers, $jar);
}

/** The values a browser would send back for a form (selected options, checked boxes), by the form's action. */
function form_fields(string $html, string $action): array
{
    $doc = new DOMDocument();
    @$doc->loadHTML($html);
    $xp = new DOMXPath($doc);
    $fields = [];
    foreach ($xp->query("//form[@action=\"$action\"]//input | //form[@action=\"$action\"]//select | //form[@action=\"$action\"]//textarea") as $el) {
        $name = $el->getAttribute('name');
        $type = $el->getAttribute('type');
        if ($name === '' || (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked'))) {
            continue;
        }
        if ($el->nodeName === 'select') {
            $sel = $xp->query('.//option[@selected]', $el)->item(0) ?? $xp->query('.//option', $el)->item(0);
            $fields[$name] = $sel ? $sel->getAttribute('value') : '';
        } else {
            $fields[$name] = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
        }
    }
    return $fields;
}
