<?php

declare(strict_types=1);

namespace FolderFolio\Database;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One structural write to a site's folders at a time.
 *
 * Every write that shapes the tree — create, rename, move, reorder, copy,
 * delete, a bulk create, an import's batch — asks its questions first and
 * writes afterwards: is that name free here, is the new parent outside the
 * folder being moved, does the parent exist. Each answer is true when it is
 * given and can be false by the time the write lands, if another request is
 * between its own questions and its own write. Two moves then tie two
 * folders into a loop, two creates make one name twice, and a create lands
 * in a folder a delete has already read past (security audit, K1–K3: 9, 12
 * and 2 of 25 attempts with nothing but two requests sent at once).
 *
 * So the questions and the write happen inside one named lock for the
 * site's tree. It is taken **before** the transaction opens and let go after
 * it ends: a transaction that opened first would be reading a snapshot from
 * before the lock was granted, which is the stale answer again.
 *
 * - **Named for the database and the table prefix**, as the importer's lock
 *   is: a network's sites, and two installs on one server, do not share it.
 * - **The connection's.** A PHP that dies lets it go with its connection.
 * - **Re-entrant**: `reorder()` calls `move()`, a bulk create calls
 *   `create()` — the outermost `hold()` is the one that takes and releases.
 * - **A database with no named locks** (WordPress on SQLite answers
 *   `GET_LOCK()` with `1=1`) is let through: only the answer `0` — somebody
 *   else has it — is a refusal. Such a database has one writer at a time
 *   anyway.
 */
final class TreeLock
{
    /** Seconds a write waits for its turn. Filter: `folderfolio_tree_lock_wait`. */
    public const WAIT_SECONDS = 15;

    private static int $depth = 0;

    /** Counts the turns taken, so that what is cached for one is not read in the next. */
    private static int $turn = 0;

    /**
     * The turn being held, or 0 when none is — `FolderLimit` keeps its count
     * of a tree's folders for as long as this number does not change.
     */
    public static function turn(): int
    {
        return self::$depth > 0 ? self::$turn : 0;
    }

    public static function name(): string
    {
        global $wpdb;

        // Asked for by name: a site whose database is chosen by a drop-in
        // may not define the constant, and an undefined constant is fatal.
        $database = defined('DB_NAME') ? (string) constant('DB_NAME') : '';

        return 'folderfolio_tree_' . md5($database . '/' . $wpdb->prefix);
    }

    /**
     * Run `$work` as the only structural write to this site's tree.
     *
     * @template T
     * @param callable(): T $work
     * @return T|WP_Error The work's own answer, or a refusal when the tree
     *                    stayed busy for the whole wait.
     */
    public static function hold(callable $work): mixed
    {
        global $wpdb;

        if (self::$depth > 0) {
            self::$depth++;

            try {
                return $work();
            } finally {
                self::$depth--;
            }
        }

        $name = self::name();
        $wait = max(0, (int) apply_filters('folderfolio_tree_lock_wait', self::WAIT_SECONDS));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not a data read; nothing to cache.
        $answer = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $wait));

        if (!self::granted($answer)) {
            return new WP_Error(
                'folderfolio_tree_busy',
                __('Somebody else is changing the folders right now. Try again in a moment.', 'folderfolio'),
                ['status' => 409]
            );
        }

        self::$depth = 1;
        ++self::$turn;

        try {
            return $work();
        } finally {
            self::$depth = 0;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not a data read; nothing to cache.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /**
     * Whether what the database answered `GET_LOCK()` with lets the write run.
     *
     * `0` is the one answer that means somebody else holds it. `1` is a
     * grant; anything else is a database that has no named locks, and is
     * let through — `Modules\Import\Runner::lockGranted()` reads it the same.
     */
    public static function granted(mixed $answer): bool
    {
        return '0' !== trim((string) $answer);
    }
}
