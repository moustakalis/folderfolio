<?php

declare(strict_types=1);

namespace FolderFolio\Domain;

use FolderFolio\Database\TreeLock;
use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * How many folders one tree may hold.
 *
 * Until the security audit's phase 6 nothing said. The tree is read whole —
 * the rail asks for all of it — and that read's memory grows with every
 * folder, so past some number the answer no longer fits in the memory PHP
 * gives a request and the rail has no tree for anybody. An Author, who may
 * make folders, could get a site there in under a minute through the bulk
 * route (finding L1).
 *
 * 20,000 is the number an import file was already held to
 * (`JsonSource::MAX_FOLDERS`), and the tree read is measured to fit in a PHP
 * with 128 MB at that size (`FolderCeilingTest`, `tests/security/ceiling.py`).
 * It is per tree: media, posts and pages each have their own.
 *
 * Asked wherever folders are made — `FolderService::create()` and
 * `duplicate()`, a bulk create's plan, an import's start — and always inside
 * the tree's lock, so that the count and the write are one step.
 *
 * Filter: `folderfolio_max_folders` (int). A site that knows its PHP has
 * room can raise it; `0` is no limit at all.
 */
final class FolderLimit
{
    public const MAX = 20000;

    /**
     * The count of each type's folders, for the turn it was read in.
     *
     * A bulk create asks for room once for every folder it makes, and a
     * count of 20,000 rows 500 times over is most of a second. Inside one
     * hold of the tree's lock nobody else can add or remove a folder, so the
     * count is read once and kept in step by `made()`. Outside a hold it is
     * read every time.
     *
     * @var array{turn: int, have: array<string, int>}
     */
    private static array $counted = ['turn' => 0, 'have' => []];

    public static function max(): int
    {
        $max = apply_filters('folderfolio_max_folders', self::MAX);

        return is_numeric($max) ? max(0, (int) $max) : self::MAX;
    }

    /**
     * Said after folders are made, so the count kept for this turn stays true.
     */
    public static function made(string $objectType, int $count = 1): void
    {
        $turn = TreeLock::turn();

        if ($turn !== 0 && self::$counted['turn'] === $turn && isset(self::$counted['have'][$objectType])) {
            self::$counted['have'][$objectType] += $count;
        }
    }

    private static function have(string $objectType, FolderRepository $folders): int
    {
        $turn = TreeLock::turn();

        if ($turn === 0) {
            return $folders->countOfType($objectType);
        }

        if (self::$counted['turn'] !== $turn) {
            self::$counted = ['turn' => $turn, 'have' => []];
        }

        return self::$counted['have'][$objectType] ??= $folders->countOfType($objectType);
    }

    /**
     * Null when `$adding` more folders fit in this type's tree, the refusal
     * when they do not.
     */
    public static function refuse(string $objectType, int $adding, ?FolderRepository $folders = null): ?WP_Error
    {
        $max = self::max();

        if ($max === 0 || $adding <= 0) {
            return null;
        }

        $have = self::have($objectType, $folders ?? new FolderRepository());

        if ($have + $adding <= $max) {
            return null;
        }

        return new WP_Error(
            'folderfolio_too_many_folders',
            sprintf(
                /* translators: 1: the most folders a library may hold, 2: how many there would be. */
                __('The limit here is %1$s folders, and that would make %2$s. Delete some folders to make room.', 'folderfolio'),
                number_format_i18n($max),
                number_format_i18n($have + $adding)
            ),
            ['status' => 400]
        );
    }
}
