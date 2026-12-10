<?php

declare(strict_types=1);

namespace FolderFolio\Support;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A file that is made, and never one that is written over or written through.
 *
 * The two commands that write to a path an operator names — `wp folderfolio
 * export --file=` and `wp folderfolio folder zip --output=` — both asked
 * `file_exists()` first, which is false for a link that points at a file
 * that is not there. `file_put_contents()` then follows the link, and so
 * does `fopen($path, 'xb')`: "x" is exclusive of a file, and PHP resolves
 * the link before it asks. Whoever could write in the directory an operator
 * exports into decided where the file landed (security audit, Y1).
 *
 * So the question is asked here, once, for both: nothing may be at the path
 * — not a file, not a directory, not a link, whatever it points at — and
 * the file is opened `xb`, which refuses one that appeared in between.
 */
final class NewFile
{
    /**
     * Open a new file for writing.
     *
     * `$what` names the refusals: `folderfolio_<what>_exists`, `_is_link`
     * and `_unwritable` — `zip` keeps the codes the ZIP has always answered.
     *
     * @return resource|WP_Error
     */
    public static function open(string $path, string $what = 'file'): mixed
    {
        // is_link() first: file_exists() follows a link, and answers for
        // what it points at.
        if (is_link($path)) {
            return new WP_Error(
                "folderfolio_{$what}_is_link",
                /* translators: %s: a file path. */
                sprintf(__('%s is a link to somewhere else. Choose another name.', 'folderfolio'), $path),
                ['status' => 409]
            );
        }

        if (file_exists($path)) {
            return new WP_Error(
                "folderfolio_{$what}_exists",
                /* translators: %s: a file path. */
                sprintf(__('%s is already there. Choose another name, or move that file first.', 'folderfolio'), $path),
                ['status' => 409]
            );
        }

        $folder = dirname($path);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a path an operator named, written in pieces; WP_Filesystem has no stream.
        $handle = is_dir($folder) && wp_is_writable($folder) ? fopen($path, 'xb') : false;

        if (false === $handle) {
            return new WP_Error(
                "folderfolio_{$what}_unwritable",
                /* translators: %s: a file path. */
                sprintf(__('%s could not be written. Check the folder exists and can be written to.', 'folderfolio'), $path),
                ['status' => 500]
            );
        }

        return $handle;
    }
}
