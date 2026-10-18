<?php
declare(strict_types=1);
require __DIR__ . '/auth.php';
require_once __DIR__ . '/lib.php';
require __DIR__ . '/partials/icons.php';

const PLAYER_MIME = [
    'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime',
    'webm' => 'video/webm', 'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo',
];

$requestedPath = (string)($_GET['path'] ?? '');
$resolvedPath = $requestedPath !== '' ? vh_resolve_video_path($requestedPath) : null;

if ($resolvedPath === null) {
    http_response_code(404);
}

$fileName = $resolvedPath !== null ? basename($resolvedPath) : '';
$fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
$titles = $resolvedPath !== null ? vh_titles_read() : [];
$displayTitle = (string)($titles[$fileName] ?? $fileName);
$fileSize = $resolvedPath !== null ? (int)filesize($resolvedPath) : 0;
$fileMtime = $resolvedPath !== null ? (int)filemtime($resolvedPath) : 0;

$playerBoot = [
    'file' => $fileName,
    'path' => $requestedPath,
    'ext' => $fileExt,
    'mime' => PLAYER_MIME[$fileExt] ?? 'video/mp4',
    'title' => $displayTitle,
];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#12110f">
<title><?= htmlspecialchars($resolvedPath !== null ? $displayTitle : 'Không tìm thấy video') ?> · VHHub</title>
<link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
<?php require __DIR__ . '/partials/fonts.php'; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VER ?>">
</head>
<body data-page="player" class="player-page">

<header class="app-header">
  <a href="index.php" class="icon-btn" aria-label="Về thư viện"><?= icon('back', 20) ?></a>
  <a href="index.php" class="wordmark">VH<b>Hub</b></a>
</header>

<?php if ($resolvedPath === null): ?>
<main class="library">
  <div class="notice notice--error">
    <h2>Không tìm thấy video này</h2>
    <p>File có thể đã bị xóa, đổi tên trên máy, hoặc đường dẫn bị sửa. Danh sách trong thư viện luôn là bản mới nhất.</p>
    <a class="btn" href="index.php">Về thư viện</a>
  </div>
</main>
<?php else: ?>
<div class="stage" id="stage">
  <video id="video" preload="metadata" playsinline webkit-playsinline>
    <source src="api.php?action=stream&amp;path=<?= rawurlencode($requestedPath) ?>" type="<?= htmlspecialchars($playerBoot['mime']) ?>">
  </video>
  <div class="stage-loading" aria-hidden="true"></div>
  <div class="seek-flash seek-flash--back mono" id="flashBack" aria-hidden="true">−10s</div>
  <div class="seek-flash seek-flash--fwd mono" id="flashFwd" aria-hidden="true">+10s</div>
  <div class="stage-error" id="stageError" hidden role="alert">
    <p id="stageErrorText"></p>
    <a class="btn" href="api.php?action=stream&amp;path=<?= rawurlencode($requestedPath) ?>" download>Tải file về máy</a>
  </div>

  <div class="controls" id="controls">
    <div class="seek" id="seek" role="slider" tabindex="0" aria-label="Tua video" aria-valuemin="0" aria-valuemax="0" aria-valuenow="0" aria-valuetext="00:00">
      <div class="seek-track">
        <span class="seek-buffered" id="seekBuffered"></span>
        <span class="seek-played" id="seekPlayed"></span>
      </div>
      <span class="seek-tip" id="seekTip">00:00</span>
    </div>
    <div class="controls-row">
      <button type="button" class="ctl" id="playBtn" aria-label="Phát"><span data-icon="play"><?= icon('play', 22) ?></span><span data-icon="pause" hidden><?= icon('pause', 22) ?></span></button>
      <button type="button" class="ctl" id="muteBtn" aria-label="Tắt tiếng"><span data-icon="volume"><?= icon('volume', 20) ?></span><span data-icon="mute" hidden><?= icon('mute', 20) ?></span></button>
      <label for="volume" class="visually-hidden">Âm lượng</label>
      <input type="range" class="volume" id="volume" min="0" max="1" step="0.05" value="1">
      <span class="time" id="timeText">00:00 / 00:00</span>
      <span class="spacer"></span>
      <button type="button" class="ctl ctl--text" id="speedBtn" aria-label="Tốc độ phát 1x">1x</button>
      <button type="button" class="ctl ctl--roomy" id="pipBtn" aria-label="Xem cửa sổ nổi"><?= icon('pip', 20) ?></button>
      <button type="button" class="ctl" id="fsBtn" aria-label="Toàn màn hình"><span data-icon="expand"><?= icon('expand', 20) ?></span><span data-icon="shrink" hidden><?= icon('shrink', 20) ?></span></button>
    </div>
  </div>
</div>

<main class="watch">
  <section aria-labelledby="watchTitle">
    <h1 class="watch-title" id="watchTitle"><?= htmlspecialchars($displayTitle) ?></h1>
    <p class="watch-meta mono">
      <?= htmlspecialchars(strtoupper($fileExt)) ?> · <span id="sizeText" data-bytes="<?= $fileSize ?>"></span> · thêm ngày <?= date('d/m/Y', $fileMtime) ?>
    </p>
    <div class="watch-actions">
      <button type="button" class="btn" id="favBtn" aria-pressed="false"><?= icon('heart') ?><span>Yêu thích</span></button>
      <button type="button" class="btn" id="shareBtn"><?= icon('share') ?><span>Copy link chia sẻ</span></button>
      <button type="button" class="btn" id="renameBtn"><?= icon('pencil') ?><span>Đổi tên</span></button>
    </div>
    <p class="shortcuts mono">Phím tắt: Space phát/dừng · ← → tua 10s · ↑ ↓ âm lượng · F toàn màn hình · M tắt tiếng · 0–9 nhảy tới 0–90%</p>
  </section>
  <aside aria-labelledby="upNextTitle">
    <h2 class="shelf-title" id="upNextTitle">Xem tiếp</h2>
    <ol class="up-next" id="upNext"></ol>
  </aside>
</main>

<script id="playerBoot" type="application/json"><?= json_encode($playerBoot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>

<?php require __DIR__ . '/partials/dialogs.php'; ?>
<div class="toasts" id="toasts" role="status" aria-live="polite"></div>
<script src="assets/app.js?v=<?= APP_VER ?>"></script>
</body>
</html>
