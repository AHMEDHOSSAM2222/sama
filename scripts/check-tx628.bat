@echo off
setlocal EnableExtensions DisableDelayedExpansion
title Sama HR - TX628 connection check
set "EXE="
if exist "%~dp0..\..\..\php\php.exe" set "EXE=%~dp0..\..\..\php\php.exe"
if not defined EXE if exist "C:\xampp\php\php.exe" set "EXE=C:\xampp\php\php.exe"
if not defined EXE for /f "delims=" %%P in ('where.exe php.exe 2^>nul') do if not defined EXE set "EXE=%%P"
if not defined EXE set /p "EXE=Enter full path to php.exe without quotes: "
if not exist "%EXE%" goto failed
set "REPORT=%TEMP%\TX628-report-%RANDOM%-%RANDOM%.txt"
echo Checking 10.10.10.29 port 4370. Please wait up to 40 seconds.
> "%REPORT%" echo Sama HR - TX628 connectivity report
if errorlevel 1 goto failed
>> "%REPORT%" echo Local time %DATE% %TIME%
"%SystemRoot%\System32\ping.exe" -n 2 -w 1500 10.10.10.29 >nul 2>&1
if errorlevel 1 (
  >> "%REPORT%" echo Ping: no reply
) else (
  >> "%REPORT%" echo Ping: reply reported
)
"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "try { $t=Get-ScheduledTask -TaskName 'Sama HR - terminals' -ErrorAction Stop; 'Worker task: '+$t.State } catch { 'Worker task: unavailable or not installed' }" >> "%REPORT%" 2>nul
"%EXE%" -n -f "%~f0" -- "%REPORT%" >nul
if errorlevel 1 goto failed
echo Report saved to "%REPORT%"
start "" notepad.exe "%REPORT%"
pause
exit /b 0
:failed
echo Cannot complete check. Verify PHP 8 in XAMPP and access to your TEMP folder.
pause
exit /b 1
<?php
// PHP CLI treats the batch preamble as plain text. Its stdout is discarded.
if (PHP_SAPI !== 'cli' || !isset($argv[1])) exit(1);
const TARGET = '10.10.10.29:4370';
function reportLine(string $text): void {
    global $argv;
    if (@file_put_contents($argv[1], $text . "\r\n", FILE_APPEND) === false) exit(1);
}
function packet(string $mode, int $cmd, int $session, int $previous): string {
    $sum = $cmd + $session + $previous;
    while ($sum > 65535) $sum -= 65535;
    $check = 65534 - $sum;
    if ($check < 0) $check += 65535;
    $body = pack('v4', $cmd, $check, $session, ($previous + 1) % 65535);
    return ($mode === 'tcp' ? pack('vvV', 0x5050, 0x7282, 8) : '') . $body;
}
function readBytes($socket, int $size, float $deadline): string {
    $data = '';
    while (strlen($data) < $size) {
        $left = $deadline - microtime(true);
        if ($left <= 0) throw new RuntimeException('TCP reply timed out');
        stream_set_timeout($socket, (int)$left, (int)(($left - (int)$left) * 1000000));
        $chunk = @fread($socket, $size - strlen($data));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException(stream_get_meta_data($socket)['timed_out'] ? 'TCP reply timed out' : 'TCP closed before a complete reply');
        }
        $data .= $chunk;
    }
    return $data;
}
function checkTerminal(string $mode): string {
    $socket = @stream_socket_client($mode . '://' . TARGET, $errno, $reason, 4);
    if (!$socket) return 'Socket connection failed (OS code ' . $errno . ') ' . $reason;
    try {
        reportLine('Local route: ' . explode(':', (string)stream_socket_get_name($socket, false))[0]);
        if ($mode === 'tcp') reportLine('TCP connection established');
        $request = packet($mode, 1000, 0, 65534);
        if (@fwrite($socket, $request) !== strlen($request)) return 'Send failed';
        $deadline = microtime(true) + 5;
        if ($mode === 'tcp') {
            $frame = unpack('va/vb/Vlength', readBytes($socket, 8, $deadline));
            if ($frame['a'] !== 0x5050 || $frame['b'] !== 0x7282 || $frame['length'] < 8 || $frame['length'] > 65535) return 'Unexpected TCP frame';
            $data = readBytes($socket, $frame['length'], $deadline);
        } else {
            $read = [$socket]; $write = $except = null;
            $ready = @stream_select($read, $write, $except, 5);
            if ($ready === 0) return 'UDP timeout (5s). No reply; port state unknown';
            if ($ready === false) return 'UDP wait failed';
            $data = @stream_socket_recvfrom($socket, 65535);
            if ($data === false || $data === '') return 'UDP receive failed or port unreachable';
            if (strlen($data) < 8) return 'Unexpected short UDP response';
        }
        $h = unpack('vcmd/vsum/vsession/vreply', $data);
        if ($h['cmd'] === 2000 || $h['cmd'] === 2005) {
            @fwrite($socket, packet($mode, 1001, $h['session'], $h['reply']));
            return $h['cmd'] === 2000 ? 'ZK ACK_OK (2000). Terminal answered' : 'ZK ACK_UNAUTH (2005). Terminal answered, Comm Key required; no key tested';
        }
        return 'Unexpected reply code ' . $h['cmd'];
    } catch (RuntimeException $e) {
        return $e->getMessage();
    } finally {
        fclose($socket);
    }
}
reportLine('Target: ' . TARGET . ' | PHP ' . PHP_VERSION);
reportLine('Only CONNECT and EXIT. No authentication or attendance data requested.');
foreach (['tcp', 'udp'] as $mode) {
    reportLine('');
    reportLine(strtoupper($mode) . ' test');
    $start = microtime(true);
    $result = checkTerminal($mode);
    reportLine($result . ' (' . round((microtime(true) - $start) * 1000) . ' ms)');
    if ($mode === 'tcp') sleep(2);
}
reportLine('End of report');
