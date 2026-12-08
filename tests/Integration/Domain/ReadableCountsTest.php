<?php

namespace FolderFolio\Tests\Integration\Domain;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\AttachmentFolderRepository;
use FolderFolio\Domain\FolderService;
use FolderFolio\Domain\FolderTree;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A folder's count is the number of rows it opens to — security audit, A2.
 *
 * For a post type every count was of every status the *All* list shows, for
 * everybody. So a Contributor's rail said a folder held two posts where the
 * list inside it showed one: the other was an Editor's private post, which
 * core tells a Contributor nothing about — not its title, not that it
 * exists. The counts now follow `wp_count_posts( $type, 'readable' )`, the
 * rule the list follows: without `read_private_posts`, a private post counts
 * only for its author.
 *
 * The oracle here is core's own query (`perm => readable`), not a number
 * written down: whatever the list would show is what the rail has to say.
 */
class ReadableCountsTest extends WP_UnitTestCase
{
    private FolderService $service;
    private int $editor;
    private int $contributor;
    private int $parent;
    private int $child;
    private int $other;

    /** @var array<string, int> */
    private array $posts = [];

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;

        foreach (['folderfolio_attachment_folders', 'folderfolio_folders', 'folderfolio_folder_meta'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }

        update_option('folderfolio_settings', ['post_types' => ['post'], 'count_mode' => 'inherited']);

        $this->editor = self::factory()->user->create(['role' => 'editor']);
        $this->contributor = self::factory()->user->create(['role' => 'contributor']);
        wp_set_current_user($this->editor);

        $this->service = new FolderService();
        $this->parent = $this->service->create(['name' => 'Parent', 'object_type' => 'post'])->id;
        $this->child = $this->service->create(['name' => 'Child', 'object_type' => 'post', 'parent_id' => $this->parent])->id;
        $this->other = $this->service->create(['name' => 'Other', 'object_type' => 'post'])->id;

        $post = fn (string $status, int $author): int => self::factory()->post->create(['post_status' => $status, 'post_author' => $author]);

        $this->posts = [
            'published' => $post('publish', $this->editor),
            'their draft' => $post('draft', $this->editor),
            'their private' => $post('private', $this->editor),
            // Filed twice under one parent: the roll-up takes the second
            // counting off, and must take it off only where it was counted.
            'their private, twice' => $post('private', $this->editor),
            'my draft' => $post('draft', $this->contributor),
            // A Contributor cannot publish one; somebody else can, in their name.
            'my private' => $post('private', $this->contributor),
            'trashed' => $post('trash', $this->editor),
            'their private, unfiled' => $post('private', $this->editor),
            'published, unfiled' => $post('publish', $this->editor),
        ];

        $in = fn (string ...$names): array => array_map(fn (string $n): int => $this->posts[$n], $names);

        $this->service->assignAttachments($this->parent, $in('published', 'their private', 'their private, twice', 'my private', 'trashed'));
        $this->service->assignAttachments($this->child, $in('their draft', 'their private, twice', 'my draft'));
        $this->service->assignAttachments($this->other, $in('their private'));
    }

    /**
     * What core's list would show of these posts to whoever is signed in.
     *
     * @param list<int> $ids
     */
    private function listed(array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        $query = new WP_Query([
            'post_type' => 'post',
            'post__in' => $ids,
            'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
            'perm' => 'readable',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'orderby' => 'none',
        ]);

        return count($query->posts);
    }

    /** @return array<int, array{count: int, total_count: int}> */
    private function tree(): array
    {
        $counts = [];

        FolderTree::walk($this->service->tree('post'), static function (array $node) use (&$counts): void {
            $counts[(int) $node['id']] = ['count' => (int) $node['count'], 'total_count' => (int) $node['total_count']];
        });

        return $counts;
    }

    /** @return list<int> */
    private function filedIn(int ...$folders): array
    {
        $assignments = new AttachmentFolderRepository();
        $ids = [];

        foreach ($folders as $folder) {
            $ids = array_merge($ids, $assignments->attachmentIdsForFolder($folder));
        }

        return array_values(array_unique($ids));
    }

    /** @return array<string, mixed> */
    private function rest(string $path): array
    {
        $request = new WP_REST_Request('GET', '/folderfolio/v1' . $path);
        $request->set_query_params(['object_type' => 'post']);
        $response = rest_do_request($request);

        $this->assertSame(200, $response->get_status(), $path);

        return $response->get_data()['data'];
    }

    private function assertCountsAreTheList(string $who): void
    {
        $tree = $this->tree();

        foreach ([$this->parent, $this->child, $this->other] as $folder) {
            $this->assertSame($this->listed($this->filedIn($folder)), $tree[$folder]['count'], "{$who}: folder {$folder}, its own count");
            $this->assertSame(
                $this->listed($this->filedIn($folder)),
                $this->service->countAttachments($folder, false),
                "{$who}: folder {$folder}, countAttachments() without subfolders"
            );
        }

        $whole = $this->listed($this->filedIn($this->parent, $this->child));

        $this->assertSame($whole, $tree[$this->parent]['total_count'], "{$who}: the parent with its subfolder, each post once");
        $this->assertSame($whole, $this->service->countAttachments($this->parent), "{$who}: countAttachments() with subfolders");

        $counts = $this->rest('/counts');

        $this->assertSame($tree[$this->parent], $counts['counts'][$this->parent], "{$who}: GET /counts");
        $this->assertSame($this->listed(array_values($this->posts)), $counts['library']['all'], "{$who}: the All row");
        $this->assertSame(
            $this->listed([$this->posts['their private, unfiled'], $this->posts['published, unfiled']]),
            $counts['library']['unassigned'],
            "{$who}: the Unassigned row"
        );

        $this->assertSame($whole, $this->rest("/folders/{$this->parent}")['count'], "{$who}: GET /folders/{id}");
    }

    /** @test */
    public function somebody_who_reads_private_posts_is_counted_all_of_them(): void
    {
        wp_set_current_user($this->editor);

        $this->assertCountsAreTheList('Editor');

        // And the numbers themselves, so the oracle cannot drift to zero.
        $tree = $this->tree();
        $this->assertSame(4, $tree[$this->parent]['count']);
        $this->assertSame(6, $tree[$this->parent]['total_count']);
        $this->assertSame(1, $tree[$this->other]['count']);
    }

    /** @test */
    public function a_contributor_is_not_counted_a_private_post_that_is_not_theirs(): void
    {
        wp_set_current_user($this->contributor);

        $this->assertCountsAreTheList('Contributor');

        $tree = $this->tree();

        // Parent: published and their own private. Not the Editor's two.
        $this->assertSame(2, $tree[$this->parent]['count']);
        // Child: both drafts — core's list shows a Contributor other people's drafts.
        $this->assertSame(2, $tree[$this->child]['count']);
        $this->assertSame(4, $tree[$this->parent]['total_count']);
        // A folder of nothing they may read says nothing is in it.
        $this->assertSame(0, $tree[$this->other]['count']);
    }

    /** @test */
    public function with_nobody_signed_in_everything_is_counted_as_core_counts_it(): void
    {
        // WP-CLI and cron: `wp_count_posts( $type, 'readable' )` only narrows
        // for a signed-in person.
        wp_set_current_user(0);

        $tree = $this->tree();

        $this->assertSame(4, $tree[$this->parent]['count']);
        $this->assertSame(6, $tree[$this->parent]['total_count']);
        $this->assertSame((int) wp_count_posts('post', 'readable')->private, 4, 'the fixture: four private posts, and core counts them all here');
    }

    /** @test */
    public function the_rule_is_the_one_core_counts_by(): void
    {
        wp_set_current_user($this->contributor);

        $core = wp_count_posts('post', 'readable');
        $all = (int) $core->publish + (int) $core->draft + (int) $core->pending + (int) $core->future + (int) $core->private;

        $this->assertSame(1, (int) $core->private, 'the fixture: of four private posts, core counts a Contributor their own');
        $this->assertSame($all, (new AttachmentFolderRepository())->libraryCounts('post')['all']);
    }
}
