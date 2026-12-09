@echo off
rem Sama HR on Windows (XAMPP): downloads punches from the IP fingerprint terminals and sends the queued
rem emails every 5 minutes, even when nobody has the system open (Windows Task Scheduler).
rem Right-click this file and choose "Run as administrator". Run it again after moving the folder.
rem To remove the tasks:  schtasks /delete /tn "Sama HR - terminals" /f   and   schtasks /delete /tn "Sama HR - emails" /f
setlocal
for %%I in ("%~dp0..") do set "APP=%%~fI"
for %%I in ("%APP%\..\..\php\php.exe") do set "PHP=%%~fI"
if not exist "%PHP%" for /f "delims=" %%P in ('where php 2^>nul') do if not defined FOUND (set "PHP=%%P" & set "FOUND=1")
if not exist "%PHP%" (
  echo php.exe was not found next to XAMPP. Open this file in Notepad and set PHP to the full path of php.exe.
  pause
  exit /b 1
)
net session >nul 2>&1
if errorlevel 1 (
  echo Right-click this file and choose "Run as administrator".
  pause
  exit /b 1
)
echo PHP: %PHP%
echo App: %APP%
schtasks /create /f /tn "Sama HR - terminals" /sc minute /mo 5 /ru SYSTEM /tr "\"%PHP%\" \"%APP%\scripts\pull-devices.php\""
if errorlevel 1 goto failed
schtasks /create /f /tn "Sama HR - emails" /sc minute /mo 5 /ru SYSTEM /tr "\"%PHP%\" \"%APP%\scripts\send-emails.php\""
if errorlevel 1 goto failed
echo.
echo Done: every 5 minutes Windows downloads the punches and sends the emails (MySQL in XAMPP must be running).
echo Downloading once now:
"%PHP%" "%APP%\scripts\pull-devices.php"
pause
exit /b 0
:failed
echo Windows did not accept the scheduled task. Use Task Scheduler by hand (see README).
pause
exit /b 1
