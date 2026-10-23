<?php
declare(strict_types=1);

/**
 * scanner.php - Server-side thumbnail generator using FFmpeg
 */

set_time_limit(0);
ini_set('memory_limit', '512M');
require_once __DIR__ . '/lib.php';
$config = vh_config();
$videoDir      = $config['video_dir'];
$scanDirs      = $config['scan_dirs'];
$thumbDir      = $config['thumb_dir'];
$supportedExts = $config['supported_extensions'];
$titlesFile    = $config['titles_file'];
// Next to titles.json, so it follows the library when the store is moved out of the web root.
$metadataFile  = dirname($titlesFile) . '/metadata.json';

if (!is_dir($thumbDir) && !mkdir($thumbDir, 0770, true) && !is_dir($thumbDir)) throw new RuntimeException('Cannot create thumbnail directory');

// Load titles
$titles = vh_titles_read();

$newMetadata = [];
$processedCount = 0;
$skippedCount = 0;

echo "Scanning videos...\n";

foreach ($scanDirs as $dir) {
    if (!is_dir($dir)) continue;
    
    $filter = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        static fn($entry): bool => !$entry->isDir() || !str_starts_with($entry->getFilename(), '.')
    );
    $iter = new RecursiveIteratorIterator($filter);

    foreach ($iter as $file) {
        if (!$file->isFile()) continue;
        
        $ext = strtolower($file->getExtension());
        if (!in_array($ext, $supportedExts)) continue;

        $fileName = $file->getFilename();
        $filePath = $file->getPathname();
        $key = md5($fileName);
        $thumbName = $key . '.webp';
        $thumbPath = $thumbDir . DIRECTORY_SEPARATOR . $thumbName;

        // Also check if old .jpg exists - if so, maybe we don't need to re-extract? 
        // But WebP is better. Let's only skip if .webp exists.
        $hasThumb = file_exists($thumbPath);

        if (!$hasThumb) {
            echo "Generating thumbnail for: $fileName... ";
            
            $cmd = sprintf(
                'ffmpeg -ss 00:00:05 -i %s -frames:v 1 -vf "scale=480:-1" -q:v 75 %s -y 2>&1',
                escapeshellarg($filePath),
                escapeshellarg($thumbPath)
            );

            exec($cmd, $output, $returnCode);

            if ($returnCode === 0) {
                echo "Done.\n";
                $hasThumb = true;
                $processedCount++;
            } else {
                echo "Failed (5s). Trying 1s... ";
                $cmd = sprintf(
                    'ffmpeg -ss 00:00:01 -i %s -frames:v 1 -vf "scale=480:-1" -q:v 75 %s -y 2>&1',
                    escapeshellarg($filePath),
                    escapeshellarg($thumbPath)
                );
                exec($cmd, $output, $returnCode);
                if ($returnCode === 0) {
                    echo "Done.\n";
                    $hasThumb = true;
                    $processedCount++;
                } else {
                    echo "Permanent Failure.\n";
                }
            }
        } else {
            $skippedCount++;
        }

        $newMetadata[] = [
            'name' => $fileName,
            'path' => $filePath,
            'size' => $file->getSize(),
            'ext'  => $ext,
            'title_custom' => $titles[$fileName] ?? null,
            'thumbnail_exists' => $hasThumb,
            'thumbnail_file' => $hasThumb ? $thumbName : null,
            'mtime' => $file->getMTime()
        ];
    }
}

// Bust list cache
vh_bust_list_cache();

// Save metadata just in case, but API will scan too
file_put_contents($metadataFile, json_encode($newMetadata, JSON_PRETTY_PRINT));

echo "\n--- Summary ---\n";
echo "Processed: $processedCount\n";
echo "Skipped: $skippedCount\n";
echo "Total: " . count($newMetadata) . "\n";
echo "Metadata saved to metadata.json\n";
