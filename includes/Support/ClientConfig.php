<?php

declare(strict_types=1);

namespace FolderFolio\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The inline script that hands a bundle its `window.folderFolio`.
 *
 * ## Why one writer, and why it merges
 *
 * Five screens' PHP each printed `window.folderFolio = window.folderFolio ||
 * {…}` — first writer wins, the rest are discarded whole. That was safe only
 * while no two of them met on one page with different contents, and they do:
 * on the block editor the gallery block's config (enqueued first) and the
 * media picker's both run. Found verifying tier 2 item 9 (23 Sep): the
 * gallery's config won, so the picker read **its** abilities —
 * `create`, `rename` and `delete` all false, written for a read-only
 * inspector tree — and was read-only for an administrator; read **its**
 * strings, and fell back to English for every picker label; and a directory
 * dropped there uploaded flat because `can('create')` said no.
 *
 * So the writers merge instead. Scalars keep first-writer-wins, which is what
 * every writer's comment already assumed. `i18n` is a union — no writer's
 * string can be lost to another's. `can` is not merged at all, because since
 * this change every writer states the same four answers from
 * `Capabilities::can()`: an ability is a fact about the user, and a screen
 * that wants to offer less narrows it in its own bundle (the gallery does,
 * `restrictAbilities()` in lib/can.ts), never in a global other bundles read.
 *
 * `pluralRule` is added to every config here: the expression that chooses
 * among the forms of a counted label (Support\Plurals, `tn()`).
 */
final class ClientConfig
{
    /**
     * @param array<string, mixed> $config
     */
    public static function script(array $config): string
    {
        // Every bundle with counted labels needs the rule that picks among
        // their forms (Plurals), and it is the same on every screen, so it is
        // stated here once rather than by each writer.
        $config['pluralRule'] ??= Plurals::rule();

        return '(function(own){'
            . 'var had=window.folderFolio||{};'
            . 'var merged=Object.assign({},own,had);'
            . 'merged.i18n=Object.assign({},own.i18n||{},had.i18n||{});'
            . 'window.folderFolio=merged;'
            . '})(' . self::encode($config) . ');';
    }

    /**
     * A value as JSON that is safe to print between `<script>` tags.
     *
     * JSON is not HTML. `wp_json_encode()` escapes the slash, which keeps a
     * `</script>` in a string from ending the element — and leaves `<` as it
     * is, so a string holding `<!--<script>` puts the HTML parser into a
     * state where the real `</script>` no longer closes anything, and the
     * rest of the page is read as script text. Nothing a visitor can write
     * reaches a config today, and WordPress 7.1 rewrites `<script` inside
     * inline scripts by itself where 6.4 to 6.8 do not (security audit,
     * phase 1, Notes). With `<`, `>` and `&` written as `\u003C`, `\u003E`
     * and `\u0026` there is no HTML in the output for a parser to find,
     * whatever a config comes to carry and whichever WordPress prints it.
     *
     * Every inline script the plugin prints goes through here;
     * `InlineJsonTest` fails on a `wp_json_encode()` anywhere else under
     * `Admin/` or `Blocks/`.
     */
    public static function encode(mixed $value): string
    {
        return (string) wp_json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP);
    }
}
