// VHHub front-end. One file, no build step: shared utilities, then the library page, the uploader and the player.
'use strict';

(() => {
  const API_URL = 'api.php';
  const KEYS = {
    favorites: 'vhub_favorites',
    history: 'vhub_history',
    view: 'vhub_viewmode',
    blur: 'vhub_global_blur',
    volume: 'vhub_volume',
    listCache: 'vhhub_list_v2',
    progressPrefix: 'vhub_progress:',
    legacyProgressPrefix: 'video_progress_',
  };
  const HISTORY_LIMIT = 50;
  const CONTINUE_MIN_PCT = 3;
  const CONTINUE_MAX_PCT = 95;
  const CONTINUE_LIMIT = 8;
  const SUGGEST_LIMIT = 12;
  const LOW_DISK_BYTES = 2 * 1024 ** 3;
  const VIDEO_EXTENSIONS = ['mp4', 'mkv', 'avi', 'mov', 'webm', 'm4v'];

  // ── Utilities ──────────────────────────────────────────────
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function formatBytes(bytes) {
    const value = Number(bytes);
    if (!Number.isFinite(value) || value <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const exponent = Math.min(Math.floor(Math.log(value) / Math.log(1024)), units.length - 1);
    const scaled = value / 1024 ** exponent;
    return `${scaled.toLocaleString('vi-VN', { maximumFractionDigits: exponent >= 3 ? 1 : 0 })} ${units[exponent]}`;
  }

  function formatTime(totalSeconds) {
    if (!Number.isFinite(totalSeconds) || totalSeconds < 0) return '00:00';
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = Math.floor(totalSeconds % 60);
    const mm = String(minutes).padStart(2, '0');
    const ss = String(seconds).padStart(2, '0');
    return hours > 0 ? `${hours}:${mm}:${ss}` : `${mm}:${ss}`;
  }

  function formatDuration(seconds) {
    if (!Number.isFinite(seconds) || seconds <= 0) return '';
    if (seconds < 60) return `${Math.ceil(seconds)} giây`;
    if (seconds < 3600) return `${Math.ceil(seconds / 60)} phút`;
    return `${Math.floor(seconds / 3600)} giờ ${Math.ceil((seconds % 3600) / 60)} phút`;
  }

  const formatDate = (unixSeconds) => new Date(unixSeconds * 1000).toLocaleDateString('vi-VN');

  // Server reads duration from the MP4/MOV header; other containers (and caches from older servers) send null.
  const durationClock = ({ duration }) => (Number(duration) > 0 ? formatTime(Number(duration)) : '');
  const durationBadge = (clock) => (clock ? `<span class="card-duration">${clock}</span>` : '');

  function debounce(fn, waitMs) {
    let timerId = 0;
    return (...args) => {
      clearTimeout(timerId);
      timerId = setTimeout(() => fn(...args), waitMs);
    };
  }

  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

  // Storage can throw (private mode, quota); reads fall back, writes are best-effort by design.
  const store = {
    get(key, fallback) {
      try {
        const raw = localStorage.getItem(key);
        return raw === null ? fallback : JSON.parse(raw);
      } catch (error) {
        return fallback;
      }
    },
    getRaw(key) {
      try { return localStorage.getItem(key); } catch (error) { return null; }
    },
    set(key, value) {
      try { localStorage.setItem(key, typeof value === 'string' ? value : JSON.stringify(value)); } catch (error) { reportStorageFailure(error); }
    },
    remove(key) {
      try { localStorage.removeItem(key); } catch (error) { reportStorageFailure(error); }
    },
  };

  let storageWarned = false;
  function reportStorageFailure(error) {
    if (storageWarned) return;
    storageWarned = true;
    toast('Trình duyệt không cho lưu dữ liệu cục bộ, yêu thích và tiến độ xem sẽ không được nhớ.', 'error');
    console.warn('[vhhub] localStorage write failed', error);
  }

  // ── API ────────────────────────────────────────────────────
  class ApiError extends Error {
    constructor(status, code, message, details = {}) {
      super(message);
      this.status = status;
      this.code = code;
      this.details = details;
    }
  }

  function apiUrl(action, query = {}) {
    const params = new URLSearchParams({ action, ...query });
    return `${API_URL}?${params.toString()}`;
  }

  async function parseApiResponse(response) {
    const isJson = (response.headers.get('Content-Type') || '').includes('application/json');
    const payload = isJson ? await response.json() : null;
    if (response.ok) return payload;
    const code = payload?.error || `http_${response.status}`;
    const message = payload?.message || describeHttpStatus(response.status);
    throw new ApiError(response.status, code, message, payload || {});
  }

  function describeHttpStatus(status) {
    if (status === 401) return 'Phiên đăng nhập đã hết hạn. Tải lại trang để đăng nhập.';
    if (status === 413) return 'File hoặc gói dữ liệu quá lớn so với giới hạn của server.';
    if (status === 502 || status === 504 || status === 524) return 'Server trên điện thoại không phản hồi kịp. Thử lại sau ít phút.';
    return `Server trả lỗi ${status}.`;
  }

  async function apiGet(action, query = {}, { signal } = {}) {
    const response = await fetch(apiUrl(action, query), { signal, credentials: 'same-origin' });
    return parseApiResponse(response);
  }

  async function apiPost(action, body, { query = {}, signal } = {}) {
    const response = await fetch(apiUrl(action, query), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
      signal,
    });
    return parseApiResponse(response);
  }

  // ── Toasts ─────────────────────────────────────────────────
  function toast(message, kind = 'info', durationMs = 3500) {
    const container = $('#toasts');
    if (!container) return;
    const element = document.createElement('div');
    element.className = `toast${kind === 'error' ? ' toast--error' : ''}`;
    element.textContent = message;
    container.appendChild(element);
    setTimeout(() => {
      element.classList.add('is-leaving');
      element.addEventListener('transitionend', () => element.remove(), { once: true });
      setTimeout(() => element.remove(), 400);
    }, kind === 'error' ? Math.max(durationMs, 6000) : durationMs);
  }

  // ── Dialogs (native <dialog>: focus trap + Esc for free) ──
  function openDialog(dialog) {
    return new Promise((resolve) => {
      dialog.returnValue = '';
      dialog.addEventListener('close', () => resolve(dialog.returnValue || 'cancel'), { once: true });
      dialog.showModal();
    });
  }

  async function confirmAction({ title, message, okLabel }) {
    const dialog = $('#confirmDialog');
    $('#confirmTitle', dialog).textContent = title;
    $('#confirmMessage', dialog).textContent = message;
    $('#confirmOk', dialog).textContent = okLabel;
    return (await openDialog(dialog)) === 'ok';
  }

  async function askConflict(fileName) {
    const dialog = $('#conflictDialog');
    $('#conflictName', dialog).textContent = fileName;
    const choice = await openDialog(dialog);
    return ['overwrite', 'keepboth'].includes(choice) ? choice : 'skip';
  }

  async function askRename(currentTitle) {
    const dialog = $('#renameDialog');
    const input = $('#renameInput', dialog);
    input.value = currentTitle;
    const pending = openDialog(dialog);
    input.select();
    const choice = await pending;
    return choice === 'save' ? input.value.trim() : null;
  }

  // ── Personal library state (per browser) ───────────────────
  const favorites = {
    list: () => store.get(KEYS.favorites, []),
    has: (name) => favorites.list().includes(name),
    toggle(name) {
      const current = favorites.list();
      const isAdding = !current.includes(name);
      store.set(KEYS.favorites, isAdding ? [...current, name] : current.filter((item) => item !== name));
      return isAdding;
    },
    remove(names) {
      const removal = new Set(names);
      store.set(KEYS.favorites, favorites.list().filter((item) => !removal.has(item)));
    },
  };

  const watchHistory = {
    list: () => store.get(KEYS.history, []),
    add(entry) {
      const rest = watchHistory.list().filter((item) => item.name !== entry.name);
      store.set(KEYS.history, [{ ...entry, time: Date.now() }, ...rest].slice(0, HISTORY_LIMIT));
    },
  };

  // Format "currentTime|duration" is kept from v1 so existing progress survives the upgrade.
  // Keyed by file name like favorites and history: the absolute path changes whenever the library moves host.
  const progress = {
    get(name) {
      const raw = store.getRaw(KEYS.progressPrefix + name);
      if (!raw) return null;
      const [current, duration] = raw.split('|').map(Number);
      return Number.isFinite(current) ? { current, duration: Number.isFinite(duration) ? duration : 0 } : null;
    },
    percent(name) {
      const entry = progress.get(name);
      return entry && entry.duration > 0 ? (entry.current / entry.duration) * 100 : 0;
    },
    save: (name, current, duration) => store.set(KEYS.progressPrefix + name, `${current}|${duration}`),
    clear: (name) => store.remove(KEYS.progressPrefix + name),
  };

  // Folds v2 path-keyed entries ("E:\...\a.mp4", "/srv/.../a.mp4") into name keys once; the old keys are dropped,
  // so later loads find nothing to do. When two paths share a name, the first one seen wins.
  function migratePathProgress() {
    let legacyKeys = [];
    try { legacyKeys = Object.keys(localStorage).filter((key) => key.startsWith(KEYS.legacyProgressPrefix)); } catch (error) { return; }
    legacyKeys.forEach((key) => {
      const name = key.slice(KEYS.legacyProgressPrefix.length).split(/[\\/]/).pop();
      const raw = store.getRaw(key);
      if (name && raw !== null && store.getRaw(KEYS.progressPrefix + name) === null) store.set(KEYS.progressPrefix + name, raw);
      store.remove(key);
    });
  }
  migratePathProgress();

  function nameSimilarity(nameA, nameB) {
    const tokenize = (value) => value.toLowerCase().replace(/\.[^.]+$/, '').split(/[\s\-_.,()[\]]+/).filter((token) => token.length > 1);
    const tokensA = tokenize(nameA);
    const tokensB = new Set(tokenize(nameB));
    if (!tokensA.length || !tokensB.size) return 0;
    return tokensA.filter((token) => tokensB.has(token)).length / Math.max(tokensA.length, tokensB.size);
  }

  const displayTitle = (video) => video.title_custom || video.name;
  const playerHref = (video) => `player.php?path=${encodeURIComponent(video.path)}`;
  const thumbnailUrl = (name) => `${API_URL}?action=thumbnail&file=${encodeURIComponent(name)}`;

  function readListCache() {
    try {
      const raw = sessionStorage.getItem(KEYS.listCache);
      return raw ? JSON.parse(raw) : null;
    } catch (error) {
      return null;
    }
  }

  function writeListCache(videos) {
    try { sessionStorage.setItem(KEYS.listCache, JSON.stringify(videos)); } catch (error) { console.warn('[vhhub] list cache skipped', error); }
  }

  async function copyToClipboard(text) {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return;
    }
    const field = document.createElement('textarea');
    field.value = text;
    field.setAttribute('readonly', '');
    field.style.position = 'fixed';
    field.style.opacity = '0';
    document.body.appendChild(field);
    field.select();
    const copied = document.execCommand('copy');
    field.remove();
    if (!copied) throw new Error('copy_failed');
  }

  async function copyShareLink(path) {
    try {
      const { link } = await apiGet('get_share_link', { path });
      await copyToClipboard(link);
      toast('Đã copy link xem công khai. Ai có link đều xem được video này, không cần mật khẩu.');
    } catch (error) {
      toast(error instanceof ApiError ? error.message : 'Không copy được link. Trình duyệt chặn clipboard.', 'error');
    }
  }

  async function saveTitle(fileName, title) {
    const result = await apiPost('update_title', { file: fileName, title });
    return result.title ?? null;
  }

  // ═══════════════════════════════════════════════════════════
  // LIBRARY PAGE
  // ═══════════════════════════════════════════════════════════
  function initLibraryPage() {
    const grid = $('#videoGrid');
    const gridNotice = $('#gridNotice');
    const continueShelf = $('#continueShelf');
    const continueGrid = $('#continueGrid');
    const searchInput = $('#searchInput');
    const sortSelect = $('#sortSelect');
    const blurToggle = $('#blurToggle');
    const selectionBar = $('#selectionBar');
    const selectionCount = $('#selectionCount');
    const deleteSelectedBtn = $('#deleteSelected');
    const statusLine = $('#libraryStatus');

    const legacyView = { none: 'text', detail: 'list' };
    const savedView = store.getRaw(KEYS.view);
    const state = {
      videos: [],
      loaded: false,
      loadError: null,
      tab: 'all',
      view: ['grid', 'list', 'text'].includes(savedView) ? savedView : (legacyView[savedView] || 'grid'),
      query: '',
      selecting: false,
      selected: new Set(),
      visible: [],
    };

    function filteredVideos() {
      const query = state.query.trim().toLowerCase();
      const byTab = videosForTab(state.tab);
      const matching = query
        ? byTab.filter((video) => displayTitle(video).toLowerCase().includes(query) || video.name.toLowerCase().includes(query))
        : byTab;
      return ['all', 'favorites'].includes(state.tab) ? sortVideos(matching, sortSelect.value) : matching;
    }

    function videosForTab(tab) {
      if (tab === 'favorites') {
        const favoriteNames = new Set(favorites.list());
        return state.videos.filter((video) => favoriteNames.has(video.name));
      }
      if (tab === 'history') {
        const byName = new Map(state.videos.map((video) => [video.name, video]));
        return watchHistory.list().map((entry) => byName.get(entry.name)).filter(Boolean);
      }
      if (tab === 'suggest') return suggestedVideos();
      return state.videos;
    }

    function suggestedVideos() {
      const recent = watchHistory.list().slice(0, 5);
      const favoriteNames = new Set(favorites.list());
      return state.videos
        .map((video) => {
          const watched = progress.percent(video.name);
          let score = watched > 90 ? -8 : 0;
          if (favoriteNames.has(video.name)) score += 1;
          recent.forEach((entry, rank) => { score += nameSimilarity(video.name, entry.name) * (3 - rank * 0.5); });
          return { video, score: score + Math.random() * 0.5 };
        })
        .sort((a, b) => b.score - a.score)
        .slice(0, SUGGEST_LIMIT)
        .map((entry) => entry.video);
    }

    function sortVideos(videos, mode) {
      const sorted = [...videos];
      const byTitle = (a, b) => displayTitle(a).localeCompare(displayTitle(b), 'vi', { numeric: true });
      const comparators = {
        newest: (a, b) => b.mtime - a.mtime,
        oldest: (a, b) => a.mtime - b.mtime,
        largest: (a, b) => b.size - a.size,
        smallest: (a, b) => a.size - b.size,
        az: byTitle,
        za: (a, b) => byTitle(b, a),
      };
      return sorted.sort(comparators[mode] || comparators.newest);
    }

    function continueWatching() {
      const recency = new Map(watchHistory.list().map((entry) => [entry.name, entry.time]));
      return state.videos
        .filter((video) => {
          const pct = progress.percent(video.name);
          return pct >= CONTINUE_MIN_PCT && pct <= CONTINUE_MAX_PCT;
        })
        .sort((a, b) => (recency.get(b.name) || 0) - (recency.get(a.name) || 0))
        .slice(0, CONTINUE_LIMIT);
    }

    function cardHtml(video) {
      const title = displayTitle(video);
      const href = playerHref(video);
      const pct = progress.percent(video.name);
      const isFavorite = favorites.has(video.name);
      const isSelected = state.selected.has(video.name);
      const thumb = video.thumbnail_exists
        ? `<img src="${escapeHtml(thumbnailUrl(video.name))}" alt="" loading="lazy" decoding="async">`
        : '<span class="placeholder">Chưa có ảnh</span>';
      const watched = pct > 90 ? '<span class="card-watched">ĐÃ XEM</span>' : '';
      const bar = pct > 0 && pct <= 90 ? `<span class="card-progress"><span style="transform:scaleX(${(pct / 100).toFixed(3)})"></span></span>` : '';
      const clock = durationClock(video);
      return `
        <article class="card${isSelected ? ' is-selected' : ''}" data-name="${escapeHtml(video.name)}">
          <button type="button" class="card-check" data-action="select" aria-pressed="${isSelected}" aria-label="Chọn ${escapeHtml(title)}">${CHECK_ICON}</button>
          <a class="card-thumb${video.thumbnail_exists ? ' is-pending' : ''}" href="${escapeHtml(href)}" tabindex="-1" aria-hidden="true">
            ${thumb}${watched}<span class="card-badge">${escapeHtml(video.ext.toUpperCase())}</span>${durationBadge(clock)}${bar}
          </a>
          <div class="card-body">
            <a class="card-title" href="${escapeHtml(href)}" title="${escapeHtml(title)}">${escapeHtml(title)}</a>
            <span class="card-meta mono">${clock ? `<span class="card-meta-duration">${clock} · </span>` : ''}${formatBytes(video.size)} · ${formatDate(video.mtime)}</span>
            <div class="card-actions">
              <button type="button" class="icon-btn" data-action="favorite" aria-pressed="${isFavorite}" aria-label="Yêu thích">${ICONS.heart}</button>
              <button type="button" class="icon-btn" data-action="share" aria-label="Copy link chia sẻ">${ICONS.share}</button>
              <button type="button" class="icon-btn" data-action="rename" aria-label="Đổi tên">${ICONS.pencil}</button>
              <button type="button" class="icon-btn icon-btn--danger" data-action="delete" aria-label="Xóa">${ICONS.trash}</button>
            </div>
          </div>
        </article>`;
    }

    function renderSkeleton() {
      const card = '<div class="skeleton-card" aria-hidden="true"><div class="skeleton skeleton-thumb"></div><div class="skeleton skeleton-line"></div><div class="skeleton skeleton-line"></div></div>';
      grid.innerHTML = card.repeat(8);
    }

    function noticeHtml() {
      if (state.loadError) {
        return `<div class="notice notice--error"><h2>Không đọc được thư viện</h2><p>${escapeHtml(state.loadError)}</p><button type="button" class="btn" data-action="retry">Thử lại</button></div>`;
      }
      if (state.query) {
        return `<div class="notice"><h2>Không có video nào khớp “${escapeHtml(state.query)}”</h2><p>Tìm theo cả tên hiển thị lẫn tên file gốc. Thử bỏ dấu hoặc gõ ít chữ hơn.</p><button type="button" class="btn" data-action="clear-search">Xóa tìm kiếm</button></div>`;
      }
      const copy = {
        all: ['Thư viện đang trống', 'Bấm “Tải lên” để đưa video đầu tiên lên điện thoại. Video trong /storage/emulated/0/Videos cũng tự hiện ở đây.'],
        favorites: ['Chưa ghim video nào', 'Bấm biểu tượng trái tim trên thẻ video để ghim vào đây. Danh sách này chỉ lưu trên trình duyệt này.'],
        history: ['Chưa xem video nào trên trình duyệt này', 'Video bạn mở sẽ được ghi lại ở đây, tối đa 50 video gần nhất.'],
        suggest: ['Chưa đủ dữ liệu để gợi ý', 'Xem vài video trước, gợi ý dựa trên tên các video bạn vừa xem.'],
      }[state.tab];
      return `<div class="notice"><h2>${copy[0]}</h2><p>${copy[1]}</p></div>`;
    }

    function render() {
      state.visible = filteredVideos();
      grid.className = `video-grid${state.view !== 'grid' ? ` view-${state.view}` : ''}${state.selecting ? ' is-selecting' : ''}${blurToggle.checked ? ' blur-thumbs' : ''}`;
      grid.innerHTML = state.visible.map(cardHtml).join('');
      grid.setAttribute('aria-busy', 'false');
      gridNotice.innerHTML = state.visible.length === 0 ? noticeHtml() : '';
      renderContinueShelf();
      renderTabCounts();
    }

    function renderContinueShelf() {
      const items = state.tab === 'all' && !state.query && !state.selecting ? continueWatching() : [];
      continueShelf.hidden = items.length === 0;
      continueGrid.className = `video-grid video-grid--strip${blurToggle.checked ? ' blur-thumbs' : ''}`;
      continueGrid.innerHTML = items.map(cardHtml).join('');
    }

    function renderTabCounts() {
      const counts = {
        all: state.videos.length,
        favorites: videosForTab('favorites').length,
        history: videosForTab('history').length,
      };
      Object.entries(counts).forEach(([tab, count]) => {
        const element = $(`[data-count="${tab}"]`);
        if (element) element.textContent = state.loaded ? String(count) : '';
      });
    }

    async function loadVideos({ force = false } = {}) {
      const cached = force ? null : readListCache();
      if (cached) {
        state.videos = cached;
        state.loaded = true;
        render();
      } else if (!state.loaded) {
        renderSkeleton();
      }
      try {
        const videos = await apiGet('list');
        state.videos = Array.isArray(videos) ? videos : [];
        state.loaded = true;
        state.loadError = null;
        writeListCache(state.videos);
        render();
        thumbnailFiller.queue(state.videos);
      } catch (error) {
        handleLoadFailure(error, Boolean(cached));
      }
    }

    function handleLoadFailure(error, hasCachedCopy) {
      const message = error instanceof ApiError ? error.message : 'Mất kết nối tới điện thoại. Kiểm tra tunnel hoặc mạng rồi thử lại.';
      if (hasCachedCopy) {
        toast(`Đang hiện bản lưu tạm. ${message}`, 'error');
        return;
      }
      state.loadError = message;
      state.loaded = false;
      render();
    }

    async function loadStats() {
      try {
        const stats = await apiGet('stats');
        const freeClass = stats.freeBytes < LOW_DISK_BYTES ? ' class="is-low"' : '';
        statusLine.innerHTML = `<strong>${stats.count.toLocaleString('vi-VN')}</strong> video · <strong>${formatBytes(stats.totalBytes)}</strong> · <span${freeClass}>ổ còn ${formatBytes(stats.freeBytes)} trống</span>`;
      } catch (error) {
        statusLine.textContent = state.videos.length ? `${state.videos.length} video` : '';
      }
    }

    function refreshLibrary() {
      loadVideos({ force: true });
      loadStats();
    }

    // Card actions via one delegated listener (cards are re-rendered often).
    async function handleCardAction(action, video, card) {
      if (action === 'select') { toggleSelected(video.name, card); return; }
      if (action === 'favorite') {
        const added = favorites.toggle(video.name);
        $('[data-action="favorite"]', card).setAttribute('aria-pressed', String(added));
        if (state.tab === 'favorites') render(); else renderTabCounts();
        return;
      }
      if (action === 'share') { await copyShareLink(video.path); return; }
      if (action === 'rename') { await renameVideo(video); return; }
      if (action === 'delete') await deleteVideos([video.name]);
    }

    async function renameVideo(video) {
      const nextTitle = await askRename(displayTitle(video));
      if (nextTitle === null || nextTitle === displayTitle(video)) return;
      try {
        video.title_custom = await saveTitle(video.name, nextTitle);
        writeListCache(state.videos);
        render();
      } catch (error) {
        toast(error instanceof ApiError ? error.message : 'Không lưu được tên mới.', 'error');
      }
    }

    async function deleteVideos(names) {
      const single = names.length === 1;
      const label = single ? `“${displayTitle(state.videos.find((video) => video.name === names[0]) || { name: names[0] })}”` : `${names.length} video`;
      const confirmed = await confirmAction({
        title: single ? 'Xóa video này?' : `Xóa ${names.length} video?`,
        message: `${label} sẽ bị xóa khỏi điện thoại cùng ảnh thu nhỏ. Không khôi phục được.`,
        okLabel: single ? 'Xóa video' : `Xóa ${names.length} video`,
      });
      if (!confirmed) return;
      try {
        const result = single ? await apiPost('delete', { file: names[0] }) : await apiPost('delete_many', { files: names });
        const removed = new Set(names.filter((name) => !(result.errors || []).includes(name)));
        state.videos = state.videos.filter((video) => !removed.has(video.name));
        favorites.remove([...removed]);
        removed.forEach((name) => state.selected.delete(name));
        writeListCache(state.videos);
        if ((result.errors || []).length) toast(`${result.errors.length} video không xóa được (có thể nằm ngoài thư mục upload).`, 'error');
        render();
        updateSelectionBar();
        loadStats();
      } catch (error) {
        toast(error instanceof ApiError ? error.message : 'Xóa thất bại, mất kết nối tới server.', 'error');
      }
    }

    function toggleSelected(name, card) {
      if (state.selected.has(name)) state.selected.delete(name); else state.selected.add(name);
      const isSelected = state.selected.has(name);
      card.classList.toggle('is-selected', isSelected);
      $('[data-action="select"]', card).setAttribute('aria-pressed', String(isSelected));
      updateSelectionBar();
    }

    function setSelecting(enabled) {
      state.selecting = enabled;
      state.selected.clear();
      selectionBar.hidden = !enabled;
      $('#selectMode').setAttribute('aria-pressed', String(enabled));
      render();
      updateSelectionBar();
    }

    function updateSelectionBar() {
      selectionCount.textContent = `${state.selected.size} video đã chọn`;
      deleteSelectedBtn.disabled = state.selected.size === 0;
    }

    function onGridClick(event) {
      const actionTarget = event.target.closest('[data-action]');
      if (actionTarget?.dataset.action === 'retry') { state.loadError = null; refreshLibrary(); return; }
      if (actionTarget?.dataset.action === 'clear-search') { searchInput.value = ''; state.query = ''; render(); return; }
      const card = event.target.closest('.card');
      if (!card) return;
      const video = state.videos.find((item) => item.name === card.dataset.name);
      if (!video) return;
      if (state.selecting) {
        event.preventDefault();
        toggleSelected(video.name, card);
        return;
      }
      if (!actionTarget) return;
      event.preventDefault();
      handleCardAction(actionTarget.dataset.action, video, card);
    }

    // Images report load/error per element; capture phase lets one listener cover every card.
    function onThumbSettled(event) {
      if (event.target.tagName !== 'IMG') return;
      const wrapper = event.target.closest('.card-thumb');
      wrapper?.classList.remove('is-pending');
      if (event.type === 'load') event.target.classList.add('is-loaded');
      else event.target.replaceWith(Object.assign(document.createElement('span'), { className: 'placeholder', textContent: 'Lỗi ảnh' }));
    }

    function bindToolbar() {
      $$('.tab').forEach((tab) => tab.addEventListener('click', () => {
        state.tab = tab.dataset.tab;
        $$('.tab').forEach((other) => other.setAttribute('aria-selected', String(other === tab)));
        render();
      }));
      $$('[data-view]').forEach((button) => button.addEventListener('click', () => {
        state.view = button.dataset.view;
        store.set(KEYS.view, state.view);
        $$('[data-view]').forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
        render();
      }));
      $$('[data-view]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.view === state.view)));
      sortSelect.addEventListener('change', render);
      blurToggle.checked = store.getRaw(KEYS.blur) === 'true';
      blurToggle.addEventListener('change', () => { store.set(KEYS.blur, String(blurToggle.checked)); render(); });
      searchInput.addEventListener('input', debounce(() => { state.query = searchInput.value; render(); }, 180));
    }

    function bindSearchShortcuts() {
      const searchBox = $('#searchBox');
      const toggle = $('#searchToggle');
      toggle.addEventListener('click', () => {
        const open = searchBox.classList.toggle('is-open');
        toggle.setAttribute('aria-expanded', String(open));
        if (open) searchInput.focus();
      });
      document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || isTypingTarget(event.target) || document.querySelector('dialog[open]')) return;
        event.preventDefault();
        searchBox.classList.add('is-open');
        searchInput.focus();
      });
      $('#searchHint').hidden = window.matchMedia('(hover: none)').matches;
    }

    function bindSelection() {
      $('#selectMode').addEventListener('click', () => setSelecting(!state.selecting));
      $('#selectDone').addEventListener('click', () => setSelecting(false));
      $('#selectAll').addEventListener('click', () => { state.visible.forEach((video) => state.selected.add(video.name)); render(); updateSelectionBar(); });
      $('#selectNone').addEventListener('click', () => { state.selected.clear(); render(); updateSelectionBar(); });
      deleteSelectedBtn.addEventListener('click', () => deleteVideos([...state.selected]));
    }

    const thumbnailFiller = createThumbnailFiller((name) => {
      const video = state.videos.find((item) => item.name === name);
      if (video) video.thumbnail_exists = true;
      writeListCache(state.videos);
      $$(`.card[data-name="${CSS.escape(name)}"] .card-thumb`).forEach((wrapper) => {
        wrapper.querySelector('.placeholder')?.remove();
        const img = Object.assign(document.createElement('img'), { alt: '', decoding: 'async', src: `${thumbnailUrl(name)}&t=${Date.now()}` });
        wrapper.prepend(img);
      });
    });

    [grid, continueGrid, gridNotice].forEach((element) => element.addEventListener('click', onGridClick));
    [grid, continueGrid].forEach((element) => {
      element.addEventListener('load', onThumbSettled, true);
      element.addEventListener('error', onThumbSettled, true);
    });
    bindToolbar();
    bindSearchShortcuts();
    bindSelection();
    initUploader({ onFileStored: refreshLibrary });
    loadVideos();
    loadStats();
  }

  function isTypingTarget(element) {
    return element instanceof HTMLElement && (element.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName));
  }

  // Server-side ffmpeg makes thumbnails for new uploads. This only backfills old browser-decodable files,
  // two at a time, by grabbing a frame in a hidden <video>.
  function createThumbnailFiller(onCreated) {
    const DECODABLE = ['mp4', 'm4v', 'webm', 'mov'];
    const MAX_PARALLEL = 2;
    const FRAME_TIMEOUT_MS = 20000;
    const pending = [];
    const seen = new Set();
    let active = 0;

    function queue(videos) {
      videos
        .filter((video) => !video.thumbnail_exists && DECODABLE.includes(video.ext) && !seen.has(video.name))
        .forEach((video) => { seen.add(video.name); pending.push(video); });
      pump();
    }

    function pump() {
      while (active < MAX_PARALLEL && pending.length) {
        const video = pending.shift();
        active += 1;
        captureFrame(video)
          .then((dataUrl) => uploadFrame(video.name, dataUrl))
          .then(() => onCreated(video.name))
          .catch((error) => console.info('[vhhub] thumbnail skipped', video.name, error.message))
          .finally(() => { active -= 1; pump(); });
      }
    }

    function captureFrame(video) {
      return new Promise((resolve, reject) => {
        const element = Object.assign(document.createElement('video'), { muted: true, playsInline: true, preload: 'metadata' });
        const timer = setTimeout(() => finish(new Error('timeout')), FRAME_TIMEOUT_MS);
        function finish(error, dataUrl) {
          clearTimeout(timer);
          element.removeAttribute('src');
          element.load();
          if (error) reject(error); else resolve(dataUrl);
        }
        element.addEventListener('loadedmetadata', () => { element.currentTime = Math.min(Math.max(element.duration * 0.1, 1), 30); }, { once: true });
        element.addEventListener('seeked', () => {
          try { finish(null, drawFrame(element)); } catch (error) { finish(error); }
        }, { once: true });
        element.addEventListener('error', () => finish(new Error('decode_failed')), { once: true });
        element.src = `${API_URL}?action=stream&path=${encodeURIComponent(video.path)}`;
      });
    }

    function drawFrame(element) {
      const scale = Math.min(1, 640 / Math.max(element.videoWidth, element.videoHeight));
      const canvas = document.createElement('canvas');
      canvas.width = Math.round(element.videoWidth * scale);
      canvas.height = Math.round(element.videoHeight * scale);
      if (!canvas.width || !canvas.height) throw new Error('no_video_track');
      canvas.getContext('2d').drawImage(element, 0, 0, canvas.width, canvas.height);
      return canvas.toDataURL('image/jpeg', 0.82);
    }

    async function uploadFrame(name, dataUrl) {
      const body = new FormData();
      body.append('file', name);
      body.append('image', dataUrl);
      const response = await fetch(`${API_URL}?action=upload_thumbnail`, { method: 'POST', body, credentials: 'same-origin' });
      await parseApiResponse(response);
    }

    return { queue };
  }

  // ═══════════════════════════════════════════════════════════
  // UPLOADER
  // Protocol v2: init (dedup id, resume list, conflict) → raw chunks at fixed offsets → finalize (rename, no merge).
  // ═══════════════════════════════════════════════════════════
  const UPLOAD_MAX_INFLIGHT = 3;     // php-fpm has 8 workers; leave room for browsing while uploading
  const UPLOAD_MAX_ATTEMPTS = 6;
  const UPLOAD_CHUNK_TIMEOUT_MS = 180000;
  const UPLOAD_SPEED_WINDOW_MS = 6000;
  const RETRYABLE_STATUS = new Set([0, 408, 425, 429, 500, 502, 503, 504, 520, 522, 524]);
  const STATE_LABEL = {
    queued: 'Chờ', preparing: 'Kiểm tra', uploading: 'Đang tải', finalizing: 'Ghép file',
    done: 'Xong', skipped: 'Bỏ qua', paused: 'Tạm dừng', error: 'Lỗi',
  };

  function initUploader({ onFileStored }) {
    const dialog = $('#uploadDialog');
    const queueList = $('#uploadQueue');
    const summary = $('#uploadSummary');
    const tray = $('#uploadTray');
    const fileInput = $('#fileInput');
    const dropzone = $('#dropzone');
    const buttons = Object.fromEntries($$('[data-upload]', dialog).map((button) => [button.dataset.upload, button]));

    const items = [];
    const activeRequests = new Set();
    const speedSamples = [];
    let running = false;
    let stopRequested = false;
    let wakeLock = null;
    let renderQueued = false;

    function addFiles(fileList) {
      let rejected = 0;
      Array.from(fileList).forEach((file) => {
        const extension = file.name.split('.').pop().toLowerCase();
        if (!VIDEO_EXTENSIONS.includes(extension)) { rejected += 1; return; }
        const duplicate = items.some((item) => item.file.name === file.name && item.file.size === file.size && !['done', 'skipped'].includes(item.state));
        if (duplicate) return;
        items.push(createItem(file));
      });
      if (rejected) toast(`Bỏ qua ${rejected} file không phải video (chỉ nhận ${VIDEO_EXTENSIONS.join(', ').toUpperCase()}).`, 'error');
      renderQueue();
    }

    function createItem(file) {
      const element = document.createElement('li');
      element.className = 'upload-item';
      element.innerHTML = `
        <div class="upload-item-row">
          <span class="upload-item-name" title="${escapeHtml(file.name)}">${escapeHtml(file.name)}</span>
          <span class="upload-item-state mono"></span>
          <button type="button" class="icon-btn" data-remove aria-label="Bỏ ${escapeHtml(file.name)} khỏi danh sách">${ICONS.close}</button>
        </div>
        <div class="meter"><span></span></div>
        <p class="upload-item-error" hidden></p>`;
      const item = {
        file, element, state: 'queued', uploadId: null, chunkSize: 0, totalChunks: 0,
        pending: [], completed: new Set(), inflightBytes: new Map(), bytesDone: 0, error: '',
      };
      $('[data-remove]', element).addEventListener('click', () => removeItem(item));
      queueList.appendChild(element);
      return item;
    }

    async function removeItem(item) {
      if (['uploading', 'preparing', 'finalizing'].includes(item.state)) return;
      items.splice(items.indexOf(item), 1);
      item.element.remove();
      renderQueue();
      if (item.uploadId && !['done', 'skipped'].includes(item.state)) {
        try { await apiPost('upload_abort', { uploadId: item.uploadId }); } catch (error) { console.warn('[vhhub] abort failed, server GC will clean it', error); }
      }
    }

    function itemPercent(item) {
      if (item.state === 'done') return 100;
      const inflight = [...item.inflightBytes.values()].reduce((sum, bytes) => sum + bytes, 0);
      return item.file.size ? Math.min(100, ((item.bytesDone + inflight) / item.file.size) * 100) : 0;
    }

    function renderItem(item) {
      const { element } = item;
      element.dataset.state = item.state;
      const percent = Math.floor(itemPercent(item));
      const showPercent = ['paused', 'error'].includes(item.state) && percent > 0;
      $('.upload-item-state', element).textContent = item.state === 'uploading'
        ? `${percent}% · ${formatBytes(item.file.size)}`
        : `${STATE_LABEL[item.state]}${showPercent ? ` ${percent}%` : ''} · ${formatBytes(item.file.size)}`;
      $('.meter span', element).style.transform = `scaleX(${(itemPercent(item) / 100).toFixed(4)})`;
      $('[data-remove]', element).hidden = ['uploading', 'preparing', 'finalizing'].includes(item.state);
      const errorLine = $('.upload-item-error', element);
      errorLine.hidden = !item.error;
      errorLine.textContent = item.error;
    }

    function totals() {
      const active = items.filter((item) => !['skipped'].includes(item.state));
      const totalBytes = active.reduce((sum, item) => sum + item.file.size, 0);
      const sentBytes = active.reduce((sum, item) => sum + (itemPercent(item) / 100) * item.file.size, 0);
      return { totalBytes, sentBytes, done: items.filter((item) => item.state === 'done').length, failed: items.filter((item) => item.state === 'error').length };
    }

    function currentSpeed() {
      const now = performance.now();
      while (speedSamples.length && now - speedSamples[0].at > UPLOAD_SPEED_WINDOW_MS) speedSamples.shift();
      if (speedSamples.length < 2) return 0;
      const bytes = speedSamples.reduce((sum, sample) => sum + sample.bytes, 0);
      return bytes / ((now - speedSamples[0].at) / 1000);
    }

    function renderQueue() {
      renderQueued = false;
      items.forEach(renderItem);
      const { totalBytes, sentBytes, done, failed } = totals();
      const hasWork = items.some((item) => ['queued', 'paused', 'error'].includes(item.state));
      buttons.start.hidden = running || !hasWork;
      buttons.start.textContent = items.some((item) => ['paused', 'error'].includes(item.state)) ? 'Tải tiếp' : 'Bắt đầu tải';
      buttons.stop.hidden = !running;
      buttons.clear.hidden = running || items.length === 0;
      const speed = currentSpeed();
      const eta = speed > 0 ? formatDuration((totalBytes - sentBytes) / speed) : '';
      summary.textContent = items.length === 0 ? ''
        : running ? `${formatBytes(speed)}/s${eta ? ` · còn ${eta}` : ''} · ${done}/${items.length} xong`
          : `${items.length} file · ${formatBytes(totalBytes)}${failed ? ` · ${failed} lỗi` : ''}`;
      tray.hidden = !running || dialog.open;
      $('#uploadTrayText').textContent = `Đang tải ${done}/${items.length} · ${Math.floor(totalBytes ? (sentBytes / totalBytes) * 100 : 0)}%${speed > 0 ? ` · ${formatBytes(speed)}/s` : ''}`;
      $('#uploadTrayMeter').style.transform = `scaleX(${totalBytes ? (sentBytes / totalBytes).toFixed(4) : 0})`;
    }

    function scheduleRender() {
      if (renderQueued) return;
      renderQueued = true;
      requestAnimationFrame(renderQueue);
    }

    async function prepareItem(item, conflictPolicy) {
      item.state = 'preparing';
      item.error = '';
      scheduleRender();
      const meta = { fileName: item.file.name, size: item.file.size, lastModified: item.file.lastModified };
      let session;
      try {
        session = await apiPost('upload_init', { ...meta, conflict: conflictPolicy });
      } catch (error) {
        if (!(error instanceof ApiError) || error.code !== 'conflict') throw error;
        const choice = await askConflict(item.file.name);
        if (choice === 'skip') { item.state = 'skipped'; return; }
        session = await apiPost('upload_init', { ...meta, conflict: choice });
      }
      if (session.skipped) { item.state = 'skipped'; return; }
      applySession(item, session);
    }

    function applySession(item, session) {
      const received = new Set(session.received || []);
      item.uploadId = session.uploadId;
      item.chunkSize = session.chunkSize;
      item.totalChunks = session.totalChunks;
      item.completed = received;
      item.pending = Array.from({ length: session.totalChunks }, (_, index) => index).filter((index) => !received.has(index));
      item.bytesDone = [...received].reduce((sum, index) => sum + chunkLength(item, index), 0);
      item.state = 'uploading';
    }

    const chunkLength = (item, index) => Math.min(item.chunkSize, item.file.size - index * item.chunkSize);

    function sendChunk(item, index) {
      return new Promise((resolve, reject) => {
        const start = index * item.chunkSize;
        const request = new XMLHttpRequest();
        activeRequests.add(request);
        request.open('POST', apiUrl('upload_chunk', { id: item.uploadId, index }));
        request.timeout = UPLOAD_CHUNK_TIMEOUT_MS;
        request.setRequestHeader('Content-Type', 'application/octet-stream');
        let lastLoaded = 0;
        request.upload.onprogress = (event) => {
          speedSamples.push({ at: performance.now(), bytes: event.loaded - lastLoaded });
          lastLoaded = event.loaded;
          item.inflightBytes.set(index, event.loaded);
          scheduleRender();
        };
        const settle = (error) => {
          activeRequests.delete(request);
          item.inflightBytes.delete(index);
          if (error) reject(error); else resolve();
        };
        request.onload = () => settle(request.status >= 200 && request.status < 300 ? null : xhrError(request));
        request.onerror = () => settle(new ApiError(0, 'network', 'Mất kết nối khi đang gửi.'));
        request.ontimeout = () => settle(new ApiError(0, 'timeout', 'Gửi chunk quá lâu, đang thử lại.'));
        request.onabort = () => settle(new ApiError(-1, 'aborted', 'Đã dừng.'));
        request.send(item.file.slice(start, start + item.chunkSize));
      });
    }

    function xhrError(request) {
      try {
        const payload = JSON.parse(request.responseText);
        return new ApiError(request.status, payload.error || `http_${request.status}`, payload.message || describeHttpStatus(request.status));
      } catch (error) {
        return new ApiError(request.status, `http_${request.status}`, describeHttpStatus(request.status));
      }
    }

    async function sendChunkWithRetry(item, index) {
      for (let attempt = 1; ; attempt += 1) {
        try {
          await sendChunk(item, index);
          return;
        } catch (error) {
          const retryable = RETRYABLE_STATUS.has(error.status) && error.code !== 'aborted';
          if (!retryable || attempt >= UPLOAD_MAX_ATTEMPTS || stopRequested) throw error;
          await sleep(Math.min(1000 * 2 ** (attempt - 1), 15000));
        }
      }
    }

    function nextChunk() {
      for (const item of items) {
        if (item.state === 'uploading' && item.pending.length) return { item, index: item.pending.shift() };
      }
      return null;
    }

    async function chunkWorker() {
      for (let job = nextChunk(); job && !stopRequested; job = nextChunk()) {
        const { item, index } = job;
        try {
          await sendChunkWithRetry(item, index);
          item.completed.add(index);
          item.bytesDone += chunkLength(item, index);
          if (item.completed.size === item.totalChunks) await finalizeItem(item);
        } catch (error) {
          failChunk(item, index, error);
        }
        scheduleRender();
      }
    }

    function failChunk(item, index, error) {
      if (error.code === 'aborted' || stopRequested) {
        item.pending.unshift(index);
        return;
      }
      item.state = 'error';
      item.pending = [];
      item.error = error.code === 'no_session'
        ? 'Phiên tải trên server đã hết hạn. Bấm “Tải tiếp” để bắt đầu lại file này.'
        : error.message;
    }

    async function finalizeItem(item) {
      item.state = 'finalizing';
      scheduleRender();
      try {
        await apiPost('upload_finalize', { uploadId: item.uploadId });
        item.state = 'done';
      } catch (error) {
        item.state = 'error';
        item.error = error.message;
      }
    }

    async function prepareAll(conflictPolicy) {
      for (const item of items) {
        if (stopRequested) return;
        if (!['queued', 'paused', 'error'].includes(item.state)) continue;
        try {
          await prepareItem(item, conflictPolicy);
        } catch (error) {
          item.state = 'error';
          item.error = error instanceof ApiError ? error.message : 'Không liên lạc được server.';
        }
        scheduleRender();
      }
    }

    async function start() {
      if (running) return;
      running = true;
      stopRequested = false;
      await holdWakeLock();
      renderQueue();
      const conflictPolicy = $('input[name="conflict"]:checked', dialog)?.value || 'ask';
      await prepareAll(conflictPolicy);
      // A resumed session can already hold every chunk (connection dropped right before finalize):
      // no worker would ever pick it up, so finalize those directly.
      for (const item of items) {
        if (!stopRequested && item.state === 'uploading' && item.totalChunks > 0 && item.completed.size === item.totalChunks) {
          await finalizeItem(item);
        }
      }
      await Promise.all(Array.from({ length: UPLOAD_MAX_INFLIGHT }, chunkWorker));
      finishRun();
    }

    function finishRun() {
      items.filter((item) => ['uploading', 'preparing'].includes(item.state)).forEach((item) => { item.state = 'paused'; });
      running = false;
      releaseWakeLock();
      renderQueue();
      const { done, failed } = totals();
      if (failed) toast(`${failed} file lỗi. Bấm “Tải tiếp”, phần đã lên không phải gửi lại.`, 'error');
      else if (!stopRequested && done && !dialog.open) toast(`Đã tải xong ${done} video.`);
      if (done) onFileStored();
    }

    function stop() {
      stopRequested = true;
      activeRequests.forEach((request) => request.abort());
    }

    async function holdWakeLock() {
      if (!('wakeLock' in navigator)) return;
      try {
        wakeLock = await navigator.wakeLock.request('screen');
      } catch (error) {
        console.info('[vhhub] wake lock unavailable', error.message);
      }
    }

    function releaseWakeLock() {
      wakeLock?.release().catch((error) => console.info('[vhhub] wake lock release', error.message));
      wakeLock = null;
    }

    function bindDropzone() {
      ['dragenter', 'dragover'].forEach((type) => dropzone.addEventListener(type, (event) => { event.preventDefault(); dropzone.classList.add('is-over'); }));
      ['dragleave', 'drop'].forEach((type) => dropzone.addEventListener(type, () => dropzone.classList.remove('is-over')));
      dropzone.addEventListener('drop', (event) => { event.preventDefault(); addFiles(event.dataTransfer.files); });
      fileInput.addEventListener('change', () => { addFiles(fileInput.files); fileInput.value = ''; });
    }

    function bindControls() {
      $('#openUpload').addEventListener('click', () => { dialog.showModal(); renderQueue(); });
      tray.addEventListener('click', () => { dialog.showModal(); renderQueue(); });
      buttons.minimize.addEventListener('click', () => dialog.close());
      buttons.close.addEventListener('click', () => dialog.close());
      dialog.addEventListener('close', renderQueue);
      buttons.start.addEventListener('click', start);
      buttons.stop.addEventListener('click', stop);
      buttons.clear.addEventListener('click', () => {
        items.filter((item) => !['uploading', 'preparing', 'finalizing'].includes(item.state)).forEach(removeItem);
      });
      window.addEventListener('beforeunload', (event) => {
        if (!running) return;
        event.preventDefault();
        event.returnValue = '';
      });
      document.addEventListener('visibilitychange', () => {
        // The browser silently releases the lock when the tab is hidden; the sentinel object stays around.
        if (running && document.visibilityState === 'visible' && (!wakeLock || wakeLock.released)) holdWakeLock();
      });
    }

    bindDropzone();
    bindControls();
  }

  // ═══════════════════════════════════════════════════════════
  // PLAYER PAGE
  // ═══════════════════════════════════════════════════════════
  const SEEK_STEP_SECONDS = 10;
  const VOLUME_STEP = 0.1;
  const IDLE_HIDE_MS = 2500;
  const DOUBLE_TAP_MS = 300;
  const PROGRESS_SAVE_MS = 5000;
  const SPEEDS = [1, 1.25, 1.5, 2, 0.5, 0.75];

  function initPlayerPage() {
    const bootElement = $('#playerBoot');
    if (!bootElement) return;
    const boot = JSON.parse(bootElement.textContent);
    const video = $('#video');
    const stage = $('#stage');
    const ui = {
      play: $('#playBtn'), mute: $('#muteBtn'), volume: $('#volume'), time: $('#timeText'),
      speed: $('#speedBtn'), pip: $('#pipBtn'), fullscreen: $('#fsBtn'), seek: $('#seek'),
      played: $('#seekPlayed'), buffered: $('#seekBuffered'), tip: $('#seekTip'),
      error: $('#stageError'), errorText: $('#stageErrorText'),
    };

    $('#sizeText').textContent = formatBytes(Number($('#sizeText').dataset.bytes));
    watchHistory.add({ name: boot.file, path: boot.path, title: boot.title });

    const controls = createPlaybackControls(video, stage, ui, boot);
    bindPlayerKeyboard(video, controls);
    bindWatchActions(boot);
    persistProgress(video, boot.file);
    renderUpNext(boot);
  }

  function createPlaybackControls(video, stage, ui, boot) {
    let idleTimer = 0;
    let scrubbing = false;
    let speedIndex = 0;

    const toggleIcon = (button, showName) => $$('[data-icon]', button).forEach((icon) => { icon.hidden = icon.dataset.icon !== showName; });

    function togglePlay() {
      if (video.paused || video.ended) {
        video.play().catch((error) => toast(`Không phát được: ${error.message}`, 'error'));
      } else {
        video.pause();
      }
    }

    function seekBy(seconds) {
      if (!Number.isFinite(video.duration)) return;
      video.currentTime = Math.min(Math.max(video.currentTime + seconds, 0), video.duration);
      const flash = seconds < 0 ? $('#flashBack') : $('#flashFwd');
      flash.classList.remove('is-shown');
      void flash.offsetWidth; // restart the CSS animation
      flash.classList.add('is-shown');
    }

    function setVolume(level) {
      video.volume = Math.min(Math.max(level, 0), 1);
      video.muted = video.volume === 0;
    }

    function syncTime() {
      const duration = Number.isFinite(video.duration) ? video.duration : 0;
      if (!scrubbing) ui.played.style.transform = `scaleX(${duration ? video.currentTime / duration : 0})`;
      ui.time.textContent = `${formatTime(video.currentTime)} / ${formatTime(duration)}`;
      ui.seek.setAttribute('aria-valuemax', String(Math.floor(duration)));
      ui.seek.setAttribute('aria-valuenow', String(Math.floor(video.currentTime)));
      ui.seek.setAttribute('aria-valuetext', `${formatTime(video.currentTime)} trên ${formatTime(duration)}`);
    }

    function syncBuffered() {
      const { buffered, duration, currentTime } = video;
      if (!Number.isFinite(duration) || duration === 0) return;
      for (let range = 0; range < buffered.length; range += 1) {
        if (buffered.start(range) <= currentTime && currentTime <= buffered.end(range)) {
          ui.buffered.style.transform = `scaleX(${buffered.end(range) / duration})`;
          return;
        }
      }
    }

    function syncVolume() {
      toggleIcon(ui.mute, video.muted || video.volume === 0 ? 'mute' : 'volume');
      ui.mute.setAttribute('aria-label', video.muted ? 'Bật tiếng' : 'Tắt tiếng');
      ui.volume.value = video.muted ? '0' : String(video.volume);
      store.set(KEYS.volume, String(video.volume));
    }

    function wake() {
      stage.classList.remove('is-idle');
      clearTimeout(idleTimer);
      idleTimer = setTimeout(() => { if (!video.paused) stage.classList.add('is-idle'); }, IDLE_HIDE_MS);
    }

    function ratioFromPointer(event) {
      const rect = ui.seek.getBoundingClientRect();
      return Math.min(Math.max((event.clientX - rect.left) / rect.width, 0), 1);
    }

    function bindSeekBar() {
      ui.seek.addEventListener('pointerdown', (event) => {
        if (!Number.isFinite(video.duration)) return;
        scrubbing = true;
        ui.seek.setPointerCapture(event.pointerId);
        ui.played.style.transform = `scaleX(${ratioFromPointer(event)})`;
      });
      ui.seek.addEventListener('pointermove', (event) => {
        const ratio = ratioFromPointer(event);
        ui.tip.textContent = formatTime(ratio * (video.duration || 0));
        ui.tip.style.left = `${ratio * 100}%`;
        if (scrubbing) ui.played.style.transform = `scaleX(${ratio})`;
      });
      ui.seek.addEventListener('pointerup', (event) => {
        if (!scrubbing) return;
        scrubbing = false;
        video.currentTime = ratioFromPointer(event) * video.duration;
      });
      ui.seek.addEventListener('pointercancel', () => { scrubbing = false; });
      ui.seek.addEventListener('keydown', (event) => {
        const steps = { ArrowLeft: -5, ArrowRight: 5, PageDown: -60, PageUp: 60 };
        if (event.key in steps) { event.preventDefault(); event.stopPropagation(); seekBy(steps[event.key]); }
        if (event.key === 'Home') { event.preventDefault(); video.currentTime = 0; }
        if (event.key === 'End' && Number.isFinite(video.duration)) { event.preventDefault(); video.currentTime = video.duration - 1; }
      });
    }

    function bindStageGestures() {
      let lastTap = { at: 0, side: '' };
      stage.addEventListener('pointermove', wake);
      video.addEventListener('click', (event) => {
        if (event.pointerType === 'mouse' || !event.pointerType) { togglePlay(); return; }
        const rect = video.getBoundingClientRect();
        const third = (event.clientX - rect.left) / rect.width;
        const side = third < 1 / 3 ? 'back' : third > 2 / 3 ? 'fwd' : 'mid';
        const now = performance.now();
        if (side !== 'mid' && lastTap.side === side && now - lastTap.at < DOUBLE_TAP_MS) {
          seekBy(side === 'back' ? -SEEK_STEP_SECONDS : SEEK_STEP_SECONDS);
          lastTap = { at: 0, side: '' };
          return;
        }
        const controlsWereHidden = stage.classList.contains('is-idle');
        lastTap = { at: now, side };
        wake();
        if (!controlsWereHidden && side === 'mid') togglePlay();
      });
    }

    function showError() {
      stage.classList.remove('is-buffering');
      const playable = ['video/mp4', 'video/webm'].includes(boot.mime);
      ui.errorText.textContent = playable
        ? 'Không tải được video. Server trên điện thoại có thể đang khởi động lại hoặc mất kết nối. Tải lại trang sau ít giây.'
        : `Trình duyệt này không phát được định dạng ${boot.ext.toUpperCase()}. Thử Safari trên iPhone, VLC, hoặc tải file về máy.`;
      ui.error.hidden = false;
    }

    async function toggleFullscreen() {
      try {
        if (document.fullscreenElement || document.webkitFullscreenElement) {
          await (document.exitFullscreen || document.webkitExitFullscreen).call(document);
        } else if (stage.requestFullscreen || stage.webkitRequestFullscreen) {
          await (stage.requestFullscreen || stage.webkitRequestFullscreen).call(stage);
          // Orientation lock only exists on some mobile browsers; refusing it is normal, not an error.
          screen.orientation?.lock?.('landscape')?.catch((error) => console.info('[vhhub] orientation lock', error.message));
        } else if (video.webkitEnterFullscreen) {
          video.webkitEnterFullscreen(); // iOS Safari only allows fullscreen on <video>
        }
      } catch (error) {
        toast('Trình duyệt không cho mở toàn màn hình.', 'error');
      }
    }

    async function togglePip() {
      try {
        if (document.pictureInPictureElement) await document.exitPictureInPicture();
        else await video.requestPictureInPicture();
      } catch (error) {
        toast('Không mở được cửa sổ nổi.', 'error');
      }
    }

    function cycleSpeed() {
      speedIndex = (speedIndex + 1) % SPEEDS.length;
      video.playbackRate = SPEEDS[speedIndex];
      ui.speed.textContent = `${SPEEDS[speedIndex]}x`;
      ui.speed.setAttribute('aria-label', `Tốc độ phát ${SPEEDS[speedIndex]}x`);
    }

    function bindMediaEvents() {
      video.addEventListener('play', () => { toggleIcon(ui.play, 'pause'); ui.play.setAttribute('aria-label', 'Tạm dừng'); wake(); });
      video.addEventListener('pause', () => { toggleIcon(ui.play, 'play'); ui.play.setAttribute('aria-label', 'Phát'); stage.classList.remove('is-idle'); });
      video.addEventListener('waiting', () => stage.classList.add('is-buffering'));
      ['playing', 'canplay', 'seeked'].forEach((type) => video.addEventListener(type, () => stage.classList.remove('is-buffering')));
      video.addEventListener('timeupdate', syncTime);
      video.addEventListener('progress', syncBuffered);
      video.addEventListener('durationchange', syncTime);
      video.addEventListener('volumechange', syncVolume);
      video.addEventListener('error', showError);
      $('source', video)?.addEventListener('error', showError);
      document.addEventListener('fullscreenchange', () => toggleIcon(ui.fullscreen, document.fullscreenElement ? 'shrink' : 'expand'));
    }

    function bindButtons() {
      ui.play.addEventListener('click', togglePlay);
      ui.mute.addEventListener('click', () => { video.muted = !video.muted; if (!video.muted && video.volume === 0) video.volume = 0.5; });
      ui.volume.addEventListener('input', () => setVolume(Number(ui.volume.value)));
      ui.speed.addEventListener('click', cycleSpeed);
      ui.fullscreen.addEventListener('click', toggleFullscreen);
      if (document.pictureInPictureEnabled) ui.pip.addEventListener('click', togglePip); else ui.pip.hidden = true;
    }

    const savedVolume = Number(store.getRaw(KEYS.volume));
    if (store.getRaw(KEYS.volume) !== null && Number.isFinite(savedVolume)) video.volume = Math.min(Math.max(savedVolume, 0), 1);
    bindMediaEvents();
    bindButtons();
    bindSeekBar();
    bindStageGestures();
    syncVolume();

    return { togglePlay, seekBy, setVolume, toggleFullscreen, toggleMute: () => { video.muted = !video.muted; }, wake };
  }

  function bindPlayerKeyboard(video, controls) {
    document.addEventListener('keydown', (event) => {
      if (isTypingTarget(event.target) || document.querySelector('dialog[open]') || event.ctrlKey || event.metaKey || event.altKey) return;
      const key = event.key.toLowerCase();
      const actions = {
        ' ': controls.togglePlay, k: controls.togglePlay,
        arrowleft: () => controls.seekBy(-SEEK_STEP_SECONDS), j: () => controls.seekBy(-SEEK_STEP_SECONDS),
        arrowright: () => controls.seekBy(SEEK_STEP_SECONDS), l: () => controls.seekBy(SEEK_STEP_SECONDS),
        arrowup: () => controls.setVolume(video.volume + VOLUME_STEP),
        arrowdown: () => controls.setVolume(video.volume - VOLUME_STEP),
        f: controls.toggleFullscreen, m: controls.toggleMute,
      };
      if (/^[0-9]$/.test(key) && Number.isFinite(video.duration)) {
        video.currentTime = (Number(key) / 10) * video.duration;
      } else if (actions[key]) {
        if (key === ' ' && event.target instanceof HTMLButtonElement) return; // let the focused button handle Space
        actions[key]();
      } else {
        return;
      }
      event.preventDefault();
      controls.wake();
    });
  }

  function persistProgress(video, name) {
    let resumed = false;
    const save = () => {
      if (!Number.isFinite(video.duration) || video.currentTime <= 0) return;
      if (video.currentTime / video.duration > CONTINUE_MAX_PCT / 100) progress.clear(name);
      else progress.save(name, video.currentTime, video.duration);
    };
    video.addEventListener('loadedmetadata', () => {
      const saved = progress.get(name);
      if (resumed || !saved || saved.current < 5 || saved.current > video.duration - 10) return;
      resumed = true;
      video.currentTime = saved.current;
      toast(`Xem tiếp từ ${formatTime(saved.current)}. Bấm 0 để xem lại từ đầu.`);
    });
    const timer = setInterval(() => { if (!video.paused) save(); }, PROGRESS_SAVE_MS);
    video.addEventListener('pause', save);
    video.addEventListener('ended', () => progress.clear(name));
    window.addEventListener('pagehide', () => {
      save();
      clearInterval(timer);
      // Drop the media connection right away so the phone's php-fpm worker is not held by a dead tab.
      video.pause();
      video.removeAttribute('src');
      $$('source', video).forEach((source) => source.removeAttribute('src'));
      video.load();
    });
  }

  function bindWatchActions(boot) {
    const favoriteButton = $('#favBtn');
    const titleElement = $('#watchTitle');
    favoriteButton.setAttribute('aria-pressed', String(favorites.has(boot.file)));
    favoriteButton.addEventListener('click', () => favoriteButton.setAttribute('aria-pressed', String(favorites.toggle(boot.file))));
    $('#shareBtn').addEventListener('click', () => copyShareLink(boot.path));
    $('#renameBtn').addEventListener('click', async () => {
      const nextTitle = await askRename(titleElement.textContent);
      if (nextTitle === null || nextTitle === titleElement.textContent) return;
      try {
        const saved = await saveTitle(boot.file, nextTitle);
        titleElement.textContent = saved || boot.file;
        document.title = `${titleElement.textContent} · VHHub`;
        const cached = readListCache();
        const entry = cached?.find((item) => item.name === boot.file);
        if (entry) { entry.title_custom = saved; writeListCache(cached); }
      } catch (error) {
        toast(error instanceof ApiError ? error.message : 'Không lưu được tên mới.', 'error');
      }
    });
  }

  async function renderUpNext(boot) {
    const list = $('#upNext');
    let videos = readListCache();
    try {
      if (!videos) {
        videos = await apiGet('list');
        writeListCache(videos);
      }
    } catch (error) {
      list.innerHTML = '<li class="mono">Không tải được danh sách gợi ý.</li>';
      return;
    }
    const picks = videos
      .filter((video) => video.name !== boot.file)
      .map((video) => ({ video, score: nameSimilarity(boot.file, video.name) * 4 - (progress.percent(video.name) > 90 ? 2 : 0) + Math.random() * 0.3 }))
      .sort((a, b) => b.score - a.score)
      .slice(0, SUGGEST_LIMIT)
      .map(({ video }) => video);
    list.innerHTML = picks.map((video) => `
      <li><a href="${escapeHtml(playerHref(video))}">
        <span class="card-thumb">${video.thumbnail_exists ? `<img src="${escapeHtml(thumbnailUrl(video.name))}" alt="" loading="lazy" decoding="async" class="is-loaded">` : '<span class="placeholder">Chưa có ảnh</span>'}${durationBadge(durationClock(video))}</span>
        <span><span class="up-next-title">${escapeHtml(displayTitle(video))}</span><span class="card-meta mono">${formatBytes(video.size)} · ${escapeHtml(video.ext.toUpperCase())}</span></span>
      </a></li>`).join('') || '<li class="mono">Chưa có video khác.</li>';
  }

  // Icons duplicated from partials/icons.php for client-rendered markup; keep the two in sync.
  const svg = (body) => `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="square" aria-hidden="true" focusable="false">${body}</svg>`;
  const ICONS = {
    heart: svg('<path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/>'),
    share: svg('<path d="M14 5h5v5M19 5l-8 8"/><path d="M18 14v5H5V6h5"/>'),
    pencil: svg('<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13 7 4 4"/>'),
    trash: svg('<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>'),
    close: svg('<path d="M6 6l12 12M18 6 6 18"/>'),
  };
  const CHECK_ICON = svg('<path d="m5 12 5 5 9-10"/>');

  const page = document.body.dataset.page;
  if (page === 'library') initLibraryPage();
  if (page === 'player') initPlayerPage();
})();
