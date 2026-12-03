@echo off
cd /d "%~dp0"

where npm.cmd >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Node.js / npm.cmd was not found in PATH.
    echo Please install Node.js 18+ LTS and try again.
    pause
    exit /b 1
)

if not exist "node_modules\" (
    echo Installing agent dependencies...
    call npm.cmd install
    if errorlevel 1 (
        echo [ERROR] Failed to install dependencies.
        pause
        exit /b 1
    )
)

echo Starting Device Monitoring Windows Agent...
call npm.cmd start
if errorlevel 1 (
    echo.
    echo [ERROR] Agent exited with an error.
)
pause
