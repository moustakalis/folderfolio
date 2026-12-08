<?php

namespace FolderFolio\Tests\Integration\Rest;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * "Assign, and `edit_post` per item" — on every route that carries items,
 * not only the ones named Assign (security audit, phase 2).
 *
 * A folder ability says what somebody may do to folders. It never says they
 * may file a thing they could not edit: an Author holds Assign, and may file
 * their own uploads, not a colleague's. Three routes move or copy what is in
 * a folder without being called filing — arranging its files, copying it
 * with its files, deleting it and sending its files elsewhere — and each has
 * to ask about every item too. On 8 Dec 2026 all of them did, on the rig;
 * only two had a test.
 *
 * The person here holds **every** folder ability the matrix can give (all
 * boxes ticked for their role), so the only thing that can refuse them is
 * the item.
 */
class ItemLevelTest extends WP_UnitTestCase
{
    private FolderService $service;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;

        foreach (['folderfolio_attachment_folders', 'folderfolio_folders', 'folderfolio_folder_meta'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }

        $all = ['create', 'rename', 'delete', 'assign', 'lock', 'download'];

        update_option('folderfolio_settings', [
            'roles' => ['administrator' => $all, 'editor' => $all, 'author' => $all, 'contributor' => $all, 'subscriber' => $all],
            'abilities' => $all,
        ]);

        $this->service = new FolderService();
    }

    /** @return array<string, array{0: string, 1: string}> the kind of content, and a role that reaches it without editing other people's */
    public function kinds(): array
    {
        return [
            'media, as an Author' => ['attachment', 'author'],
            'posts, as a Contributor' => ['post', 'contributor'],
        ];
    }

    private function item(string $type, int $owner): int
    {
        return 'attachment' === $type
            ? self::factory()->attachment->create(['post_mime_type' => 'image/png', 'post_author' => $owner])
            // A draft: a Contributor may edit their own until it is published, and nobody else's.
            : self::factory()->post->create(['post_type' => $type, 'post_status' => 'draft', 'post_author' => $owner]);
    }

    /** @return array{0: int, 1: string} status, code */
    private function send(string $method, string $path, array $params = []): array
    {
        $request = new WP_REST_Request($method, '/folderfolio/v1' . $path);

        if ('DELETE' === $method) {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }

        $response = rest_do_request($request);
        $data = $response->get_data();

        return [$response->get_status(), is_array($data) ? (string) ($data['code'] ?? ($data['error']['code'] ?? '')) : ''];
    }

    /** @return array<string, mixed> everything the plugin has stored */
    private function stored(): array
    {
        global $wpdb;

        return [
            $wpdb->get_results("SELECT * FROM {$wpdb->prefix}folderfolio_folders ORDER BY id", ARRAY_A),
            $wpdb->get_results("SELECT * FROM {$wpdb->prefix}folderfolio_attachment_folders ORDER BY 1, 2", ARRAY_A),
        ];
    }

    /**
     * @test
     * @dataProvider kinds
     */
    public function nobody_files_arranges_copies_or_moves_an_item_they_could_not_edit(string $type, string $role): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        $owner = self::factory()->user->create(['role' => 'author']);
        $person = self::factory()->user->create(['role' => $role]);

        wp_set_current_user($admin);

        $theirs = $this->service->create(['name' => 'Theirs', 'object_type' => $type]);
        $other = $this->service->create(['name' => 'Other', 'object_type' => $type]);
        $mine = $this->service->create(['name' => 'Mine', 'object_type' => $type]);

        $notMine = $this->item($type, $owner);
        $alsoNotMine = $this->item($type, $owner);
        $own = $this->item($type, $person);

        $this->service->assignAttachments($theirs->id, [$notMine, $alsoNotMine]);
        $this->service->assignAttachments($mine->id, [$own]);

        $before = $this->stored();

        wp_set_current_user($person);
        $this->assertFalse(current_user_can('edit_post', $notMine), 'the premise: this person could not edit it');
        $this->assertTrue(current_user_can('edit_post', $own));

        $attempts = [
            'file it (add)' => ['POST', '/assignments', ['attachment_ids' => [$notMine], 'folder_id' => $other->id, 'mode' => 'add']],
            'file it (move)' => ['POST', '/assignments', ['attachment_ids' => [$notMine], 'folder_id' => $other->id, 'mode' => 'move']],
            'file it among their own' => ['POST', '/assignments', ['attachment_ids' => [$own, $notMine], 'folder_id' => $other->id, 'mode' => 'add']],
            'unfile it from its folder' => ['DELETE', '/assignments', ['attachment_ids' => [$notMine], 'folder_id' => $theirs->id]],
            // No folder is named, so the request says which kind of content it is about.
            'unfile it from every folder' => ['DELETE', '/assignments', ['attachment_ids' => [$notMine], 'object_type' => $type]],
            'move it between folders' => ['POST', '/assignments/move', ['attachment_ids' => [$notMine], 'source_folder_id' => $theirs->id, 'folder_id' => $other->id]],
            'arrange it inside its folder' => ['POST', "/folders/{$theirs->id}/files/order", ['ids' => [$alsoNotMine], 'place' => 'start']],
            'copy its folder with the files' => ['POST', "/folders/{$theirs->id}/duplicate", ['with_files' => true]],
            'delete its folder, sending the files elsewhere' => ['DELETE', "/folders/{$theirs->id}", ['children' => 'reparent', 'reassign_to' => $other->id]],
        ];

        $wrong = [];

        foreach ($attempts as $what => [$method, $path, $params]) {
            [$status, $code] = $this->send($method, $path, $params);

            if ('folderfolio_attachment_forbidden' !== $code || $status < 400) {
                $wrong[] = "{$what}: {$status} {$code}";
            }

            if ($this->stored() !== $before) {
                $wrong[] = "{$what}: something was written";
                $before = $this->stored();
            }
        }

        $this->assertSame([], $wrong);

        // The controls: the same routes, with an item that is theirs or with none.
        $this->assertSame(200, $this->send('POST', '/assignments', ['attachment_ids' => [$own], 'folder_id' => $other->id, 'mode' => 'add'])[0]);
        $this->assertSame(200, $this->send('POST', "/folders/{$mine->id}/files/order", ['ids' => [$own], 'place' => 'start'])[0]);
        $this->assertSame(201, $this->send('POST', "/folders/{$mine->id}/duplicate", ['with_files' => true])[0]);
        $this->assertSame(200, $this->send('DELETE', "/folders/{$mine->id}", ['children' => 'reparent', 'reassign_to' => $other->id])[0]);

        // And what a folder ability does allow: a copy without the files, and
        // deleting a folder outright — which unfiles, and files nothing.
        $this->assertSame(201, $this->send('POST', "/folders/{$theirs->id}/duplicate", [])[0]);
        $this->assertSame(200, $this->send('DELETE', "/folders/{$theirs->id}", ['children' => 'reparent'])[0]);
    }
}
