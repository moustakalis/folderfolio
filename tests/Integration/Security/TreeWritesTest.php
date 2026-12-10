<?php

namespace FolderFolio\Tests\Integration\Security;

use FolderFolio\Database\Doctor;
use FolderFolio\Database\Schema;
use FolderFolio\Database\TreeLock;
use FolderFolio\Domain\Folder;
use FolderFolio\Domain\FolderBulk;
use FolderFolio\Domain\FolderLimit;
use FolderFolio\Domain\FolderService;
use FolderFolio\Modules\Import\Run;
use FolderFolio\Modules\Import\Runner;
use FolderFolio\Modules\Import\RunStore;
use FolderFolio\Tests\Integration\Modules\Import\ScriptedSource;
use FolderFolio\Modules\Import\SourceFolder;
use FolderFolio\Plugin;
use FolderFolio\Support\Settings;
use WP_UnitTestCase;

// `ScriptedSource` — a source a test can change between batches.
require_once dirname(__DIR__) . '/Modules/Import/ImportReviewTest.php';

/**
 * The security audit's phase 6, December 2026: what two requests at once did
 * to the tree (K1–K3), what repairs it, how many folders a tree may hold
 * (L1), a move's path (W1), a copy's cost (M1), an import's report (I1).
 *
 * The races themselves are sent on the rig (`tests/security/races.py`): two
 * requests that overlap need two PHP processes. What is held here is what
 * stops them — every structural write takes the tree's lock and is refused
 * while another connection has it.
 */
class TreeWritesTest extends WP_UnitTestCase
{
    private FolderService $service;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();
        update_option('folderfolio_db_version', Plugin::DB_VERSION);
        delete_option(Settings::OPTION);
        $this->service = new FolderService();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folder_meta");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        (new RunStore())->clear();
        add_filter('folderfolio_import_sources', [$this, 'addSource']);
    }

    /**
     * @param list<\FolderFolio\Modules\Import\Source> $sources
     * @return list<\FolderFolio\Modules\Import\Source>
     */
    public function addSource(array $sources): array
    {
        return [...$sources, new ScriptedSource()];
    }

    public function tearDown(): void
    {
        remove_filter('folderfolio_import_sources', [$this, 'addSource']);
        (new RunStore())->clear();
        ScriptedSource::$folders = [];
        ScriptedSource::$files = [];
        ScriptedSource::$during = null;
        parent::tearDown();
    }

    private function folder(string $name, ?int $parent = null): Folder
    {
        $folder = $this->service->create(['name' => $name, 'parent_id' => $parent]);
        $this->assertInstanceOf(Folder::class, $folder);

        return $folder;
    }

    /** Every folder's id, parent and path, as one string. */
    private function shape(): string
    {
        global $wpdb;

        return (string) $wpdb->get_var(
            "SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', id, COALESCE(parent_id, 0), path, name, sort_order) ORDER BY id SEPARATOR '|'), '') FROM {$wpdb->prefix}folderfolio_folders"
        );
    }

    /** @return list<int> the ids `GET /folders` would show */
    private function inTree(): array
    {
        $ids = [];
        \FolderFolio\Domain\FolderTree::walk($this->service->tree('attachment', 'none'), static function (array $node) use (&$ids): void {
            $ids[] = (int) $node['id'];
        });
        sort($ids);

        return $ids;
    }

    /**
     * Run `$work` while another connection holds this site's tree.
     *
     * @param callable(): mixed $work
     */
    private function whileSomebodyElseHasTheTree(callable $work): mixed
    {
        $elsewhere = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->assertSame('1', (string) $elsewhere->get_var($elsewhere->prepare('SELECT GET_LOCK(%s, 0)', TreeLock::name())));
        add_filter('folderfolio_tree_lock_wait', '__return_zero');

        try {
            return $work();
        } finally {
            remove_filter('folderfolio_tree_lock_wait', '__return_zero');
            $elsewhere->query($elsewhere->prepare('SELECT RELEASE_LOCK(%s)', TreeLock::name()));
            $elsewhere->close();
        }
    }

    /** The filing table, as text. */
    private function filings(): string
    {
        global $wpdb;

        return (string) $wpdb->get_var(
            "SELECT COALESCE(GROUP_CONCAT(CONCAT_WS(':', folder_id, attachment_id, sort_order) ORDER BY folder_id, attachment_id SEPARATOR '|'), '') FROM {$wpdb->prefix}folderfolio_attachment_folders"
        );
    }

    /**
     * O1 and O2: a filing asks whether its folder is there and then writes,
     * and an arrangement reads the order and then writes all of it. Raced on
     * the rig, 4 of 25 each: files left filed in a folder a delete had just
     * taken (in no folder, and not in Unassigned), and one of two
     * arrangements lost. So the filing writes take the tree's turn as well.
     *
     * @test
     */
    public function every_filing_write_waits_its_turn_too(): void
    {
        $a = $this->folder('A');
        $b = $this->folder('B');
        $files = self::factory()->attachment->create_many(4);
        $spare = self::factory()->attachment->create();

        $this->assertSame(4, $this->service->assignAttachments($a->id, $files));
        $this->assertSame(4, $this->service->moveFiles($a->id, $files, 'start'));
        $before = $this->filings();
        $this->assertNotSame('', $before);

        $writes = [
            'file in a folder' => fn () => $this->service->assignAttachments($b->id, [$spare]),
            'move into a folder' => fn () => $this->service->assignAttachments($b->id, [$files[0]], FolderService::MODE_MOVE),
            'arrange a folder' => fn () => $this->service->moveFiles($a->id, [$files[3]], 'start'),
            'take out of a folder' => fn () => $this->service->unassignAttachments($a->id, [$files[0]]),
            'take out of every folder' => fn () => $this->service->unassignAttachments(null, [$files[1]]),
            'move between folders' => fn () => $this->service->moveAttachments($a->id, $b->id, [$files[2]]),
        ];

        foreach ($writes as $what => $write) {
            $answer = $this->whileSomebodyElseHasTheTree($write);

            $this->assertWPError($answer, $what);
            $this->assertSame('folderfolio_tree_busy', $answer->get_error_code(), $what);
            $this->assertSame($before, $this->filings(), $what . ' wrote something');
        }

        // And with the tree free, each is what it was.
        $this->assertSame(1, $this->service->assignAttachments($b->id, [$spare]));
        $this->assertSame(4, $this->service->moveFiles($a->id, [$files[3]], 'start'), 'the folder is written whole');
        $this->assertSame(1, $this->service->moveAttachments($a->id, $b->id, [$files[2]]));
        $this->assertSame(1, $this->service->unassignAttachments($a->id, [$files[0]]));

        // A move between folders opens a transaction, and a lock taken inside
        // one is granted to a snapshot from before it: the turn is taken first.
        $turnWhenItOpened = null;
        $watch = static function (string $query) use (&$turnWhenItOpened): string {
            if (null === $turnWhenItOpened && 1 === preg_match('/^\s*(START TRANSACTION|SAVEPOINT)/i', $query)) {
                $turnWhenItOpened = TreeLock::turn();
            }

            return $query;
        };
        add_filter('query', $watch);
        $this->assertSame(1, $this->service->moveAttachments($a->id, $b->id, [$files[1]]));
        remove_filter('query', $watch);
        $this->assertNotNull($turnWhenItOpened, 'a transaction was opened');
        $this->assertGreaterThan(0, $turnWhenItOpened, 'and the tree was already held when it was');

        // A delete that hands its files on files them inside its own turn.
        $this->assertNotWPError($this->service->delete($b->id, FolderService::CHILDREN_CASCADE, $a->id));
        $this->assertSame(0, TreeLock::turn(), 'and the turn is given back');
    }

    /** @test */
    public function every_structural_write_waits_its_turn_and_is_refused_when_the_tree_stays_busy(): void
    {
        $a = $this->folder('A');
        $b = $this->folder('B');
        $kid = $this->folder('Kid', $a->id);
        $before = $this->shape();

        $writes = [
            'create' => fn () => $this->service->create(['name' => 'New']),
            'rename' => fn () => $this->service->update($a->id, ['name' => 'Renamed']),
            'move' => fn () => $this->service->move($a->id, $b->id),
            'reorder' => fn () => $this->service->reorder(null, [$b->id, $a->id]),
            'copy' => fn () => $this->service->duplicate($a->id, null),
            'delete' => fn () => $this->service->delete($a->id, FolderService::CHILDREN_CASCADE),
            'a path' => fn () => $this->service->getOrCreateByPath('One/Two'),
            'a bulk create' => fn () => (new FolderBulk())->run("X/Y\nZ"),
        ];

        foreach ($writes as $what => $write) {
            $answer = $this->whileSomebodyElseHasTheTree($write);

            $this->assertWPError($answer, $what);
            $this->assertSame('folderfolio_tree_busy', $answer->get_error_code(), $what);
            $this->assertSame(409, $answer->get_error_data()['status'] ?? null, $what);
            $this->assertSame($before, $this->shape(), $what . ' wrote something');
        }

        // Over REST the refusal is a 400 with the code in its body, as every
        // refusal of the folder routes is; 409 is what the error carries.
        $response = $this->whileSomebodyElseHasTheTree(static function () use ($a, $b) {
            $request = new \WP_REST_Request('POST', "/folderfolio/v1/folders/{$a->id}/move");
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode(['parent_id' => $b->id]));

            return rest_do_request($request);
        });
        $this->assertSame(400, $response->get_status());
        $this->assertSame('folderfolio_tree_busy', $response->get_data()['error']['code']);
        $this->assertSame($before, $this->shape(), 'the REST move wrote something');

        // The repair is a structural write too: it reports nothing repaired.
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}folderfolio_folders SET path = '/1/' WHERE id = %d", $kid->id));
        $drifted = $this->shape();
        $this->assertSame(0, $this->whileSomebodyElseHasTheTree(fn () => (new Schema())->backfillPaths(true)));
        $this->assertSame($drifted, $this->shape());
        $this->assertSame(1, (new Schema())->backfillPaths(true));

        // And with the tree free, each of them goes through — a write inside
        // a write (reorder moves, a bulk create creates) takes the lock once.
        $this->assertSame($before, $this->shape());
        $this->assertInstanceOf(Folder::class, $writes['create']());
        $this->assertInstanceOf(Folder::class, $writes['rename']());
        $this->assertInstanceOf(Folder::class, $writes['move']());
        $this->assertIsArray($writes['a bulk create']());
        $this->assertInstanceOf(Folder::class, $writes['copy']());
        $this->assertSame(0, TreeLock::turn(), 'the lock is let go');

        $free = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->assertSame('1', (string) $free->get_var($free->prepare('SELECT IS_FREE_LOCK(%s)', TreeLock::name())));
        $free->close();
    }

    /** @test */
    public function the_lock_is_this_sites_and_a_database_without_locks_is_let_through(): void
    {
        global $wpdb;

        $here = TreeLock::name();
        $this->assertLessThanOrEqual(64, strlen($here));

        $prefix = $wpdb->prefix;
        $wpdb->prefix = $prefix . '2_';
        $there = TreeLock::name();
        $wpdb->prefix = $prefix;

        $this->assertNotSame($here, $there);
        $this->assertNotSame($here, Runner::lockName(), 'not the importer’s lock: an import’s batch makes folders');

        $this->assertTrue(TreeLock::granted('1'));
        $this->assertFalse(TreeLock::granted('0'));
        // WordPress on SQLite answers GET_LOCK() with this; and NULL is a
        // database that could not say.
        $this->assertTrue(TreeLock::granted('1=1'));
        $this->assertTrue(TreeLock::granted(null));
    }

    /** @test */
    public function repair_opens_a_loop_and_brings_back_a_folder_whose_parent_is_gone(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'folderfolio_folders';

        $a = $this->folder('A');
        $b = $this->folder('B');
        $under = $this->folder('Under A', $a->id);
        $lost = $this->folder('Lost');
        $twin = $this->folder('Twin');
        $lostTwin = $this->folder('Twin', $a->id);

        // What two moves at once left (K1), and a create in a deleted folder (K3).
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET parent_id = %d WHERE id = %d", $b->id, $a->id));
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET parent_id = %d WHERE id = %d", $a->id, $b->id));
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET parent_id = 999999 WHERE id IN (%d, %d)", $lost->id, $lostTwin->id));
        wp_cache_set_last_changed('folderfolio');

        $this->assertSame([$twin->id], $this->inTree(), 'nothing leads to the others');
        $codes = array_column((new Doctor())->check(), 'code');
        $this->assertContains('cycle', $codes);
        $this->assertContains('missing_parent', $codes);

        $fixed = (new Schema())->backfillPaths(true);
        $this->assertGreaterThanOrEqual(3, $fixed);

        $all = [$a->id, $b->id, $under->id, $lost->id, $twin->id, $lostTwin->id];
        sort($all);
        $this->assertSame($all, $this->inTree(), 'every folder is in the tree again');
        $this->assertSame([], array_values(array_diff(array_column((new Doctor())->check(), 'code'), ['storage_engine'])));

        // The loop is opened at its lowest id, and the rest hangs as it did.
        $this->assertNull($this->service->get($a->id)->parentId);
        $this->assertSame($a->id, $this->service->get($b->id)->parentId);
        $this->assertSame($a->id, $this->service->get($under->id)->parentId);
        $this->assertNull($this->service->get($lost->id)->parentId);

        // A name already at the top level is not made twice there.
        $this->assertSame('Twin', $this->service->get($twin->id)->name);
        $this->assertSame('Twin (2)', $this->service->get($lostTwin->id)->name);

        $this->assertSame(0, (new Schema())->backfillPaths(true), 'and a second repair finds nothing');
    }

    /** @test */
    public function a_move_asks_the_width_of_the_path_it_would_write(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'folderfolio_folders';

        // Ids of fifteen digits: eight levels are 129 characters.
        $wpdb->query("ALTER TABLE {$table} AUTO_INCREMENT = 900000000000000");

        $chain = function (string $name): array {
            $ids = [];
            $parent = null;

            for ($i = 0; $i < 8; $i++) {
                $parent = $this->folder($name . $i, $parent)->id;
                $ids[] = $parent;
            }

            return $ids;
        };

        $one = $chain('a');
        $two = $chain('b');
        $before = $this->shape();

        foreach ([
            'a move' => fn () => $this->service->move($two[0], $one[7]),
            'an order that moves' => fn () => $this->service->reorder($one[7], [$two[0]]),
        ] as $what => $write) {
            $answer = $write();

            $this->assertWPError($answer, $what);
            $this->assertSame('folderfolio_path_too_long', $answer->get_error_code(), $what);
            $this->assertSame($before, $this->shape(), $what . ' wrote something');
        }

        $this->assertLessThanOrEqual(255, (int) $wpdb->get_var("SELECT MAX(CHAR_LENGTH(path)) FROM {$table}"));

        // One that fits still moves.
        $this->assertInstanceOf(Folder::class, $this->service->move($two[7], $one[2]));

        $wpdb->query("DELETE FROM {$table}");
        $wpdb->query("ALTER TABLE {$table} AUTO_INCREMENT = 1");
    }

    /** @test */
    public function a_tree_holds_so_many_folders_and_no_more(): void
    {
        $this->assertSame(20000, FolderLimit::max());

        add_filter('folderfolio_max_folders', $five = static fn (): int => 5);

        $first = $this->folder('One');
        $this->folder('Two', $first->id);
        $this->folder('Three');
        $this->assertNull(FolderLimit::refuse('attachment', 2));

        // Five is the limit: a bulk create, a copy and an import that would
        // pass it are refused whole, before any of it is made.
        $before = $this->shape();

        $plan = (new FolderBulk())->plan("Four\nFive\nSix");
        $this->assertWPError($plan);
        $this->assertSame('folderfolio_too_many_folders', $plan->get_error_code());
        $this->assertStringContainsString('5', $plan->get_error_message());
        $this->assertStringContainsString('6', $plan->get_error_message());

        $run = (new FolderBulk())->run("Four\nFive\nSix");
        $this->assertWPError($run);
        $this->assertSame('folderfolio_too_many_folders', $run->get_error_code());

        $this->folder('Four');
        $before = $this->shape();
        $copy = $this->service->duplicate($first->id, null);
        $this->assertWPError($copy, 'a copy of two into room for one');
        $this->assertSame('folderfolio_too_many_folders', $copy->get_error_code());

        ScriptedSource::$folders = [new SourceFolder(1, null, 'Imported one', 0), new SourceFolder(2, null, 'Imported two', 1)];
        $started = (new Runner())->start(new ScriptedSource());
        $this->assertWPError($started, 'an import of two into room for one');
        $this->assertSame('folderfolio_too_many_folders', $started->get_error_code());
        $this->assertSame($before, $this->shape());

        // The fifth fits, the sixth does not, and another type's tree is its own.
        $this->folder('Five');
        $sixth = $this->service->create(['name' => 'Six']);
        $this->assertWPError($sixth);
        $this->assertSame('folderfolio_too_many_folders', $sixth->get_error_code());
        $this->assertSame(400, $sixth->get_error_data()['status'] ?? null);
        $this->assertInstanceOf(Folder::class, $this->service->create(['name' => 'A page folder', 'object_type' => 'page']));

        remove_filter('folderfolio_max_folders', $five);

        // No limit at all, for a site that says so.
        add_filter('folderfolio_max_folders', '__return_zero');
        $this->assertNull(FolderLimit::refuse('attachment', 1000000));
        remove_filter('folderfolio_max_folders', '__return_zero');
    }

    /** @test */
    public function the_tree_read_fits_a_small_php_at_the_limit(): void
    {
        global $wpdb;
        $folders = $wpdb->prefix . 'folderfolio_folders';
        $filed = $wpdb->prefix . 'folderfolio_attachment_folders';

        // 20,000 folders three levels deep, and 60,000 filings, by SQL.
        $id = 0;
        $rows = [];
        $files = [];
        $put = static function () use (&$rows, &$files, $wpdb, $folders, $filed): void {
            if ($rows !== []) {
                $wpdb->query("INSERT INTO {$folders} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows));
                $wpdb->query("INSERT INTO {$filed} (folder_id, attachment_id) VALUES " . implode(',', $files));
                $rows = [];
                $files = [];
            }
        };

        for ($root = 0; $root < 200; $root++) {
            $rootId = ++$id;
            $rows[] = "({$rootId}, NULL, 'root {$root}', 'root-{$root}', '/{$rootId}/', 0, 'attachment', {$root}, 1)";
            $files[] = "({$rootId}, " . (1000000 + $rootId) . ')';

            for ($kid = 0; $kid < 9; $kid++) {
                $kidId = ++$id;
                $rows[] = "({$kidId}, {$rootId}, 'kid {$kid}', 'kid-{$kid}', '/{$rootId}/{$kidId}/', 1, 'attachment', {$kid}, 1)";
                $files[] = "({$kidId}, " . (1000000 + $kidId) . ')';

                for ($grand = 0; $grand < 10; $grand++) {
                    $grandId = ++$id;
                    $rows[] = "({$grandId}, {$kidId}, 'g {$grand}', 'g-{$grand}', '/{$rootId}/{$kidId}/{$grandId}/', 2, 'attachment', {$grand}, 1)";
                    $files[] = "({$grandId}, " . (1000000 + $grandId) . '),(' . $grandId . ', ' . (2000000 + $grandId) . ')';
                }
            }

            if (count($rows) >= 1000) {
                $put();
            }
        }

        $put();
        wp_cache_set_last_changed('folderfolio');
        $wpdb->flush();
        $this->assertSame(FolderLimit::MAX, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$folders}"));

        // The peak can only be measured where it can be put back to now:
        // memory_reset_peak_usage() is PHP 8.2's. On 8.1 the process's peak
        // is whatever an earlier test reached, so there the answer is asked
        // for and its size is not — the legs on 8.2 and later hold the
        // bound. (The first form called it unasked, and both 8.1 legs of CI
        // run #87 failed on "Call to undefined function".)
        $measurable = function_exists('memory_reset_peak_usage');

        foreach (['inherited', 'direct', 'none'] as $mode) {
            gc_collect_cycles();

            if ($measurable) {
                memory_reset_peak_usage();
            }

            $base = memory_get_usage();

            $request = new \WP_REST_Request('GET', '/folderfolio/v1/folders');
            $request->set_param('counts', $mode);
            $answer = rest_do_request($request);
            $json = wp_json_encode(rest_get_server()->response_to_data($answer, false));

            $peak = (memory_get_peak_usage() - $base) / 1048576;
            $this->assertSame(200, $answer->get_status());
            $this->assertGreaterThan(5000000, strlen((string) $json));

            // Measured here at 46 MB with counts and 40 without; on the rig,
            // with 100,000 files filed, 51 where it had been 97. A tree
            // copied once more while it is counted is 64. So 56: under it, a
            // PHP with 128 MB has more than half left for WordPress and
            // everything else on the request.
            if ($measurable) {
                $this->assertLessThan(56, $peak, "the tree read with counts={$mode} took " . round($peak) . ' MB');
            }

            unset($answer, $json, $request);
        }

        $wpdb->query("DELETE FROM {$filed}");
        $wpdb->query("DELETE FROM {$folders}");
    }

    /** @test */
    public function a_copy_costs_two_statements_a_folder_and_says_so_for_each(): void
    {
        global $wpdb;

        $source = $this->folder('Wide');

        for ($i = 0; $i < 60; $i++) {
            $kid = $this->folder('Kid ' . $i, $source->id);

            if ($i < 3) {
                $this->folder('Grand ' . $i, $kid->id);
            }
        }

        $heard = [];
        add_action('folderfolio_folder_created', $listen = static function (Folder $folder) use (&$heard): void {
            $heard[] = $folder->id;
        });

        $queries = $wpdb->num_queries;
        $copy = $this->service->duplicate($source->id, null);
        $spent = $wpdb->num_queries - $queries;
        remove_action('folderfolio_folder_created', $listen);

        $this->assertInstanceOf(Folder::class, $copy);
        $this->assertSame('Wide copy', $copy->name);

        // 64 folders. It was five statements each (320 and the fixed ones);
        // it is two, and about thirty that do not grow with the copy.
        $this->assertLessThan(64 * 2 + 45, $spent, "a copy of 64 folders took {$spent} statements");

        // The copy is whole, each path is its parent's and its own id, and
        // every folder of it was announced once.
        $made = $this->service->subtreeIds($copy->id);
        $this->assertCount(64, $made);
        sort($made);
        sort($heard);
        $this->assertSame($made, $heard);
        $this->assertSame(
            0,
            (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_folders f JOIN {$wpdb->prefix}folderfolio_folders p ON p.id = f.parent_id WHERE f.path <> CONCAT(p.path, f.id, '/') OR f.depth <> p.depth + 1")
        );
        $this->assertSame([], array_values(array_diff(array_column((new Doctor())->check(), 'code'), ['storage_engine'])));
    }

    /** @test */
    public function an_import_says_how_many_folders_it_put_at_the_top_level(): void
    {
        $folders = [new SourceFolder(1, null, 'Root', 0)];

        for ($i = 2; $i <= Runner::BATCH + 6; $i++) {
            $folders[] = new SourceFolder($i, 1, 'Under root ' . $i, $i);
        }

        ScriptedSource::$folders = $folders;
        $runner = new Runner();
        $runner->start(new ScriptedSource());

        $first = $runner->step();
        $this->assertSame(Runner::BATCH, $first->cursor);
        $this->assertSame(0, $first->movedToTop);

        // Somebody deletes the folder the rest belong in, and all in it.
        $root = $this->service->findByPath('Root');
        $this->assertInstanceOf(Folder::class, $root);
        $this->assertIsInt($this->service->delete($root->id, FolderService::CHILDREN_CASCADE));

        $run = $runner->step();

        while (Run::RUNNING === $run->status) {
            $run = $runner->step();
        }

        $this->assertSame(Run::DONE, $run->status);
        $this->assertSame(6, $run->movedToTop, 'the six made after the delete');
        $this->assertSame(6, $run->toArray()['moved_to_top']);
        $this->assertSame(6, Run::fromArray($run->store())?->movedToTop, 'and the number survives the record');
        $this->assertCount(6, $this->inTree());
    }
}
