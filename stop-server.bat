@echo off
echo Stopping Laravel Server and Scheduler...

taskkill /FI "WINDOWTITLE eq Laravel Server*" /T /F >nul 2>&1
taskkill /FI "WINDOWTITLE eq Scheduler*" /T /F >nul 2>&1

echo Server and Scheduler windows closed.
pause
