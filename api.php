<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
$config = vh_config();
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : 'list';
$path = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
$key = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
$invalidShareKey = $action === 'stream' && $key !== '' && !hash_equals(vh_share_key($path), $key);
if ($invalidShareKey) vh_error(403, 'invalid_share_key', 'Liên kết chia sẻ không hợp lệ.');
$publicStream = $action === 'stream' && $path !== '' && $key !== '' && hash_equals(vh_share_key($path), $key);
if ($action !== 'health' && !$publicStream) require __DIR__ . '/auth.php';

function api_directory(string $path): void {
    if (!is_dir($path) && !mkdir($path, 0770, true) && !is_dir($path)) vh_error(500, 'storage_error', 'Không tạo được thư mục lưu trữ.');
}

function api_incoming(): string {
    $videoDir = vh_config()['video_dir'];
    api_directory($videoDir);
    $incoming = $videoDir . '/.incoming';
    api_directory($incoming);
    return $incoming;
}

function api_upload_id($value): string {
    if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/', $value)) vh_error(400, 'invalid_upload_id', 'Mã tải lên không hợp lệ.');
    return $value;
}

function api_session_paths(string $id): array {
    $base = api_incoming() . '/' . $id;
    return [$base . '.json', $base . '.part', $base . '.chunks'];
}

function api_session_read($handle): ?array {
    rewind($handle);
    $raw = stream_get_contents($handle);
    $meta = $raw === false ? null : json_decode($raw, true);
    return is_array($meta) && isset($meta['name'], $meta['size'], $meta['chunkSize'], $meta['mode']) ? $meta : null;
}

function api_session_write($handle, array $meta): void {
    $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    rewind($handle);
    if (!ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) vh_error(500, 'storage_error', 'Không lưu được phiên tải lên.');
}

function api_session_delete(string $id, bool $alreadyLocked = false): void {
    [$metaPath, $partPath, $markers] = api_session_paths($id);
    $lock = !$alreadyLocked && is_file($metaPath) ? fopen($metaPath, 'r+') : false;
    if ($lock !== false && !flock($lock, LOCK_EX)) vh_error(500, 'storage_error', 'Không khóa được phiên tải lên.');
    try {
        api_session_remove_files($metaPath, $partPath, $markers);
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function api_session_remove_files(string $metaPath, string $partPath, string $markers): void {
    if (is_dir($markers)) {
        foreach (glob($markers . '/*') ?: [] as $marker) {
            if (is_file($marker) && !unlink($marker) && is_file($marker)) error_log('Cannot delete upload marker: ' . $marker);
        }
        // Another request may have removed the directory after the check.
        if (is_dir($markers)) @rmdir($markers);
    }
    foreach ([$partPath, $metaPath] as $file) {
        // The session may be finalized or aborted by another request.
        if (is_file($file)) @unlink($file);
    }
}

function api_upload_gc(): void {
    $ttl = vh_config()['incoming_ttl_seconds'];
    foreach (glob(api_incoming() . '/*.json') ?: [] as $metaPath) {
        if (time() - (int)filemtime($metaPath) <= $ttl) continue;
        $id = basename($metaPath, '.json');
        if (preg_match('/^[a-f0-9]{32}$/', $id)) api_session_delete($id);
    }
}

function api_received(array $meta, string $markers): array {
    $received = [];
    $total = (int)ceil($meta['size'] / $meta['chunkSize']);
    for ($index = 0; $index < $total; $index++) {
        if (is_file($markers . '/' . $index)) $received[] = $index;
    }
    return $received;
}

function api_received_bytes(array $meta, array $received): int {
    $bytes = 0;
    foreach ($received as $index) $bytes += min($meta['chunkSize'], $meta['size'] - $index * $meta['chunkSize']);
    return $bytes;
}

function api_check_space(array $meta, array $received): void {
    $free = disk_free_space(vh_config()['video_dir']);
    $need = $meta['size'] - api_received_bytes($meta, $received) + vh_config()['free_space_reserve_bytes'];
    if ($free === false || $free < $need) vh_error(507, 'insufficient_storage', 'Không đủ dung lượng lưu trữ.', ['freeBytes' => $free === false ? 0 : (int)$free, 'needBytes' => $need]);
}

function api_upload_init(): void {
    vh_require_method('POST');
    $body = vh_json_body();
    $name = is_string($body['fileName'] ?? null) ? vh_safe_filename($body['fileName']) : null;
    if ($name === null) vh_error(400, 'invalid_name', 'Tên tệp không hợp lệ.');
    $size = $body['size'] ?? null;
    if (!is_int($size) || $size < 1 || $size > vh_config()['max_upload_bytes']) vh_error(413, 'too_large', 'Kích thước tệp không hợp lệ hoặc quá lớn.');
    $modified = $body['lastModified'] ?? null;
    if (!is_int($modified) && !is_string($modified)) vh_error(400, 'invalid_modified', 'Thời gian tệp không hợp lệ.');
    $mode = $body['conflict'] ?? 'ask';
    if (!in_array($mode, ['ask', 'overwrite', 'keepboth', 'skip'], true)) vh_error(400, 'invalid_conflict', 'Cách xử lý tệp trùng không hợp lệ.');
    api_upload_gc();
    $id = substr(sha1($name . '|' . $size . '|' . $modified), 0, 32);
    [$metaPath, , $markers] = api_session_paths($id);
    $handle = fopen($metaPath, 'c+');
    if ($handle === false) vh_error(500, 'storage_error', 'Không tạo được phiên tải lên.');
    try {
        if (!flock($handle, LOCK_EX)) vh_error(500, 'storage_error', 'Không khóa được phiên tải lên.');
        $meta = api_session_read($handle);
        if ($meta !== null && ($meta['size'] !== $size || $meta['chunkSize'] !== vh_config()['upload_chunk_bytes'])) {
            // Chunk size changed in config since this session started: its byte offsets are useless, start over.
            api_session_remove_files($metaPath, api_session_paths($id)[1], $markers);
            $meta = null;
        }
        if ($meta === null) {
            if (is_file(vh_config()['video_dir'] . '/' . $name)) {
                if ($mode === 'ask') {
                    api_session_delete($id, true);
                    vh_error(409, 'conflict', 'Tệp đã tồn tại.', ['fileName' => $name]);
                }
                if ($mode === 'skip') {
                    api_session_delete($id, true);
                    vh_json(200, ['skipped' => true]);
                }
            }
            $meta = ['name' => $name, 'size' => $size, 'chunkSize' => vh_config()['upload_chunk_bytes'], 'mode' => $mode];
            api_session_write($handle, $meta);
        } elseif (in_array($mode, ['overwrite', 'keepboth'], true) && $mode !== $meta['mode']) {
            $meta['mode'] = $mode;
            api_session_write($handle, $meta);
        }
        api_directory($markers);
        $received = api_received($meta, $markers);
        api_check_space($meta, $received);
        vh_json(200, ['uploadId' => $id, 'chunkSize' => $meta['chunkSize'], 'totalChunks' => (int)ceil($size / $meta['chunkSize']), 'received' => $received]);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function api_upload_chunk(): void {
    vh_require_method('POST');
    set_time_limit(0);
    ini_set('memory_limit', '512M');
    $id = api_upload_id($_GET['id'] ?? null);
    $indexRaw = $_GET['index'] ?? null;
    if (!is_string($indexRaw) || !preg_match('/^(0|[1-9][0-9]*)$/', $indexRaw)) vh_error(400, 'bad_index', 'Chỉ số chunk không hợp lệ.');
    [$metaPath, $partPath, $markers] = api_session_paths($id);
    $lock = is_file($metaPath) ? fopen($metaPath, 'r+') : false;
    if ($lock === false) vh_error(404, 'no_session', 'Không tìm thấy phiên tải lên.');
    try {
        // Shared lock: chunks write disjoint byte ranges, so parallel chunks of one file must not queue
        // behind each other. finalize/abort/init take LOCK_EX and wait for in-flight chunks to finish.
        if (!flock($lock, LOCK_SH)) vh_error(500, 'storage_error', 'Không khóa được phiên tải lên.');
        $meta = api_session_read($lock);
        if ($meta === null) vh_error(404, 'no_session', 'Không tìm thấy phiên tải lên.');
        $index = (int)$indexRaw;
        $total = (int)ceil($meta['size'] / $meta['chunkSize']);
        if ($index >= $total) vh_error(400, 'bad_index', 'Chỉ số chunk không hợp lệ.');
        $expected = min($meta['chunkSize'], $meta['size'] - $index * $meta['chunkSize']);
        $marker = $markers . '/' . $index;
        if (is_file($marker) && !unlink($marker)) vh_error(500, 'storage_error', 'Không đặt lại được chunk.');
        $input = fopen('php://input', 'rb');
        $part = fopen($partPath, 'c+b');
        if ($input === false || $part === false) vh_error(500, 'storage_error', 'Không mở được dữ liệu tải lên.');
        try {
            if (fseek($part, $index * $meta['chunkSize']) !== 0) vh_error(500, 'storage_error', 'Không ghi được chunk.');
            $written = stream_copy_to_stream($input, $part, $expected);
            $extra = fgetc($input);
            if ($written !== $expected || $extra !== false) vh_error(400, 'length_mismatch', 'Kích thước chunk không khớp.');
            if (!fflush($part)) vh_error(500, 'storage_error', 'Không lưu được chunk.');
        } finally {
            fclose($input);
            fclose($part);
        }
        api_directory($markers);
        if (file_put_contents($marker, '', LOCK_EX) === false) vh_error(500, 'storage_error', 'Không đánh dấu được chunk.');
        if (!touch($metaPath)) error_log('Cannot refresh upload session: ' . $metaPath);
        vh_json(200, ['ok' => true, 'index' => $index]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function api_final_name(string $name, string $mode): string {
    $dir = vh_config()['video_dir'];
    if ($mode !== 'keepboth' || !file_exists($dir . '/' . $name)) return $name;
    $stem = pathinfo($name, PATHINFO_FILENAME);
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    for ($index = 2; $index < 100000; $index++) {
        $candidate = $stem . ' (' . $index . ').' . $ext;
        if (!file_exists($dir . '/' . $candidate)) return $candidate;
    }
    vh_error(500, 'storage_error', 'Không tìm được tên tệp mới.');
}

function api_upload_finalize(): void {
    vh_require_method('POST');
    $id = api_upload_id(vh_json_body()['uploadId'] ?? null);
    [$metaPath, $partPath, $markers] = api_session_paths($id);
    $lock = is_file($metaPath) ? fopen($metaPath, 'r+') : false;
    if ($lock === false) vh_error(404, 'no_session', 'Không tìm thấy phiên tải lên.');
    try {
        if (!flock($lock, LOCK_EX)) vh_error(500, 'storage_error', 'Không khóa được phiên tải lên.');
        $meta = api_session_read($lock);
        if ($meta === null) vh_error(404, 'no_session', 'Không tìm thấy phiên tải lên.');
        $missing = [];
        for ($index = 0, $total = (int)ceil($meta['size'] / $meta['chunkSize']); $index < $total; $index++) {
            if (!is_file($markers . '/' . $index) && count($missing) < 50) $missing[] = $index;
        }
        if ($missing !== []) vh_error(409, 'incomplete', 'Tệp chưa được tải lên đầy đủ.', ['missing' => $missing]);
        if (!is_file($partPath) || filesize($partPath) !== $meta['size']) vh_error(409, 'size_mismatch', 'Kích thước tệp không khớp.');
        $name = api_final_name($meta['name'], $meta['mode']);
        $target = vh_config()['video_dir'] . '/' . $name;
        if (file_exists($target) && in_array($meta['mode'], ['ask', 'skip'], true)) vh_error(409, 'conflict', 'Tệp đã tồn tại.', ['fileName' => $name]);
        $replacing = is_file($target);
        if (!rename($partPath, $target)) vh_error(500, 'storage_error', 'Không hoàn tất được tệp.');
        if ($replacing) api_remove_thumbnails($name); // overwrite: the old frame belongs to the old video
        api_session_delete($id, true);
        vh_bust_list_cache();
        api_postprocess($target, $name);
        vh_json(200, ['ok' => true, 'file' => $name, 'path' => $target]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function api_upload_abort(): void {
    vh_require_method('POST');
    $id = api_upload_id(vh_json_body()['uploadId'] ?? null);
    api_session_delete($id);
    vh_json(200, ['ok' => true]);
}

function vh_mp4_needs_faststart(string $path): bool {
    $handle = fopen($path, 'rb');
    if ($handle === false) return false;
    try {
        $size = filesize($path);
        $offset = 0;
        $sawMdat = false;
        while ($offset + 8 <= $size) {
            if (fseek($handle, $offset) !== 0) return false;
            $header = fread($handle, 8);
            if ($header === false || strlen($header) !== 8) return false;
            $boxSize = unpack('N', substr($header, 0, 4))[1];
            $type = substr($header, 4, 4);
            $headerSize = 8;
            if ($boxSize === 1) {
                $large = fread($handle, 8);
                if ($large === false || strlen($large) !== 8) return false;
                $parts = unpack('Nhigh/Nlow', $large);
                $boxSize = $parts['high'] * 4294967296 + $parts['low'];
                $headerSize = 16;
            } elseif ($boxSize === 0) $boxSize = $size - $offset;
            if ($boxSize < $headerSize || $offset + $boxSize > $size) return false;
            if ($type === 'moov') return $sawMdat;
            if ($type === 'mdat') $sawMdat = true;
            $offset += $boxSize;
        }
        return false;
    } finally {
        fclose($handle);
    }
}

function api_postprocess(string $path, string $name): void {
    $thumbDir = vh_config()['thumb_dir'];
    api_directory($thumbDir);
    $thumbBase = $thumbDir . '/' . md5($name);
    $needsThumb = !is_file($thumbBase . '.webp') && !is_file($thumbBase . '.jpg');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $needsFaststart = in_array($ext, ['mp4', 'm4v', 'mov'], true) && vh_mp4_needs_faststart($path);
    if (!$needsThumb && !$needsFaststart) return;
    $quotedPath = escapeshellarg($path);
    $listCache = escapeshellarg($thumbDir . '/_list_cache.json');
    $commands = ['FFMPEG=$(command -v ffmpeg) || exit 0'];
    // Thumbnail first: it takes a second, while faststart rewrites the whole file (minutes for multi-GB).
    if ($needsThumb) {
        $tmpThumb = escapeshellarg($thumbBase . '.tmp.webp');
        $thumb = escapeshellarg($thumbBase . '.webp');
        $commands[] = 'DURATION=$(ffprobe -v error -show_entries format=duration -of csv=p=0 ' . $quotedPath . ' 2>/dev/null)';
        // Parenthesised: inside awk `print`, a bare `>` is an output redirection, not a comparison.
        $commands[] = "SEEK=\$(awk -v d=\"\$DURATION\" 'BEGIN { s = d * 0.1; print (d > 0 ? (s >= 1 ? s : 1) : 3) }')";
        $commands[] = '"$FFMPEG" -loglevel error -ss "$SEEK" -i ' . $quotedPath . ' -frames:v 1 -vf scale=640:-2 -f webp -y ' . $tmpThumb . ' && mv ' . $tmpThumb . ' ' . $thumb;
        $commands[] = 'rm -f ' . $listCache;
    }
    if ($needsFaststart) {
        $tmpVideo = escapeshellarg($path . '.faststart.tmp');
        $format = $ext === 'mov' ? 'mov' : 'mp4';
        $commands[] = '"$FFMPEG" -loglevel error -i ' . $quotedPath . ' -c copy -movflags +faststart -f ' . $format . ' -y ' . $tmpVideo . ' && mv ' . $tmpVideo . ' ' . $quotedPath . ' || rm -f ' . $tmpVideo;
        $commands[] = 'rm -f ' . $listCache;
    }
    if (!vh_spawn_background(implode("\n", $commands))) error_log('Could not start video post-processing: ' . $path);
}

const API_ISO_MEDIA_EXTENSIONS = ['mp4', 'm4v', 'mov'];
// Bounds the walk on a corrupt file; real files have a handful of top-level boxes and moov holds ~10 children.
const API_MAX_BOXES_PER_LEVEL = 64;

/** @return array{0:int,1:int}|null payload [start, end) of the first box of $type within [$start, $end) */
function api_find_box($handle, string $type, int $start, int $end): ?array {
    $offset = $start;
    for ($walked = 0; $walked < API_MAX_BOXES_PER_LEVEL && $offset + 8 <= $end; $walked++) {
        if (fseek($handle, $offset) !== 0) return null;
        $header = fread($handle, 8);
        if ($header === false || strlen($header) < 8) return null;
        ['size' => $size, 'type' => $boxType] = unpack('Nsize/a4type', $header);
        $headerLength = 8;
        if ($size === 1) {
            $largeSize = fread($handle, 8);
            if ($largeSize === false || strlen($largeSize) < 8) return null;
            $size = unpack('J', $largeSize)[1];
            $headerLength = 16;
        } elseif ($size === 0) {
            $size = $end - $offset;
        }
        if ($size < $headerLength) return null;
        if ($boxType === $type) return [$offset + $headerLength, min($offset + $size, $end)];
        $offset += $size;
    }
    return null;
}

/** @return array{0:bool,1:string}|null [is version 1, first $length payload bytes] of a full box */
function api_read_full_box($handle, array $box, int $length): ?array {
    if (fseek($handle, $box[0]) !== 0) return null;
    $payload = fread($handle, $length);
    if ($payload === false || strlen($payload) < $length) return null;
    return [ord($payload[0]) === 1, $payload];
}

// 32-bit "all ones" means unknown per ISO/IEC 14496-12; 0 is what fragmented files write in mvhd.
function api_box_units(bool $isVersion1, string $payload, int $offset): int {
    $units = $isVersion1 ? unpack('J', substr($payload, $offset, 8))[1] : unpack('N', substr($payload, $offset, 4))[1];
    return !$isVersion1 && $units === 0xFFFFFFFF ? 0 : $units;
}

// Reads moov/mvhd straight from the file so the PC (no ffmpeg) and the phone report the same value; only box headers
// are read, so a moov stored after a multi-GB mdat costs one seek, not a scan.
function api_iso_media_duration(string $path, int $size): ?float {
    $handle = @fopen($path, 'rb');
    if ($handle === false) return null;
    try {
        $moov = api_find_box($handle, 'moov', 0, $size);
        $mvhd = $moov === null ? null : api_find_box($handle, 'mvhd', $moov[0], $moov[1]);
        $header = $mvhd === null ? null : api_read_full_box($handle, $mvhd, 32);
        if ($header === null) return null;
        [$isVersion1, $payload] = $header;
        $timescale = unpack('N', substr($payload, $isVersion1 ? 20 : 12, 4))[1];
        $units = api_box_units($isVersion1, $payload, $isVersion1 ? 24 : 16);
        if ($units <= 0) {
            // Fragmented MP4 (DASH downloads): the total lives in moov/mvex/mehd, in the same mvhd timescale.
            $mvex = api_find_box($handle, 'mvex', $moov[0], $moov[1]);
            $mehd = $mvex === null ? null : api_find_box($handle, 'mehd', $mvex[0], $mvex[1]);
            $fragment = $mehd === null ? null : api_read_full_box($handle, $mehd, 12);
            $units = $fragment === null ? 0 : api_box_units($fragment[0], $fragment[1], 4);
        }
        return $timescale > 0 && $units > 0 ? round($units / $timescale, 1) : null;
    } finally {
        fclose($handle);
    }
}

function api_scan_videos(): array {
    $config = vh_config();
    $titles = vh_titles_read();
    $videos = [];
    $seen = [];
    foreach ($config['scan_dirs'] as $directory) {
        if (!is_dir($directory)) continue;
        try {
            $filter = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), static function ($entry): bool {
                return !$entry->isDir() || !str_starts_with($entry->getFilename(), '.');
            });
            foreach (new RecursiveIteratorIterator($filter) as $file) {
                if (!$file->isFile()) continue;
                $ext = strtolower($file->getExtension());
                $name = $file->getFilename();
                if (!in_array($ext, $config['supported_extensions'], true) || isset($seen[$name])) continue;
                $seen[$name] = true;
                $thumb = $config['thumb_dir'] . '/' . md5($name);
                $size = $file->getSize();
                $duration = in_array($ext, API_ISO_MEDIA_EXTENSIONS, true) ? api_iso_media_duration($file->getPathname(), $size) : null;
                $videos[] = ['name' => $name, 'path' => $file->getPathname(), 'size' => $size, 'ext' => $ext, 'duration' => $duration, 'title_custom' => $titles[$name] ?? null, 'thumbnail_exists' => is_file($thumb . '.webp') || is_file($thumb . '.jpg'), 'mtime' => $file->getMTime()];
            }
        } catch (Throwable $exception) {
            error_log('Video scan failed: ' . $exception->getMessage());
        }
    }
    usort($videos, static fn(array $left, array $right): int => $right['mtime'] <=> $left['mtime']);
    return $videos;
}

function api_list_data(): array {
    $cache = vh_config()['thumb_dir'] . '/_list_cache.json';
    if (is_file($cache)) {
        $raw = file_get_contents($cache);
        $videos = $raw === false ? null : json_decode($raw, true);
        // Caches written before durations existed lack the key; rescanning once fills it without a manual purge.
        if (is_array($videos) && ($videos === [] || array_key_exists('duration', $videos[0]))) return $videos;
    }
    $videos = api_scan_videos();
    api_directory(vh_config()['thumb_dir']);
    $tmp = tempnam(vh_config()['thumb_dir'], '.list-');
    if ($tmp !== false) {
        try {
            $json = json_encode($videos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp, $json) !== false) rename($tmp, $cache);
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }
    return $videos;
}

function api_list(): void {
    vh_require_method('GET');
    $videos = api_list_data();
    $json = json_encode($videos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $etag = '"' . hash('sha256', $json) . '"';
    header('Content-Type: application/json; charset=utf-8');
    // private: authenticated data must never be stored by Cloudflare or any shared cache.
    header('Cache-Control: private, no-cache');
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
    echo $json;
    exit;
}

function api_stats(): void {
    vh_require_method('GET');
    $videos = api_list_data();
    $total = array_sum(array_column($videos, 'size'));
    $dir = vh_config()['video_dir'];
    vh_json(200, ['count' => count($videos), 'totalBytes' => $total, 'freeBytes' => is_dir($dir) ? (int)disk_free_space($dir) : 0, 'diskBytes' => is_dir($dir) ? (int)disk_total_space($dir) : 0]);
}

function api_get_share_link(): void {
    vh_require_method('GET');
    $path = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
    if (vh_resolve_video_path($path) === null) vh_error(404, 'not_found', 'Không tìm thấy video.');
    $link = vh_base_url() . '/share.php?path=' . rawurlencode($path) . '&k=' . vh_share_key($path);
    vh_json(200, ['success' => true, 'link' => $link]);
}

function api_update_title(): void {
    vh_require_method('POST');
    $body = vh_json_body();
    $file = is_string($body['file'] ?? null) ? basename(str_replace('\\', '/', $body['file'])) : '';
    if ($file === '') vh_error(400, 'invalid_file', 'Tên tệp không hợp lệ.');
    $title = $body['title'] ?? null;
    if (!is_string($title)) vh_error(400, 'invalid_title', 'Tiêu đề không hợp lệ.');
    $title = trim((string)preg_replace('/[\x00-\x1f\x7f]/u', '', $title));
    $title = function_exists('mb_substr') ? mb_substr($title, 0, 200, 'UTF-8') : substr($title, 0, 200);
    vh_titles_update(static function (array $titles) use ($file, $title): array {
        if ($title === '') unset($titles[$file]); else $titles[$file] = $title;
        return $titles;
    });
    vh_bust_list_cache();
    vh_json(200, ['success' => true, 'title' => $title === '' ? null : $title]);
}

function api_upload_thumbnail(): void {
    vh_require_method('POST');
    $file = is_string($_POST['file'] ?? null) ? basename(str_replace('\\', '/', $_POST['file'])) : '';
    $image = $_POST['image'] ?? null;
    if ($file === '' || !is_string($image) || !preg_match('~^data:image/(jpeg|webp);base64,([A-Za-z0-9+/=]+)$~D', $image, $match)) vh_error(400, 'invalid_image', 'Ảnh thu nhỏ không hợp lệ.');
    $bytes = base64_decode($match[2], true);
    if ($bytes === false || strlen($bytes) > 2 * 1024 * 1024) vh_error(413, 'image_too_large', 'Ảnh thu nhỏ quá lớn.');
    $valid = $match[1] === 'jpeg' ? str_starts_with($bytes, "\xFF\xD8\xFF") : substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP';
    if (!$valid) vh_error(400, 'invalid_image', 'Định dạng ảnh không hợp lệ.');
    $dir = vh_config()['thumb_dir'];
    api_directory($dir);
    $suffix = $match[1] === 'jpeg' ? '.jpg' : '.webp';
    $target = $dir . '/' . md5($file) . $suffix;
    $tmp = tempnam($dir, '.thumb-');
    if ($tmp === false || file_put_contents($tmp, $bytes) === false || !rename($tmp, $target)) vh_error(500, 'storage_error', 'Không lưu được ảnh thu nhỏ.');
    vh_bust_list_cache();
    vh_json(200, ['success' => true]);
}

function api_thumbnail(): void {
    vh_require_method('GET');
    $file = is_string($_GET['file'] ?? null) ? basename(str_replace('\\', '/', $_GET['file'])) : '';
    if ($file === '') vh_error(404, 'not_found', 'Không tìm thấy ảnh thu nhỏ.');
    $base = vh_config()['thumb_dir'] . '/' . md5($file);
    $path = is_file($base . '.webp') ? $base . '.webp' : $base . '.jpg';
    if (!is_file($path)) vh_error(404, 'not_found', 'Không tìm thấy ảnh thu nhỏ.');
    $etag = '"' . hash_file('sha256', $path) . '"';
    header('Content-Type: ' . (str_ends_with($path, '.webp') ? 'image/webp' : 'image/jpeg'));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=604800');
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    readfile($path);
    exit;
}

function api_remove_thumbnails(string $name): void {
    $thumb = vh_config()['thumb_dir'] . '/' . md5($name);
    foreach (['.webp', '.jpg'] as $ext) {
        if (is_file($thumb . $ext) && !unlink($thumb . $ext)) error_log('Cannot delete thumbnail: ' . $thumb . $ext);
    }
}

function api_delete_files(array $files): array {
    $deleted = 0;
    $errors = [];
    $removed = [];
    $dir = vh_config()['video_dir'];
    foreach ($files as $file) {
        $name = is_string($file) ? basename(str_replace('\\', '/', $file)) : '';
        $target = $dir . '/' . $name;
        if ($name === '' || !is_file($target) || is_link($target) || !unlink($target)) { $errors[] = $name; continue; }
        $deleted++;
        $removed[] = $name;
        api_remove_thumbnails($name);
    }
    if ($removed !== []) vh_titles_update(static function (array $titles) use ($removed): array {
        foreach ($removed as $name) unset($titles[$name]);
        return $titles;
    });
    vh_bust_list_cache();
    return [$deleted, $errors];
}

function api_delete(): void {
    vh_require_method('POST');
    $file = vh_json_body()['file'] ?? null;
    if (!is_string($file) || $file === '') vh_error(400, 'invalid_file', 'Tên tệp không hợp lệ.');
    [$deleted] = api_delete_files([$file]);
    if ($deleted === 0) vh_error(404, 'not_found', 'Không tìm thấy video.');
    vh_json(200, ['success' => true]);
}

function api_delete_many(): void {
    vh_require_method('POST');
    $files = vh_json_body()['files'] ?? null;
    if (!is_array($files) || count($files) > 1000 || array_filter($files, 'is_string') !== $files) vh_error(400, 'invalid_files', 'Danh sách tệp không hợp lệ.');
    [$deleted, $errors] = api_delete_files($files);
    vh_json(200, ['success' => true, 'deleted' => $deleted, 'errors' => $errors]);
}

function api_stream_range(int $size): array {
    $range = $_SERVER['HTTP_RANGE'] ?? null;
    if ($range === null) return [0, $size - 1, false];
    if (!is_string($range) || !preg_match('/^bytes=(\d*)-(\d*)$/', $range, $match) || ($match[1] === '' && $match[2] === '')) return [-1, -1, true];
    if ($match[1] === '') {
        $length = (int)$match[2];
        return $length > 0 ? [max(0, $size - $length), $size - 1, true] : [-1, -1, true];
    }
    $start = (int)$match[1];
    $end = $match[2] === '' ? $size - 1 : min((int)$match[2], $size - 1);
    return $start < $size && $end >= $start ? [$start, $end, true] : [-1, -1, true];
}

function api_stream(): void {
    vh_require_method('GET');
    $requested = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
    $path = vh_resolve_video_path($requested);
    // Always 404: answering 403 for "exists but outside the library" would let callers probe the filesystem.
    if ($path === null) vh_error(404, 'not_found', 'Không tìm thấy video.');
    while (ob_get_level() > 0) ob_end_clean();
    $types = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo', 'mov' => 'video/quicktime', 'webm' => 'video/webm'];
    $type = $types[strtolower(pathinfo($path, PATHINFO_EXTENSION))];
    header('Content-Disposition: inline; filename*=UTF-8\'\'' . rawurlencode(basename($path)));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    if (getenv('USE_NGINX') === '1') {
        $root = realpath(vh_config()['video_dir']);
        $relative = null;
        $location = null;
        if ($root !== false && str_starts_with($path, $root . DIRECTORY_SEPARATOR)) [$location, $relative] = ['/internal_videos', str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root)))];
        elseif (str_starts_with($path, '/storage/emulated/0/Videos/')) [$location, $relative] = ['/internal_storage', substr($path, strlen('/storage/emulated/0/Videos'))];
        if ($relative !== null) {
            // nginx parses this header as a URI: a raw "?" would start a query string and "%xx" would be decoded.
            header('X-Accel-Redirect: ' . $location . implode('/', array_map('rawurlencode', explode('/', $relative))));
            header('Content-Type: ' . $type);
            header('Accept-Ranges: bytes');
            exit;
        }
    }
    $size = filesize($path);
    if ($size === false || $size < 1) vh_error(404, 'not_found', 'Không tìm thấy video.');
    [$start, $end, $partial] = api_stream_range($size);
    if ($start < 0) { header('Content-Range: bytes */' . $size); vh_error(416, 'range_not_satisfiable', 'Khoảng byte không hợp lệ.'); }
    $handle = fopen($path, 'rb');
    if ($handle === false) vh_error(500, 'storage_error', 'Không mở được video.');
    set_time_limit(0);
    ini_set('zlib.output_compression', 'Off');
    try {
        if (fseek($handle, $start) !== 0) vh_error(500, 'storage_error', 'Không đọc được video.');
        http_response_code($partial ? 206 : 200);
        header('Content-Type: ' . $type);
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . ($end - $start + 1));
        if ($partial) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && connection_status() === CONNECTION_NORMAL) {
            $bytes = fread($handle, min(256 * 1024, $remaining));
            if ($bytes === false || $bytes === '') break;
            echo $bytes;
            $remaining -= strlen($bytes);
            flush();
        }
    } finally {
        fclose($handle);
    }
    exit;
}

switch ($action) {
    case 'health': vh_json(200, ['ok' => true, 'ts' => time()]);
    case 'list': api_list();
    case 'stats': api_stats();
    case 'get_share_link': api_get_share_link();
    case 'upload_init': api_upload_init();
    case 'upload_chunk': api_upload_chunk();
    case 'upload_finalize': api_upload_finalize();
    case 'upload_abort': api_upload_abort();
    case 'update_title': api_update_title();
    case 'upload_thumbnail': api_upload_thumbnail();
    case 'thumbnail': api_thumbnail();
    case 'delete': api_delete();
    case 'delete_many': api_delete_many();
    case 'stream': api_stream();
    default: vh_error(400, 'unknown_action', 'Thao tác không được hỗ trợ.');
}
