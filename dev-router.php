<?php
declare(strict_types=1);

/**
 * Router for `php -S` (local runs only). The built-in server serves every file in the folder,
 * so this mirrors the nginx deny rules: media, git metadata, data files and include-only PHP stay private.
 * Returning false hands the request back to the built-in server (static file or PHP script).
 */

const DEV_DENY_PATTERNS = [
    '~(^|/)\.~',                                                // dotfiles and dot-dirs (.git, .incoming)
    '~^/(videos|thumbnails|partials|data)(/|$)~',               // media, thumbnails, includes, secrets
    '~\.(json|log|md|sh|bat|example|txt|lock|tmp|part|bak|key)$~i',
    '~^/(config|config\.example|lib|scanner|dev-router)\.php$~',
];

$requestPath = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));

foreach (DEV_DENY_PATTERNS as $pattern) {
    if (preg_match($pattern, $requestPath) === 1) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        return true;
    }
}

return false;
