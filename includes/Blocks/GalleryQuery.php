<?php

declare(strict_types=1);

namespace FolderFolio\Blocks;

use FolderFolio\Domain\FolderService;
use WP_Post;
use WP_Query;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which attachments a gallery block shows.
 *
 * Kept apart from render.php because this is the part with consequences: it is
 * **the first code path in this plugin an unauthenticated visitor reaches**.
 * Everything else is behind `upload_files`. So it is a class with one job, it
 * can be tested directly, and the rules it has to keep are written where they
 * are enforced rather than in a template:
 *
 * - attachments only, `post_status = inherit`, through WP_Query rather than
 *   SQL of ours — **and then `publiclyViewable()`, because WP_Query alone
 *   does not apply the rule**: an image uploaded to a private, draft or
 *   password-protected post is not shown, whoever is looking.
 * - **Folders are not access control.** Putting a file in a folder does not
 *   make it private and never will. A gallery can only ever surface what the
 *   theme would surface anyway; that is a rule, not an implementation detail,
 *   and the docs say so in those words.
 * - nothing is read from the request. The block's attributes are the whole
 *   input, and they come from the post content.
 */
final class GalleryQuery
{
    /**
     * A ceiling, not a default.
     *
     * `limit: 0` means "the whole folder", and a folder with nine thousand
     * files in it would otherwise render nine thousand `<img>` tags into a
     * page. The number is high enough that no real gallery meets it and low
     * enough that a mistake stays a page rather than becoming an outage.
     */
    public const MAX = 500;

    /**
     * How many folders one gallery reads.
     *
     * Each folder is a query, and in folder order with subfolders it is one
     * per subfolder. The list comes from post content — or from anyone who
     * may edit a post, through core's block-renderer route — and nothing
     * bounded it: the security audit of December 2026 (S3) held a PHP worker
     * for 38 seconds with one folder id repeated ten thousand times, as a
     * Contributor, on a tree of eight folders. A folder is read once however
     * often it is named, and the fifty-first distinct folder is not read.
     */
    public const MAX_FOLDERS = 50;

    /**
     * How many files a gallery in folder order looks at, and how many
     * subfolders it walks to find them.
     *
     * Folder order was the one order in which the database was handed the
     * whole folder: `orderby => post__in` is `ORDER BY FIELD(ID, …every id…)`,
     * which compares every row with the whole list. The security audit of
     * December 2026 (C1) measured a page view at 26 seconds with 100,000
     * files in the folder, a Contributor asking the block renderer for it on
     * any folder, and four such requests leaving a site with four workers
     * unable to answer its login page. With subfolders it was also a query
     * a folder: 2,000 of them, 2.7 seconds.
     *
     * So the ids are read in order up to `MAX_IDS`, across every folder the
     * gallery was given, walking no more than `MAX_SUBFOLDERS` folders for
     * them — folders that hold something: an empty one is neither read nor
     * counted; and the posts are asked for `MAX` at a time, from the front,
     * until the gallery is full. No query sorts more than `MAX` rows.
     */
    public const MAX_IDS = 5000;
    public const MAX_SUBFOLDERS = 500;

    /**
     * How long a resolved id list is kept by a persistent object cache. The
     * key already changes with every write to the folders, so this is not
     * what keeps it fresh; it is what stops entries nobody will read again
     * from staying for ever.
     */
    private const CACHE_SECONDS = DAY_IN_SECONDS;

    /**
     * `folder` since tier 2 item 8: the order the folder shows its files in
     * the library — its positions when it is in Custom order, its own file
     * sort when it has one, newest first when it has neither.
     *
     * @var list<string>
     */
    public const ORDER_BY = ['date', 'title', 'menu_order', 'rand', 'folder'];

    private FolderService $folders;

    public function __construct(?FolderService $folders = null)
    {
        $this->folders = $folders ?? new FolderService();
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return list<WP_Post>
     */
    public function attachments(array $attributes): array
    {
        $orderBy = is_string($attributes['orderBy'] ?? null) ? $attributes['orderBy'] : 'date';
        $order = 'asc' === ($attributes['order'] ?? 'desc') ? 'ASC' : 'DESC';
        $limit = (int) ($attributes['limit'] ?? 0);

        if (!in_array($orderBy, self::ORDER_BY, true)) {
            $orderBy = 'date';
        }

        $inFolderOrder = 'folder' === $orderBy;
        $ids = $this->attachmentIds($attributes, $inFolderOrder);

        if ([] === $ids) {
            return [];
        }

        if ($inFolderOrder) {
            return $this->inTheirOrder($ids, $limit > 0 ? min($limit, self::MAX) : self::MAX);
        }

        $query = new WP_Query([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            // Images only, asked of the database: the renderer skips what is
            // not one, and a limit taken before that left "show me six"
            // showing five when a PDF was among the newest six.
            'post_mime_type' => 'image',
            'post__in' => $ids,
            'orderby' => $orderBy,
            'order' => $order,
            // Always the ceiling, not the block's limit: the visibility filter
            // below removes rows, and slicing afterwards is what keeps
            // "show me six" meaning six.
            'posts_per_page' => self::MAX,
            'ignore_sticky_posts' => true,
            // Nothing paginates, so the second COUNT query is waste on a page
            // that is very often served from a full-page cache anyway.
            'no_found_rows' => true,
            'update_post_term_cache' => false,
        ]);

        /** @var list<WP_Post> $posts */
        $posts = $query->posts;

        $posts = $this->publiclyViewable($posts);

        return $limit > 0 ? array_slice($posts, 0, $limit) : $posts;
    }

    /**
     * The first `$want` of these ids that may be shown, in the order given.
     *
     * The ids already are the order, so they are taken from the front a
     * piece at a time and each piece's posts asked for by themselves:
     * `post__in` keeps a piece's order, and a piece is `MAX` ids. A file
     * that may not be shown costs the gallery nothing — the next piece
     * fills its place — where one query for the first `MAX` rows left a gap
     * for every hidden file among them.
     *
     * @param list<int> $ids
     *
     * @return list<WP_Post>
     */
    private function inTheirOrder(array $ids, int $want): array
    {
        $found = [];

        foreach (array_chunk($ids, self::MAX) as $piece) {
            $query = new WP_Query([
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'post_mime_type' => 'image',
                'post__in' => $piece,
                'orderby' => 'post__in',
                'posts_per_page' => count($piece),
                'ignore_sticky_posts' => true,
                'no_found_rows' => true,
                'update_post_term_cache' => false,
            ]);

            /** @var list<WP_Post> $posts */
            $posts = $query->posts;

            array_push($found, ...$this->publiclyViewable($posts));

            if (count($found) >= $want) {
                break;
            }
        }

        return array_slice($found, 0, $want);
    }

    /**
     * Drop anything the theme would not show anyway.
     *
     * **WP_Query does not do this for us, and the test that says so was worth
     * writing.** `post_status = 'inherit'` returns an attachment whose parent
     * is private, draft or trashed, to a logged-out visitor — measured, not
     * assumed. Core's own gallery never hits this because its ids live in post
     * content; ours come from a folder, and a folder is not access control.
     *
     * `is_post_publicly_viewable()` is the right question because it is the
     * same question the rest of WordPress asks, and because it does not depend
     * on who is looking: an editor previewing the page sees exactly the
     * gallery a visitor will get. A gallery that shows the author one more
     * image than it shows the world is the worst version of this bug — it
     * publishes a page that does not contain what they saw.
     *
     * @param list<WP_Post> $posts
     *
     * @return list<WP_Post>
     */
    private function publiclyViewable(array $posts): array
    {
        $parents = array_values(array_unique(array_filter(
            array_map(static fn (WP_Post $post): int => (int) $post->post_parent, $posts)
        )));

        if ([] !== $parents) {
            // One query for the parents rather than one per image: the check
            // below reads each attachment's parent status.
            _prime_post_caches($parents, false, false);
        }

        return array_values(array_filter(
            $posts,
            static fn (WP_Post $post): bool => is_post_publicly_viewable($post)
                && !self::behindAPassword($post)
                && !self::onABinnedPost($post)
        ));
    }

    /**
     * Whether the post this file was uploaded to is in the bin.
     *
     * Core takes such a file's status from what its parent was *before* it
     * was binned, so a file on a post that was published and then thrown
     * away still counts as publicly viewable — and was shown (security
     * audit, V1). Somebody took that post down; its pictures go with it,
     * and come back when it is restored. Core's REST media routes refuse
     * such a file to a visitor as well.
     *
     * A parent of a post type that is not public is deliberately *not*
     * asked about: a picture uploaded while editing a synced pattern hangs
     * on a post of such a type, and is meant to be seen.
     */
    private static function onABinnedPost(WP_Post $post): bool
    {
        $parent = $post->post_parent > 0 ? get_post($post->post_parent) : null;

        return $parent instanceof WP_Post && 'trash' === $parent->post_status;
    }

    /**
     * Whether an image was uploaded to a post that asks for a password.
     *
     * A password-protected post's status is `publish`, so
     * `is_post_publicly_viewable()` says yes — and this class's own comment
     * said such a parent was respected, which it was not (security audit S6,
     * December 2026). Core's `[gallery]` refuses the same image.
     *
     * The parent's password is read, not `post_password_required()`: that
     * asks whether *this visitor* has typed it, and a gallery that differs by
     * visitor is the thing the rule above exists to prevent — as well as one
     * a page cache would then serve to everybody.
     */
    private static function behindAPassword(WP_Post $post): bool
    {
        if ('' !== (string) $post->post_password) {
            return true;
        }

        $parent = $post->post_parent > 0 ? get_post($post->post_parent) : null;

        return $parent instanceof WP_Post && '' !== (string) $parent->post_password;
    }

    /**
     * The folders' attachment ids, resolved once and cached.
     *
     * `wp_cache_get_last_changed()` is in the key, which is how core's own term
     * and comment queries do this: any write to the assignments table calls
     * `wp_cache_set_last_changed('folderfolio')` and every cached id set for
     * the old timestamp becomes unreachable in the same instant. Without a
     * persistent object cache this is a per-request cache and still worth
     * having — a page with four galleries on it resolves each folder once.
     *
     * In folder order the ids come back in the order each folder shows its
     * files, and the key says so: the same folders in date order are a
     * different list.
     *
     * @param array<string, mixed> $attributes
     *
     * @return list<int>
     */
    private function attachmentIds(array $attributes, bool $inFolderOrder = false): array
    {
        $folderIds = self::folderIds($attributes['folderIds'] ?? null);

        if ([] === $folderIds) {
            return [];
        }

        $descendants = (bool) ($attributes['includeDescendants'] ?? false);

        // The list is hashed: at fifty ids the key is still short, but a key
        // is not somewhere to put a string whose length a request chooses.
        $key = 'gallery:' . md5(implode(',', $folderIds)) . ':' . ($descendants ? '1' : '0')
            . ($inFolderOrder ? ':ordered' : '')
            . ':' . wp_cache_get_last_changed('folderfolio');

        $cached = wp_cache_get($key, 'folderfolio');

        if (is_array($cached)) {
            /** @var list<int> $cached */
            return $cached;
        }

        $ids = [];
        $foldersLeft = self::MAX_SUBFOLDERS;

        foreach ($folderIds as $folderId) {
            // In folder order the list is bounded as it is read: MAX_IDS
            // files and MAX_SUBFOLDERS folders, for all the folders together.
            $room = self::MAX_IDS - count($ids);

            if ($inFolderOrder && $room <= 0) {
                break;
            }

            $inFolder = match (true) {
                $inFolderOrder && $descendants => $this->folders->orderedSubtreeAttachmentIds($folderId, $room, $foldersLeft),
                $inFolderOrder => $this->folders->orderedAttachmentIds($folderId, $room),
                default => $this->folders->attachmentIds($folderId, $descendants),
            };

            foreach ($inFolder as $attachmentId) {
                $ids[] = (int) $attachmentId;
            }
        }

        $ids = array_values(array_unique($ids));

        if ($inFolderOrder) {
            $ids = array_slice($ids, 0, self::MAX_IDS);
        }

        wp_cache_set($key, $ids, 'folderfolio', self::CACHE_SECONDS);

        return $ids;
    }

    /**
     * The folders a gallery reads: positive ids, each once, in the order they
     * were given, and no more than `MAX_FOLDERS` of them.
     *
     * Public and static because it is the whole of the rule, and the rule is
     * worth being able to ask without a database.
     *
     * @return list<int>
     */
    public static function folderIds(mixed $given): array
    {
        if (!is_array($given)) {
            return [];
        }

        $ids = [];

        foreach ($given as $id) {
            $id = is_scalar($id) ? (int) $id : 0;

            if ($id > 0 && !isset($ids[$id])) {
                $ids[$id] = true;

                if (count($ids) === self::MAX_FOLDERS) {
                    break;
                }
            }
        }

        return array_keys($ids);
    }
}
