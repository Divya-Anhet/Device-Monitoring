@echo off
cd /d "%~dp0"
echo Starting Device Monitoring Windows Agent...
node agent.js
pause
