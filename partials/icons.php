<?php
declare(strict_types=1);

/**
 * Inline SVG icon set (one stroke style for the whole app). Decorative: always aria-hidden,
 * the owning button carries the accessible name.
 */
function icon(string $name, int $size = 18): string
{
    static $paths = [
        'search'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4.2-4.2"/>',
        'upload'   => '<path d="M12 15V4m0 0-4 4m4-4 4 4"/><path d="M4 15v4a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-4"/>',
        'grid'     => '<path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/>',
        'list'     => '<path d="M4 5h5v4H4zM4 15h5v4H4zM12 7h8M12 17h8"/>',
        'lines'    => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'close'    => '<path d="M6 6l12 12M18 6 6 18"/>',
        'minimize' => '<path d="M5 18h14"/>',
        'heart'    => '<path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/>',
        'share'    => '<path d="M14 5h5v5M19 5l-8 8"/><path d="M18 14v5H5V6h5"/>',
        'pencil'   => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13 7 4 4"/>',
        'trash'    => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
        'check'    => '<path d="m5 12 5 5 9-10"/>',
        'play'     => '<path d="M7 4v16l13-8z" fill="currentColor"/>',
        'pause'    => '<path d="M7 4h4v16H7zM13 4h4v16h-4z" fill="currentColor"/>',
        'volume'   => '<path d="M4 9v6h4l5 4V5L8 9z"/><path d="M16.5 8.5a5 5 0 0 1 0 7M19 6a8.5 8.5 0 0 1 0 12"/>',
        'mute'     => '<path d="M4 9v6h4l5 4V5L8 9z"/><path d="m17 9 5 6m0-6-5 6"/>',
        'pip'      => '<path d="M3 5h18v14H3z"/><path d="M12 12h7v5h-7z" fill="currentColor"/>',
        'expand'   => '<path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/>',
        'shrink'   => '<path d="M9 4v5H4M20 9h-5V4M15 20v-5h5M4 15h5v5"/>',
        'back'     => '<path d="M15 5l-7 7 7 7"/>',
    ];
    $body = $paths[$name] ?? '';
    return sprintf(
        '<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="square" stroke-linejoin="miter" aria-hidden="true" focusable="false">%2$s</svg>',
        $size,
        $body
    );
}
