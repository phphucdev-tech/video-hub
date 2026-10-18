<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';
vh_config();

function auth_make_token(): string {
    $payload = base64_encode(json_encode(['v' => 1, 'exp' => time() + AUTH_TTL], JSON_THROW_ON_ERROR));
    return $payload . '.' . hash_hmac('sha256', $payload, AUTH_SECRET);
}

function auth_verify_token(string $token): bool {
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], AUTH_SECRET), $parts[1])) return false;
    $decoded = base64_decode($parts[0], true);
    $payload = $decoded === false ? null : json_decode($decoded, true);
    return is_array($payload) && is_int($payload['exp'] ?? null) && $payload['exp'] > time();
}

function auth_set_cookie(string $token): void {
    setcookie(AUTH_COOKIE, $token, ['expires' => time() + AUTH_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => vh_is_https()]);
}

function auth_clear_cookie(): void {
    setcookie(AUTH_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => vh_is_https()]);
}

function auth_redirect(string $candidate): string {
    if (str_contains($candidate, chr(92)) || preg_match('/[\x00-\x1f\x7f]/', $candidate)) return 'index.php';
    $parts = parse_url($candidate);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) return 'index.php';
    $path = $parts['path'] ?? '';
    if (str_starts_with($path, '/') && !str_starts_with($path, '//')) return $candidate;
    if (preg_match('~^(index|player)\.php(?:$|[?\#])~', $candidate)) return $candidate;
    return 'index.php';
}

function auth_attempts(string $ip, bool $clear = false, bool $record = false): array {
    $path = sys_get_temp_dir() . '/vhhub_login_' . sha1($ip) . '.json';
    $handle = fopen($path, 'c+');
    if ($handle === false) throw new RuntimeException('Cannot open login limiter');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('Cannot lock login limiter');
        rewind($handle);
        $attempts = json_decode((string)stream_get_contents($handle), true);
        $attempts = is_array($attempts) ? array_values(array_filter($attempts, static fn($time): bool => is_int($time) && $time > time() - 900)) : [];
        if ($clear) $attempts = [];
        if ($record) $attempts[] = time();
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, json_encode($attempts, JSON_THROW_ON_ERROR)) === false || !fflush($handle)) throw new RuntimeException('Cannot save login limiter');
        return $attempts;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

$existingToken = $_COOKIE[AUTH_COOKIE] ?? '';
if (is_string($existingToken) && $existingToken !== '' && auth_verify_token($existingToken)) {
    $payload = json_decode((string)base64_decode(explode('.', $existingToken, 2)[0], true), true);
    if ($payload['exp'] - time() < AUTH_TTL / 2) auth_set_cookie(auth_make_token());
    return;
}

if (($_GET['action'] ?? '') === 'logout') {
    auth_clear_cookie();
    header('Location: index.php');
    exit;
}

$authError = '';
$authRetryMinutes = 0;
$isApiContext = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'api.php';
$clientIp = vh_client_ip();
// API calls never accept a password, so they skip the limiter file entirely.
$failedAttempts = $isApiContext ? [] : auth_attempts($clientIp);
if (!$isApiContext && count($failedAttempts) >= 5) {
    http_response_code(429);
    $authRetryMinutes = max(1, (int)ceil(($failedAttempts[0] + 900 - time()) / 60));
    $authError = "Sai quá nhiều lần. Thử lại sau {$authRetryMinutes} phút.";
} elseif (!$isApiContext && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $submitted = $_POST['password'] ?? '';
    if (is_string($submitted) && hash_equals((string)VHHUB_PASSWORD, $submitted)) {
        auth_attempts($clientIp, true);
        auth_set_cookie(auth_make_token());
        header('Location: ' . auth_redirect(is_string($_POST['redirect'] ?? null) ? $_POST['redirect'] : 'index.php'));
        exit;
    }
    $failedAttempts = auth_attempts($clientIp, false, true);
    $authError = 'Sai mật khẩu.';
    if (count($failedAttempts) >= 5) {
        http_response_code(429);
        $authRetryMinutes = max(1, (int)ceil(($failedAttempts[0] + 900 - time()) / 60));
        $authError = "Sai quá nhiều lần. Thử lại sau {$authRetryMinutes} phút.";
    }
}

if ($isApiContext) {
    vh_error(401, 'unauthorized', 'Phiên đăng nhập đã hết hạn.');
}

header('Content-Type: text/html; charset=utf-8');
$redirectUri = htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? 'index.php'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#12110f">
  <title>Đăng nhập · VHHub</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <?php require __DIR__ . '/partials/fonts.php'; ?>
  <link rel="stylesheet" href="assets/style.css?v=<?= APP_VER ?>">
</head>
<body>
  <main class="solo">
    <div class="solo-panel">
      <p class="wordmark">VH<b>Hub</b></p>
      <?php if ($authError !== ''): ?>
        <p class="alert" role="alert"><?= htmlspecialchars($authError, ENT_QUOTES, 'UTF-8') ?></p>
      <?php endif; ?>
      <form method="post">
        <input type="hidden" name="redirect" value="<?= $redirectUri ?>">
        <label class="field-label" for="loginPwd">Mật khẩu</label>
        <input type="password" id="loginPwd" name="password" class="field" autofocus autocomplete="current-password" required <?= $authRetryMinutes > 0 ? 'disabled' : '' ?>>
        <button type="submit" class="btn btn--accent" <?= $authRetryMinutes > 0 ? 'disabled' : '' ?>>Mở thư viện</button>
      </form>
    </div>
  </main>
</body>
</html>
<?php exit;
