<?php

namespace FolderFolio\Tests\Integration\Blocks;

use FolderFolio\Blocks\GalleryQuery;
use FolderFolio\Database\Schema;
use WP_UnitTestCase;

/**
 * What a gallery can and cannot show.
 *
 * This is the plugin's only unauthenticated surface: everything else is behind
 * `upload_files`, and this runs for whoever is reading the page. So the tests
 * are written from the visitor's side — logged out, no capabilities — and they
 * assert the thing the docs promise in those words: **folders are not access
 * control**. Filing a private site's attachment into a folder must not publish
 * it, and a gallery must not become a way to enumerate media a theme would
 * never show.
 */
class GalleryQueryTest extends WP_UnitTestCase
{
    private int $folder;

    public function setUp(): void
    {
        parent::setUp();

        (new Schema())->migrate();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");

        // The fixture is built as somebody who is allowed to build it. Filing
        // media is `upload_files` plus `edit_post` per attachment, so a run
        // with no user gets a WP_Error from `assign()` and a test that fails
        // for the wrong reason — which is how this was written the first time.
        // Every assertion below then switches to the visitor.
        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));

        $folder = \FolderFolio::createFolder('Gallery');
        $this->assertNotWPError($folder);
        $this->folder = $folder->id;
    }

    /**
     * An attachment that behaves like one.
     *
     * The factory alone makes a row with no `_wp_attached_file`, so
     * `wp_get_attachment_image()` returns an empty string and the renderer —
     * correctly — skips it as a non-image. Half an hour went into that the
     * first time.
     */
    private function attachment(int $parent): int
    {
        $id = $this->factory->post->create([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_parent' => $parent,
            'post_mime_type' => 'image/jpeg',
        ]);

        update_post_meta($id, '_wp_attached_file', 'folderfolio-test.jpg');
        wp_update_attachment_metadata($id, [
            'width' => 600,
            'height' => 400,
            'file' => 'folderfolio-test.jpg',
            'sizes' => [],
        ]);

        return $id;
    }

    /** An attachment on a published post: the ordinary case. */
    private function publicImage(): int
    {
        return $this->attachment($this->factory->post->create(['post_status' => 'publish']));
    }

    /**
     * @test
     */
    public function a_gallery_shows_the_folder_it_was_given(): void
    {
        $image = $this->publicImage();
        \FolderFolio::assign([$image], $this->folder);

        wp_set_current_user(0);

        $found = (new GalleryQuery())->attachments(['folderIds' => [$this->folder]]);

        $this->assertSame([$image], array_map(static fn ($post): int => $post->ID, $found));
    }

    /**
     * @test
     */
    public function a_gallery_does_not_publish_an_attachment_on_a_private_post(): void
    {
        $hidden = $this->attachment($this->factory->post->create(['post_status' => 'private']));
        $visible = $this->publicImage();

        \FolderFolio::assign([$hidden, $visible], $this->folder);

        // The visitor. No user, no capabilities, which is who this code path
        // actually runs for.
        wp_set_current_user(0);

        $found = array_map(
            static fn ($post): int => $post->ID,
            (new GalleryQuery())->attachments(['folderIds' => [$this->folder]])
        );

        $this->assertContains($visible, $found);
        $this->assertNotContains(
            $hidden,
            $found,
            'Filing an attachment into a folder does not make it public.'
        );
    }

    /**
     * @test
     *
     * Security audit S6. A password-protected post is `publish`, so the
     * status test alone lets its images through — to a visitor who has not
     * typed the password, and by the same rule to one who has: the gallery
     * does not depend on who is looking.
     */
    public function a_gallery_does_not_publish_an_image_uploaded_to_a_password_protected_post(): void
    {
        $post = $this->factory->post->create(['post_status' => 'publish', 'post_password' => 'open sesame']);
        $hidden = $this->attachment($post);
        $visible = $this->publicImage();

        \FolderFolio::assign([$hidden, $visible], $this->folder);

        // The precondition: the status test alone would show it.
        $this->assertTrue(is_post_publicly_viewable($hidden));

        $gallery = fn (): array => array_map(
            static fn ($found): int => $found->ID,
            (new GalleryQuery())->attachments(['folderIds' => [$this->folder]])
        );

        wp_set_current_user(0);
        $this->assertContains($visible, $gallery());
        $this->assertNotContains($hidden, $gallery(), 'a visitor');

        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));
        $this->assertNotContains($hidden, $gallery(), 'and the administrator sees the gallery the visitor gets');
    }

    /**
     * @test
     */
    public function an_administrator_sees_the_same_gallery_a_visitor_does(): void
    {
        $hidden = $this->attachment($this->factory->post->create(['post_status' => 'private']));

        \FolderFolio::assign([$hidden], $this->folder);

        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));

        // Deliberate: a gallery is page content, and page content cannot mean
        // one thing for the author and another for everybody else. An editor
        // who could see an extra image here would publish a page that does not
        // contain it, which is the worst version of this bug — invisible to
        // the person who could fix it.
        $found = array_map(
            static fn ($post): int => $post->ID,
            (new GalleryQuery())->attachments(['folderIds' => [$this->folder]])
        );

        $this->assertNotContains($hidden, $found);
    }

    /**
     * @test
     */
    public function nothing_comes_back_for_a_folder_that_does_not_exist(): void
    {
        $this->assertSame([], (new GalleryQuery())->attachments(['folderIds' => [999999]]));
        $this->assertSame([], (new GalleryQuery())->attachments(['folderIds' => []]));
        $this->assertSame([], (new GalleryQuery())->attachments([]));
    }

    /**
     * @test
     */
    public function subfolders_are_included_only_when_asked(): void
    {
        $child = \FolderFolio::createFolder('Below', $this->folder);
        $this->assertNotWPError($child);

        $top = $this->publicImage();
        $below = $this->publicImage();

        \FolderFolio::assign([$top], $this->folder);
        \FolderFolio::assign([$below], $child->id);

        $ids = static fn (array $posts): array => array_map(
            static fn ($post): int => $post->ID,
            $posts
        );

        $query = new GalleryQuery();

        $this->assertSame(
            [$top],
            $ids($query->attachments(['folderIds' => [$this->folder]]))
        );

        $with = $ids($query->attachments([
            'folderIds' => [$this->folder],
            'includeDescendants' => true,
        ]));

        sort($with);
        $expected = [$top, $below];
        sort($expected);

        $this->assertSame($expected, $with);
    }

    /**
     * @test
     */
    public function the_limit_is_capped_however_large_it_is_asked_to_be(): void
    {
        $images = [];

        for ($i = 0; $i < 5; $i++) {
            $images[] = $this->publicImage();
        }

        \FolderFolio::assign($images, $this->folder);

        $found = (new GalleryQuery())->attachments([
            'folderIds' => [$this->folder],
            'limit' => 3,
        ]);

        $this->assertCount(3, $found);

        // A page is not an export. GalleryQuery::MAX is the ceiling whatever
        // the block asks for, and `limit: 0` means "the folder", not
        // "everything ever uploaded".
        $this->assertLessThanOrEqual(
            GalleryQuery::MAX,
            count((new GalleryQuery())->attachments([
                'folderIds' => [$this->folder],
                'limit' => 100000,
            ]))
        );
    }
    /**
     * How many queries a gallery sends to the folders' own tables.
     *
     * @param array<string, mixed> $attributes
     */
    private function folderQueries(array $attributes): int
    {
        // Each measurement from cold: the id list is cached by its folders.
        wp_cache_flush();

        $count = 0;
        $counter = static function (string $sql) use (&$count): string {
            if (str_contains($sql, 'folderfolio_')) {
                $count++;
            }

            return $sql;
        };

        add_filter('query', $counter);
        (new GalleryQuery())->attachments($attributes);
        remove_filter('query', $counter);

        return $count;
    }

    /**
     * @test
     *
     * Security audit S3: the list of folders comes from post content, or from
     * anyone who may edit a post through core's block-renderer route, and it
     * was read as given — one folder named ten thousand times was ten
     * thousand lookups, and held a PHP worker for 38 seconds.
     */
    public function a_folder_named_many_times_is_read_once(): void
    {
        $child = \FolderFolio::createFolder('Child', $this->folder);
        $this->assertNotWPError($child);
        \FolderFolio::assign([$this->publicImage()], $this->folder);
        \FolderFolio::assign([$this->publicImage()], $child->id);

        wp_set_current_user(0);

        foreach ([['orderBy' => 'date'], ['orderBy' => 'folder'], ['orderBy' => 'folder', 'includeDescendants' => true]] as $shape) {
            $once = $this->folderQueries($shape + ['folderIds' => [$this->folder]]);
            $often = $this->folderQueries($shape + ['folderIds' => array_fill(0, 2000, $this->folder)]);

            // The precondition: reading the folder costs something to repeat.
            $this->assertGreaterThan(0, $once, wp_json_encode($shape));
            $this->assertSame($once, $often, 'named 2,000 times, read as often as named once: ' . wp_json_encode($shape));
        }

        // And the gallery is the same gallery.
        $ids = static fn (array $posts): array => array_map(static fn ($post): int => $post->ID, $posts);
        $this->assertSame(
            $ids((new GalleryQuery())->attachments(['folderIds' => [$this->folder], 'includeDescendants' => true])),
            $ids((new GalleryQuery())->attachments(['folderIds' => array_fill(0, 2000, $this->folder), 'includeDescendants' => true]))
        );
    }

    /**
     * @test
     */
    public function a_gallery_reads_at_most_fifty_folders(): void
    {
        $this->assertSame(50, GalleryQuery::MAX_FOLDERS);

        // Each once, in the order given, junk dropped, and no more than fifty.
        $this->assertSame([3, 1, 2], GalleryQuery::folderIds([3, '1', 3, 0, -4, 'x', [9], 2, 1]));
        $this->assertSame(range(1, 50), GalleryQuery::folderIds(range(1, 400)));
        $this->assertSame([], GalleryQuery::folderIds('7'));

        // End to end: the fifty-first distinct folder is not read.
        $folders = [];

        for ($i = 1; $i <= 51; $i++) {
            $folder = \FolderFolio::createFolder("Folder {$i}");
            $this->assertNotWPError($folder);
            $folders[] = $folder->id;
        }

        $first = $this->publicImage();
        $last = $this->publicImage();
        \FolderFolio::assign([$first], $folders[0]);
        \FolderFolio::assign([$last], $folders[50]);

        wp_set_current_user(0);

        $found = array_map(
            static fn ($post): int => $post->ID,
            (new GalleryQuery())->attachments(['folderIds' => $folders])
        );

        $this->assertContains($first, $found);
        $this->assertNotContains($last, $found);
    }

    /**
     * Many image rows filed in a folder, by SQL: a row a gallery can find
     * needs nothing a factory adds, and five thousand factory posts are a
     * minute. Each has a second of its own, so "newest first" is one order.
     *
     * @return list<int> Newest first.
     */
    private function manyImages(int $count, int $folder, int $parent = 0, string $mime = 'image/jpeg'): array
    {
        global $wpdb;

        $first = (int) $wpdb->get_var("SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}") + 1;
        $place = (int) $wpdb->get_var("SELECT COALESCE(MAX(sort_order), 0) FROM {$wpdb->prefix}folderfolio_attachment_folders") + 1;
        $ids = [];

        foreach (array_chunk(range(0, $count - 1), 1000) as $chunk) {
            $posts = [];
            $files = [];

            foreach ($chunk as $i) {
                $id = $first + $i;
                $date = gmdate('Y-m-d H:i:s', 1767225600 + $id);
                $posts[] = $wpdb->prepare(
                    "(%d, 1, %s, %s, '', %s, '', 'inherit', 'closed', 'closed', %s, %s, %s, '', %d, '', 0, 'attachment', %s, '', '', '')",
                    $id,
                    $date,
                    $date,
                    "many {$id}",
                    "many-{$id}",
                    $date,
                    $date,
                    $parent,
                    $mime
                );
                $files[] = sprintf('(%d, %d, %d)', $folder, $id, $place + $i);
                $ids[] = $id;
            }

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- each row is prepared above.
            $wpdb->query("INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, to_ping, pinged, post_password) VALUES " . implode(',', $posts));
            $wpdb->query("INSERT INTO {$wpdb->prefix}folderfolio_attachment_folders (folder_id, attachment_id, sort_order) VALUES " . implode(',', $files));
        }

        wp_cache_flush();
        wp_cache_set_last_changed('folderfolio');

        return array_reverse($ids);
    }

    /**
     * A gallery, and what it asked the database to sort.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array{found: list<int>, largest: int, sorts: int, sql: list<string>}
     */
    private function watched(array $attributes): array
    {
        wp_cache_flush();

        $largest = 0;
        $sorts = 0;
        $sql = [];
        $watch = static function (string $query) use (&$largest, &$sorts, &$sql): string {
            if (1 === preg_match('/ORDER BY\s+FIELD\s*\(\s*[^,]+,([0-9,\s]+)\)/i', $query, $list)) {
                $sorts++;
                $largest = max($largest, substr_count($list[1], ',') + 1);
            }

            if (str_contains($query, 'folderfolio_')) {
                $sql[] = $query;
            }

            return $query;
        };

        add_filter('query', $watch);
        $found = (new GalleryQuery())->attachments($attributes);
        remove_filter('query', $watch);

        return [
            'found' => array_map(static fn ($post): int => $post->ID, $found),
            'largest' => $largest,
            'sorts' => $sorts,
            'sql' => $sql,
        ];
    }

    /**
     * Security audit C1. In folder order the gallery gave the database every
     * id in the folder to sort — `ORDER BY FIELD(ID, …)` — to get 500 back:
     * 26 seconds a page view at 100,000 files, for a visitor, and for a
     * Contributor on any folder through the block renderer.
     *
     * @test
     */
    public function a_gallery_in_folder_order_asks_for_its_files_a_page_at_a_time(): void
    {
        global $wpdb;

        $order = $this->manyImages(1100, $this->folder);
        $this->assertSame($order, (new \FolderFolio\Domain\FolderService())->orderedAttachmentIds($this->folder), 'the folder shows its newest first');

        // The first forty a visitor would meet are on a draft.
        $draft = $this->factory->post->create(['post_status' => 'draft']);
        $hidden = array_slice($order, 0, 40);
        $wpdb->query("UPDATE {$wpdb->posts} SET post_parent = {$draft} WHERE ID IN (" . implode(',', $hidden) . ')');

        wp_set_current_user(0);

        $all = $this->watched(['folderIds' => [$this->folder], 'orderBy' => 'folder']);

        $this->assertLessThanOrEqual(GalleryQuery::MAX, $all['largest'], 'the database was given more than a page of ids to sort');
        $this->assertSame(2, $all['sorts'], 'a first page, and a second for what the hidden forty left empty');

        // Full, in the folder's order, and none of the hidden: the next page
        // fills the place of a file that may not be shown.
        $this->assertSame(array_slice($order, 40, GalleryQuery::MAX), $all['found']);

        $six = $this->watched(['folderIds' => [$this->folder], 'orderBy' => 'folder', 'limit' => 6]);
        $this->assertSame(array_slice($order, 40, 6), $six['found']);
        $this->assertSame(1, $six['sorts']);

        // The other orders never sorted by a list, and still do not.
        $newest = $this->watched(['folderIds' => [$this->folder]]);
        $this->assertSame(0, $newest['sorts']);
        $this->assertCount(GalleryQuery::MAX - 40, $newest['found']);
    }

    /**
     * C1's ceilings: what one gallery in folder order may look at, whatever
     * it was given — 5,000 files and 500 folders, for all its folders
     * together.
     *
     * @test
     */
    public function a_gallery_in_folder_order_looks_no_further_than_its_ceilings(): void
    {
        global $wpdb;

        $this->assertSame(5000, GalleryQuery::MAX_IDS);
        $this->assertSame(500, GalleryQuery::MAX_SUBFOLDERS);

        // 5,200 files, every one on a draft: nothing to show, and the
        // gallery stops looking after 5,000 — ten pages, not eleven.
        $draft = $this->factory->post->create(['post_status' => 'draft']);
        $this->manyImages(5200, $this->folder, $draft);

        wp_set_current_user(0);

        $none = $this->watched(['folderIds' => [$this->folder], 'orderBy' => 'folder']);
        $this->assertSame([], $none['found']);
        $this->assertSame(10, $none['sorts']);
        $this->assertNotEmpty(
            array_filter($none['sql'], static fn (string $sql): bool => 1 === preg_match('/LIMIT\s+(0,\s*)?5000\b/', $sql)),
            'the folder was not asked for its first 5,000'
        );

        // With subfolders: the folder's own 5,000 are all the gallery may
        // look at, so its subfolders are not read — one read of files, not
        // three.
        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));
        // (A file in each: an empty subfolder would not be read anyway.)
        foreach (['Under one', 'Under two'] as $name) {
            $under = \FolderFolio::createFolder($name, $this->folder);
            $this->assertNotWPError($under);
            $this->manyImages(1, $under->id);
        }
        wp_set_current_user(0);

        $deep = $this->watched(['folderIds' => [$this->folder], 'orderBy' => 'folder', 'includeDescendants' => true]);
        $reads = array_filter(
            $deep['sql'],
            static fn (string $sql): bool => str_contains($sql, "FROM {$wpdb->posts}") && str_contains($sql, 'folderfolio_attachment_folders')
        );
        $this->assertCount(1, $reads, 'the walk went on after it had all it may look at');
        $this->assertSame(10, $deep['sorts']);

        // A folder of 520 subfolders, a file in each, and a second folder
        // beside it: 500 folders are read — 500 of its subfolders, the
        // folder itself holding nothing — and then no more, the second
        // folder included.
        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));
        $wide = \FolderFolio::createFolder('Wide');
        $beside = \FolderFolio::createFolder('Beside');
        $this->assertNotWPError($wide);
        $this->assertNotWPError($beside);

        $table = $wpdb->prefix . 'folderfolio_folders';
        $next = (int) $wpdb->get_var("SELECT MAX(id) FROM {$table}") + 1;
        $rows = [];

        for ($i = 0; $i < 520; $i++) {
            $id = $next + $i;
            $rows[] = "({$id}, {$wide->id}, 'Sub {$i}', 'sub-{$i}', '/{$wide->id}/{$id}/', 1, 'attachment', {$i}, 1)";
        }

        $wpdb->query("INSERT INTO {$table} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows));

        $files = $this->manyImages(520, $wide->id);
        // One each: the i-th file into the i-th subfolder, oldest first.
        foreach (array_reverse($files) as $i => $file) {
            $wpdb->update($wpdb->prefix . 'folderfolio_attachment_folders', ['folder_id' => $next + $i], ['attachment_id' => $file]);
        }

        $inBeside = $this->manyImages(1, $beside->id)[0];
        $oldestFirst = array_reverse($files);

        wp_set_current_user(0);

        $walked = $this->watched(['folderIds' => [$wide->id, $beside->id], 'orderBy' => 'folder', 'includeDescendants' => true]);

        // The folder itself holds nothing now, so it is not one of the 500.
        $this->assertSame(array_slice($oldestFirst, 0, GalleryQuery::MAX_SUBFOLDERS), $walked['found'], '500 of its subfolders, in the tree\'s order');
        $this->assertNotContains($inBeside, $walked['found'], 'the allowance is for all the folders together');
        // The pictures alone would not tell: a gallery shows 500 at most,
        // however many folders were read for them.
        $this->assertCount(
            GalleryQuery::MAX_SUBFOLDERS,
            array_filter(
                $walked['sql'],
                static fn (string $sql): bool => str_contains($sql, "FROM {$wpdb->posts}") && str_contains($sql, 'folderfolio_attachment_folders')
            ),
            'more folders were read than the allowance'
        );

        // Without subfolders the second folder is its own one read.
        $flat = $this->watched(['folderIds' => [$wide->id, $beside->id], 'orderBy' => 'folder']);
        $this->assertSame([$inBeside], $flat['found']);
    }

    /**
     * The allowance is of folders that hold something. Its first form
     * counted every folder, and on the dev site — a thousand folders, one
     * file — the walk ran out before the file: a gallery of the top-level
     * folders in folder order had shown one picture and showed none.
     *
     * @test
     */
    public function an_empty_folder_is_neither_read_nor_counted(): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'folderfolio_folders';
        $next = (int) $wpdb->get_var("SELECT MAX(id) FROM {$table}") + 1;
        $rows = [];

        // 600 empty subfolders, and then one with a picture in it.
        for ($i = 0; $i <= 600; $i++) {
            $id = $next + $i;
            $rows[] = "({$id}, {$this->folder}, 'Empty {$i}', 'empty-{$i}', '/{$this->folder}/{$id}/', 1, 'attachment', {$i}, 1)";
        }

        $wpdb->query("INSERT INTO {$table} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows));

        $last = $this->manyImages(1, $next + 600)[0];

        wp_set_current_user(0);

        $seen = $this->watched(['folderIds' => [$this->folder], 'orderBy' => 'folder', 'includeDescendants' => true]);

        $this->assertSame([$last], $seen['found'], 'the picture behind six hundred empty folders');
        $this->assertCount(
            1,
            array_filter(
                $seen['sql'],
                static fn (string $sql): bool => str_contains($sql, "FROM {$wpdb->posts}") && str_contains($sql, 'folderfolio_attachment_folders')
            ),
            'an empty folder was asked for its files'
        );
    }

    /**
     * Security audit V1. Core takes the status of a file on a binned post
     * from what the post was before it was binned, so a picture on a post
     * that had been published and then thrown away was still shown.
     *
     * @test
     */
    public function a_gallery_does_not_show_a_picture_whose_post_is_in_the_bin(): void
    {
        $post = $this->factory->post->create(['post_status' => 'publish']);
        $image = $this->attachment($post);
        $loose = $this->attachment(0);
        \FolderFolio::assign([$image, $loose], $this->folder);

        $shown = function (array $more = []): array {
            wp_cache_flush();

            return array_map(
                static fn ($found): int => $found->ID,
                (new GalleryQuery())->attachments($more + ['folderIds' => [$this->folder]])
            );
        };

        wp_set_current_user(0);
        $this->assertEqualsCanonicalizing([$image, $loose], $shown());

        wp_trash_post($post);
        $this->assertSame('publish', get_post_status($image), 'core still calls it published: the precondition');
        $this->assertSame([$loose], $shown());
        $this->assertSame([$loose], $shown(['orderBy' => 'folder']), 'in folder order too');

        wp_untrash_post($post);
        wp_publish_post($post);
        $this->assertEqualsCanonicalizing([$image, $loose], $shown(), 'and it is back when the post is');
    }

    /**
     * A limit is a number of pictures. The renderer skips what is not one,
     * and the limit was taken before it did: six asked for, a PDF among the
     * newest six, five shown (security audit, phase 7, noticed).
     *
     * @test
     */
    public function a_limit_counts_pictures_and_not_the_documents_between_them(): void
    {
        $images = array_reverse($this->manyImages(3, $this->folder));
        $document = $this->manyImages(1, $this->folder, 0, 'application/pdf')[0];
        $newest = $this->manyImages(1, $this->folder)[0];

        wp_set_current_user(0);

        foreach (['date', 'folder'] as $orderBy) {
            $found = $this->watched(['folderIds' => [$this->folder], 'orderBy' => $orderBy, 'limit' => 2])['found'];

            $this->assertSame([$newest, $images[2]], $found, "the two newest pictures, by {$orderBy}");
            $this->assertNotContains($document, $found);
        }

        $this->assertNotContains($document, $this->watched(['folderIds' => [$this->folder]])['found'], 'nor is a document handed to the renderer at all');
    }
}
