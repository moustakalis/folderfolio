<?php

namespace FolderFolio\Tests\Integration\Rest;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use FolderFolio\Domain\SmartFolders;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Review L3: counts and id lists say only what the person may read, and the
 * versions are for the person who runs the site.
 */
class ReadableTest extends WP_UnitTestCase
{
    private int $admin;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");

        $this->admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin);
    }

    /**
     * @test
     */
    public function a_smart_count_leaves_out_private_files_you_cannot_read(): void
    {
        self::factory()->attachment->create_object([
            'file' => 'secret.png',
            'post_mime_type' => 'image/png',
            'post_status' => 'private',
            'post_author' => $this->admin,
            'post_title' => 'Merger plans',
        ]);
        $rules = [['field' => 'name', 'op' => 'contains', 'value' => 'Merger']];

        $this->assertSame(1, (new SmartFolders())->count($rules));

        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $this->assertSame(0, (new SmartFolders())->count($rules));
        $this->assertSame([], (new SmartFolders())->ids($rules));
    }

    /**
     * @test
     */
    public function a_folders_ids_are_the_ones_you_may_read(): void
    {
        $service = new FolderService();
        $folder = $service->create(['name' => 'News', 'object_type' => 'post']);

        $contributor = self::factory()->user->create(['role' => 'contributor']);
        $theirs = self::factory()->post->create(['post_status' => 'draft', 'post_author' => $this->admin]);
        $mine = self::factory()->post->create(['post_status' => 'draft', 'post_author' => $contributor]);
        $service->assignAttachments($folder->id, [$theirs, $mine]);

        $ids = function () use ($folder): array {
            $response = rest_do_request(new WP_REST_Request('GET', "/folderfolio/v1/folders/{$folder->id}/attachments"));

            return $response->get_data()['data']['attachment_ids'];
        };

        $this->assertEqualsCanonicalizing([$theirs, $mine], $ids());

        wp_set_current_user($contributor);
        $this->assertSame([$mine], $ids());
    }

    /**
     * @test
     *
     * Security audit S4: which folders an item is in is said only to someone
     * who may read the item. A Contributor reaches the Posts tree and gets
     * 403 from core for somebody else's draft; this route told them where it
     * was filed.
     */
    public function an_items_folders_are_for_those_who_may_read_the_item(): void
    {
        $service = new FolderService();
        $folder = $service->create(['name' => 'Private', 'object_type' => 'post']);

        $contributor = self::factory()->user->create(['role' => 'contributor']);
        $draft = self::factory()->post->create(['post_status' => 'draft', 'post_author' => $this->admin]);
        $private = self::factory()->post->create(['post_status' => 'private', 'post_author' => $this->admin]);
        $mine = self::factory()->post->create(['post_status' => 'draft', 'post_author' => $contributor]);
        $service->assignAttachments($folder->id, [$draft, $private, $mine]);

        $ask = static fn (int $id): int => rest_do_request(
            new WP_REST_Request('GET', "/folderfolio/v1/attachments/{$id}/folders")
        )->get_status();

        // The administrator, and the positive control for the route itself.
        $this->assertSame(200, $ask($draft));

        wp_set_current_user($contributor);

        // The precondition: the Contributor does reach this tree.
        $this->assertSame(200, rest_do_request(
            (function (): WP_REST_Request {
                $request = new WP_REST_Request('GET', '/folderfolio/v1/folders');
                $request->set_param('object_type', 'post');

                return $request;
            })()
        )->get_status());

        $this->assertSame(200, $ask($mine), 'their own draft');
        $this->assertSame(403, $ask($draft), 'somebody else\'s draft');
        $this->assertSame(403, $ask($private), 'somebody else\'s private post');
        $this->assertSame(403, $ask(999999), 'and an id that names nothing answers the same');
    }

    /**
     * @test
     *
     * The same audit: arranging files asked "are these in this folder?"
     * before "are these yours to arrange?", so the two refusals told someone
     * whether an item they could not read was filed there.
     */
    public function arranging_files_does_not_say_whether_an_unreadable_item_is_in_the_folder(): void
    {
        $service = new FolderService();
        $folder = $service->create(['name' => 'News', 'object_type' => 'post']);
        $other = $service->create(['name' => 'Elsewhere', 'object_type' => 'post']);

        $inside = self::factory()->post->create(['post_status' => 'private', 'post_author' => $this->admin]);
        $outside = self::factory()->post->create(['post_status' => 'private', 'post_author' => $this->admin]);
        $service->assignAttachments($folder->id, [$inside]);
        $service->assignAttachments($other->id, [$outside]);

        // Someone who may arrange Posts folders and cannot edit these posts.
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));

        $codes = [];

        foreach (['inside' => $inside, 'outside' => $outside] as $where => $id) {
            $result = $service->moveFiles($folder->id, [$id], 'start');
            $this->assertWPError($result);
            $codes[$where] = $result->get_error_code();
        }

        $this->assertSame($codes['inside'], $codes['outside'], 'one answer, wherever the item is');
        $this->assertSame('folderfolio_attachment_forbidden', $codes['inside']);
    }

    /**
     * @test
     */
    public function health_is_for_administrators(): void
    {
        $this->assertSame(200, rest_do_request(new WP_REST_Request('GET', '/folderfolio/v1/health'))->get_status());

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertSame(403, rest_do_request(new WP_REST_Request('GET', '/folderfolio/v1/health'))->get_status());
    }
}
