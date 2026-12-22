@echo off
rem Windows 10/11 or Server with the ScheduledTasks PowerShell module.
rem Run as administrator once. Use /attendance to leave the email task untouched.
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
echo PHP: %PHP%
echo App: %APP%
if not exist "%APP%\scripts\pull-devices.php" goto failed
rem Keep paths in environment variables so spaces and apostrophes survive quoting.
powershell.exe -NoProfile -NonInteractive -Command ^
  "$ErrorActionPreference='Stop';" ^
  "$name='Sama HR - terminals';" ^
  "$script=Join-Path $env:APP 'scripts\pull-devices.php';" ^
  "$argsLine=([char]34).ToString()+$script+[char]34+' --loop=10 --respawn';" ^
  "$action=New-ScheduledTaskAction -Execute $env:PHP -Argument $argsLine -WorkingDirectory $env:APP;" ^
  "$trigger=@((New-ScheduledTaskTrigger -AtStartup),(New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1)));" ^
  "Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue;" ^
  "$settings=New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1);" ^
  "$principal=New-ScheduledTaskPrincipal -UserId 'S-1-5-19' -LogonType ServiceAccount;" ^
  "Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null;" ^
  "Start-ScheduledTask -TaskName $name; Start-Sleep -Seconds 3;" ^
  "if ((Get-ScheduledTask -TaskName $name).State -ne 'Running') { throw 'Worker did not stay running. Check PHP, Local Service permissions and Task Scheduler history.' }"
if errorlevel 1 goto failed
echo Attendance started. Windows will start it at boot, even before login.
echo MySQL must also start automatically. Check Background polling on the terminal page.
if /i "%~1"=="/attendance" goto done
schtasks /create /f /tn "Sama HR - emails" /sc minute /mo 5 /ru SYSTEM /tr "\"%PHP%\" \"%APP%\scripts\send-emails.php\""
if errorlevel 1 goto failed
echo Emails scheduled every 5 minutes.
:done
pause
exit /b 0
:failed
echo Check the error above. Run as administrator and verify the task in Task Scheduler.
pause
exit /b 1
