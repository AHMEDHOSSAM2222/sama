@echo off
rem Sama HR on Windows (XAMPP): puts a backup back, also on a new computer.
rem Double-click it (MySQL must be running in XAMPP), or drag the backup's folder or one of its files onto it.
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
if "%~1"=="" (
  "%PHP%" "%APP%\scripts\restore-backup.php"
) else (
  "%PHP%" "%APP%\scripts\restore-backup.php" "%~1"
)
echo.
pause
