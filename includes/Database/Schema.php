<?php

declare(strict_types=1);

namespace FolderFolio\Database;

use FolderFolio\Domain\FolderPath;
use FolderFolio\Support\Swatches;

if (!defined('ABSPATH')) {
    exit;
}

class Schema
{
    /**
     * Every table migrate() creates, without the site's prefix.
     *
     * Named once so that a site deleted from a network takes them with it
     * (`Database\Network::dropTables()`). uninstall.php keeps its own copy —
     * it runs without the autoloader — and `SchemaTablesTest` holds the two
     * and migrate() to one list.
     */
    public const TABLES = [
        'folderfolio_folders',
        'folderfolio_attachment_folders',
        'folderfolio_folder_meta',
    ];

    /**
     * Tables an earlier version created and this one does not.
     *
     * `folderfolio_user_preferences` was made on every install from the first
     * version and nothing ever read or wrote it — a person's rail lives in a
     * user option (`RailPreferences`). Dropped before 1.0 (Nick, 25 Sep), while
     * no site has data in it, because a table that ships is a table migrated
     * for ever. migrate() drops each one; a deleted network site and
     * uninstall.php drop them too, for a site that never ran the upgrade.
     */
    public const RETIRED_TABLES = [
        'folderfolio_user_preferences',
    ];

    public function migrate(): void
    {
        global $wpdb;

        if (! function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $charset_collate = $wpdb->get_charset_collate();

        // Every CREATE TABLE below pins InnoDB, and it is load-bearing rather
        // than a default worth restating. MyISAM accepts START TRANSACTION and
        // ROLLBACK and ignores both, so on a MyISAM site Database\Transaction
        // would appear to work and would protect nothing — the delete paths
        // would go back to being able to destroy a subtree's membership and
        // leave the folders standing. dbDelta does not compare the engine
        // clause, so this only affects tables it creates; ensureInnoDb() below
        // carries an existing install across.
        $engine = 'ENGINE=InnoDB';

        // Folders table.
        //
        // parent_id is the source of truth for hierarchy. `path` and `depth`
        // are derived from it — a materialised path, so that subtree reads,
        // moves, deletes, breadcrumbs and cycle checks are all non-recursive.
        // See FolderPath for the format and why the trailing slash matters.
        //
        // object_type scopes a folder to a post type. Only 'attachment' is
        // used in 1.0; the column exists so posts and pages can follow without
        // a migration on live sites.
        $table_folders = $wpdb->prefix . 'folderfolio_folders';
        $sql_folders = "CREATE TABLE {$table_folders} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            parent_id BIGINT UNSIGNED NULL,
            path VARCHAR(255) NOT NULL DEFAULT '',
            depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
            object_type VARCHAR(20) NOT NULL DEFAULT 'attachment',
            name VARCHAR(191) NOT NULL,
            slug VARCHAR(191) NULL,
            color VARCHAR(20) NULL,
            icon VARCHAR(50) NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY parent_id (parent_id),
            KEY path (path),
            KEY object_type_parent (object_type, parent_id),
            KEY slug (slug)
        ) {$engine} {$charset_collate};";

        \dbDelta($sql_folders);

        // dbDelta adds columns and indexes; it never removes them. These three
        // were created speculatively and never read or written by any shipped
        // version, so there is no data to preserve. Dropping them now, before
        // 1.0, is the cheap moment — once a column ships to real sites,
        // removing it is a migration with a support cost.
        $this->dropColumns($table_folders, ['template_id', 'owner_id', 'visibility']);

        // 0.2.0 stored a free hex in `color`; a folder stores a swatch name
        // now. See Support\Swatches for why — in one line, a hex can only be
        // right on one admin colour scheme, and eight of them ship with core.
        //
        // Run unconditionally rather than behind a DB_VERSION check: it only
        // touches rows whose colour still starts with '#', so a second run is
        // a no-op, and a site that upgraded through a version where the check
        // did not fire is repaired rather than left half-converted.
        $this->migrateFolderColours($table_folders);

        // Attachment-folder assignments table.
        //
        // The primary key permits a file in many folders, and unlike every
        // competitor examined the code permits it too: assignment is an add,
        // not a delete-then-insert. That is what lets the migration wizard
        // import without taking files out of folders the user made.
        //
        // `import_run` is the id of the import that created the row, and null
        // on every row a person created. Undo deletes by it. It replaced a
        // window on `assigned_at`, which was wrong in a way no amount of care
        // with the window could fix: a row filed by hand *during* the import —
        // which screen 07 invites, by saying the run continues after you leave
        // the page — sat inside the window and was deleted by an undo that
        // promises to keep exactly that.
        $table_assignments = $wpdb->prefix . 'folderfolio_attachment_folders';
        $sql_assignments = "CREATE TABLE {$table_assignments} (
            folder_id BIGINT UNSIGNED NOT NULL,
            attachment_id BIGINT UNSIGNED NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            assigned_at DATETIME NOT NULL,
            import_run VARCHAR(32) NULL DEFAULT NULL,
            PRIMARY KEY  (folder_id, attachment_id),
            KEY attachment_id (attachment_id),
            KEY import_run (import_run)
        ) {$engine} {$charset_collate};";

        \dbDelta($sql_assignments);

        // Folder meta table.
        //
        // It shipped with PRIMARY KEY (folder_id) - one meta row per folder,
        // ever. dbDelta adds columns and indexes but will not alter a primary
        // key, so the table has to go and come back — only while it is empty,
        // which `dropIfEmpty()` checks rather than assumes: it holds locks,
        // pins, sorts, kinds and import provenance since tier 2.
        $table_meta = $wpdb->prefix . 'folderfolio_folder_meta';

        $this->dropIfEmpty($table_meta);
        $sql_meta = "CREATE TABLE {$table_meta} (
            folder_id BIGINT UNSIGNED NOT NULL,
            meta_key VARCHAR(191) NOT NULL,
            meta_value LONGTEXT NULL,
            PRIMARY KEY  (folder_id, meta_key),
            KEY meta_key (meta_key)
        ) {$engine} {$charset_collate};";

        \dbDelta($sql_meta);

        // Tables an earlier version made and nothing ever used (RETIRED_TABLES).
        // Unconditional: no version of the plugin wrote a row to any of them.
        foreach (self::RETIRED_TABLES as $retired) {
            // Identifiers cannot be bound as values — %i quotes one — and the
            // name is built from $wpdb->prefix and a fixed list.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping our own retired table; a schema change by definition.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $retired));
        }

        // Carry an install created before the engine was pinned: every table
        // a transactional write path touches. The meta table is one of them
        // since a delete takes a folder's meta with it (review M13), so it is
        // converted too (review L9) — a MyISAM meta table would keep rows a
        // rolled-back delete had removed.
        $this->ensureInnoDb([$table_folders, $table_assignments, $table_meta]);

        // Fill in path/depth for any row that predates those columns. Safe to
        // run every time: it only touches rows whose path is still empty.
        $this->backfillPaths();
    }

    /**
     * Convert tables that are not already InnoDB.
     *
     * Only reachable on an install that predates the pinned engine, which
     * before 1.0 means a development site. It is written to be safe anyway,
     * because the alternative to converting is a transaction that silently
     * protects nothing.
     *
     * Skipped entirely when the server cannot offer InnoDB. That is the case
     * this cannot fix, and is also why `Doctor` reports the engine rather than
     * this method assuming it succeeded: MySQL does not fail a
     * `CREATE TABLE … ENGINE=InnoDB` when InnoDB is unavailable, it quietly
     * substitutes the default engine and carries on.
     *
     * @param list<string> $tables
     */
    private function ensureInnoDb(array $tables): void
    {
        global $wpdb;

        if (!self::innoDbAvailable()) {
            return;
        }

        foreach ($tables as $table) {
            if (self::engineOf($table) === 'innodb') {
                continue;
            }

            // Identifiers cannot be bound as values — %i quotes one — and
            // $table is built from $wpdb->prefix — no caller-supplied value
            // reaches this.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- converting our own table's engine; a schema change by definition, nothing to cache.
            $wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB', $table));
        }
    }

    /**
     * The storage engine of a table, lower-cased, or null when unknown.
     *
     * `SHOW TABLE STATUS` rather than information_schema: it needs no extra
     * privilege, which matters on shared hosting where the database user often
     * cannot read information_schema.TABLES for anything but its own schema.
     */
    public static function engineOf(string $table): ?string
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema introspection; the answer must be live, never cached.
        $engine = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLE STATUS LIKE %s', $table),
            1 // The Engine column.
        );

        return $engine === null ? null : strtolower((string) $engine);
    }

    /**
     * Whether this server can create InnoDB tables at all.
     */
    public static function innoDbAvailable(): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- server introspection; the answer must be live, never cached.
        $support = $wpdb->get_var(
            "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'"
        );

        return in_array(strtoupper((string) $support), ['YES', 'DEFAULT'], true);
    }

    /**
     * Put back in the tree the folders nothing leads to.
     *
     * Two shapes, both of which the Status tab names and neither of which a
     * screen can undo, because the folders are not in the tree to be dragged:
     *
     * - **a parent that is gone** — the folder is moved to the top level;
     * - **a loop** — folders that are each other's ancestors. The one with
     *   the lowest id is moved to the top level, which opens the loop and
     *   leaves the others under it as they were.
     *
     * Until the security audit's phase 6 the repair rewrote the paths and
     * left `parent_id`, so a folder with no parent was reported fixed and
     * was still not in the tree, and a loop was not touched at all. The
     * writes that made these shapes are serialised now (`TreeLock`); this is
     * for the rows that are already there, and for whatever writes around
     * the service.
     *
     * A folder moved to the top level keeps its name unless one of that name
     * is already there, in which case it gets the next free ` (2)`.
     *
     * @return int Folders moved to the top level.
     */
    private function mendShape(): int
    {
        global $wpdb;

        $table = $wpdb->prefix . 'folderfolio_folders';

        /** @var list<array{id: string, parent_id: string|null}> $rows */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table, read during a repair; caching it would defeat the repair.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, parent_id FROM %i ORDER BY id', $table), ARRAY_A) ?: [];

        /** @var array<int, int|null> $parents */
        $parents = [];

        foreach ($rows as $row) {
            $parents[(int) $row['id']] = $row['parent_id'] === null ? null : (int) $row['parent_id'];
        }

        /** @var list<int> $toTop */
        $toTop = [];

        foreach ($parents as $id => $parent) {
            if ($parent !== null && !array_key_exists($parent, $parents)) {
                $toTop[] = $id;
                $parents[$id] = null;
            }
        }

        // In id order, so the folder that opens a loop is its lowest id.
        foreach (array_keys($parents) as $id) {
            $seen = [$id => true];
            $cursor = $parents[$id];

            while ($cursor !== null) {
                if ($cursor === $id) {
                    $toTop[] = $id;
                    $parents[$id] = null;

                    break;
                }

                // A loop further up that this folder only hangs from: it is
                // opened when the walk starts from one of its own members.
                if (isset($seen[$cursor])) {
                    break;
                }

                $seen[$cursor] = true;
                $cursor = $parents[$cursor] ?? null;
            }
        }

        foreach ($toTop as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a repair write to our own table.
            $row = $wpdb->get_row($wpdb->prepare('SELECT name, object_type FROM %i WHERE id = %d', $table, $id), ARRAY_A);

            if (!is_array($row)) {
                continue;
            }

            $name = (string) $row['name'];
            $free = $name;

            for ($n = 2; $n < 1000; $n++) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a repair read of our own table.
                $taken = (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM %i WHERE parent_id IS NULL AND object_type = %s AND name = %s AND id <> %d',
                    $table,
                    (string) $row['object_type'],
                    $free,
                    $id
                ));

                if ($taken === 0) {
                    break;
                }

                $free = mb_substr($name, 0, 185) . ' (' . $n . ')';
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a repair write to our own table.
            $wpdb->query($wpdb->prepare('UPDATE %i SET parent_id = NULL, name = %s WHERE id = %d', $table, $free, $id));
        }

        if ($toTop !== []) {
            wp_cache_set_last_changed('folderfolio');
        }

        return count($toTop);
    }

    /**
     * Recompute path and depth for every folder, from parent_id.
     *
     * parent_id is the source of truth, so this can always rebuild the derived
     * columns from scratch. Exposed through the Status screen and WP-CLI as a
     * repair action — Real Media Library ships five "reset" endpoints and
     * CatFolders a "clean-db"; two competitors independently concluding a
     * folder plugin needs a repair tool is enough evidence to build one before
     * the support inbox asks for it.
     *
     * Every row's path and depth are computed, and **only a row whose stored
     * values differ is written**. A repair on a tree that is in step issues no
     * UPDATE at all — until 25 Sep it wrote every folder (1,053 on the dev
     * site), and the Status tab then announced a repair that had not happened
     * (settings finding A8, Nick's call: an honest repair).
     *
     * @param bool $force Check every row. Without it — the migration's call —
     *                    nothing is read unless some row has an empty path.
     * @return int Folders whose path or depth had drifted, and were rewritten.
     */
    public function backfillPaths(bool $force = false): int
    {
        if (!$force) {
            return $this->rebuildPaths(false);
        }

        // The explicit repair is a structural write like any other, and
        // takes its turn. A tree that stayed busy for the whole wait is
        // reported as nothing repaired, which is what happened.
        $fixed = TreeLock::hold(fn (): int => $this->rebuildPaths(true));

        return is_int($fixed) ? $fixed : 0;
    }

    private function rebuildPaths(bool $force): int
    {
        global $wpdb;

        $table = $wpdb->prefix . 'folderfolio_folders';

        if (!$force) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table, read during a migration/repair; must not be cached.
            $pending = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT COUNT(*) FROM %i WHERE path = '' OR path IS NULL", $table)
            );

            if ($pending === 0) {
                return 0;
            }
        }

        // The explicit repair first puts back in the tree what no screen
        // can reach: a folder whose parent is gone, and folders tied into a
        // loop. Then the paths are rebuilt from what that leaves.
        $mended = $force ? $this->mendShape() : 0;

        /** @var list<array{id: string, parent_id: string|null, path: string|null, depth: string|null}> $rows */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table, read during a migration/repair; must not be cached.
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT id, parent_id, path, depth FROM %i', $table),
            ARRAY_A
        ) ?: [];

        /** @var array<int, int|null> $parents */
        $parents = [];

        /** @var array<int, array{path: string, depth: int|null}> $stored */
        $stored = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $parents[$id] = $row['parent_id'] === null ? null : (int) $row['parent_id'];
            $stored[$id] = [
                'path' => (string) $row['path'],
                'depth' => $row['depth'] === null ? null : (int) $row['depth'],
            ];
        }

        $written = $mended;

        foreach ($parents as $id => $_parent) {
            $chain = [];
            $cursor = $id;
            $guard = 0;

            // Walk to the root, defending against a cycle in existing data
            // rather than looping forever. A cycle cannot be created through
            // FolderService, but this routine exists precisely for rows that
            // got into a state the service would not have allowed.
            while ($cursor !== null && $guard++ <= FolderPath::MAX_DEPTH + 1) {
                if (in_array($cursor, $chain, true)) {
                    $chain = [];
                    break;
                }

                array_unshift($chain, $cursor);
                $next = $parents[$cursor] ?? null;

                // A parent that is not a folder any more ends the chain, as
                // Doctor's check reads it: such a folder's path starts at
                // itself. Walking on put the missing id at the front, Doctor
                // then expected a path without it, and the Status tab asked
                // for a repair that could never clear (review L9).
                $cursor = $next !== null && array_key_exists($next, $parents) ? $next : null;
            }

            if ($chain === []) {
                continue;
            }

            $path = FolderPath::SEPARATOR
                . implode(FolderPath::SEPARATOR, $chain)
                . FolderPath::SEPARATOR;
            $depth = count($chain) - 1;

            if ($stored[$id]['path'] === $path && $stored[$id]['depth'] === $depth) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a repair write to our own table; last_changed is bumped below.
            $written += (int) $wpdb->update(
                $table,
                ['path' => $path, 'depth' => $depth],
                ['id' => $id]
            );
        }

        // A path is what subtree reads and the tree are built from; every
        // write to our tables bumps the key the folder queries are cached by.
        if ($written > 0) {
            wp_cache_set_last_changed('folderfolio');
        }

        return $written;
    }

    /**
     * Turn every stored hex colour into the nearest swatch name.
     *
     * Reads the distinct values rather than the rows: a site with 5,000
     * folders has at most ten colours among them, so this is ten small
     * UPDATEs and not one per folder.
     */
    private function migrateFolderColours(string $table): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table, read once during a migration; must not be cached.
        $hexes = $wpdb->get_col(
            $wpdb->prepare('SELECT DISTINCT color FROM %i WHERE color LIKE %s', $table, '#%')
        );

        foreach ($hexes as $hex) {
            // null when the value is not a hex this can read — '#nope', or a
            // truncation. Clearing it is the safe end of the two: the column
            // is validated against the ten names from here on, and a value
            // that is none of them would fail every later save of that folder.
            $swatch = Swatches::nearest((string) $hex);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a write to our own table during a migration; nothing to cache.
            $wpdb->update(
                $table,
                ['color' => $swatch],
                ['color' => $hex],
                ['%s'],
                ['%s']
            );
        }
    }

    /**
     * Drop columns, if they are there.
     *
     * An ALTER against a column that was never created must not fatal — a site
     * installing 1.0 fresh never had these, and a site upgrading did.
     *
     * @param list<string> $columns
     */
    private function dropColumns(string $table, array $columns): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema introspection; the answer must be live, never cached.
        $existing = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table)) ?: [];

        foreach ($columns as $column) {
            if (!in_array($column, $existing, true)) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping a dead column from our own table; a schema change by definition.
            $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN %i', $table, $column));
        }
    }

    /**
     * Drop a table only when it holds no rows.
     *
     * Used where a definition changed in a way dbDelta cannot apply in place.
     */
    private function dropIfEmpty(string $table): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema introspection; the answer must be live, never cached.
        $exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $table)
        );

        if ($exists !== $table) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table, counted during a migration; must not be cached.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)) > 0) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- replacing our own empty table; a schema change by definition.
        $wpdb->query($wpdb->prepare('DROP TABLE %i', $table));
    }
}
