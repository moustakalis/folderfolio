<?php

declare(strict_types=1);

namespace FolderFolio\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * How many ZIP downloads may be streaming at once (security audit, F1).
 *
 * A download is written by PHP as it is read, so each one open is one PHP
 * worker for as long as its reader takes — and a reader may take hours on
 * purpose. With as many slow downloads as PHP has workers, measured on nginx
 * and PHP-FPM, the site stopped answering. So a download takes a **slot**
 * first, and there are only so many: a few for the whole install, fewer for
 * one person, so that nobody can hold the install's by themselves.
 *
 * ## Why a file lock and not a database lock
 *
 * A slot has to be given back when the download ends *however* it ends — the
 * reader went away, the worker was killed — and it has to stay taken for as
 * long as the worker is busy. `flock()` does both: the operating system drops
 * it with the process's file handle, and holds it until then. A MySQL named
 * lock (which the importer uses, for requests that last a second) does the
 * first and not the second: a worker waiting on a slow reader sends the
 * database nothing, the server closes the idle connection at `wait_timeout`,
 * and the lock goes with it while the download carries on. Measured: with
 * `wait_timeout` 5, a lock taken at 0 s was free at 8 s.
 *
 * The lock files are empty, in the server's temporary directory, and local to
 * the machine — which is the right reach, because so are the workers.
 *
 * ## When it cannot work
 *
 * No writable temporary directory, a file system without `flock()`: the
 * download goes ahead unlimited, as it did before there were slots. A limit
 * that failed shut would turn a host's odd configuration into "downloads
 * never work".
 */
final class DownloadSlots
{
    public const SITE = 'site';
    public const PERSON = 'person';

    /** @var list<array{0: resource, 1: string, 2: bool}> Handle, path, and whether the file goes when the slot does. */
    private array $held = [];

    private string $directory;

    /** @param string|null $directory Where the lock files go; the server's temporary directory when null. */
    public function __construct(?string $directory = null)
    {
        $this->directory = trailingslashit($directory ?? get_temp_dir());
    }

    /** Downloads streaming at once on this install. 0 is no limit. */
    public static function siteLimit(): int
    {
        /**
         * Filters how many ZIP downloads may be streaming at once on this
         * install — every site of a network together, because they share
         * PHP's workers. 3 by default; 0 is no limit.
         *
         * Each open download holds one PHP worker until its reader has it
         * all. Keep this below the number of workers PHP runs (PHP-FPM's
         * `pm.max_children`, 5 where nobody has changed it).
         *
         * @param int $downloads
         */
        return max(0, (int) apply_filters('folderfolio_zip_max_open', 3));
    }

    /** Downloads one person may have streaming at once. 0 is no limit. */
    public static function personLimit(): int
    {
        /**
         * Filters how many ZIP downloads one person may have streaming at
         * once. 2 by default; 0 is no limit. Below the install's own limit,
         * so that one person cannot take every slot.
         *
         * @param int $downloads
         */
        return max(0, (int) apply_filters('folderfolio_zip_max_open_per_user', 2));
    }

    /**
     * Take a slot for this person, and hold it until `release()` or the end
     * of the request.
     *
     * @return self::SITE|self::PERSON|null Which limit refused it; null when
     *                                      the slot is held, or when slots
     *                                      cannot work here.
     */
    public function take(int $userId): ?string
    {
        $person = self::personLimit();

        if ($person > 0) {
            $got = $this->first('u' . $userId, $person, true);

            if (null === $got) {
                return null;
            }

            if (!$got) {
                return self::PERSON;
            }
        }

        $site = self::siteLimit();

        if ($site > 0 && false === $this->first('s', $site, false)) {
            $this->release();

            return self::SITE;
        }

        return null;
    }

    /** Would `take()` be refused now? Takes a slot and gives it straight back. */
    public function busy(int $userId): ?string
    {
        $refused = $this->take($userId);
        $this->release();

        return $refused;
    }

    public function release(): void
    {
        foreach ($this->held as [$handle, $path, $removable]) {
            // Removed while still locked, so nobody can take the name between
            // the two; `lock()` looks for exactly this.
            if ($removable) {
                @unlink($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- an empty lock file in the temporary directory; failing to remove it costs nothing.
            }

            flock($handle, LOCK_UN);
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a lock handle, not a file being written.
        }

        $this->held = [];
    }

    /**
     * The first free slot of `$count`.
     *
     * @return bool|null True: held. False: all taken. Null: cannot lock here.
     */
    private function first(string $kind, int $count, bool $removable): ?bool
    {
        for ($slot = 0; $slot < $count; $slot++) {
            $state = $this->lock($this->directory . 'folderfolio-zip-' . self::install() . '-' . $kind . '-' . $slot . '.lock', $removable);

            if (false !== $state) {
                return $state;
            }
        }

        return false;
    }

    /** @return bool|null True: held. False: somebody else has it. Null: cannot lock here. */
    private function lock(string $path, bool $removable): ?bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $isNew = !file_exists($path);
            // 'c': made if missing, never emptied, never written.
            $handle = @fopen($path, 'c'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock() needs a handle; WP_Filesystem has no locks.

            if (false === $handle) {
                return null;
            }

            if ($isNew) {
                // The temporary directory may be shared with other accounts
                // on the machine; a lock they could open they could hold.
                @chmod($path, 0600); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
            }

            $wouldBlock = 0;

            if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

                return 1 === $wouldBlock ? false : null;
            }

            $stat = fstat($handle);

            // Its last holder removed it between our open and our lock: what
            // we hold is a file with no name, and the next request would make
            // a new one and hold that. Ask again.
            if (is_array($stat) && 0 === $stat['nlink']) {
                fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

                continue;
            }

            $this->held[] = [$handle, $path, $removable];

            return true;
        }

        return null;
    }

    /**
     * This install's part of a lock file's name.
     *
     * Hashed with the site's salt, so that another account on the machine
     * cannot know the name before the file exists and make it first.
     */
    private static function install(): string
    {
        global $wpdb;

        $database = defined('DB_NAME') ? (string) constant('DB_NAME') : '';

        return substr(wp_hash('folderfolio-zip|' . $database . '|' . $wpdb->base_prefix), 0, 12);
    }
}
