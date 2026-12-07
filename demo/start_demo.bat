@echo off
setlocal EnableExtensions

set "DEMO_DIR=%~dp0"
if "%DEMO_DIR:~-1%"=="\" set "DEMO_DIR=%DEMO_DIR:~0,-1%"
for %%I in ("%DEMO_DIR%\..") do set "ROOT_DIR=%%~fI"

echo [1/5] Checking MariaDB/MySQL on 127.0.0.1:3306...
powershell -NoProfile -Command "try { $c = New-Object System.Net.Sockets.TcpClient; $ar = $c.BeginConnect('127.0.0.1', 3306, $null, $null); if (-not $ar.AsyncWaitHandle.WaitOne(2000, $false)) { exit 1 }; $c.EndConnect($ar); $c.Close(); exit 0 } catch { exit 1 }"
if errorlevel 1 (
    echo.
    echo Start MySQL in the XAMPP control panel
    echo.
    pause
    exit /b 1
)

set "PROVENDOR_ENV_FILE=%DEMO_DIR%\demo.env"
echo [2/5] Using config: %PROVENDOR_ENV_FILE%

set "PYTHON_EXE="
if exist "%ROOT_DIR%\python\.venv\Scripts\python.exe" (
    set "PYTHON_EXE=%ROOT_DIR%\python\.venv\Scripts\python.exe"
) else (
    for /f "delims=" %%P in ('where python 2^>nul') do (
        if not defined PYTHON_EXE set "PYTHON_EXE=%%P"
    )
)
if not defined PYTHON_EXE (
    echo ERROR: Python not found. Install Python or create python\.venv first.
    pause
    exit /b 1
)

set "PHP_EXE="
for /f "delims=" %%P in ('where php 2^>nul') do (
    if not defined PHP_EXE set "PHP_EXE=%%P"
)
if not defined PHP_EXE if exist "C:\xampp\php\php.exe" set "PHP_EXE=C:\xampp\php\php.exe"
if not defined PHP_EXE (
    echo ERROR: php.exe not found on PATH or in C:\xampp\php\php.exe.
    pause
    exit /b 1
)

echo [3/5] Starting Flask forecast service on http://127.0.0.1:5000...
start "ProVendor Flask" /D "%ROOT_DIR%" "%PYTHON_EXE%" "%ROOT_DIR%\python\app.py"

echo [4/5] Starting PHP demo server on http://127.0.0.1:8080...
start "ProVendor PHP" /D "%ROOT_DIR%" "%PHP_EXE%" -S 127.0.0.1:8080 -t "%ROOT_DIR%" "%DEMO_DIR%\router.php"

echo [5/5] Starting Cloudflare quick tunnel...
where cloudflared >nul 2>&1
if errorlevel 1 (
    echo WARNING: cloudflared is not installed. Run: winget install --id Cloudflare.cloudflared
) else (
    start "ProVendor Cloudflare Tunnel" cloudflared tunnel --url http://127.0.0.1:8080
    echo Copy the https://....trycloudflare.com link from the "ProVendor Cloudflare Tunnel" window.
)

echo.
echo Local fallback address: http://localhost:8080
echo To stop all demo processes later, run: "%DEMO_DIR%\stop_demo.bat"
echo.
endlocal
