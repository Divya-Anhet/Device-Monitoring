@echo off
cd /d "%~dp0"

set "PHP_BIN="
where php >nul 2>&1
if %errorlevel%==0 (
    set "PHP_BIN=php"
) else (
    for /f "delims=" %%d in ('dir /b /ad /o-n "C:\laragon\bin\php\*" 2^>nul') do (
        if not defined PHP_BIN if exist "C:\laragon\bin\php\%%d\php.exe" (
            set "PHP_BIN=C:\laragon\bin\php\%%d\php.exe"
        )
    )
)

if not defined PHP_BIN (
    echo [ERROR] PHP was not found in PATH or under C:\laragon\bin\php\.
    echo Please install PHP or Laragon, then try again.
    pause
    exit /b 1
)

echo ========================================================
echo   Device Monitoring System - Server Launcher
echo ========================================================
echo Make sure MySQL is started in Laragon (Start All).
echo.

echo Starting Laravel Server (port 8000)...
start "Laravel Server" /min cmd /k ""%PHP_BIN%" artisan serve --host=0.0.0.0 --port=8000"

echo Starting Laravel Scheduler...
start "Scheduler" /min cmd /k ""%PHP_BIN%" artisan schedule:work"

echo.
echo Server URL(s) for employees (and http://127.0.0.1:8000 locally):
for /f "tokens=2 delims=:" %%a in ('ipconfig ^| findstr /i "IPv4"') do (
    for /f "tokens=*" %%b in ("%%a") do echo   http://%%b:8000
)
echo.
echo Use stop-server.bat to close the Server and Scheduler windows.
pause
