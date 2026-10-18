<?php
declare(strict_types=1);
require __DIR__ . '/auth.php';
require __DIR__ . '/partials/icons.php';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#12110f">
<title>VHHub</title>
<link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
<?php require __DIR__ . '/partials/fonts.php'; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VER ?>">
</head>
<body data-page="library">

<header class="app-header">
  <a href="index.php" class="wordmark">VH<b>Hub</b></a>
  <div class="search" id="searchBox">
    <label for="searchInput" class="visually-hidden">Tìm video</label>
    <input type="search" id="searchInput" class="field" placeholder="Tìm theo tên video" autocomplete="off" enterkeyhint="search">
  </div>
  <div class="header-actions">
    <span class="kbd" aria-hidden="true" id="searchHint" hidden>/</span>
    <button type="button" class="icon-btn search-toggle" id="searchToggle" aria-label="Mở ô tìm kiếm" aria-expanded="false" aria-controls="searchBox"><?= icon('search') ?></button>
    <button type="button" class="btn btn--accent" id="openUpload"><?= icon('upload') ?><span>Tải lên</span></button>
  </div>
</header>

<main class="library">
  <p class="library-status mono" id="libraryStatus" aria-live="polite">Đang đọc thư viện…</p>

  <div class="toolbar">
    <div class="tabs" role="tablist" aria-label="Lọc thư viện">
      <button type="button" class="tab" role="tab" data-tab="all" aria-selected="true">Tất cả<span class="count" data-count="all"></span></button>
      <button type="button" class="tab" role="tab" data-tab="favorites" aria-selected="false">Yêu thích<span class="count" data-count="favorites"></span></button>
      <button type="button" class="tab" role="tab" data-tab="history" aria-selected="false">Đã xem<span class="count" data-count="history"></span></button>
      <button type="button" class="tab" role="tab" data-tab="suggest" aria-selected="false">Gợi ý</button>
    </div>
    <div class="toolbar-controls">
      <label for="sortSelect" class="visually-hidden">Sắp xếp</label>
      <select id="sortSelect" class="field">
        <option value="newest">Mới thêm</option>
        <option value="oldest">Cũ nhất</option>
        <option value="az">Tên A → Z</option>
        <option value="za">Tên Z → A</option>
        <option value="largest">Nặng nhất</option>
        <option value="smallest">Nhẹ nhất</option>
      </select>
      <div class="segmented" role="group" aria-label="Kiểu hiển thị">
        <button type="button" data-view="grid" aria-pressed="true" aria-label="Lưới ảnh"><?= icon('grid') ?></button>
        <button type="button" data-view="list" aria-pressed="false" aria-label="Danh sách"><?= icon('list') ?></button>
        <button type="button" data-view="text" aria-pressed="false" aria-label="Chỉ tên"><?= icon('lines') ?></button>
      </div>
      <label class="toggle"><input type="checkbox" id="blurToggle">Che ảnh</label>
      <button type="button" class="btn btn--quiet" id="selectMode">Chọn nhiều</button>
    </div>
  </div>

  <div class="selection-bar" id="selectionBar" hidden>
    <span class="count" id="selectionCount" aria-live="polite">0 video</span>
    <button type="button" class="btn btn--quiet" id="selectAll">Chọn hết trang này</button>
    <button type="button" class="btn btn--quiet" id="selectNone">Bỏ chọn</button>
    <button type="button" class="btn btn--danger" id="deleteSelected" disabled>Xóa đã chọn</button>
    <button type="button" class="btn" id="selectDone">Xong</button>
  </div>

  <section class="shelf" id="continueShelf" hidden aria-labelledby="continueTitle">
    <h2 class="shelf-title" id="continueTitle">Xem tiếp</h2>
    <div class="video-grid video-grid--strip" id="continueGrid"></div>
  </section>

  <section aria-label="Danh sách video">
    <div class="video-grid" id="videoGrid" aria-busy="true"></div>
    <div id="gridNotice"></div>
  </section>
</main>

<dialog class="sheet" id="uploadDialog" aria-labelledby="uploadTitle">
  <div class="sheet-head">
    <h2 id="uploadTitle">Tải video lên</h2>
    <button type="button" class="icon-btn" data-upload="minimize" aria-label="Thu nhỏ, tiếp tục tải ở nền"><?= icon('minimize') ?></button>
    <button type="button" class="icon-btn" data-upload="close" aria-label="Đóng"><?= icon('close') ?></button>
  </div>
  <div class="sheet-body">
    <label class="dropzone" id="dropzone">
      <strong>Thả file vào đây hoặc bấm để chọn</strong>
      <span>MP4, MKV, MOV, WEBM, AVI, M4V. Mất mạng giữa chừng thì chọn lại đúng file đó, phần đã lên sẽ được giữ.</span>
      <input type="file" id="fileInput" class="visually-hidden" multiple accept=".mp4,.mkv,.avi,.mov,.webm,.m4v,video/*">
    </label>
    <fieldset class="conflict-policy">
      <legend class="field-label">Nếu trên máy đã có file trùng tên</legend>
      <div class="options">
        <label><input type="radio" name="conflict" value="ask" checked>Hỏi từng file</label>
        <label><input type="radio" name="conflict" value="keepboth">Giữ cả hai</label>
        <label><input type="radio" name="conflict" value="overwrite">Ghi đè</label>
        <label><input type="radio" name="conflict" value="skip">Bỏ qua</label>
      </div>
    </fieldset>
    <ul class="upload-queue" id="uploadQueue" aria-live="polite"></ul>
  </div>
  <div class="sheet-foot">
    <span class="grow mono" id="uploadSummary"></span>
    <button type="button" class="btn btn--quiet" data-upload="clear" hidden>Xóa danh sách</button>
    <button type="button" class="btn btn--danger" data-upload="stop" hidden>Dừng</button>
    <button type="button" class="btn btn--accent" data-upload="start" hidden>Bắt đầu tải</button>
  </div>
</dialog>

<button type="button" class="upload-tray" id="uploadTray" hidden aria-label="Mở bảng tải lên">
  <span class="upload-tray-text" id="uploadTrayText"></span>
  <span class="meter"><span id="uploadTrayMeter"></span></span>
</button>

<?php require __DIR__ . '/partials/dialogs.php'; ?>
<div class="toasts" id="toasts" role="status" aria-live="polite"></div>

<script src="assets/app.js?v=<?= APP_VER ?>"></script>
</body>
</html>
