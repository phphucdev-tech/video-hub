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

rem Library, thumbnails, titles and secret live outside the web root (same store as pc-server\httpd-vh.conf).
set "STORE_DIR=E:\VHHub-store"
if not exist "%STORE_DIR%\videos" (
  echo [VHHub] Khong thay %STORE_DIR%\videos. Thu muc nay phai duoc tao va khoa quyen truoc.
  pause
  exit /b 1
)
set "VHHUB_VIDEO_DIR=%STORE_DIR%\videos"
set "VHHUB_THUMB_DIR=%STORE_DIR%\thumbnails"
set "VHHUB_TITLES_FILE=%STORE_DIR%\titles.json"
if not exist "%STORE_DIR%\local.secret" php -r "file_put_contents(getenv('STORE_DIR') . '/local.secret', bin2hex(random_bytes(32)));"
set /p VHHUB_SECRET=<"%STORE_DIR%\local.secret"

rem The list cache copied from the phone holds Android paths; rebuild it for this machine.
if exist "%STORE_DIR%\thumbnails\_list_cache.json" del /q "%STORE_DIR%\thumbnails\_list_cache.json"

echo [VHHub] Thu vien: %VHHUB_VIDEO_DIR%
echo [VHHub] Mo: http://127.0.0.1:%PORT%   (mat khau nhu tren dien thoai)
if /i "%HOST%"=="0.0.0.0" echo [VHHub] Che do LAN: may khac mo http://^<IP may nay^>:%PORT%
echo [VHHub] Dong cua so nay de tat server.
echo.

start "" "http://127.0.0.1:%PORT%/index.php"
php -d post_max_size=64M -d upload_max_filesize=64M -d memory_limit=512M -d max_execution_time=0 -S %HOST%:%PORT% -t "%CD%" "%CD%\dev-router.php"
endlocal
