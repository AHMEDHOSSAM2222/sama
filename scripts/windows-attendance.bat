@echo off
rem Run as administrator once. Existing email settings are left alone.
call "%~dp0windows-tasks.bat" /attendance
exit /b %errorlevel%
