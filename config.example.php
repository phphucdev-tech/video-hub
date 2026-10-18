<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

$passwordEnv = getenv('VHHUB_PASSWORD');
if (!defined('VHHUB_PASSWORD')) define('VHHUB_PASSWORD', $passwordEnv !== false ? $passwordEnv : 'change-me');
if (!defined('AUTH_SECRET')) define('AUTH_SECRET', vh_secret());
if (!defined('AUTH_COOKIE')) define('AUTH_COOKIE', 'vhhub_tok');
if (!defined('AUTH_TTL')) define('AUTH_TTL', 60 * 60 * 24 * 30);
if (!defined('APP_VER')) define('APP_VER', is_file(__DIR__ . '/assets/app.js') ? (string)filemtime(__DIR__ . '/assets/app.js') : '1');

$videoDir = getenv('VHHUB_VIDEO_DIR') ?: __DIR__ . '/videos';
$scanDirs = [$videoDir];
if (getenv('VHHUB_VIDEO_DIR') === false && is_dir('/storage/emulated/0/Videos')) $scanDirs[] = '/storage/emulated/0/Videos';

return [
    'video_dir' => $videoDir,
    'scan_dirs' => $scanDirs,
    'thumb_dir' => getenv('VHHUB_THUMB_DIR') ?: __DIR__ . '/thumbnails',
    'titles_file' => getenv('VHHUB_TITLES_FILE') ?: __DIR__ . '/titles.json',
    'supported_extensions' => ['mp4', 'mkv', 'avi', 'mov', 'webm', 'm4v'],
    'max_upload_bytes' => 20 * 1024 * 1024 * 1024,
    'upload_chunk_bytes' => 16 * 1024 * 1024,
    'free_space_reserve_bytes' => 512 * 1024 * 1024,
    'incoming_ttl_seconds' => 7 * 24 * 60 * 60,
];
