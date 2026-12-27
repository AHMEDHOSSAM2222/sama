<?php
declare(strict_types=1);

/**
 * Pretends to be a ZKTeco terminal that only speaks the standalone SDK protocol (port 4370, UDP + TCP),
 * like an older TX628. Use it to try "pull" mode without hardware, and in the automated tests.
 *
 *   php scripts/fake-zk-device.php [--port=4370] [--host=127.0.0.1] [--state=fake-zk.json]
 *
 * The terminal's memory (users, punches, Comm Key, record format …) lives in the JSON state file,
 * which is re-read before every command, so you can edit it while the fake terminal runs.
 * Add a punch:  php scripts/fake-zk-device.php --state=fake-zk.json --punch=1001[,1002] [--time="Y-m-d H:i:s"]
 *
 * State keys: serial, name, firmware, timezone, comm_key (0 = none), says_unauthorised (true = answers "unauthorised"
 * to the connection and to key 0 although it has no key, then works, like some newer firmware),
 * att_size (8, 16 or 40), user_size (28 or 72),
 * legacy (true = no buffered reads, like very old firmware), tcp (false = UDP only),
 * busy (true = behaves like a terminal another program is connected to: TCP accepted then closed, UDP ignored),
 * mute (list of command numbers left unanswered, e.g. [1504] = stalls while sending a table),
 * mute_once (the same, but only the next time each command comes; then it answers again),
 * slow ({"1503": 8} = takes 8 seconds before answering that command, like a terminal preparing many punches),
 * rwb_stream (true = answers a buffered read with the data stream at once), drop_ack (N = loses the final
 * ACK of the next N UDP data blocks, like a lost packet), chunk_limit (N = answers only the next N blocks of a table,
 * then stops answering them, like a terminal that stalls half way), lossy_over (N = over UDP every block bigger than
 * N bytes loses a packet, like a busy link), chunk_log (the blocks asked for, [start, size], the latest 100),
 * claim_extra (N = says the punch table is N bytes bigger than it is, and sends what it has),
 * say_users (N = reports N people, whatever is in the list), hide_users (true = sends an empty list of people),
 * bad_area ([from, to] = never answers a block with these bytes of the punch table, like damaged memory),
 * late (true = over UDP, sends the end of the block before once more before each block, like packets that come late),
 * no_events (true = refuses to send live punches, like very old firmware), event_acks (live punches confirmed so far),
 * users[], attendance[]. A punch added while a program listens for live punches is sent to it at once.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}
require_once dirname(__DIR__) . '/app/Services/ZkClient.php';

use App\Services\ZkClient as Zk;

$o = getopt('', ['port::', 'host::', 'state::', 'punch::', 'time::']);
$host = $o['host'] ?? '127.0.0.1';
$port = (int) ($o['port'] ?? 4370);
$stateFile = $o['state'] ?? __DIR__ . '/fake-zk.json';

function load_state(string $file): array
{
    $s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return (is_array($s) ? $s : []) + [
        'serial' => 'FAKE' . substr(md5($file), 0, 8), 'name' => 'TX628', 'firmware' => 'Ver 6.60 Apr 28 2017',
        'platform' => 'ZMM220_TFT', 'comm_key' => 0, 'att_size' => 40, 'user_size' => 72, 'legacy' => false, 'tcp' => true,
        'clock_offset' => 0, 'users' => [], 'attendance' => [], 'bad_checksums' => 0, 'commands' => 0,
    ];
}

function save_state(string $file, array $s): void
{
    file_put_contents($file, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** Runs $fn while nobody else (a test, --punch) reads or changes the state file. */
function locked(string $file, callable $fn): mixed
{
    $lock = fopen($file . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        return $fn();
    } finally {
        fclose($lock);
    }
}

if (isset($o['punch'])) {
    $s = locked($stateFile, static function () use ($stateFile, $o): array {
        $s = load_state($stateFile);
        foreach (explode(',', (string) $o['punch']) as $pin) {
            $s['attendance'][] = ['pin' => trim($pin), 'time' => $o['time'] ?? date('Y-m-d H:i:s'), 'state' => 0, 'verify' => 1];
        }
        save_state($stateFile, $s);
        return $s;
    });
    echo 'Stored ' . count($s['attendance']) . " punches.\n";
    exit(0);
}

/** Builds the bytes of a users or punches table as the terminal stores it. */
function table(array $s, string $kind): string
{
    $out = '';
    if ($kind === 'users') {
        foreach ($s['users'] as $u) {
            $out .= $s['user_size'] === 28
                ? pack('vCa5a8VxCvV', $u['uid'], $u['privilege'], $u['password'], $u['name'], $u['card'], (int) $u['group'], 0, (int) $u['user_id'])
                : pack('vCa8a24Vxa7xa24', $u['uid'], $u['privilege'], $u['password'], $u['name'], $u['card'], $u['group'], $u['user_id']);
        }
    } else {
        $uids = array_column($s['users'], 'uid', 'user_id');
        foreach ($s['attendance'] as $a) {
            $t = Zk::encodeTime($a['time']);
            $out .= match ((int) $s['att_size']) {
                8 => pack('vCVC', $uids[$a['pin']] ?? (int) $a['pin'], $a['verify'], $t, $a['state']),
                16 => pack('VVCCa2V', (int) $a['pin'], $t, $a['verify'], $a['state'], '', 0),
                default => pack('va24CVCa8', $uids[$a['pin']] ?? 0, $a['pin'], $a['verify'], $t, $a['state'], ''),
            };
        }
    }
    return pack('V', strlen($out)) . $out;
}

function parse_user(string $p): array
{
    if (strlen($p) === 28) {
        $u = unpack('vuid/Cprivilege/a5password/a8name/Vcard/x/Cgroup/vtz/Vuser_id', $p);
        unset($u['tz']);
    } else {
        $u = unpack('vuid/Cprivilege/a8password/a24name/Vcard/x/a7group/x/a24user_id', $p);
    }
    foreach (['password', 'name', 'group', 'user_id'] as $k) {
        $u[$k] = rtrim((string) $u[$k], "\0");
    }
    return $u;
}

/** How a real terminal's TCP messages start (from recorded traffic; written here again so that it checks ZkClient). */
const TCP_START = "\x50\x50\x82\x7d";

final class Conn
{
    public string $buf = '';
    public int $session = 0;
    public bool $authed = false;
    public string $pending = '';   // table waiting to be read in chunks
    public array $lastBlock = [];
    public bool $live = false;     // wants every punch as it happens

    public function __construct(public mixed $sock, public ?string $peer = null)
    {
    }
}

/** @return list<string> reply packets (without the TCP frame) */
function handle(Conn $c, string $packet, string $stateFile): array
{
    $s = load_state($stateFile);
    if (!empty($s['timezone'])) {
        date_default_timezone_set($s['timezone']);   // terminals keep local wall-clock time
    }
    $h = unpack('vcmd/vsum/vsession/vreply', $packet);
    $data = substr($packet, 8);
    $prev = ($h['reply'] + Zk::USHRT_MAX - 1) % Zk::USHRT_MAX;   // clients checksum the previous reply id
    if (Zk::checksum(pack('v4', $h['cmd'], 0, $h['session'], $prev) . $data) !== $h['sum']) {
        $s['bad_checksums']++;
        fwrite(STDERR, "bad checksum on command {$h['cmd']}\n");
    }
    $s['commands']++;
    $reply = static fn (int $code, string $d = '') => pack('v4', $code, 0, $c->session, $h['reply']) . $d;
    $stream = static function (string $bytes) use ($reply, $c): array {
        $out = [$reply(Zk::CMD_PREPARE_DATA, pack('VV', strlen($bytes), 0))];
        foreach ($c->peer === null ? [$bytes] : str_split($bytes, 1024) as $part) {
            $out[] = $reply(Zk::CMD_DATA, $part);
        }
        $out[] = $reply(Zk::ACK_OK);
        return $out;
    };
    $cmd = $h['cmd'];
    if ($cmd === Zk::ACK_OK) {   // confirms a live punch
        $s['event_acks'] = ($s['event_acks'] ?? 0) + 1;
        save_state($stateFile, $s);
        return [];
    }
    if (in_array($cmd, $s['mute'] ?? [], true)) {
        save_state($stateFile, $s);
        return [];
    }
    if (in_array($cmd, $s['mute_once'] ?? [], true)) {
        $s['mute_once'] = array_values(array_diff($s['mute_once'], [$cmd]));
        save_state($stateFile, $s);
        return [];
    }
    if (($delay = (float) ($s['slow'][(string) $cmd] ?? 0)) > 0) {
        usleep((int) ($delay * 1e6));
    }
    if ($cmd === Zk::CMD_CONNECT) {
        $c->session = random_int(1, 60000);
        $c->authed = (int) $s['comm_key'] === 0;
        save_state($stateFile, $s);
        return [$reply($c->authed && empty($s['says_unauthorised']) ? Zk::ACK_OK : Zk::ACK_UNAUTH)];
    }
    if ($cmd === Zk::CMD_AUTH) {
        $c->authed = $data === Zk::commKey((int) $s['comm_key'], $c->session);
        save_state($stateFile, $s);
        return [$reply($c->authed && empty($s['says_unauthorised']) ? Zk::ACK_OK : Zk::ACK_UNAUTH)];
    }
    if (!$c->authed) {
        return [$reply(Zk::ACK_UNAUTH)];
    }
    $out = [$reply(Zk::ACK_OK)];
    switch ($cmd) {
        case Zk::CMD_REG_EVENT:
            $c->live = empty($s['no_events']) && (unpack('V', $data)[1] & Zk::EF_ATTLOG);
            $out = [$reply(empty($s['no_events']) ? Zk::ACK_OK : Zk::ACK_ERROR)];
            break;
        case Zk::CMD_GET_VERSION:
            $out = [$reply(Zk::ACK_OK, $s['firmware'] . "\0")];
            break;
        case Zk::CMD_OPTIONS_RRQ:
            $key = rtrim($data, "\0");
            $map = ['~SerialNumber' => $s['serial'], '~DeviceName' => $s['name'], '~Platform' => $s['platform']];
            $out = [isset($map[$key]) ? $reply(Zk::ACK_OK, $key . '=' . $map[$key] . "\0") : $reply(Zk::ACK_ERROR)];
            break;
        case Zk::CMD_GET_FREE_SIZES:
            $f = array_fill(0, 20, 0);
            $f[4] = (int) ($s['say_users'] ?? count($s['users']));
            $f[8] = count($s['attendance']);
            $f[14] = 3000; $f[15] = 3000; $f[16] = 100000;
            $f[17] = 3000; $f[18] = 3000 - $f[4]; $f[19] = 100000 - $f[8];
            $out = [$reply(Zk::ACK_OK, pack('l20', ...$f) . pack('l3', 0, 0, 0))];
            break;
        case Zk::CMD_GET_TIME:
            $out = [$reply(Zk::ACK_OK, pack('V', Zk::encodeTime(date('Y-m-d H:i:s', time() + (int) $s['clock_offset']))))];
            break;
        case Zk::CMD_SET_TIME:
            $set = Zk::decodeTime(unpack('V', $data)[1]);
            $s['clock_offset'] = $set ? strtotime($set) - time() : 0;
            break;
        case Zk::CMD_READ_BUFFER:
            if ($s['legacy']) {
                $out = [$reply(Zk::ACK_ERROR)];
                break;
            }
            $r = unpack('cone/vcmd/Vfct/Vext', $data);
            $c->pending = table($r['cmd'] === Zk::CMD_USERTEMP_RRQ && !empty($s['hide_users']) ? ['users' => []] + $s : $s,
                $r['cmd'] === Zk::CMD_USERTEMP_RRQ ? 'users' : 'attendance');
            $out = match (true) {
                !empty($s['rwb_stream']) => $stream($c->pending),
                strlen($c->pending) <= 64 => [$reply(Zk::CMD_DATA, $c->pending)],   // small tables come back at once
                default => [$reply(Zk::ACK_OK, "\0" . pack('V', strlen($c->pending) + (int) ($s['claim_extra'] ?? 0)) . pack('V', 0))],
            };
            break;
        case Zk::CMD_READ_CHUNK:
            $r = unpack('Vstart/Vsize', $data);
            if (isset($s['chunk_limit'])) {
                if ($s['chunk_limit'] <= 0) {
                    save_state($stateFile, $s);
                    return [];
                }
                $s['chunk_limit']--;
            }
            $s['chunk_log'] = array_slice([...($s['chunk_log'] ?? []), [$r['start'], $r['size']]], -100);
            if (isset($s['bad_area']) && $r['start'] < $s['bad_area'][1] && $r['start'] + $r['size'] > $s['bad_area'][0]) {
                save_state($stateFile, $s);
                return [];
            }
            $out = $stream(substr($c->pending, $r['start'], $r['size']));
            if ($c->peer !== null && !empty($s['late'])) {
                $again = $c->lastBlock;
                $c->lastBlock = array_slice($out, -3);
                $out = [...$again, ...$out];
            }
            if ($c->peer !== null && isset($s['lossy_over']) && $r['size'] > $s['lossy_over'] && count($out) > 3) {
                array_splice($out, 2, 1);   // the second data packet gets lost on the way
            }
            if ($c->peer !== null && ($s['drop_ack'] ?? 0) > 0) {
                array_pop($out);   // the final ACK_OK gets lost on the way
                $s['drop_ack']--;
            }
            break;
        case Zk::CMD_ATTLOG_RRQ:
        case Zk::CMD_USERTEMP_RRQ:
            $out = $stream(table($s, $cmd === Zk::CMD_USERTEMP_RRQ ? 'users' : 'attendance'));
            break;
        case Zk::CMD_USER_WRQ:
            $u = parse_user($data);
            $s['user_size'] = strlen($data) === 28 ? 28 : 72;
            $s['users'] = array_values(array_filter($s['users'], static fn ($x) => $x['uid'] !== $u['uid']));
            $s['users'][] = $u;
            usort($s['users'], static fn ($a, $b) => $a['uid'] <=> $b['uid']);
            break;
        case Zk::CMD_DELETE_USER:
            $uid = unpack('v', $data)[1];
            $s['users'] = array_values(array_filter($s['users'], static fn ($x) => $x['uid'] !== $uid));
            break;
        case Zk::CMD_CLEAR_ATTLOG:
            $s['attendance'] = [];
            break;
        case Zk::CMD_FREE_DATA:
            $c->pending = '';
            break;
        case Zk::CMD_EXIT:
            $c->authed = $c->live = false;
            break;
        case Zk::CMD_REFRESHDATA:
        case Zk::CMD_ENABLEDEVICE:
        case Zk::CMD_DISABLEDEVICE:
        case Zk::CMD_RESTART:
            break;
        default:
            $out = [$reply(Zk::ACK_ERROR)];
    }
    save_state($stateFile, $s);
    return $out;
}

/** The packet a terminal sends by itself when somebody punches. */
function live_event(array $s, array $punch): string
{
    [$y, $mo, $d, $h, $i, $sec] = array_map('intval', preg_split('/\D+/', $punch['time']));
    return pack('v4', Zk::CMD_REG_EVENT, 0, Zk::EF_ATTLOG, 0)
        . ((int) $s['att_size'] === 40 ? pack('a24', $punch['pin']) : pack('V', (int) $punch['pin']))
        . pack('C8', $punch['verify'], $punch['state'], $y - 2000, $mo, $d, $h, $i, $sec);
}

$udp = stream_socket_server("udp://$host:$port", $errno, $errstr, STREAM_SERVER_BIND);
$tcp = load_state($stateFile)['tcp'] ? stream_socket_server("tcp://$host:$port", $errno2, $errstr2) : null;
if (!$udp) {
    fwrite(STDERR, "Cannot listen on $host:$port: $errstr\n");
    exit(1);
}
echo "Fake ZKTeco terminal listening on $host:$port (" . ($tcp ? 'TCP + UDP' : 'UDP only') . "), state $stateFile\n";

/** @var array<int, Conn> $tcpConns */
$tcpConns = [];
/** @var array<string, Conn> $udpConns */
$udpConns = [];
$known = count(load_state($stateFile)['attendance']);
while (true) {
    $listening = array_filter([...array_values($tcpConns), ...array_values($udpConns)], static fn ($c) => $c->live);
    $s = $listening ? locked($stateFile, static fn () => load_state($stateFile)) : null;
    if ($s) {
        foreach (array_slice($s['attendance'], $known) as $punch) {
            foreach ($listening as $conn) {
                $out = live_event($s, $punch);
                $conn->peer !== null ? stream_socket_sendto($udp, $out, 0, $conn->peer) : @fwrite($conn->sock, TCP_START . pack('V', strlen($out)) . $out);
            }
        }
        $known = count($s['attendance']);
    }
    $read = [$udp];
    if ($tcp) {
        $read[] = $tcp;
    }
    foreach ($tcpConns as $conn) {
        $read[] = $conn->sock;
    }
    $w = $e = null;
    if (!stream_select($read, $w, $e, $listening ? 0 : 60, $listening ? 100000 : 0)) {
        continue;
    }
    foreach ($read as $sock) {
        if ($sock === $udp) {
            $packet = stream_socket_recvfrom($udp, 65535, 0, $peer);
            if (strlen($packet) >= 8 && empty(locked($stateFile, static fn () => load_state($stateFile))['busy'])) {
                $conn = $udpConns[$peer] ??= new Conn($udp, $peer);
                $was = $conn->live;
                $answers = locked($stateFile, static fn () => handle($conn, $packet, $stateFile));
                if ($conn->live && !$was && !$listening) {
                    $known = count(locked($stateFile, static fn () => load_state($stateFile))['attendance']);
                }
                foreach ($answers as $out) {
                    stream_socket_sendto($udp, $out, 0, $peer);
                }
            }
        } elseif ($sock === $tcp) {
            $client = @stream_socket_accept($tcp, 5);
            if ($client && !empty(locked($stateFile, static fn () => load_state($stateFile))['busy'])) {
                fclose($client);
            } elseif ($client) {
                $tcpConns[(int) $client] = new Conn($client);
            }
        } else {
            $conn = $tcpConns[(int) $sock];
            $chunk = fread($sock, 65536);
            if ($chunk === '' || $chunk === false) {
                fclose($sock);
                unset($tcpConns[(int) $sock]);
                continue;
            }
            $conn->buf .= $chunk;
            while (strlen($conn->buf) >= 8) {
                if (!str_starts_with($conn->buf, TCP_START)) {   // a real terminal hangs up
                    fclose($sock);
                    unset($tcpConns[(int) $sock]);
                    break;
                }
                $top = unpack('Vlen', $conn->buf, 4);
                if (strlen($conn->buf) < 8 + $top['len']) {
                    break;
                }
                $packet = substr($conn->buf, 8, $top['len']);
                $conn->buf = (string) substr($conn->buf, 8 + $top['len']);
                $was = $conn->live;
                $answers = locked($stateFile, static fn () => handle($conn, $packet, $stateFile));
                if ($conn->live && !$was && !$listening) {
                    $known = count(locked($stateFile, static fn () => load_state($stateFile))['attendance']);
                }
                foreach ($answers as $out) {
                    fwrite($sock, TCP_START . pack('V', strlen($out)) . $out);
                }
            }
        }
    }
}
