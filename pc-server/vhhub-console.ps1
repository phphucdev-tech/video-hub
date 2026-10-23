<#
  VHHub PC server console: starts the standalone Apache (127.0.0.1:8088) and the vh-pc Cloudflare tunnel
  hidden in the background, then shows a live status board in this window.
  Usage:  vhhub-console.ps1            start (if needed) + dashboard
          vhhub-console.ps1 -Stop      stop Apache instance + tunnel and exit
          vhhub-console.ps1 -Snapshot  print the board once (no key handling) and exit
          vhhub-console.ps1 -StartOnly start Apache + tunnel hidden and exit (for scheduled/autostart use)
  Windows PowerShell 5.1 compatible. Saved as UTF-8 with BOM so 5.1 reads the Vietnamese text correctly.
#>
param([switch]$Stop, [switch]$Snapshot, [switch]$StartOnly)

$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

$ProjectDir    = Split-Path -Parent $PSScriptRoot
$XamppDir      = 'D:\STUDIES\XAMPP\XAMPP'
$HttpdExe      = Join-Path $XamppDir 'apache\bin\httpd.exe'
$PhpExe        = Join-Path $XamppDir 'php\php.exe'
$HttpdConf     = Join-Path $PSScriptRoot 'httpd-vh.conf'
$CloudflaredExe = Join-Path $env:USERPROFILE 'cloudflared\cloudflared.exe'
$TunnelConfig  = Join-Path $env:USERPROFILE '.cloudflared\config-vh.yml'
# Must match VH_STORE in httpd-vh.conf. Kept outside the web root and locked to this Windows account.
$StoreDir      = 'E:\VHHub-store'
$RuntimeDir    = Join-Path $StoreDir 'apache'
$SecretFile    = Join-Path $StoreDir 'local.secret'
$AccessLog     = Join-Path $RuntimeDir 'access.log'
$TunnelLog     = Join-Path $RuntimeDir 'tunnel.log'
$VideoDir      = Join-Path $StoreDir 'videos'

$PublicUrl     = 'https://vh.example.com'
$LocalUrl      = 'http://127.0.0.1:8088'
$MetricsAddr   = '127.0.0.1:20248'
$VideoExtensions = @('.mp4', '.mkv', '.avi', '.mov', '.webm', '.m4v')

$RefreshSeconds      = 3
$PublicCheckSeconds  = 15
$LibraryScanSeconds  = 60
$RecentRequestCount  = 8
$RecentWindowMinutes = 15
$LogTailLines        = 4000

# ── Process control ──────────────────────────────────────────
function Get-ApacheProcesses {
    Get-CimInstance Win32_Process -Filter "Name='httpd.exe'" | Where-Object { $_.CommandLine -like '*httpd-vh.conf*' }
}

function Get-TunnelProcess {
    Get-CimInstance Win32_Process -Filter "Name='cloudflared.exe'" | Where-Object { $_.CommandLine -like '*config-vh.yml*' }
}

function Stop-VHHub {
    $targets = @(Get-ApacheProcesses) + @(Get-TunnelProcess) | Where-Object { $_ }
    if (-not $targets) { Write-Host '[VHHub] Không có tiến trình nào đang chạy.'; return }
    foreach ($proc in $targets) {
        Stop-Process -Id $proc.ProcessId -Force -ErrorAction SilentlyContinue
        Write-Host ("[VHHub] Đã tắt {0} (PID {1})" -f $proc.Name, $proc.ProcessId)
    }
}

function Assert-Prerequisites {
    # The store must already exist: creating it here would give it the open, inherited permissions of E:\.
    foreach ($path in @($HttpdExe, $PhpExe, $HttpdConf, $CloudflaredExe, $TunnelConfig, $VideoDir)) {
        if (-not (Test-Path -LiteralPath $path)) { throw "Thiếu file: $path" }
    }
    New-Item -ItemType Directory -Force -Path $RuntimeDir | Out-Null
    if (-not (Test-Path -LiteralPath $SecretFile)) {
        & $PhpExe -r "file_put_contents('$($SecretFile -replace '\\','/')', bin2hex(random_bytes(32)));"
    }
    $env:VHHUB_SECRET = (Get-Content -LiteralPath $SecretFile -Raw).Trim()
    # The list cache copied from the phone holds Android paths; rebuild it for this machine.
    Remove-Item -LiteralPath (Join-Path $StoreDir 'thumbnails\_list_cache.json') -ErrorAction SilentlyContinue
}

function Start-Apache {
    if (Get-ApacheProcesses) { return 'đang chạy sẵn' }
    # httpd -t prints even "Syntax OK" on stderr; PS 5.1 would turn that into a terminating error, so go through cmd.
    $check = cmd.exe /c "`"$HttpdExe`" -t -f `"$HttpdConf`" 2>&1"
    if ($LASTEXITCODE -ne 0) { throw "Cấu hình Apache lỗi:`n$check" }
    Start-Process -FilePath $HttpdExe -ArgumentList @('-f', "`"$HttpdConf`"") -WindowStyle Hidden | Out-Null
    return 'vừa khởi động'
}

function Start-Tunnel {
    $existing = Get-TunnelProcess
    # An older launcher started the tunnel without the metrics port the dashboard reads; restart it once.
    if ($existing -and $existing.CommandLine -like "*$MetricsAddr*") { return 'đang chạy sẵn' }
    if ($existing) { Stop-Process -Id $existing.ProcessId -Force; Start-Sleep -Milliseconds 500 }
    $arguments = @('--no-autoupdate', '--metrics', $MetricsAddr, '--logfile', "`"$TunnelLog`"", '--config', "`"$TunnelConfig`"", 'tunnel', 'run')
    Start-Process -FilePath $CloudflaredExe -ArgumentList $arguments -WindowStyle Hidden | Out-Null
    return 'vừa khởi động'
}

# ── Probes ───────────────────────────────────────────────────
function Test-Endpoint([string]$Url, [int]$TimeoutSec) {
    $timer = [System.Diagnostics.Stopwatch]::StartNew()
    try {
        $response = Invoke-WebRequest -Uri "$Url/api.php?action=health" -UseBasicParsing -TimeoutSec $TimeoutSec
        return @{ Online = ($response.StatusCode -eq 200); Ms = $timer.ElapsedMilliseconds; Error = '' }
    } catch {
        return @{ Online = $false; Ms = $timer.ElapsedMilliseconds; Error = $_.Exception.Message }
    }
}

function Get-TunnelConnections {
    try {
        $ready = Invoke-RestMethod -Uri "http://$MetricsAddr/ready" -TimeoutSec 2
        return [int]$ready.readyConnections
    } catch {
        return -1
    }
}

function Get-LibrarySummary {
    $files = Get-ChildItem -LiteralPath $VideoDir -File -ErrorAction SilentlyContinue |
        Where-Object { $VideoExtensions -contains $_.Extension.ToLower() }
    $bytes = ($files | Measure-Object -Property Length -Sum).Sum
    $drive = New-Object System.IO.DriveInfo((Split-Path -Qualifier $ProjectDir))
    return @{ Count = @($files).Count; Bytes = [double]$bytes; Free = [double]$drive.AvailableFreeSpace }
}

# LogFormat in httpd-vh.conf: "%{CF-Connecting-IP}i %t \"%r\" %>s %b %D"
$LogPattern = '^(?<ip>\S+) \[(?<time>[^\]]+)\] "(?<method>\S+) (?<path>\S+)[^"]*" (?<status>\d{3}) (?<bytes>\S+) (?<micros>\d+)'

function Read-AccessLog {
    if (-not (Test-Path -LiteralPath $AccessLog)) { return @() }
    $entries = foreach ($line in (Get-Content -LiteralPath $AccessLog -Tail $LogTailLines)) {
        $match = [regex]::Match($line, $LogPattern)
        if (-not $match.Success) { continue }
        # Apache writes the offset as +0700 (no colon) which .NET's zzz rejects; the log is local time anyway.
        $localPart = $match.Groups['time'].Value.Split(' ')[0]
        $stamp = [datetime]::ParseExact($localPart, 'dd/MMM/yyyy:HH:mm:ss', [Globalization.CultureInfo]::InvariantCulture)
        [pscustomobject]@{
            Time = $stamp; Ip = $(if ($match.Groups['ip'].Value -eq '-') { 'máy này' } else { $match.Groups['ip'].Value }); Method = $match.Groups['method'].Value
            Path = $match.Groups['path'].Value; Status = [int]$match.Groups['status'].Value
        }
    }
    return @($entries)
}

# ── Rendering ────────────────────────────────────────────────
function Format-Bytes([double]$Bytes) {
    $units = @('B', 'KB', 'MB', 'GB', 'TB'); $index = 0
    while ($Bytes -ge 1024 -and $index -lt $units.Length - 1) { $Bytes /= 1024; $index++ }
    return ('{0:N1} {1}' -f $Bytes, $units[$index])
}

function Write-Status([string]$Label, [bool]$Ok, [string]$Detail) {
    Write-Host ('  {0,-9}' -f $Label) -NoNewline
    if ($Ok) { Write-Host ' ONLINE  ' -ForegroundColor Black -BackgroundColor Green -NoNewline }
    else { Write-Host ' OFFLINE ' -ForegroundColor White -BackgroundColor Red -NoNewline }
    Write-Host "  $Detail"
}

function Get-RequestLabel($entry) {
    $path = $entry.Path
    if ($path -match 'action=stream') { return 'xem video' }
    if ($path -match 'action=upload_finalize') { return 'upload xong 1 file' }
    if ($path -match 'action=upload_chunk') { return 'đang upload' }
    if ($path -match 'action=(delete|delete_many)') { return 'xóa video' }
    if ($path -match '^/player\.php') { return 'mở trang xem' }
    if ($path -match '^/share\.php') { return 'mở link chia sẻ' }
    if ($path -match '^/(index\.php)?(\?|$)') { return 'mở thư viện' }
    if ($path -match 'action=') { return ($path -replace '^.*action=([a-z_]+).*$', 'api: $1') }
    return $path
}

function Write-Activity($entries) {
    $windowStart = (Get-Date).AddMinutes(-$RecentWindowMinutes)
    $today = (Get-Date).Date
    $recent = @($entries | Where-Object { $_.Time -ge $windowStart })
    $uploadsToday = @($entries | Where-Object { $_.Time -ge $today -and $_.Status -eq 200 -and $_.Path -match 'action=upload_finalize' }).Count
    $visitors = @($recent | Select-Object -ExpandProperty Ip -Unique).Count
    Write-Host ("  Truy cập  {0} request / {1} phút · {2} IP · {3} file upload hôm nay" -f $recent.Count, $RecentWindowMinutes, $visitors, $uploadsToday)
    Write-Host ''
    Write-Host '  Gần nhất' -ForegroundColor DarkYellow
    $interesting = @($entries | Where-Object { $_.Path -notmatch '^/assets/|action=(thumbnail|health)' } | Select-Object -Last $RecentRequestCount)
    if (-not $interesting) { Write-Host '  (chưa có truy cập nào)' -ForegroundColor DarkGray }
    foreach ($entry in $interesting) {
        $color = if ($entry.Status -ge 500) { 'Red' } elseif ($entry.Status -ge 400) { 'Yellow' } else { 'Gray' }
        Write-Host ('  {0:HH:mm:ss}  {1,-15}  {2,3}  {3}' -f $entry.Time, $entry.Ip, $entry.Status, (Get-RequestLabel $entry)) -ForegroundColor $color
    }
}

function Write-Dashboard($state) {
    Clear-Host
    Write-Host ''
    Write-Host '  VHHub' -ForegroundColor Yellow -NoNewline
    Write-Host ("  ·  máy chủ trên PC này  ·  {0:HH:mm:ss dd/MM}" -f (Get-Date)) -ForegroundColor DarkGray
    Write-Host ('  ' + ('─' * 64)) -ForegroundColor DarkGray
    Write-Status 'Public' $state.Public.Online ("{0}   {1} ms" -f $PublicUrl, $state.Public.Ms)
    Write-Status 'Local' $state.Local.Online ("{0}    {1} ms" -f $LocalUrl, $state.Local.Ms)
    $apachePids = (@($state.Apache) | ForEach-Object { $_.ProcessId }) -join ', '
    Write-Status 'Apache' ([bool]$state.Apache) ("PID {0}" -f $apachePids)
    $tunnelDetail = if ($state.Connections -ge 0) { "{0} kết nối tới Cloudflare" -f $state.Connections } else { 'không đọc được metrics' }
    Write-Status 'Tunnel' ($state.Connections -gt 0) $tunnelDetail
    Write-Host ('  ' + ('─' * 64)) -ForegroundColor DarkGray
    Write-Host ("  Thư viện  {0} video · {1} · ổ {2} còn {3} trống" -f $state.Library.Count, (Format-Bytes $state.Library.Bytes), (Split-Path -Qualifier $ProjectDir), (Format-Bytes $state.Library.Free))
    Write-Activity $state.Log
    Write-Host ('  ' + ('─' * 64)) -ForegroundColor DarkGray
    if (-not $state.Public.Online -and $state.Public.Error) { Write-Host ("  Lỗi public: {0}" -f $state.Public.Error) -ForegroundColor Red }
    Write-Host '  [Q] tắt server và thoát   [O] mở web   [L] mở thư mục log' -ForegroundColor Cyan
    Write-Host '  Đóng cửa sổ này thì server VẪN CHẠY ngầm. Muốn tắt hẳn: bấm Q hoặc chạy stop-public.bat' -ForegroundColor DarkGray
}

function Wait-ForKey([int]$Seconds) {
    $deadline = (Get-Date).AddSeconds($Seconds)
    while ((Get-Date) -lt $deadline) {
        if ([Console]::KeyAvailable) { return [Console]::ReadKey($true).Key }
        Start-Sleep -Milliseconds 200
    }
    return $null
}

function Invoke-Dashboard([bool]$Once) {
    $state = @{ Public = @{ Online = $false; Ms = 0; Error = '' }; Library = (Get-LibrarySummary) }
    $lastPublic = [datetime]::MinValue; $lastScan = Get-Date
    while ($true) {
        $now = Get-Date
        if (($now - $lastPublic).TotalSeconds -ge $PublicCheckSeconds) { $state.Public = Test-Endpoint $PublicUrl 8; $lastPublic = $now }
        if (($now - $lastScan).TotalSeconds -ge $LibraryScanSeconds) { $state.Library = Get-LibrarySummary; $lastScan = $now }
        $state.Local = Test-Endpoint $LocalUrl 3
        $state.Apache = @(Get-ApacheProcesses)
        $state.Connections = Get-TunnelConnections
        $state.Log = Read-AccessLog
        Write-Dashboard $state
        if ($Once) { return }
        $key = Wait-ForKey $RefreshSeconds
        if ($key -eq [ConsoleKey]::Q) { Write-Host ''; Stop-VHHub; return }
        if ($key -eq [ConsoleKey]::O) { Start-Process $PublicUrl }
        if ($key -eq [ConsoleKey]::L) { Start-Process explorer.exe $RuntimeDir }
    }
}

# ── Entry ────────────────────────────────────────────────────
try {
    if ($Stop) { Stop-VHHub; exit 0 }
    if ($Snapshot) { Invoke-Dashboard $true; exit 0 }
    $Host.UI.RawUI.WindowTitle = 'VHHub server · vh.example.com'
    Assert-Prerequisites
    Write-Host ("[VHHub] Apache: {0}" -f (Start-Apache))
    Write-Host ("[VHHub] Tunnel: {0}" -f (Start-Tunnel))
    if ($StartOnly) { exit 0 }
    Write-Host '[VHHub] Đợi tunnel kết nối...'
    Start-Sleep -Seconds 4
    Invoke-Dashboard $false
} catch {
    Write-Host ''
    Write-Host ("[VHHub] LỖI: {0}" -f $_.Exception.Message) -ForegroundColor Red
    Write-Host 'Bấm phím bất kỳ để đóng.'
    [void][Console]::ReadKey($true)
    exit 1
}
