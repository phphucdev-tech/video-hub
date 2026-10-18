@echo off
setlocal EnableExtensions
cd /d "%~dp0"
rem Stops only the VHHub Apache instance and the vh-pc tunnel; XAMPP's own Apache service keeps running.
powershell -NoProfile -Command ^
  "$procs = Get-CimInstance Win32_Process | Where-Object { ($_.Name -eq 'httpd.exe' -and $_.CommandLine -like '*httpd-vh.conf*') -or ($_.Name -eq 'cloudflared.exe' -and $_.CommandLine -like '*config-vh.yml*') };" ^
  "if (-not $procs) { Write-Host '[VHHub] Khong co tien trinh nao dang chay.'; exit 0 };" ^
  "$procs | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction Stop; Write-Host ('[VHHub] Da tat ' + $_.Name + ' PID ' + $_.ProcessId) }"
endlocal
