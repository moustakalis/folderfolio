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
 * The C0 and C1 controls and DEL — and the nine characters that turn the
 * direction of the text **after** them: the embeddings, the overrides and
 * the isolates (U+202A–202E, U+2066–2069). With a right-to-left override in
 * it, a folder called `gnp.exe` is shown as `exe.png`, in the rail and as the
 * name of the ZIP it downloads as (security audit, P1).
 *
 * Not the other format characters: a zero-width joiner is what holds an
 * emoji sequence together, and a right-to-left *mark* belongs in a
 * right-to-left name — Hebrew and Arabic read correctly without any of the
 * nine, which exist for text that has to lie about its order.
 *
 * No WordPress in here, so `SourceTree` — which is tested without it — can
 * use it.
 */
final class Plain
{
    public static function text(string $text): string
    {
        $clean = preg_replace('/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);

        // Null when the string is not valid UTF-8: take the bytes that are
        // controls in any encoding, and leave the rest for whoever validates.
        return is_string($clean) ? $clean : (string) preg_replace('/[\x00-\x1F\x7F]/', '', $text);
    }
}
