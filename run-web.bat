@echo off
setlocal EnableExtensions
chcp 65001 >nul
title VHHub (local)
cd /d "%~dp0"

rem Usage: run-web.bat [port] [lan]
rem   port  default 8080
rem   lan   also listen on the LAN (other devices on the same Wi-Fi can open it)
set "PORT=%~1"
if "%PORT%"=="" set "PORT=8080"
set "HOST=127.0.0.1"
if /i "%~2"=="lan" set "HOST=0.0.0.0"

where php >nul 2>nul
if errorlevel 1 (
  echo [VHHub] Khong tim thay php trong PATH. Cai PHP 8+ hoac them thu muc php.exe vao PATH.
  pause
  exit /b 1
)

netstat -ano | findstr /r /c:":%PORT% .*LISTENING" >nul
if not errorlevel 1 (
  echo [VHHub] Cong %PORT% dang bi chuong trinh khac dung. Chay: run-web.bat 8090
  pause
  exit /b 1
)

rem Local secret for cookies and share links, kept in data\ (gitignored, blocked by dev-router.php).
if not exist "data" mkdir "data"
if not exist "data\local.secret" php -r "file_put_contents('data/local.secret', bin2hex(random_bytes(32)));"
set /p VHHUB_SECRET=<"data\local.secret"

rem The list cache copied from the phone holds Android paths; rebuild it for this machine.
if exist "thumbnails\_list_cache.json" del /q "thumbnails\_list_cache.json"

echo [VHHub] Thu vien: %CD%\videos
echo [VHHub] Mo: http://127.0.0.1:%PORT%   (mat khau nhu tren dien thoai)
if /i "%HOST%"=="0.0.0.0" echo [VHHub] Che do LAN: may khac mo http://^<IP may nay^>:%PORT%
echo [VHHub] Dong cua so nay de tat server.
echo.

start "" "http://127.0.0.1:%PORT%/index.php"
php -d post_max_size=64M -d upload_max_filesize=64M -d memory_limit=512M -d max_execution_time=0 -S %HOST%:%PORT% -t "%CD%" "%CD%\dev-router.php"
endlocal
