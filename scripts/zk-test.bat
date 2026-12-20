@echo off
rem Sama HR on Windows (XAMPP): checks the connection to a fingerprint terminal, then runs the system's own
rem download, and saves everything to zk-test-result.txt in the system's folder (opened in Notepad at the end).
rem Double-click it. Nothing is changed on the terminal. Optional: zk-test.bat TERMINAL_IP COMM_KEY
setlocal
chcp 65001 >nul
for %%I in ("%~dp0..") do set "APP=%%~fI"
for %%I in ("%APP%\..\..\php\php.exe") do set "PHP=%%~fI"
if not exist "%PHP%" if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not exist "%PHP%" for /f "delims=" %%P in ('where php 2^>nul') do if not defined FOUND (set "PHP=%%P" & set "FOUND=1")
if not exist "%PHP%" (
  echo php.exe was not found next to XAMPP. Open this file in Notepad and set PHP to the full path of php.exe.
  pause
  exit /b 1
)
set "IP=%~1"
if "%IP%"=="" set /p "IP=Terminal IP address (as on its page in the system, e.g. 192.168.1.201): "
if "%IP%"=="" exit /b 1
set "KEY=%~2"
if "%KEY%"=="" set /p "KEY=Comm Key (press Enter for 0): "
if "%KEY%"=="" set "KEY=0"
set "OUT=%APP%\zk-test-result.txt"
if exist "%OUT%" del "%OUT%"
> "%OUT%" echo Sama HR terminal check  %DATE% %TIME%
"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "try { $t=Get-ScheduledTask -TaskName 'Sama HR - terminals' -ErrorAction Stop; 'Download task (talks to the terminal too): '+$t.State } catch { 'Download task: not installed' }" >> "%OUT%" 2>nul
>> "%OUT%" echo.
echo.
echo Checking %IP% ... with many punches this takes a few minutes. Leave this window open.
echo.
"%PHP%" "%APP%\scripts\zk-test.php" --ip=%IP% --key=%KEY% --save="%OUT%"
echo.
echo Now the system's own download (scripts\pull-devices.php) ...
>> "%OUT%" echo.
>> "%OUT%" echo ==== The system's own download (scripts\pull-devices.php) ====
"%PHP%" "%APP%\scripts\pull-devices.php" >> "%OUT%" 2>&1
>> "%OUT%" echo ==== %DATE% %TIME% ====
echo.
echo Done. The result is in %OUT% (opening it in Notepad): copy all of it and send it.
start "" notepad "%OUT%"
pause
