<?php

namespace FolderFolio\Tests\Integration\Security;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use FolderFolio\Domain\SmartFolders;
use FolderFolio\Support\DownloadSlots;
use FolderFolio\Support\FileSizes;
use FolderFolio\Tests\Integration\Rest\AuthorisationMatrixTest;
use WP_REST_Request;
use WP_UnitTestCase;

require_once dirname(__DIR__) . '/Rest/AuthorisationMatrixTest.php';

/**
 * A read does not write — security audit, phase 5.
 *
 * A GET is the one request a page elsewhere can make a signed-in person's
 * browser send without knowing anything. WordPress's REST API asks a nonce of
 * a cookie session whatever the method, so the plugin's routes are not open
 * that way; this is the second lock. **No GET route of the plugin changes
 * anything the plugin stores** — its three tables, its options and transients,
 * its user and post meta — with one exception that is named, bounded and
 * happens once: the size index a smart folder's size rule needs
 * (`FileSizes::backfill()`).
 *
 * Generated from the registered routes, with the authorisation table's own
 * requests, so a GET route added later is held to it the day it is added.
 */
class ReadsDoNotWriteTest extends WP_UnitTestCase
{
    /** @var array<string, array{type: string, a: int, b: int, c: int, items: list<int>, smart: int}> */
    private array $fixtures = [];

    /** @var list<string> */
    private array $locks = [];

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;

        foreach (['folderfolio_attachment_folders', 'folderfolio_folders', 'folderfolio_folder_meta'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }

        delete_option(SmartFolders::OPTION);
        delete_option('folderfolio_settings');
        FileSizes::forget();
        $this->locks = $this->lockFiles();

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        foreach (['attachment', 'post'] as $type) {
            $this->fixtures[$type] = $this->fixture($type);
        }
    }

    public function tearDown(): void
    {
        // GET /folders/{id}/zip asks whether a download slot is free, which
        // leaves an empty lock file in the temporary directory (not a write
        // to anything the plugin stores, and uninstall removes it).
        array_map('unlink', array_diff($this->lockFiles(), $this->locks));

        parent::tearDown();
    }

    /** @return list<string> This install's lock files, and nobody else's (see DownloadSlotsTest). */
    private function lockFiles(): array
    {
        $install = new \ReflectionMethod(DownloadSlots::class, 'install');
        $install->setAccessible(true);

        return glob(get_temp_dir() . 'folderfolio-zip-' . $install->invoke(null) . '-*.lock') ?: [];
    }

    /** @return array{type: string, a: int, b: int, c: int, items: list<int>, smart: int} */
    private function fixture(string $type): array
    {
        $service = new FolderService();
        $ids = [];

        foreach (['a' => null, 'b' => 'a', 'c' => null] as $key => $parent) {
            $folder = $service->create([
                'name' => "{$type} {$key}",
                'parent_id' => null === $parent ? null : $ids[$parent],
                'object_type' => $type,
            ]);
            $this->assertNotInstanceOf(\WP_Error::class, $folder);
            $ids[$key] = $folder->id;
        }

        $items = 'attachment' === $type
            ? [self::factory()->attachment->create(['post_mime_type' => 'image/png']), self::factory()->attachment->create(['post_mime_type' => 'image/png'])]
            : [self::factory()->post->create(['post_status' => 'publish']), self::factory()->post->create(['post_status' => 'publish'])];

        $this->assertNotInstanceOf(\WP_Error::class, $service->assignAttachments($ids['a'], [$items[0]]));

        $smart = 0;

        if ('attachment' === $type) {
            // A size rule, so that listing and counting it need every file's size.
            $created = (new SmartFolders())->create('Large', 'attachment', [['field' => 'size', 'op' => 'gt', 'value' => 1]]);
            $this->assertIsArray($created);
            $smart = (int) $created['id'];
        }

        return ['type' => $type, 'a' => $ids['a'], 'b' => $ids['b'], 'c' => $ids['c'], 'items' => $items, 'smart' => $smart];
    }

    /**
     * Everything the plugin stores, by where it is stored.
     *
     * @return array<string, string>
     */
    private function state(): array
    {
        global $wpdb;

        $state = [];

        foreach (['folderfolio_folders', 'folderfolio_attachment_folders', 'folderfolio_folder_meta'] as $table) {
            $state[$table] = (string) wp_json_encode($wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$table} ORDER BY 1, 2", ARRAY_N));
        }

        $state['options'] = (string) wp_json_encode($wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'folderfolio%' ORDER BY option_name",
            ARRAY_N
        ));
        $state['transients'] = (string) wp_json_encode($wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_folderfolio%' ORDER BY option_name",
            ARRAY_N
        ));
        $state['user meta'] = (string) wp_json_encode($wpdb->get_results(
            "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE '%folderfolio%' ORDER BY umeta_id",
            ARRAY_N
        ));
        $state['post meta'] = (string) wp_json_encode($wpdb->get_results(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_folderfolio%' ORDER BY meta_id",
            ARRAY_N
        ));
        $state['posts'] = (string) $wpdb->get_var("SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(ID), 0)) FROM {$wpdb->posts}");

        return $state;
    }

    /** @return list<string> Which parts differ. */
    private function moved(array $before): array
    {
        $after = $this->state();

        return array_values(array_filter(array_keys($before), static fn (string $part): bool => $before[$part] !== $after[$part]));
    }

    /**
     * Every GET the plugin registers, as the authorisation table writes it.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}> Label, path, parameters.
     */
    private function reads(): array
    {
        $requests = AuthorisationMatrixTest::requests();
        $reads = [];

        foreach (rest_get_server()->get_routes('folderfolio/v1') as $route => $registered) {
            $path = (string) preg_replace('/\(\?P<(\w+)>[^)]*\)/', '{$1}', (string) preg_replace('#^/folderfolio/v1#', '', $route));

            foreach ($registered as $handler) {
                if ('' === $path || '/' === $path || empty($handler['methods']['GET'])) {
                    continue;
                }

                $this->assertArrayHasKey("GET {$path}", $requests, "GET {$path} is a route the authorisation table has no request for.");

                foreach ($this->fixtures as $type => $fixture) {
                    if (($requests["GET {$path}"][1] ?? false) && 'attachment' !== $type) {
                        continue;
                    }

                    // Keyed, because a server that other tests have registered
                    // the routes on more than once lists each handler as often.
                    $written = $requests["GET {$path}"][0]($fixture);
                    $reads["GET {$path} ({$type})"] = ["GET {$path} ({$type})", $written['path'], $written['params'] ?? []];
                }
            }
        }

        return array_values($reads);
    }

    /** @param array<string, mixed> $params */
    private function get(string $path, array $params): int
    {
        $request = new WP_REST_Request('GET', '/folderfolio/v1' . $path);
        $request->set_query_params($params);

        return rest_do_request($request)->get_status();
    }

    /** @test */
    public function no_get_route_changes_anything_the_plugin_stores(): void
    {
        // The one read that is allowed to write has written already.
        $this->assertTrue(FileSizes::backfill());

        $reads = $this->reads();
        $this->assertGreaterThanOrEqual(20, count($reads), 'the GET routes were found');
        $unanswered = [];

        foreach ($reads as [$label, $path, $params]) {
            $before = $this->state();
            $status = $this->get($path, $params);

            if ($status >= 300) {
                $unanswered[] = "{$label}: {$status}";
            }

            $this->assertSame([], $this->moved($before), "{$label} answered {$status} and changed something.");
        }

        // A refusal changes nothing by being a refusal; these have to be
        // answers. The two that are not: only a media folder has a ZIP, and
        // no rival plugin's data is here to plan an import from.
        $this->assertSame(
            ['GET /folders/{id}/zip (post): 403', 'GET /import/{source}/plan (attachment): 404'],
            $unanswered
        );
    }

    /** @test */
    public function the_size_index_is_the_one_read_that_writes_and_it_writes_once(): void
    {
        $before = $this->state();

        // Counting a smart folder whose rule compares sizes needs every
        // file's size as a number SQL can compare.
        $this->assertSame(200, $this->get('/smart', ['object_type' => 'attachment']));
        $this->assertSame(['options', 'post meta'], $this->moved($before), 'the index and the note that it is complete, and nothing else');

        $this->assertNotFalse(get_option('folderfolio_filesizes_checked'), 'which is the note');

        foreach ($this->fixtures['attachment']['items'] as $file) {
            $this->assertNotSame('', get_post_meta($file, FileSizes::META, true), 'and every file has its size');
        }

        $before = $this->state();
        $this->assertSame(200, $this->get('/smart', ['object_type' => 'attachment']));
        $this->assertSame([], $this->moved($before), 'A second read writes nothing.');
    }
}
