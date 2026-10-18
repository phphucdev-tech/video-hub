<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
$path = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
$key = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
if ($path === '' || $key === '' || !hash_equals(vh_share_key($path), $key)) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    die('Liên kết không hợp lệ hoặc đã hết hạn.');
}
$resolvedPath = vh_resolve_video_path($path);
if ($resolvedPath === null) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    die('Video không tồn tại.');
}
$filename = basename($resolvedPath);
$extMime = [
    'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska',
    'avi' => 'video/x-msvideo', 'webm' => 'video/webm', 'm4v' => 'video/mp4'
];
$fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
$mimeType = $extMime[$fileExt] ?? 'video/mp4';
$titles = vh_titles_read();
$displayTitle = $titles[$filename] ?? $filename;
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#12110f">
<meta name="robots" content="noindex, nofollow">
<title><?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') ?> · VHHub</title>
<link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
<?php require __DIR__ . '/partials/fonts.php'; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VER ?>">
</head>
<body>
<header class="app-header">
  <span class="wordmark">VH<b>Hub</b></span>
  <span class="card-meta mono">LINK CHIA SẺ</span>
</header>
<main class="share-stage">
  <video id="sharedVideo" preload="metadata" playsinline controls>
    <source src="api.php?action=stream&amp;path=<?= rawurlencode($path) ?>&amp;k=<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" type="<?= htmlspecialchars($mimeType, ENT_QUOTES, 'UTF-8') ?>">
    Trình duyệt này không phát được video. Thử Chrome, Safari hoặc Firefox bản mới.
  </video>
  <div class="share-caption library">
    <h1 class="watch-title"><?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') ?></h1>
    <p class="watch-meta mono"><?= htmlspecialchars(strtoupper($fileExt), ENT_QUOTES, 'UTF-8') ?> · chia sẻ từ thư viện riêng, chỉ người có link mới xem được</p>
  </div>
</main>
<script>
  // Drop the media connection on leave so the phone's php-fpm worker is freed immediately.
  window.addEventListener('pagehide', () => {
    const video = document.getElementById('sharedVideo');
    video.pause();
    video.querySelectorAll('source').forEach((source) => source.removeAttribute('src'));
    video.load();
  });
</script>
</body>
</html>
