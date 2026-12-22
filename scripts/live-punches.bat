@echo off
rem Sama HR on Windows (XAMPP): shows every punch of the IP terminals the moment it happens, and saves it in the system.
rem Double-click it and let somebody punch. Close the window to stop. For all day without a window, run
rem windows-attendance.bat as administrator once instead.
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
echo Connecting to the terminals. When it says "waiting for punches", let somebody punch.
echo.
"%PHP%" "%APP%\scripts\pull-devices.php" --loop=10
echo.
echo It stopped. "Already running" means the background task is receiving the punches: look at the terminal's page.
pause
