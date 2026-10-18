<?php
declare(strict_types=1);

// Last line of defence: log the real error, never print paths/stack traces to the client.
set_exception_handler(static function (Throwable $exception): void {
    error_log('[vhhub] ' . get_class($exception) . ': ' . $exception->getMessage() . ' @ ' . $exception->getFile() . ':' . $exception->getLine());
    if (headers_sent()) return;
    if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'api.php') {
        vh_error(500, 'server_error', 'Lỗi máy chủ, thử lại sau ít phút.');
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Lỗi máy chủ, thử lại sau ít phút.';
});

function vh_config(): array {
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
    }
    return $config;
}

function vh_json(int $status, array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function vh_error(int $status, string $code, string $message, array $extra = []): void {
    vh_json($status, array_merge(['error' => $code, 'message' => $message], $extra));
}

function vh_require_method(string $method): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        vh_error(405, 'method_not_allowed', 'Phương thức không được hỗ trợ.');
    }
}

function vh_json_body(int $maxBytes = 1048576): array {
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > $maxBytes) vh_error(413, 'body_too_large', 'Dữ liệu gửi lên quá lớn.');
    $input = fopen('php://input', 'rb');
    if ($input === false) vh_error(400, 'invalid_json', 'Không đọc được dữ liệu.');
    try {
        $raw = stream_get_contents($input, $maxBytes + 1);
    } finally {
        fclose($input);
    }
    if ($raw === false || strlen($raw) > $maxBytes) vh_error(413, 'body_too_large', 'Dữ liệu gửi lên quá lớn.');
    try {
        $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        vh_error(400, 'invalid_json', 'Dữ liệu JSON không hợp lệ.');
    }
    if (!is_array($body) || array_keys($body) === range(0, count($body) - 1)) vh_error(400, 'invalid_json', 'Dữ liệu JSON không hợp lệ.');
    return $body;
}

function vh_secret(): string {
    $env = getenv('VHHUB_SECRET');
    if ($env !== false && $env !== '') return $env;
    $primary = dirname(__DIR__) . '/.vhhub_secret';
    $fallback = __DIR__ . '/data/.secret';
    // An existing secret always wins over "where could we write one": switching location would
    // silently mint a new secret and invalidate every login cookie and share link.
    if (is_file($primary)) $path = $primary;
    elseif (is_file($fallback)) $path = $fallback;
    else $path = is_writable(dirname($primary)) ? $primary : $fallback;
    if ($path === $fallback && !is_dir(dirname($fallback))) {
        if (!mkdir(dirname($fallback), 0700, true) && !is_dir(dirname($fallback))) throw new RuntimeException('Cannot create secret directory');
    }
    if ($path === $fallback) {
        $htaccess = dirname($fallback) . '/.htaccess';
        if (!is_file($htaccess) && file_put_contents($htaccess, "Require all denied\n", LOCK_EX) === false) throw new RuntimeException('Cannot protect secret directory');
    }
    $handle = fopen($path . '.lock', 'c');
    if ($handle === false) throw new RuntimeException('Cannot open secret lock');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('Cannot lock secret file');
        $secret = is_file($path) ? trim((string)file_get_contents($path)) : '';
        if ($secret !== '' && !preg_match('/^[a-f0-9]{64}$/', $secret)) throw new RuntimeException('Invalid secret file');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
            $tmp = tempnam(dirname($path), '.secret-');
            if ($tmp === false) throw new RuntimeException('Cannot create secret temp file');
            try {
                if (file_put_contents($tmp, $secret, LOCK_EX) !== 64 || !chmod($tmp, 0600) || !rename($tmp, $path)) throw new RuntimeException('Cannot save secret');
            } finally {
                if (is_file($tmp)) unlink($tmp);
            }
        }
        if (!chmod($path, 0600)) throw new RuntimeException('Cannot protect secret file');
        return $secret;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function vh_share_key(string $path): string {
    return hash_hmac('sha256', 'share:' . $path, vh_secret());
}

function vh_resolve_video_path(string $path): ?string {
    $real = realpath($path);
    if ($real === false || !is_file($real)) return null;
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    if (!in_array($ext, vh_config()['supported_extensions'], true)) return null;
    foreach (vh_config()['scan_dirs'] as $directory) {
        $root = realpath($directory);
        if ($root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) return $real;
    }
    return null;
}

function vh_safe_filename(string $name): ?string {
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]/u', '', $name);
    if ($name === null) return null;
    $name = trim($name, " .\t\r\n");
    if ($name === '') return null;
    if (strlen($name) > 200) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $ext === '' ? '' : '.' . $ext;
        $stem = $suffix === '' ? $name : substr($name, 0, -strlen($suffix));
        $budget = 200 - strlen($suffix);
        $name = vh_utf8_byte_cut($stem, $budget) . $suffix;
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return in_array($ext, vh_config()['supported_extensions'], true) ? $name : null;
}

function vh_utf8_byte_cut(string $text, int $limit): string {
    if (function_exists('mb_strcut')) return mb_strcut($text, 0, $limit, 'UTF-8');
    $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if ($characters === false) return '';
    $result = '';
    foreach ($characters as $character) {
        if (strlen($result) + strlen($character) > $limit) break;
        $result .= $character;
    }
    return $result;
}

function vh_titles_read(): array {
    $file = vh_config()['titles_file'];
    if (!is_file($file)) return [];
    $raw = file_get_contents($file);
    if ($raw === false) throw new RuntimeException('Cannot read titles');
    $titles = json_decode($raw, true);
    return is_array($titles) ? $titles : [];
}

function vh_titles_update(callable $mutator): array {
    $file = vh_config()['titles_file'];
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) throw new RuntimeException('Cannot open titles lock');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock titles');
        $titles = $mutator(vh_titles_read());
        if (!is_array($titles)) throw new RuntimeException('Invalid titles update');
        $tmp = tempnam(dirname($file), '.titles-');
        if ($tmp === false) throw new RuntimeException('Cannot create titles temp file');
        try {
            $json = json_encode($titles, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $file)) throw new RuntimeException('Cannot save titles');
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
        return $titles;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function vh_bust_list_cache(): void {
    $cache = vh_config()['thumb_dir'] . '/_list_cache.json';
    if (is_file($cache) && !unlink($cache) && is_file($cache)) error_log('Cannot remove list cache: ' . $cache);
}

function vh_client_ip(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (!in_array($remote, ['127.0.0.1', '::1'], true)) return vh_rate_limit_key($remote);
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'] as $header) {
        $candidate = trim(explode(',', (string)($_SERVER[$header] ?? ''))[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) return vh_rate_limit_key($candidate);
    }
    return $remote;
}

// One IPv6 subscriber owns a whole /64, so per-address limits are trivially bypassed; bucket by prefix.
function vh_rate_limit_key(string $ip): string {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return $ip;
    $packed = inet_pton($ip);
    return $packed === false ? $ip : inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
}

function vh_is_https(): bool {
    if (strtolower((string)($_SERVER['HTTPS'] ?? '')) === 'on') return true;
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return true;
    return str_contains((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
}

function vh_base_url(): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/', $host)) $host = 'localhost';
    $directory = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
    return (vh_is_https() ? 'https' : 'http') . '://' . $host . ($directory === '/' ? '' : rtrim($directory, '/'));
}

function vh_spawn_background(string $shellScript): bool {
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('exec')) return false;
    // php-fpm defaults to clear_env=yes, so workers have no PATH and `ffmpeg`/`nohup` would never resolve.
    // PHP_BINDIR is where Termux (and most distros) install ffmpeg alongside php.
    $inheritedPath = getenv('PATH');
    $searchPath = PHP_BINDIR . ':/usr/local/bin:/usr/bin:/bin' . ($inheritedPath ? ':' . $inheritedPath : '');
    exec('PATH=' . escapeshellarg($searchPath) . ' nohup sh -c ' . escapeshellarg($shellScript) . ' >/dev/null 2>&1 &', $output, $status);
    return $status === 0;
}
