<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Talks to ZKTeco terminals over their built-in "standalone SDK" protocol (UDP or TCP, port 4370).
 * This is the protocol the ZKTeco desktop software uses, so it works on terminals that have no
 * ADMS / Cloud server option (older TX628, K14, F18, iClock …): the server connects to the
 * terminal's IP address and downloads punches / uploads users.
 *
 * No database or framework code in here, so scripts/zk-bridge.php can use this file on its own.
 * Packet format follows zkemsdk / pyzk.
 */
final class ZkClient
{
    public const CMD_REG_EVENT = 500;   // sent to ask for live events; also the code of every event the terminal then sends
    public const CMD_CONNECT = 1000;
    public const CMD_EXIT = 1001;
    public const CMD_ENABLEDEVICE = 1002;
    public const CMD_DISABLEDEVICE = 1003;
    public const CMD_RESTART = 1004;
    public const CMD_REFRESHDATA = 1013;
    public const CMD_GET_VERSION = 1100;
    public const CMD_AUTH = 1102;
    public const CMD_PREPARE_DATA = 1500;
    public const CMD_DATA = 1501;
    public const CMD_FREE_DATA = 1502;
    public const CMD_READ_BUFFER = 1503;
    public const CMD_READ_CHUNK = 1504;
    public const CMD_USER_WRQ = 8;
    public const CMD_USERTEMP_RRQ = 9;
    public const CMD_OPTIONS_RRQ = 11;
    public const CMD_ATTLOG_RRQ = 13;
    public const CMD_CLEAR_ATTLOG = 15;
    public const CMD_DELETE_USER = 18;
    public const CMD_GET_FREE_SIZES = 50;
    public const CMD_GET_TIME = 201;
    public const CMD_SET_TIME = 202;

    public const ACK_OK = 2000;
    public const ACK_ERROR = 2001;
    public const ACK_UNAUTH = 2005;

    public const EF_ATTLOG = 1;         // live event: somebody punched
    public const FCT_USER = 5;
    /** Every message over TCP starts with these four bytes, then its length. The terminal hangs up on anything else. */
    private const TCP_START = "\x50\x50\x82\x7d";

    public const REFUSED = 1;   // exception code: the terminal answered "no" (the connection itself is fine)
    public const BUSY = 2;      // exception code: TCP connection accepted, then closed unanswered (another program is connected)
    public const USHRT_MAX = 65535;

    /** @var resource|null */
    private $sock = null;
    private string $transport = '';
    private int $session = 0;
    private int $reply = self::USHRT_MAX - 1;
    private ?array $sizes = null;
    private ?array $users = null;
    private int $userSize = 0;
    private bool $dirty = false;   // users changed: the terminal needs CMD_REFRESHDATA
    private int $block = 0;        // bytes asked for per block of a table: smaller after a block got lost on the way
    private int $packets = 0;      // packets received so far (tells a block that came incomplete from one that got no answer)
    private ?int $announced = null; // bytes the terminal said the answer has (PREPARE_DATA), null = one DATA packet
    private ?int $asked = null;    // number of the question waiting for its answer
    /** @var list<int> numbers of the questions before it */
    private array $earlier = [];
    private int $numbered = 0;     // answers that carried the number of their question (terminals that do not are left alone)
    private ?int $counted = null;
    private string $sizesRaw = '';
    /** @var array{total:int, header:int, size:int, count:int, data:?string, uids:array<int, string>}|null the open punch table */
    private ?array $table = null;
    private bool $watch = false;     // live punches are wanted: asked for again on every new session
    private bool $watching = false;  // the terminal agreed to send them on this session
    /** @var (\Closure(array{pin:string, time:string, state:int, verify:int} $punch, string $raw): void)|null */
    private ?\Closure $onPunch = null;
    private string $first = 'tcp';   // tried first when the protocol is automatic
    /** Called about once a second while something is read, with the seconds this answer has been waited for. @var (\Closure(float): void)|null */
    public ?\Closure $beat = null;
    /** Seconds until a block of a prepared table must have started; one that takes longer is not coming. */
    public float $blockWait = 15.0;
    /** @var (\Closure(string $line): void)|null */
    private ?\Closure $log = null;

    public function __construct(
        private string $host,
        private int $port = 4370,
        private int $commKey = 0,
        private string $mode = 'auto',     // auto | tcp | udp
        private float $timeout = 5.0,
        private float $dataTimeout = 60.0, // a terminal with many punches can take this long to prepare the table
    ) {
        $this->dataTimeout = max($this->timeout, $this->dataTimeout);
    }

    public function transport(): string
    {
        return $this->transport;
    }

    /** With the automatic protocol, tries this one first: the one that worked last time saves seconds on every connection. */
    public function prefer(string $transport): self
    {
        $this->first = $transport === 'udp' ? 'udp' : 'tcp';
        return $this;
    }

    /** Reports every step and packet (scripts/zk-test.php uses it to show what the terminal answers). */
    public function onLog(\Closure $log): self
    {
        $this->log = $log;
        return $this;
    }

    private function log(string $line): void
    {
        if ($this->log) {
            ($this->log)($line);
        }
    }

    // ------------------------------------------------------------------ connection

    public function connect(): self
    {
        $errors = [];
        foreach ($this->mode === 'auto' ? ($this->first === 'udp' ? ['udp', 'tcp'] : ['tcp', 'udp']) : [$this->mode] as $t) {
            try {
                return $this->login($t);
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'Comm Key')) {
                    throw $e;  // the terminal answered: trying the other transport will not help
                }
                $errors[] = strtoupper($t) . ': ' . $e->getMessage();
            }
        }
        throw new \RuntimeException(implode(' / ', $errors));
    }

    /**
     * Starts a new session over the transport that worked, after a step stopped half way
     * (the old session may still be sending the rest of a table).
     */
    public function reconnect(): self
    {
        $t = $this->transport ?: ($this->mode === 'udp' ? 'udp' : 'tcp');
        if ($this->sock) {
            try {
                $this->send(self::CMD_EXIT, '');   // ends the old session on the terminal; no need to wait for its answer
            } catch (\RuntimeException) {
            }
        }
        $this->close();
        $this->log('-- connecting again');
        self::await(null, 0.5);
        $this->login($t);
        if ($this->watch) {
            $this->watch();
        }
        return $this;
    }

    private function login(string $t): self
    {
        for ($try = 0; ; $try++) {
            try {
                $this->open($t);
                $this->handshake();
                return $this;
            } catch (\RuntimeException $e) {
                $this->close();
                if ($e->getCode() === self::BUSY && $try === 0 && !str_contains($e->getMessage(), 'Comm Key')) {
                    self::await(null, 2);   // busy with another program: it may be done in a moment
                    continue;
                }
                throw $e;
            }
        }
    }

    public function disconnect(): void
    {
        if ($this->sock) {
            try {
                $this->refresh();
                $this->command(self::CMD_EXIT);
            } catch (\RuntimeException) {
            }
        }
        $this->close();
    }

    private function open(string $t): void
    {
        $this->transport = $t;
        $this->log(strtoupper($t) . " connect {$this->host}:{$this->port}");
        [$sock, $errstr] = $this->dial($t . '://' . $this->host . ':' . $this->port, $t === 'tcp' && \Fiber::getCurrent() !== null);
        if (!$sock) {
            $this->log("  failed: $errstr");
            throw new \RuntimeException(stripos((string) $errstr, 'refused') !== false
                ? 'port closed (connection refused)'
                : 'cannot reach the address (' . ($errstr ?: 'no connection') . ')');
        }
        $this->sock = $sock;
        [$this->asked, $this->earlier, $this->numbered, $this->counted] = [null, [], 0, null];
        if ($t === 'udp' && function_exists('socket_import_stream')) {
            // A table arrives as a burst of UDP packets; Windows' default receive buffer is small.
            $raw = @socket_import_stream($sock);
            if ($raw) {
                @socket_set_option($raw, SOL_SOCKET, SO_RCVBUF, 1 << 20);
            }
        }
    }

    /**
     * @param bool $together other terminals go on while this one is waited for (see Tasks)
     * @return array{0:resource|null, 1:string} the connection, or why there is none
     */
    private function dial(string $address, bool $together): array
    {
        $flags = STREAM_CLIENT_CONNECT | ($together ? STREAM_CLIENT_ASYNC_CONNECT : 0);
        $sock = @stream_socket_client($address, $errno, $errstr, $this->timeout, $flags);
        if (!$sock || !$together) {
            return [$sock ?: null, (string) $errstr];
        }
        if (!self::await($sock, $this->timeout, true)) {
            $errstr = 'Connection timed out';
        } elseif (stream_socket_get_name($sock, true) === false) {
            $raw = function_exists('socket_import_stream') ? @socket_import_stream($sock) : false;
            $code = $raw ? (int) @socket_get_option($raw, SOL_SOCKET, SO_ERROR) : 0;
            $errstr = $code ? socket_strerror($code) : 'Connection refused';
        } else {
            stream_set_blocking($sock, true);
            return [$sock, ''];
        }
        fclose($sock);
        return [null, $errstr];
    }

    private function close(): void
    {
        if ($this->sock) {
            @fclose($this->sock);
        }
        $this->sock = null;
        $this->watching = false;
        $this->sizes = $this->users = $this->table = null;
    }

    private function handshake(): void
    {
        $this->session = 0;
        $this->reply = self::USHRT_MAX - 1;
        try {
            [$code, , $session] = $this->command(self::CMD_CONNECT);
        } catch (\RuntimeException $e) {
            if ($this->transport !== 'tcp') {
                throw $e;
            }
            if (preg_match('/closed|lost/', $e->getMessage())) {
                throw new \RuntimeException('the terminal accepted the connection but closed it without answering', self::BUSY);
            }
            throw new \RuntimeException('connected, but the terminal did not answer within ' . round($this->timeout, 1) . ' s');
        }
        $this->session = $session;
        if ($code === self::ACK_UNAUTH) {
            try {
                [$code] = $this->command(self::CMD_AUTH, self::commKey($this->commKey, $session));
            } catch (\RuntimeException $e) {
                throw new \RuntimeException('the terminal answered and asked for its key, then went silent when it got one: ' . $e->getMessage());
            }
            if ($code === self::ACK_UNAUTH && $this->commKey === 0 && $this->answersAnyway()) {
                $code = self::ACK_OK;
            }
            if ($code === self::ACK_UNAUTH) {
                try {
                    $this->command(self::CMD_EXIT);   // end the session at once so the terminal is free again
                } catch (\RuntimeException) {
                }
                // The terminal has a Comm Key and this one is not it (Menu → Comm. → PC Connection → Comm Key).
                throw new \RuntimeException('wrong Comm Key: the terminal refused Comm Key ' . $this->commKey);
            }
        }
        if ($code !== self::ACK_OK) {
            throw new \RuntimeException('the terminal refused the connection (code ' . $code . ')');
        }
    }

    /**
     * Some firmware says "unauthorised" to the connection and to key 0 although no Comm Key is set, and then works
     * normally. One harmless question (its firmware version) tells: a terminal that has a key refuses that too.
     */
    private function answersAnyway(): bool
    {
        $this->log('  key 0 refused: asking for the firmware version to see whether the terminal really has a key');
        try {
            [$code] = $this->command(self::CMD_GET_VERSION);
        } catch (\RuntimeException) {
            return false;
        }
        return $code === self::ACK_OK;
    }

    /**
     * Waits until the socket has something to read (or, with $write, can be written to). False: nothing in time.
     * In a task of App\Core\Tasks the other terminals go on meanwhile.
     * @param resource|null $sock null: only waits
     */
    public static function await($sock, float $seconds, bool $write = false): bool
    {
        $seconds = max(0.0, $seconds);
        if (\Fiber::getCurrent() !== null) {
            return (bool) \Fiber::suspend([$sock, microtime(true) + $seconds, $write]);
        }
        if ($sock === null) {
            usleep((int) ($seconds * 1e6));
            return false;
        }
        $r = $write ? [] : [$sock];
        $w = $e = $write ? [$sock] : [];
        return (bool) @stream_select($r, $w, $e, (int) $seconds, (int) (($seconds - (int) $seconds) * 1e6));
    }

    // ------------------------------------------------------------------ live punches

    /**
     * Asks the terminal to send every punch the moment it happens, for as long as this session lasts. $save gets each
     * one, also those that arrive while something else is being read. False: this firmware cannot do it.
     * @param (\Closure(array{pin:string, time:string, state:int, verify:int} $punch, string $raw): void)|null $save
     */
    public function watch(?\Closure $save = null): bool
    {
        $this->onPunch = $save ?? $this->onPunch;
        $this->watch = true;
        return $this->watching = $this->command(self::CMD_REG_EVENT, pack('V', self::EF_ATTLOG))[0] === self::ACK_OK;
    }

    public function watching(): bool
    {
        return $this->watching;
    }

    /** @return resource|null for stream_select(): readable when the terminal sent something */
    public function socket()
    {
        return $this->sock;
    }

    /** Takes what the terminal has sent by itself so far, waiting up to $seconds for the first of it. Returns the number of punches. */
    public function listen(float $seconds = 0.0): int
    {
        for ($n = 0; $this->sock && self::await($this->sock, $seconds); $seconds = 0.0) {
            $packet = $this->packet($this->timeout);
            if (unpack('v', $packet)[1] === self::CMD_REG_EVENT) {
                $n += $this->event($packet) ? 1 : 0;
            }   // anything else is a late answer to a question nobody waits for any more
        }
        return $n;
    }

    /** Something the terminal sent by itself: confirmed (it sends it again otherwise) and, when it is a punch, passed on. */
    private function event(string $packet): bool
    {
        $data = substr($packet, 8);
        $this->log('  < event  ' . bin2hex(substr($packet, 0, 64)));
        $ack = pack('v4', self::ACK_OK, self::checksum(pack('v4', self::ACK_OK, 0, $this->session, self::USHRT_MAX - 1)), $this->session, 0);
        @fwrite($this->sock, $this->transport === 'tcp' ? self::frame($ack) : $ack);
        $punch = self::eventPunch($data);
        if ($punch !== null && $this->onPunch) {
            ($this->onPunch)($punch, bin2hex($data));
        }
        return $punch !== null;
    }

    /**
     * The punch in a live event: the number (text of 24 bytes, or a number of 4 or 2 bytes on older firmware), how the
     * person was recognised, the key pressed, then year, month, day, hour, minute and second, one byte each.
     * @return array{pin:string, time:string, state:int, verify:int}|null null: not a punch
     */
    public static function eventPunch(string $data): ?array
    {
        $n = strlen($data);
        foreach ($n >= 32 ? [24] : ($n === 14 ? [2, 4] : [4, 2]) as $id) {
            if ($n < $id + 8) {
                continue;
            }
            $b = array_values(unpack('C8', substr($data, $id, 8)));
            $pin = $id === 24 ? trim(self::cstr(substr($data, 0, 24))) : (string) unpack($id === 4 ? 'V' : 'v', $data)[1];
            if ($pin !== '' && $pin !== '0' && $b[2] >= 1 && $b[2] < 100 && checkdate($b[3], $b[4], 2000 + $b[2]) && $b[5] < 24 && $b[6] < 60 && $b[7] < 60) {
                return ['pin' => $pin, 'time' => sprintf('20%02d-%02d-%02d %02d:%02d:%02d', ...array_slice($b, 2)), 'state' => $b[1], 'verify' => $b[0]];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ device info

    /** Firmware, serial number, name, user / fingerprint / punch counts and the terminal clock. */
    public function info(): array
    {
        $sizes = $this->sizes(true);
        $info = ['serial' => $this->option('~SerialNumber'), 'firmware' => '', 'name' => '', 'platform' => '', 'time' => null];
        try {
            $info['firmware'] = $this->firmware();
            $info['name'] = $this->option('~DeviceName');
            $info['platform'] = $this->option('~Platform');
            $info['time'] = $this->getTime();
        } catch (\RuntimeException $e) {
            // Some terminals ignore optional queries. Discard any delayed reply and
            // require a working new session before proceeding with attendance.
            $this->log('Optional details unavailable: ' . $e->getMessage());
            $sizes = $this->reconnect()->sizes(true);
            $info['partial'] = true;
        }
        return $info + ['users' => $sizes['users'], 'fingers' => $sizes['fingers'], 'records' => $sizes['records']];
    }

    public function firmware(): string
    {
        [$code, $data] = $this->command(self::CMD_GET_VERSION);
        return $code === self::ACK_OK ? trim(explode("\0", $data)[0]) : '';
    }

    public function option(string $name): string
    {
        [$code, $data] = $this->command(self::CMD_OPTIONS_RRQ, $name . "\0");
        if ($code !== self::ACK_OK) {
            return '';
        }
        $value = explode("\0", $data)[0];
        $eq = strpos($value, '=');
        return trim($eq === false ? $value : substr($value, $eq + 1));
    }

    /** @return array{users:int, fingers:int, records:int, users_cap:int, rec_cap:int} */
    public function sizes(bool $fresh = false): array
    {
        if ($this->sizes !== null && !$fresh) {
            return $this->sizes;
        }
        [$code, $data] = $this->command(self::CMD_GET_FREE_SIZES);
        $s = ['users' => 0, 'fingers' => 0, 'records' => 0, 'users_cap' => 0, 'rec_cap' => 0];
        if ($code === self::ACK_OK && strlen($data) >= 80) {
            $f = array_values(unpack('l20', substr($data, 0, 80)));
            $s = ['users' => $f[4], 'fingers' => $f[6], 'records' => $f[8], 'users_cap' => $f[15], 'rec_cap' => $f[16]];
        }
        $this->sizesRaw = $code . ':' . bin2hex(substr($data, 0, 80));
        return $this->sizes = $s;
    }

    public function getTime(): ?string
    {
        [$code, $data] = $this->command(self::CMD_GET_TIME);
        return $code === self::ACK_OK && strlen($data) >= 4 ? self::decodeTime(unpack('V', $data)[1]) : null;
    }

    public function setTime(string $datetime): bool
    {
        return $this->command(self::CMD_SET_TIME, pack('V', self::encodeTime($datetime)))[0] === self::ACK_OK;
    }

    /** Makes the terminal reload its user table after changes (done once, not after every user). */
    public function refresh(): void
    {
        if ($this->dirty) {
            $this->command(self::CMD_REFRESHDATA);
            $this->dirty = false;
        }
    }

    public function restart(): bool
    {
        $this->refresh();
        $ok = $this->command(self::CMD_RESTART)[0] === self::ACK_OK;
        $this->close();
        return $ok;
    }

    public function clearAttendance(): bool
    {
        $ok = $this->command(self::CMD_CLEAR_ATTLOG)[0] === self::ACK_OK;
        $this->sizes = null;
        return $ok;
    }

    // ------------------------------------------------------------------ users

    /** @return list<array{uid:int, user_id:string, name:string, privilege:int, password:string, card:int, group:string}> */
    public function users(bool $fresh = false): array
    {
        if ($this->users !== null && !$fresh) {
            return $this->users;
        }
        $this->refresh();
        $sizes = $this->sizes($fresh);
        if ($sizes['users'] === 0 && $sizes['records'] === 0) {
            return $this->users = [];
        }
        // Some terminals report 0 people although people punch on them: with punches, the list itself is asked for.
        $data = self::stripSize($this->readData(self::CMD_USERTEMP_RRQ, self::FCT_USER, chr(self::FCT_USER)));
        if ($data === '') {
            return $this->users = [];
        }
        $this->userSize = self::userRecordSize($data, $sizes['users']);
        return $this->users = self::parseUsers($data, $this->userSize);
    }

    /** Bytes per person: from the count when it fits, else the size that gives sensible people. */
    public static function userRecordSize(string $data, int $count = 0): int
    {
        $size = $count > 0 ? intdiv(strlen($data), $count) : 0;
        if (in_array($size, [28, 72], true)) {
            return $size;
        }
        $fits = array_values(array_filter([72, 28], static fn ($n) => strlen($data) % $n === 0)) ?: [72, 28];
        $score = static function (int $size) use ($data): float {
            $rows = self::parseUsers(substr($data, 0, $size * 50), $size);
            $good = count(array_filter($rows, static fn ($u) => $u['uid'] > 0 && $u['privilege'] <= 15 && preg_match('/^[A-Za-z0-9]{1,24}$/', $u['user_id'])));
            return $rows ? $good / count($rows) : 0.0;
        };
        return count($fits) === 1 || $score($fits[0]) >= $score($fits[1]) ? $fits[0] : $fits[1];
    }

    /**
     * People as the terminal stores them (28 or 72 bytes each); also the user.dat file a terminal writes to a USB drive.
     * @return list<array{uid:int, user_id:string, name:string, privilege:int, password:string, card:int, group:string}>
     */
    public static function parseUsers(string $data, int $size): array
    {
        $out = [];
        foreach ($data === '' ? [] : str_split($data, $size) as $rec) {
            if (strlen($rec) < $size) {
                break;
            }
            if ($size === 28) {
                $u = unpack('vuid/Cpriv/a5pass/a8name/Vcard/x/Cgroup/vtz/Vuser_id', $rec);
                $userId = (string) $u['user_id'];
                $group = (string) $u['group'];
            } else {
                $u = unpack('vuid/Cpriv/a8pass/a24name/Vcard/x/a7group/x/a24user_id', $rec);
                $userId = self::cstr($u['user_id']);
                $group = self::cstr($u['group']);
            }
            $out[] = [
                'uid' => $u['uid'], 'user_id' => $userId, 'name' => trim(self::cstr($u['name'])),
                'privilege' => $u['priv'], 'password' => self::cstr($u['pass']), 'card' => $u['card'], 'group' => $group,
            ];
        }
        return $out;
    }

    /** Adds or updates a user, keyed by the user ID / PIN typed on the terminal. */
    public function setUser(string $userId, string $name, string $card = '', int $privilege = 0): void
    {
        $userId = trim($userId);
        $existing = null;
        $maxUid = 0;
        foreach ($this->users() as $u) {
            $maxUid = max($maxUid, $u['uid']);
            if ($u['user_id'] === $userId) {
                $existing = $u;
            }
        }
        if ($maxUid === 0 && $this->sizes()['records'] > 0) {
            // People punched on it, so it has people: writing "the first person" would replace a real one.
            throw new \RuntimeException('the terminal has punches but did not send its list of people: nobody is written to it', self::REFUSED);
        }
        $uid = $existing['uid'] ?? $maxUid + 1;
        if ($uid > self::USHRT_MAX - 1) {
            throw new \RuntimeException('the terminal is full', self::REFUSED);
        }
        $size = $this->userSize ?: ($this->transport === 'tcp' ? 72 : 28);
        $password = (string) ($existing['password'] ?? '');
        $priv = $existing ? $existing['privilege'] : $privilege;   // never demote a terminal admin
        $card = ctype_digit($card) ? (int) $card : (int) ($existing['card'] ?? 0);
        if ($size === 28) {
            if (!ctype_digit($userId) || (int) $userId > 0xFFFFFFFF) {
                throw new \RuntimeException('this terminal only accepts numeric PINs: ' . $userId, self::REFUSED);
            }
            $packet = pack('vCa5a8VxCvV', $uid, $priv, $password, self::cut($name, 8), $card, (int) ($existing['group'] ?? 1) ?: 1, 0, (int) $userId);
        } else {
            $packet = pack('vCa8a24a4xa7xa24', $uid, $priv, $password, self::cut($name, 24), pack('V', $card), (string) ($existing['group'] ?? '1') ?: '1', $userId);
        }
        [$code] = $this->command(self::CMD_USER_WRQ, $packet);
        if ($code !== self::ACK_OK) {
            throw new \RuntimeException('the terminal did not accept user ' . $userId, self::REFUSED);
        }
        $this->dirty = true;
        $this->userSize = $size;
        // Keep the cached list current instead of re-reading the whole table after every user.
        $row = ['uid' => $uid, 'user_id' => $userId, 'name' => self::cut($name, $size === 28 ? 8 : 24), 'privilege' => $priv,
                'password' => $password, 'card' => $card, 'group' => (string) ($existing['group'] ?? '1')];
        $this->users = array_values(array_filter($this->users ?? [], static fn ($u) => $u['uid'] !== $uid));
        $this->users[] = $row;
        $this->sizes = null;
    }

    /** Deletes a user (and its fingerprints) by user ID / PIN. Returns false when it is not on the terminal. */
    public function deleteUser(string $userId): bool
    {
        foreach ($this->users() as $u) {
            if ($u['user_id'] === trim($userId)) {
                [$code] = $this->command(self::CMD_DELETE_USER, pack('v', $u['uid']));
                if ($code !== self::ACK_OK) {
                    throw new \RuntimeException('the terminal did not delete user ' . $userId, self::REFUSED);
                }
                $this->dirty = true;
                $this->users = array_values(array_filter($this->users ?? [], static fn ($x) => $x['uid'] !== $u['uid']));
                $this->sizes = null;
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ punches

    /**
     * All punches stored on the terminal.
     * @return list<array{pin:string, time:string, state:int, verify:int}>
     *         state = key pressed (0 check-in, 1 check-out, 2 break-out, 3 break-in, 4 OT-in, 5 OT-out),
     *         verify = how the person was identified (1 fingerprint, 15 face, 0/3 password, 2/4 card …)
     */
    public function attendance(): array
    {
        $rows = [];
        $this->punches(0, null, static function (array $batch) use (&$rows): void {
            array_push($rows, ...$batch);
        });
        return $rows;
    }

    /**
     * Reads the punches from record number $from on. A terminal adds new punches after the old ones, which stay where
     * they are, so a download only needs the records after the last one it read. $mark is that record as it was read
     * (hex): when it is not there any more (the log was cleared, or its oldest punches deleted), every punch is read again.
     * $save gets the punches block by block — fn(list<punch> $rows, int $next, ?string $mark) — so a download that stops
     * half way keeps what it got, and the next one starts where it stopped.
     * @return int how many punches the terminal holds
     */
    public function punches(int $from, ?string $mark, \Closure $save): int
    {
        $count = $this->sizes(true)['records'];
        if ($count === 0) {
            $save([], 0, null);
            return 0;
        }
        if ($from > $count || !self::isMark($mark)) {
            [$from, $mark] = [0, null];   // a cleared log, or nothing read yet
        }
        if ($from === $count && $from > 0) {
            $this->log("  no new punches ($count on the terminal, all read before)");
            return $count;
        }
        $n = $this->openPunches($mark);
        if ($from > 0 && ($from > $n || $this->punchHex($from - 1) !== $mark)) {
            $this->log('  the punches read before are not on the terminal any more: reading all of them again');
            $from = 0;
        }
        $next = $this->readPunches($from, $n, $save);
        $this->closePunches();
        return max($count, $next);
    }

    private static function isMark(?string $mark): bool
    {
        return $mark !== null && in_array(strlen($mark), [16, 32, 80], true);
    }

    /**
     * Prepares the punch table, so punches can be read by their number: readPunches(), punchHex(), findPunch(), firstSince().
     * @param string|null $mark a punch read before (hex): gives the format without asking for a sample
     * @return int how many punches the table holds
     */
    public function openPunches(?string $mark = null): int
    {
        $count = $this->sizes()['records'];
        $byUid = [];
        for ($pass = 1; ; $pass++) {
            [$total, $data] = $this->openTable(self::CMD_ATTLOG_RRQ);
            if ($total === null) {   // the terminal sent the whole table at once
                $data = self::stripSize($data);
                $t = ['total' => strlen($data), 'header' => 0, 'data' => $data];
                $bytes = strlen($data);
            } else {                 // the table starts with its length (4 bytes), then one record after the other
                $t = ['total' => $total, 'header' => 4, 'data' => null];
                $bytes = $total - 4;
            }
            $exact = $count > 0 && $bytes % $count === 0 && in_array(intdiv($bytes, $count), [8, 16, 40], true);
            if (self::isMark($mark) && $bytes % intdiv(strlen($mark), 2) === 0) {
                $t['size'] = intdiv(strlen($mark), 2);
            } elseif ($exact || $bytes < 24) {
                $t['size'] = self::recordSize($bytes, $count);
            } else {
                // The size does not follow from the count: look at the first punches and take the format that makes sense.
                $sample = $t['data'] !== null ? substr($t['data'], 0, 1004) : $this->readBlocks(0, min($total, 1004));
                [$t['size'], $t['header']] = self::layout($sample, $t['header'] === 4, self::recordSize($bytes, $count));
            }
            $t['count'] = max(0, intdiv($t['total'] - $t['header'], $t['size']));
            if ($t['size'] === 8 && $pass === 1) {   // the oldest format stores internal numbers: read the people first
                if ($t['data'] === null) {
                    $this->command(self::CMD_FREE_DATA);
                }
                $byUid = $this->uidMap();
                if ($t['data'] === null) {
                    continue;
                }
            }
            break;
        }
        $this->table = $t + ['uids' => $byUid];
        return $t['count'];
    }

    public function closePunches(): void
    {
        if ($this->table !== null && $this->table['data'] === null) {
            $this->command(self::CMD_FREE_DATA);
        }
        $this->table = null;
    }

    /** Punches that fit in one block, at the block size that gets through right now. */
    public function punchesPerBlock(): int
    {
        return max(1, intdiv($this->block > 0 ? min($this->block, $this->maxBlock()) : $this->maxBlock(), $this->table['size']));
    }

    /**
     * Reads the punches numbered $from up to (not including) $to of the open table; $save as in punches().
     * @return int the number after the last punch read
     */
    public function readPunches(int $from, int $to, \Closure $save): int
    {
        ['size' => $size, 'header' => $header, 'uids' => $byUid] = $this->table;
        $this->log(sprintf('  reading punches %d to %d (%d bytes each)', $from + 1, $to, $size));
        $rest = '';
        $next = $from;
        $this->tableBytes($header + $from * $size, $header + $to * $size, static function (string $bytes) use (&$rest, &$next, $size, $byUid, $save): void {
            $buf = $rest . $bytes;
            $whole = intdiv(strlen($buf), $size) * $size;
            $rest = (string) substr($buf, $whole);
            if ($whole === 0) {
                return;
            }
            $rows = [];
            foreach (str_split(substr($buf, 0, $whole), $size) as $rec) {
                if ($r = self::record($rec, $size, $byUid)) {
                    $rows[] = $r;
                }
            }
            $next += intdiv($whole, $size);
            $save($rows, $next, bin2hex($rec));
        });
        return $next;
    }

    /** The punch with this number as the terminal stores it (hex); '' when there is none. */
    public function punchHex(int $i): string
    {
        ['size' => $size, 'header' => $header, 'count' => $count] = $this->table;
        return $i < 0 || $i >= $count ? '' : bin2hex($this->tableBytes($header + $i * $size, $header + ($i + 1) * $size));
    }

    /**
     * The number of the first punch at or after $time (Y-m-d H:i:s). Terminals store punches in the order they happened.
     * Looked for from the end on: it is nearly always a recent one.
     */
    public function firstSince(string $time): int
    {
        $before = fn (int $i): bool => (self::hexPunch($this->punchHex($i))['time'] ?? '') < $time;
        [$lo, $hi] = [0, $this->table['count']];
        for ($step = 256; $hi > 0; $step *= 4) {
            $i = max(0, $hi - $step);
            if ($before($i)) {
                $lo = $i + 1;
                break;
            }
            $hi = $i;
        }
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($before($mid)) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return $lo;
    }

    /** Where a punch read before is now (its number changes when the terminal deletes its oldest punches), or null. */
    public function findPunch(string $mark): ?int
    {
        $time = self::hexPunch($mark)['time'] ?? null;
        ['size' => $size, 'header' => $header, 'count' => $count] = $this->table;
        if ($time === null || strlen($mark) !== $size * 2 || $count === 0) {
            return null;
        }
        $i = $this->firstSince($time);
        $from = max(0, $i - 25);
        $to = min($count, $i + 25);
        $at = array_search($mark, array_map('bin2hex', str_split($this->tableBytes($header + $from * $size, $header + $to * $size), $size)), true);
        return $at === false ? null : $from + $at;
    }

    /** @return array{pin:string, time:string, state:int, verify:int}|null a punch from punchHex() */
    public static function hexPunch(string $hex): ?array
    {
        return self::isMark($hex) ? self::record((string) hex2bin($hex), intdiv(strlen($hex), 2), []) : null;
    }

    /** What the terminal says about its memory, for whoever supports the system (no names or passwords). */
    public function describe(): string
    {
        $t = $this->table;
        return 'sizes ' . $this->sizesRaw . ($t === null ? '' : sprintf("\npunch table %d bytes, %d each, header %d, %d punches%s",
            $t['total'], $t['size'], $t['header'], $t['count'], $t['data'] !== null ? ', sent at once' : ''));
    }

    /** Bytes $start … $end of the open punch table. */
    private function tableBytes(int $start, int $end, ?\Closure $each = null): string
    {
        $data = $this->table['data'];
        if ($data === null) {
            return $this->readBlocks($start, $end, $each);
        }
        $bytes = (string) substr($data, $start, max(0, $end - $start));
        if ($each) {
            $each($bytes);
        }
        return $bytes;
    }

    /**
     * The format whose punches make sense: times from 2005 to tomorrow.
     * @return array{0:int, 1:int} [bytes per punch, bytes before the first one]
     */
    private static function layout(string $sample, bool $header, int $guess): array
    {
        $best = [0.0, $guess, $header ? 4 : 0];
        $max = date('Y-m-d H:i:s', time() + 2 * 86400);
        foreach (array_unique([$guess, 40, 16, 8]) as $size) {
            foreach ($header ? [4, 0] : [0] as $skip) {
                $recs = array_filter(str_split((string) substr($sample, $skip), $size), static fn ($r) => strlen($r) === $size);
                $good = 0;
                foreach ($recs as $r) {
                    $time = self::record($r, $size, [])['time'] ?? '';
                    $good += $time >= '2005-01-01' && $time <= $max ? 1 : 0;
                }
                if ($recs && $good / count($recs) > $best[0] + 0.05) {
                    $best = [$good / count($recs), $size, $skip];
                }
            }
        }
        if ($best[0] < 0.5) {
            throw new \RuntimeException('the punches on this terminal are in a format this system does not know: ' . bin2hex(substr($sample, 0, 64)));
        }
        return [$best[1], $best[2]];
    }

    /** Bytes per punch, from the size of the table and the number of punches the terminal reported. */
    private static function recordSize(int $bytes, int $count): int
    {
        $size = $count > 0 ? intdiv($bytes, $count) : 0;
        if (in_array($size, [8, 16, 40], true) && $bytes % $count === 0) {
            return $size;
        }
        return $bytes % 40 === 0 ? 40 : ($bytes % 16 === 0 ? 16 : 8);
    }

    /** @return array<int, string> internal user number → PIN (the oldest punch format stores the internal number) */
    private function uidMap(): array
    {
        $map = [];
        foreach ($this->users() as $u) {
            $map[$u['uid']] = $u['user_id'];
        }
        return $map;
    }

    /** @return array{pin:string, time:string, state:int, verify:int}|null */
    private static function record(string $rec, int $size, array $byUid): ?array
    {
        if ($size === 8) {
            $r = unpack('vuid/Cverify/Vtime/Cstate', $rec);
            $pin = $byUid[$r['uid']] ?? (string) $r['uid'];
        } elseif ($size === 16) {
            $r = unpack('Vpin/Vtime/Cverify/Cstate', $rec);
            $pin = (string) $r['pin'];
        } else {
            $r = unpack('vuid/a24pin/Cverify/Vtime/Cstate', $rec);
            $pin = self::cstr($r['pin']);
        }
        $time = self::decodeTime($r['time']);
        return $pin !== '' && $time !== null ? ['pin' => $pin, 'time' => $time, 'state' => $r['state'], 'verify' => $r['verify']] : null;
    }

    // ------------------------------------------------------------------ ADMS command bridge

    /**
     * Runs a command written in the ADMS ("iclock") syntax that the server queues for terminals,
     * so one command queue serves both kinds of terminal. Returns the ADMS return code
     * (0 = done, negative = failed; -1002 = not possible over this protocol).
     */
    public function runAdmsCommand(string $command): int
    {
        $pairs = static function (string $s): array {
            $out = [];
            foreach (explode("\t", $s) as $part) {
                $eq = strpos($part, '=');
                if ($eq !== false) {
                    $out[strtoupper(trim(substr($part, 0, $eq)))] = substr($part, $eq + 1);
                }
            }
            return $out;
        };
        if (str_starts_with($command, 'DATA UPDATE USERINFO ')) {
            $kv = $pairs(substr($command, 21));
            if (($kv['PIN'] ?? '') === '') {
                return -1;
            }
            $this->setUser($kv['PIN'], $kv['NAME'] ?? '', $kv['CARD'] ?? '', (int) ($kv['PRI'] ?? 0));
            return 0;
        }
        if (str_starts_with($command, 'DATA DELETE USERINFO ')) {
            $this->deleteUser($pairs(substr($command, 21))['PIN'] ?? '');
            return 0;
        }
        return match (trim($command)) {
            'CLEAR LOG' => $this->clearAttendance() ? 0 : -1,
            'REBOOT' => $this->restart() ? 0 : -1,
            'INFO', 'CHECK' => 0,
            default => -1002,
        };
    }

    // ------------------------------------------------------------------ packets

    /** @return array{0:int, 1:string, 2:int} [reply code, data, session id] */
    private function command(int $cmd, string $data = '', ?float $wait = null): array
    {
        $this->send($cmd, $data);
        [$code, $session, $reply, $body] = $this->receive($wait);
        $this->reply = $reply;
        return [$code, $body, $session];
    }

    private function send(int $cmd, string $data): void
    {
        if (!$this->sock) {
            throw new \RuntimeException('not connected');
        }
        $checksum = self::checksum(pack('v4', $cmd, 0, $this->session, $this->reply) . $data);
        if ($this->asked !== null) {
            $this->earlier = array_slice([...$this->earlier, $this->asked], -50);
        }
        $this->reply = ($this->reply + 1) % self::USHRT_MAX;
        $this->asked = $this->reply;
        $packet = pack('v4', $cmd, $checksum, $this->session, $this->reply) . $data;
        if ($this->transport === 'tcp') {
            $packet = self::frame($packet);
        }
        $this->log(sprintf('  > cmd %d  %s', $cmd, bin2hex(substr($packet, 0, 64))));
        if (@fwrite($this->sock, $packet) !== strlen($packet)) {
            throw new \RuntimeException('connection lost');
        }
    }

    /**
     * @param float|null $wait how long to wait for the packet (longer while the terminal prepares a table)
     * @return array{0:int, 1:int, 2:int, 3:string} [code, session, reply id, data]
     */
    private function receive(?float $wait = null): array
    {
        $wait ??= $this->timeout;
        $until = microtime(true) + $wait;
        while (true) {
            if ($this->beat) {
                ($this->beat)(0.0);
            }
            $packet = $this->packet(max(0.0, $until - microtime(true)), $wait);
            ['code' => $code, 'id' => $id] = unpack('vcode/vsum/vsession/vid', $packet);
            if ($code === self::CMD_REG_EVENT) {
                $this->event($packet);   // somebody punched while the terminal was answering
                continue;
            }
            // An answer carries the number of its question. One that comes late, after the question was asked again
            // or another one was asked, must not be taken for the answer to the new question.
            if ($this->transport === 'udp' && $this->numbered >= 3 && $id !== $this->asked && in_array($id, $this->earlier, true)) {
                $this->log("  < late answer to question $id dropped");
                continue;
            }
            break;
        }
        $this->packets++;
        $h = unpack('vcode/vsum/vsession/vreply', $packet);
        if ($h['reply'] === $this->asked && $this->asked !== $this->counted) {
            $this->counted = $this->asked;
            $this->numbered++;   // this terminal numbers its answers
        }
        $this->log(sprintf('  < reply %d  session %d  %d bytes  %s', $h['code'], $h['session'], strlen($packet), bin2hex(substr($packet, 0, 48))));
        return [$h['code'], $h['session'], $h['reply'], substr($packet, 8)];
    }

    /** The next packet from the terminal, waiting up to $left seconds for it. */
    private function packet(float $left, ?float $wait = null): string
    {
        $wait ??= $left;
        if ($this->transport === 'tcp') {
            $top = $this->readExact(8, $left, $wait);
            $length = unpack('V', $top, 4)[1];
            if (!str_starts_with($top, self::TCP_START) || $length < 8 || $length > 0x200000) {
                $this->log('  < not a ZKTeco message: ' . bin2hex($top));
                throw new \RuntimeException('not a ZKTeco terminal (bad reply)');
            }
            return $this->readExact($length, max($this->timeout, $left), $wait);
        }
        if (!$this->ready($left)) {
            $this->log('  < nothing within ' . round($wait, 1) . ' s');
            throw new \RuntimeException('no answer (timeout)');
        }
        $packet = (string) @stream_socket_recvfrom($this->sock, 65535);
        if (strlen($packet) < 8) {
            throw new \RuntimeException('no answer');
        }
        return $packet;
    }

    /** Waits until the terminal has sent something. */
    private function ready(float $seconds): bool
    {
        $start = microtime(true);
        $until = $start + max(0.0, $seconds);
        do {
            $left = max(0.0, $until - microtime(true));
            if (self::await($this->sock, $this->beat ? min(1.0, $left) : $left)) {
                return true;
            }
            if ($this->beat) {
                ($this->beat)(microtime(true) - $start);
            }
        } while (microtime(true) < $until);
        return false;
    }

    /** $n bytes, waiting up to $left seconds for each part of them. */
    private function readExact(int $n, float $left, float $wait): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            if (!$this->ready($left)) {
                $this->log('  < nothing within ' . round($wait, 1) . ' s');
                throw new \RuntimeException('no answer (timeout)');
            }
            $chunk = @fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $this->log('  < the terminal closed the connection');
                throw new \RuntimeException('connection closed');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /** Reads a large table (users / punches): buffered read on current firmware, direct command on old firmware. */
    private function readData(int $cmd, int $fct = 0, string $legacyArg = ''): string
    {
        [$total, $data] = $this->openTable($cmd, $fct, $legacyArg);
        if ($total === null) {
            return $data;
        }
        $out = $this->readBlocks(0, $total);
        $this->command(self::CMD_FREE_DATA);
        return $out;
    }

    /**
     * Asks the terminal for a table. Returns [its size, ''] when it is to be read block by block (then CMD_FREE_DATA
     * when done), or [null, the table] when the terminal sent all of it at once.
     * @return array{0:?int, 1:string}
     */
    private function openTable(int $cmd, int $fct = 0, string $legacyArg = ''): array
    {
        $this->log("  (waiting up to {$this->dataTimeout} s while the terminal prepares the table)");
        [$code, $data] = $this->command(self::CMD_READ_BUFFER, pack('cvVV', 1, $cmd, $fct, 0), $this->dataTimeout);
        if ($code === self::CMD_DATA) {
            return [null, $data];
        }
        if ($code === self::CMD_PREPARE_DATA) {   // some firmware streams the table straight away
            $out = $this->collectStream();
            $this->command(self::CMD_FREE_DATA);
            return [null, $out];
        }
        if ($code === self::ACK_OK && strlen($data) >= 5) {
            return [unpack('V', substr($data, 1, 4))[1], ''];
        }
        // Old firmware without buffered reads.
        $this->send($cmd, $legacyArg);
        $out = $this->collect();
        $this->command(self::CMD_FREE_DATA);
        return [null, $out];
    }

    /** The most a terminal sends in one block, and the least we go down to when blocks get lost (UDP). */
    private function maxBlock(): int
    {
        return $this->transport === 'tcp' ? 0xFFC0 : 16 * 1024;
    }

    private const MIN_BLOCK = 1024;

    /**
     * Reads bytes $start … $end of the prepared table, block by block. $each gets every block as it arrives;
     * without it the bytes are returned.
     */
    private function readBlocks(int $start, int $end, ?\Closure $each = null): string
    {
        if ($this->block <= 0 || $this->block > $this->maxBlock()) {
            $this->block = $this->maxBlock();
        }
        $out = '';
        $short = false;
        for ($pos = $start; $pos < $end;) {
            $want = min($this->block, $end - $pos);
            try {
                $bytes = $this->readBlock($pos, $want);
            } catch (\RuntimeException $e) {
                if (!$short) {
                    throw $e;
                }
                $this->log("  nothing more after $pos: the table ends there");
                break;   // the block before was the last the terminal has, though it announced a bigger table
            }
            if ($bytes === '') {
                $this->log("  nothing more after $pos: the table ends there");
                break;
            }
            $short = strlen($bytes) < $want;
            $pos += strlen($bytes);
            if ($each) {
                $each($bytes);
            } else {
                $out .= $bytes;
            }
        }
        return $out;
    }

    /**
     * One block. When a UDP block keeps arriving incomplete (a packet lost on the way), the rest of the table is asked
     * for in smaller blocks: fewer packets at once get through a busy link. A terminal that does not answer at all has
     * stalled: then a new session (the caller) is what helps.
     */
    private function readBlock(int $start, int $size): string
    {
        $tries = $size > self::MIN_BLOCK ? 2 : 4;
        $silent = 0;
        for ($try = 1; $try <= $tries; $try++) {
            $packets = $this->packets;
            $this->send(self::CMD_READ_CHUNK, pack('VV', $start, $size));
            try {
                $data = $this->collect(min($this->dataTimeout, max($this->timeout, $this->blockWait)));
            } catch (\RuntimeException $e) {
                if ($this->transport === 'tcp') {
                    // The rest of this answer may still come: only a new session is clean. It asks for smaller blocks.
                    $this->block = max(self::MIN_BLOCK * 16, intdiv($size, 2));
                    throw $e;
                }
                if ($this->packets === $packets && ++$silent >= 2) {
                    $this->block = max(self::MIN_BLOCK, intdiv($size, 4));
                    throw $e;   // no answer at all, twice: a new session, and less at once there
                }
                $data = null;
            }
            $mixed = $data !== null && $this->transport === 'udp' && $this->announced === $size && strlen($data) > $size;
            if ($data !== null && strlen($data) >= $size && !$mixed) {
                return substr($data, 0, $size);
            }
            if ($data !== null && ($this->announced === null || strlen($data) === $this->announced)) {
                // All of what the terminal said it would send arrived, only less than asked: that is what it has here.
                $this->log("  block $start:$size: the terminal sent " . strlen($data) . ' bytes');
                return $data;
            }
            if ($this->transport === 'udp') {
                $this->log("  block $start:$size incomplete, asking again");
                $this->drain();   // drop what is left of this answer before asking again
                if ($try >= 2) {
                    self::await(null, 0.3 * $try);
                }
            }
        }
        if ($size > self::MIN_BLOCK) {
            $this->block = max(self::MIN_BLOCK, min($this->block, intdiv($size, 2)));
            $this->log("  asking for smaller blocks ({$this->block} bytes)");
            return $this->readBlocks($start, $start + $size);
        }
        throw new \RuntimeException("cannot read data block $start:$size");
    }

    /** Receives a reply that is either one DATA packet or PREPARE_DATA, DATA… and a final ACK_OK. */
    private function collect(?float $wait = null): string
    {
        [$code, , $reply, $data] = $this->receive($wait ?? $this->dataTimeout);
        $this->reply = $reply;
        $this->announced = null;
        if ($code === self::CMD_DATA) {
            return $data;
        }
        if ($code !== self::CMD_PREPARE_DATA) {
            throw new \RuntimeException('the terminal refused to send data (code ' . $code . ')');
        }
        $this->announced = strlen($data) >= 4 ? unpack('V', $data)[1] : null;
        return $this->collectStream();
    }

    /** The DATA packets after PREPARE_DATA, up to the final ACK_OK. */
    private function collectStream(): string
    {
        $out = '';
        while (true) {
            // Over UDP a packet can get lost: waiting long for it only delays asking for the block again.
            [$code, , , $data] = $this->receive($this->transport === 'tcp' ? $this->dataTimeout : null);
            if ($code === self::CMD_DATA) {
                $out .= $data;
            } elseif ($code === self::ACK_OK) {
                return $out;
            } else {
                throw new \RuntimeException('data transfer interrupted (code ' . $code . ')');
            }
        }
    }

    /** Throws away UDP packets that are still arriving. */
    private function drain(): void
    {
        while (self::await($this->sock, 0.3)) {
            $packet = (string) @stream_socket_recvfrom($this->sock, 65535);
            if (strlen($packet) >= 8 && unpack('v', $packet)[1] === self::CMD_REG_EVENT) {
                $this->event($packet);
            }
        }
    }

    // ------------------------------------------------------------------ helpers (public for tests / fake device)

    /** A message as it goes over TCP. */
    public static function frame(string $packet): string
    {
        return self::TCP_START . pack('V', strlen($packet)) . $packet;
    }

    public static function checksum(string $buf): int
    {
        $sum = 0;
        $len = strlen($buf);
        for ($i = 0; $i + 1 < $len; $i += 2) {
            $sum += ord($buf[$i]) | (ord($buf[$i + 1]) << 8);
            if ($sum > self::USHRT_MAX) {
                $sum -= self::USHRT_MAX;
            }
        }
        if ($len % 2) {
            $sum += ord($buf[$len - 1]);
        }
        while ($sum > self::USHRT_MAX) {
            $sum -= self::USHRT_MAX;
        }
        $sum = ~$sum;
        while ($sum < 0) {
            $sum += self::USHRT_MAX;
        }
        return $sum;
    }

    /** Scrambles the Comm Key with the session id (zkemsdk MakeKey). */
    public static function commKey(int $key, int $session, int $ticks = 50): string
    {
        $k = 0;
        for ($i = 0; $i < 32; $i++) {
            $k = ($k << 1) | (($key >> $i) & 1);
        }
        $b = array_values(unpack('C4', pack('V', ($k + $session) & 0xFFFFFFFF)));
        $b = [$b[0] ^ ord('Z'), $b[1] ^ ord('K'), $b[2] ^ ord('S'), $b[3] ^ ord('O')];
        $b = [$b[2], $b[3], $b[0], $b[1]];
        $t = $ticks & 0xFF;
        return pack('C4', $b[0] ^ $t, $b[1] ^ $t, $t, $b[3] ^ $t);
    }

    public static function decodeTime(int $t): ?string
    {
        $sec = $t % 60; $t = intdiv($t, 60);
        $min = $t % 60; $t = intdiv($t, 60);
        $hour = $t % 24; $t = intdiv($t, 24);
        $day = $t % 31 + 1; $t = intdiv($t, 31);
        $month = $t % 12 + 1;
        $year = intdiv($t, 12) + 2000;
        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $min, $sec) : null;
    }

    public static function encodeTime(string $datetime): int
    {
        [$y, $m, $d, $h, $i, $s] = array_map('intval', preg_split('/[^0-9]+/', $datetime) + [0, 0, 0, 0, 0, 0]);
        return ((($y % 100) * 12 * 31 + ($m - 1) * 31 + $d - 1) * 86400) + ($h * 60 + $i) * 60 + $s;
    }

    private static function cstr(string $s): string
    {
        $p = strpos($s, "\0");
        $s = $p === false ? $s : substr($s, 0, $p);
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    }

    /** Cuts a UTF-8 string to at most $bytes bytes without breaking a character. */
    private static function cut(string $s, int $bytes): string
    {
        return mb_strcut(trim($s), 0, $bytes, 'UTF-8');
    }

    /** Tables start with their total size; old firmware may not send it. */
    private static function stripSize(string $data): string
    {
        if (strlen($data) >= 4 && unpack('V', $data)[1] === strlen($data) - 4) {
            return substr($data, 4);
        }
        return $data;
    }
}
