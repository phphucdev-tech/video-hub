@echo off
setlocal EnableExtensions
chcp 65001 >nul
cd /d "%~dp0"

rem Public VHHub from this PC: standalone Apache on 127.0.0.1:8088 + Cloudflare tunnel vh-pc -> https://vh.example.com
set "XAMPP_DIR=D:\STUDIES\XAMPP\XAMPP"
set "HTTPD=%XAMPP_DIR%\apache\bin\httpd.exe"
set "CLOUDFLARED=%USERPROFILE%\cloudflared\cloudflared.exe"
set "TUNNEL_CONFIG=%USERPROFILE%\.cloudflared\config-vh.yml"
set "HTTPD_CONF=%~dp0pc-server\httpd-vh.conf"

for %%F in ("%HTTPD%" "%CLOUDFLARED%" "%TUNNEL_CONFIG%" "%HTTPD_CONF%") do if not exist "%%~F" (
  echo [VHHub] Thieu file: %%~F
  pause
  exit /b 1
)

if not exist "data\apache" mkdir "data\apache"
if not exist "data\local.secret" "%XAMPP_DIR%\php\php.exe" -r "file_put_contents('data/local.secret', bin2hex(random_bytes(32)));"
set /p VHHUB_SECRET=<"data\local.secret"

rem The list cache copied from the phone holds Android paths; rebuild it for this machine.
if exist "thumbnails\_list_cache.json" del /q "thumbnails\_list_cache.json"

netstat -ano | findstr /r /c:"127.0.0.1:8088 .*LISTENING" >nul
if not errorlevel 1 (
  echo [VHHub] Apache dang chay san tren 127.0.0.1:8088.
) else (
  "%HTTPD%" -t -f "%HTTPD_CONF%" || (echo [VHHub] Cau hinh Apache loi, xem dong tren. & pause & exit /b 1)
  start "VHHub Apache" /min "%HTTPD%" -f "%HTTPD_CONF%"
)

powershell -NoProfile -Command "if (Get-CimInstance Win32_Process -Filter \"Name='cloudflared.exe'\" | Where-Object { $_.CommandLine -like '*config-vh.yml*' }) { exit 0 } else { exit 1 }"
if not errorlevel 1 (
  echo [VHHub] Tunnel vh-pc dang chay san.
) else (
  start "VHHub Tunnel" /min "%CLOUDFLARED%" --no-autoupdate --config "%TUNNEL_CONFIG%" tunnel run
)

echo [VHHub] Local : http://127.0.0.1:8088
echo [VHHub] Public: https://vh.example.com   (tunnel can ~10 giay de ket noi)
echo [VHHub] Tat   : stop-public.bat
endlocal
