<?php

declare(strict_types=1);

namespace FolderFolio\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Text with nothing in it that is not text.
 *
 * `sanitize_text_field()` takes out tags, line breaks and tabs. It leaves the
 * other control characters — ESC among them — and a folder's name is printed
 * by `wp folderfolio` into a terminal, where ESC begins a sequence that can
 * retitle the window, move the cursor or rewrite what is on screen. A name
 * comes from anyone who may make a folder, from another plugin's tables, or
 * from a file handed to an administrator (security audit S13, December 2026).
 *
 * So a name is `Plain::text(sanitize_text_field($name))` wherever one is
 * made, looked up or brought in — every one of those places, because a name
 * looked up one way and written another is never found again (trap 72).
 *
 * Only the C0 and C1 controls and DEL. Not the format characters: a
 * zero-width joiner is what holds an emoji sequence together, and a
 * right-to-left mark belongs in a right-to-left name.
 *
 * No WordPress in here, so `SourceTree` — which is tested without it — can
 * use it.
 */
final class Plain
{
    public static function text(string $text): string
    {
        $clean = preg_replace('/[\x{00}-\x{1F}\x{7F}-\x{9F}]/u', '', $text);

        // Null when the string is not valid UTF-8: take the bytes that are
        // controls in any encoding, and leave the rest for whoever validates.
        return is_string($clean) ? $clean : (string) preg_replace('/[\x00-\x1F\x7F]/', '', $text);
    }
}
