@echo off
cd /d "%~dp0"
echo Stopping Device Monitoring Agent and Lock Overlay...

rem Signal overlay to close cleanly if waiting on signal file
echo stop > "%~dp0unlock.signal" 2>nul

rem Terminate any powershell overlay/screen scripts and agent-node node processes
powershell -NoProfile -ExecutionPolicy Bypass -Command ^
  "Get-CimInstance Win32_Process | Where-Object { ($_.Name -match 'powershell|pwsh') -and ($_.CommandLine -like '*lock_overlay.ps1*' -or $_.CommandLine -like '*screen_consent.ps1*' -or $_.CommandLine -like '*screen_indicator.ps1*' -or $_.CommandLine -like '*screen_capture.ps1*') } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue };" ^
  "Get-CimInstance Win32_Process | Where-Object { $_.Name -eq 'node.exe' -and ($_.CommandLine -like '*agent.js*' -or $_.CommandLine -like '*agent-node*') } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }"

del /f /q "%~dp0unlock.signal" 2>nul
del /f /q "%~dp0agent.lock" 2>nul
echo Agent and lock overlay stopped.
pause
