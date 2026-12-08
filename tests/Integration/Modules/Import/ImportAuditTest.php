<?php

namespace FolderFolio\Tests\Integration\Modules\Import;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderBulk;
use FolderFolio\Domain\FolderExport;
use FolderFolio\Domain\FolderService;
use FolderFolio\Domain\SmartFolders;
use FolderFolio\Modules\Import\JsonSource;
use FolderFolio\Modules\Import\Planner;
use FolderFolio\Modules\Import\Provenance;
use FolderFolio\Modules\Import\Run;
use FolderFolio\Modules\Import\Runner;
use FolderFolio\Modules\Import\RunStore;
use FolderFolio\Modules\Import\Source;
use FolderFolio\Modules\Import\SourceFolder;
use WP_Error;
use WP_UnitTestCase;

// `ScriptedSource` — a source a test can change between batches — lives
// beside the review's tests.
require_once __DIR__ . '/ImportReviewTest.php';

/**
 * The importer findings of the security audit, December 2026: S7 to S13.
 *
 * Each test fails with its own fix taken out — that was run, finding by
 * finding, before the fix was committed.
 */
class ImportAuditTest extends WP_UnitTestCase
{
    private FolderService $service;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folder_meta");

        (new RunStore())->clear();
        delete_option(JsonSource::OPTION);
        $this->service = new FolderService();

        ScriptedSource::$folders = [];
        ScriptedSource::$files = [];
        ScriptedSource::$during = null;

        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));
        add_filter('folderfolio_import_sources', [$this, 'addSource']);
    }

    public function tearDown(): void
    {
        remove_filter('folderfolio_import_sources', [$this, 'addSource']);
        ScriptedSource::$during = null;
        (new RunStore())->clear();
        delete_option(JsonSource::OPTION);

        parent::tearDown();
    }

    /**
     * @param list<Source> $sources
     * @return list<Source>
     */
    public function addSource(array $sources): array
    {
        return [...$sources, new ScriptedSource()];
    }

    /** @return list<SourceFolder> */
    private function flat(int $count): array
    {
        $folders = [];

        for ($i = 1; $i <= $count; $i++) {
            $folders[] = new SourceFolder($i, null, sprintf('Folder %03d', $i));
        }

        return $folders;
    }

    private function finish(Runner $runner): Run
    {
        $run = $runner->step();

        for ($guard = 0; $run instanceof Run && !$run->isFinished() && $guard < 50; $guard++) {
            $run = $runner->step();
        }

        $this->assertInstanceOf(Run::class, $run);

        return $run;
    }

    /** @return list<string> every folder's name, sorted */
    private function names(): array
    {
        global $wpdb;

        $names = $wpdb->get_col("SELECT name FROM {$wpdb->prefix}folderfolio_folders ORDER BY name");

        return array_map('strval', $names);
    }

    private function image(): int
    {
        return self::factory()->attachment->create_object(['file' => 'a.png', 'post_mime_type' => 'image/png']);
    }

    private function folder(string $name, ?int $parent = null): int
    {
        $made = $this->service->create(['name' => $name, 'parent_id' => $parent]);
        $this->assertNotInstanceOf(WP_Error::class, $made);

        return $made->id;
    }

    /**
     * Write the stop request the way another process does: into the table,
     * with nothing told to this process's cache.
     */
    private function stopFromElsewhere(string $runId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
            $wpdb->options,
            RunStore::STOP,
            $runId,
            'off'
        ));
    }

    // ---------------------------------------------------------------- S7

    /**
     * @test
     *
     * S7: core remembers that an option is absent for the rest of the
     * process. The stop request is absent until Stop is pressed — so once a
     * process had asked, it never heard the answer change.
     */
    public function a_stop_written_by_another_process_is_seen(): void
    {
        $store = new RunStore();

        // The first look: nothing there, and core now remembers that.
        $this->assertFalse(get_option(RunStore::STOP));
        $this->assertFalse($store->stopRequested('run-1'));

        $this->stopFromElsewhere('run-1');

        $this->assertFalse(get_option(RunStore::STOP), 'the options API still says there is none — the trap');
        $this->assertTrue($store->stopRequested('run-1'), 'the store reads the table');
        $this->assertFalse($store->stopRequested('run-2'), 'and only for the run that was asked to stop');
    }

    /**
     * @test
     *
     * S7, as it happened: `wp folderfolio import run` is one process from
     * the first folder to the last, and `import stop` is another.
     */
    public function a_run_in_one_process_stops_when_another_asks(): void
    {
        ScriptedSource::$folders = $this->flat(60);
        $runner = new Runner();
        $started = $runner->start(new ScriptedSource());
        $this->assertInstanceOf(Run::class, $started);

        $test = $this;
        ScriptedSource::$during = static function (int $id) use ($test, $started): void {
            if (5 === $id) {
                $test->stopFromElsewhere($started->id);
            }
        };

        $run = $runner->toEnd();

        $this->assertInstanceOf(Run::class, $run);
        $this->assertSame(Run::DONE, $run->status);
        $this->assertSame(5, $run->cursor, 'it stopped after the folder it was on');
        $this->assertCount(5, $this->names());
    }

    // ---------------------------------------------------------------- S8

    /**
     * @test
     *
     * S8: a named lock is the whole database server's. Named for the table
     * prefix alone it was `folderfolio_import_wp_` on most sites, and two
     * sites on one server — or anybody with a connection to it — shared it.
     */
    public function the_batch_lock_is_this_sites_and_no_other(): void
    {
        global $wpdb;

        $name = Runner::lockName();
        $this->assertMatchesRegularExpression('/^folderfolio_import_[0-9a-f]{32}$/', $name);
        $this->assertLessThanOrEqual(64, strlen($name), 'MySQL allows 64 characters');

        $prefix = $wpdb->prefix;
        $wpdb->prefix = 'another_';
        $other = Runner::lockName();
        $wpdb->prefix = $prefix;

        $this->assertNotSame($name, $other, 'another site in this database has another lock');

        // The old name, held by somebody else on the server: not our lock.
        ScriptedSource::$folders = $this->flat(5);
        $runner = new Runner();
        $runner->start(new ScriptedSource());

        $elsewhere = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $old = substr('folderfolio_import_' . $wpdb->prefix, 0, 64);
        $this->assertSame('1', (string) $elsewhere->get_var($elsewhere->prepare('SELECT GET_LOCK(%s, 0)', $old)));

        $run = $runner->step();

        $elsewhere->query($elsewhere->prepare('SELECT RELEASE_LOCK(%s)', $old));
        $elsewhere->close();

        $this->assertSame(Run::DONE, $run->status, 'the import ran');
        $this->assertCount(5, $this->names());
    }

    /**
     * @test
     *
     * S8: a step that finds the lock taken answered at once, and the wizard
     * asked again at once — as fast as the server could answer, for as long
     * as the lock was held. It waits a second for the lock now.
     */
    public function a_step_waits_a_moment_for_a_lock_that_is_taken(): void
    {
        ScriptedSource::$folders = $this->flat(5);
        $runner = new Runner();
        $runner->start(new ScriptedSource());

        $elsewhere = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $name = Runner::lockName();
        $this->assertSame('1', (string) $elsewhere->get_var($elsewhere->prepare('SELECT GET_LOCK(%s, 0)', $name)));

        $began = microtime(true);
        $run = $runner->step();
        $waited = microtime(true) - $began;

        $elsewhere->query($elsewhere->prepare('SELECT RELEASE_LOCK(%s)', $name));
        $elsewhere->close();

        $this->assertSame(0, $run->cursor, 'nothing was done without the lock');
        $this->assertGreaterThan(0.9, $waited, 'and the answer took about a second');
        $this->assertLessThan(5.0, $waited);
    }

    // ---------------------------------------------------------------- S9

    /**
     * @test
     *
     * S9: the place a run has reached is a place in a list, and the list is
     * read again every batch. Turned upside down after the first batch, the
     * run picked up after "the folder it ended on" — now near the far end —
     * redid what it had done and called the import finished with thirty-five
     * folders never read.
     */
    public function a_source_reordered_mid_run_loses_no_folder(): void
    {
        ScriptedSource::$folders = $this->flat(60);
        $runner = new Runner();
        $runner->start(new ScriptedSource());

        $first = $runner->step();
        $this->assertSame(Runner::BATCH, $first->cursor);

        // Somebody sorts the old plugin's folders the other way.
        ScriptedSource::$folders = array_map(
            static fn (SourceFolder $f): SourceFolder => new SourceFolder($f->id, null, $f->name, 100 - $f->id),
            ScriptedSource::$folders
        );

        $run = $this->finish($runner);

        $this->assertSame(Run::DONE, $run->status);
        $this->assertSame('', $run->error);
        $this->assertCount(60, $this->names(), 'every folder was brought over');
        $this->assertSame(60, $run->foldersCreated, 'and counted once');
        $this->assertSame(0, $run->foldersMerged, 'the ones the first pass made are not "merged into yours"');
        $this->assertSame(1, $run->restarts);
        $this->assertCount(1, $run->warnings, 'the report says it started again');
    }

    /**
     * @test
     *
     * S9, the other half: the folder the run ended on dragged to the end.
     * "After it" was then past the last folder, the batch did nothing, and
     * the run was handed back unfinished every time it was asked.
     */
    public function a_source_reordered_mid_run_does_not_stall(): void
    {
        ScriptedSource::$folders = $this->flat(60);
        $runner = new Runner();
        $runner->start(new ScriptedSource());

        $first = $runner->step();
        $last = (int) $first->lastSourceId;

        ScriptedSource::$folders = array_map(
            static fn (SourceFolder $f): SourceFolder => $f->id === $last
                ? new SourceFolder($f->id, null, $f->name, 1000)
                : $f,
            ScriptedSource::$folders
        );

        $run = $this->finish($runner);

        $this->assertSame(Run::DONE, $run->status, 'the run ends');
        $this->assertCount(60, $this->names());
    }

    /**
     * @test
     *
     * S9: a source that never holds still. Starting again is free once and
     * is not a plan — after three, the run stops and says why.
     */
    public function a_source_that_keeps_changing_ends_the_run_with_a_reason(): void
    {
        ScriptedSource::$folders = $this->flat(60);
        $runner = new Runner();
        $runner->start(new ScriptedSource());

        $turn = 0;
        ScriptedSource::$during = static function (int $id) use (&$turn): void {
            if (1 !== $id) {
                return;
            }

            // Every pass over the first folder, the last-but-`turn` folder
            // is dragged to the front: a different order each batch.
            ++$turn;
            $moved = 60 - $turn;

            ScriptedSource::$folders = array_map(
                static fn (SourceFolder $f): SourceFolder => $f->id === $moved
                    ? new SourceFolder($f->id, null, $f->name, -$turn)
                    : $f,
                ScriptedSource::$folders
            );
        };

        $run = $this->finish($runner);

        $this->assertSame(Run::DONE, $run->status, 'the run ends rather than going round for ever');
        $this->assertNotSame('', $run->error, 'and says why');
        $this->assertSame(3, $run->restarts);
    }

    // --------------------------------------------------------------- S10

    /**
     * @test
     *
     * S10: undo deleted every folder on the run's stored list of ids, as
     * well as every folder marked as the run's. A number on a list is not a
     * folder: delete the imported folder, let the database hand the id out
     * again, and the list names a folder somebody made afterwards.
     */
    public function undo_goes_by_the_mark_on_the_folder_not_by_a_list_of_ids(): void
    {
        ScriptedSource::$folders = $this->flat(3);
        $runner = new Runner();
        $runner->start(new ScriptedSource());
        $this->assertSame(Run::DONE, $this->finish($runner)->status);

        // A folder the import never made, whose id is on the run's list —
        // what an id handed out twice looks like.
        $mine = $this->folder('Mine');

        $store = new RunStore();
        $run = $store->current();
        $this->assertInstanceOf(Run::class, $run);
        $run->createdFolderIds[] = $mine;
        $store->save($run);

        $this->assertInstanceOf(Run::class, $runner->undo());
        $this->assertSame(['Mine'], $this->names(), 'the import is undone and the folder that was never its own is kept');
    }

    /**
     * @test
     *
     * S10: and a mark is believed only on a folder that existed when the
     * run finished. A mark left behind by a folder removed outside the
     * plugin, on an id handed out again, is on somebody else's folder.
     */
    public function undo_keeps_a_folder_made_after_the_run_whatever_is_written_on_it(): void
    {
        global $wpdb;

        ScriptedSource::$folders = $this->flat(3);
        $runner = new Runner();
        $runner->start(new ScriptedSource());
        $run = $this->finish($runner);

        $later = $this->folder('Later');
        (new Provenance())->record($later, $run->sourceKey, 999, $run->id);

        $wpdb->update(
            $wpdb->prefix . 'folderfolio_folders',
            ['created_at' => gmdate('Y-m-d H:i:s', strtotime($run->finishedAt . ' UTC') + 3600)],
            ['id' => $later]
        );

        $this->assertInstanceOf(Run::class, $runner->undo());
        $this->assertSame(['Later'], $this->names());
    }

    // --------------------------------------------------------------- S12

    /** @return array<string, mixed> */
    private function document(): array
    {
        return [
            'folderfolio' => FolderExport::FORMAT,
            'site' => home_url(),
            'folders' => [
                ['id' => 10, 'parent_id' => null, 'name' => 'Brand', 'color' => 'red', 'sort_order' => 0],
                ['id' => 11, 'parent_id' => 10, 'name' => 'Logos', 'sort_order' => 2],
            ],
            'assignments' => [['folder' => 11, 'attachments' => [$this->image()]]],
        ];
    }

    /**
     * @test
     *
     * S12: the uploaded document was stored whole — any key, any size —
     * and read back on every batch.
     */
    public function only_what_is_read_from_a_file_is_kept(): void
    {
        $document = $this->document();
        $document['junk'] = str_repeat('x', 4096);
        $document['nested'] = ['a' => ['b' => ['c' => 1]]];
        $document['folders'][0]['payload'] = str_repeat('y', 4096);
        $document['folders'][1]['color'] = ['not', 'a', 'colour'];
        $document['assignments'][0]['note'] = str_repeat('z', 4096);

        $this->assertInstanceOf(JsonSource::class, JsonSource::fromDocument($document));
        $this->assertTrue(JsonSource::store($document));

        $stored = get_option(JsonSource::OPTION);

        $this->assertSame(
            ['folderfolio', 'site', 'folders', 'assignments'],
            array_keys($stored),
            'the keys this version reads, and no others'
        );
        $this->assertSame(['id', 'parent_id', 'name', 'color', 'sort_order'], array_keys($stored['folders'][0]));
        $this->assertArrayNotHasKey('color', $stored['folders'][1], 'a value of the wrong shape is not kept either');
        $this->assertSame(['folder', 'attachments'], array_keys($stored['assignments'][0]));
        $this->assertLessThan(1024, strlen(serialize($stored)));

        // And it is still the same import.
        $source = JsonSource::stored();
        $this->assertInstanceOf(JsonSource::class, $source);
        $this->assertSame(2, $source->folderCount());
        $this->assertSame(1, $source->assignmentCount());
    }

    /**
     * @test
     *
     * S12: narrowing a document does not mend it. What the reader refuses
     * it still refuses after it has been through `kept()`.
     */
    public function a_malformed_file_is_still_refused_after_narrowing(): void
    {
        $document = $this->document();
        $document['assignments'][0]['attachments'] = 'all of them';

        $this->assertInstanceOf(WP_Error::class, JsonSource::fromDocument($document));
        $this->assertInstanceOf(WP_Error::class, JsonSource::fromDocument(JsonSource::kept($document)));

        $document = $this->document();
        $document['folders'][1] = 'a folder';

        $this->assertInstanceOf(WP_Error::class, JsonSource::fromDocument(JsonSource::kept($document)));
    }

    /**
     * @test
     *
     * S12: folders were capped and assignments were not.
     */
    public function a_file_naming_more_assignments_than_the_limit_is_refused(): void
    {
        $document = $this->document();
        $document['assignments'] = [['folder' => 11, 'attachments' => range(1, JsonSource::MAX_ASSIGNMENTS)]];

        $this->assertInstanceOf(JsonSource::class, JsonSource::fromDocument($document), 'the limit itself is read');

        // One more, in a second entry: the count is of the file, not of a folder.
        $document['assignments'][] = ['folder' => 10, 'attachments' => [1]];

        $refused = JsonSource::fromDocument($document);
        $this->assertInstanceOf(WP_Error::class, $refused);
        $this->assertStringContainsString('more file assignments', $refused->get_error_message());
    }

    /**
     * @test
     *
     * S12: every folder that cannot be placed was written into the run
     * record, which is saved and read on every batch. The record keeps the
     * first two hundred and the number of all of them.
     */
    public function the_run_keeps_a_bounded_list_of_folders_it_could_not_place(): void
    {
        $folders = [new SourceFolder(1, null, 'Root')];

        // Pairs that are each other's parent: never reached.
        for ($i = 0; $i < 125; $i++) {
            $a = 100 + 2 * $i;
            $folders[] = new SourceFolder($a, $a + 1, "Loop {$a}");
            $folders[] = new SourceFolder($a + 1, $a, 'Loop ' . ($a + 1));
        }

        ScriptedSource::$folders = $folders;
        $runner = new Runner();
        $run = $runner->start(new ScriptedSource());

        $this->assertInstanceOf(Run::class, $run);
        $this->assertCount(Run::UNREACHABLE_KEPT, $run->unreachable);
        $this->assertSame(250, $run->toArray()['unreachable_total']);

        $again = (new RunStore())->current();
        $this->assertInstanceOf(Run::class, $again);
        $this->assertCount(Run::UNREACHABLE_KEPT, $again->unreachable);
        $this->assertSame(250, $again->toArray()['unreachable_total'], 'the number survives the record');
    }

    // --------------------------------------------------------------- S13

    /**
     * @test
     *
     * S13: `sanitize_text_field()` leaves ESC and BEL in a name, and
     * `wp folderfolio` prints names into a terminal.
     */
    public function a_name_is_stored_without_control_characters(): void
    {
        $made = $this->service->create(['name' => "Brand\x1b]0;owned\x07"]);
        $this->assertNotInstanceOf(WP_Error::class, $made);
        $this->assertSame('Brand]0;owned', $made->name);

        $renamed = $this->service->update($made->id, ['name' => "\x1b[2JBrand"]);
        $this->assertNotInstanceOf(WP_Error::class, $renamed);
        $this->assertSame('[2JBrand', $renamed->name);

        $smart = (new SmartFolders())->create(
            "Images\x1b[31m",
            'attachment',
            [['field' => 'type', 'op' => 'is', 'value' => 'image']]
        );
        $this->assertIsArray($smart);
        $this->assertSame('Images[31m', $smart['name']);

        $bulk = (new FolderBulk())->run("Press\x1b[1m\n  Kit\x07");
        $this->assertIsArray($bulk);
        $this->assertContains('Press[1m', $this->names());
        $this->assertContains('Kit', $this->names());
    }

    /**
     * @test
     *
     * S13: the list somebody pastes is previewed before it is run — in the
     * browser, and by `wp folderfolio create-many` in a terminal — and the
     * preview finds what exists by comparing names itself. So the names it
     * shows and compares are the names that would be written.
     */
    public function a_pasted_list_is_previewed_under_the_names_it_would_write(): void
    {
        $this->folder('Press[1m');

        $plan = (new FolderBulk())->plan("Press\x1b[1m\nPress\x1b[1m/Kit\x07");

        $this->assertIsArray($plan);
        $this->assertSame(['Press[1m'], $plan['rows'][0]['segments']);
        $this->assertSame(['Press[1m', 'Kit'], $plan['rows'][1]['segments']);
        $this->assertSame(1, $plan['counts']['unchanged'], 'the folder that exists is recognised');
        $this->assertSame(1, $plan['counts']['folders'], 'and one new folder is promised, not two');
    }

    /**
     * @test
     *
     * S13, and trap 72: a name looked up one way and written another is
     * never found again. The path is cleaned where it is split, so the
     * second call finds what the first made.
     */
    public function a_path_with_control_characters_is_found_again(): void
    {
        $first = $this->service->getOrCreateByPath("Clients\x1b[0m/Acme\x07");
        $second = $this->service->getOrCreateByPath("Clients\x1b[0m/Acme\x07");

        $this->assertNotInstanceOf(WP_Error::class, $first);
        $this->assertNotInstanceOf(WP_Error::class, $second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(['Acme', 'Clients[0m'], $this->names());
        $this->assertSame($first->id, $this->service->findByPath("Clients\x1b[0m/Acme")?->id);

        // Asked of the method itself, because the database hides the
        // difference on this server: under a Unicode collation a control
        // character weighs nothing, so the lookup finds the folder either
        // way. Under a binary one it would not, and that is not a thing to
        // leave to the collation a host chose.
        $split = new \ReflectionMethod(FolderService::class, 'splitPath');
        $split->setAccessible(true);

        $this->assertSame(['Clients[0m', 'Acme'], $split->invoke($this->service, "Clients\x1b[0m/Acme\x07"));
        $this->assertNull($split->invoke($this->service, "Clients/\x1b\x07/Acme"), 'a segment that is nothing but controls is refused, not dropped');
    }

    /**
     * @test
     *
     * S13: the names an import brings are another plugin's rows, or a file
     * somebody handed over.
     */
    public function an_imported_name_loses_its_control_characters_and_still_reconciles(): void
    {
        ScriptedSource::$folders = [
            new SourceFolder(1, null, "\x1b]0;owned\x07Press"),
            new SourceFolder(2, 1, "Kit\x1b[2J"),
        ];

        $this->assertSame(']0;ownedPress', ScriptedSource::$folders[0]->folderName());

        // Two siblings that are one name once the controls are gone. The
        // preview compares names itself: it must call them one folder, which
        // is what the run will make of them.
        ScriptedSource::$folders[] = new SourceFolder(3, 1, "K\x07it[2J");

        $before = (new Planner())->plan(new ScriptedSource())->toArray();
        $this->assertSame(2, $before['counts']['create']);
        $this->assertSame(1, $before['counts']['duplicate']);

        $runner = new Runner();
        $runner->start(new ScriptedSource());
        $this->assertSame(Run::DONE, $this->finish($runner)->status);
        $this->assertSame([']0;ownedPress', 'Kit[2J'], $this->names());

        // Forget where they came from: a second look has only the names to
        // go by, and must find the two it made rather than plan two more.
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folder_meta");

        $plan = (new Planner())->plan(new ScriptedSource())->toArray();
        $this->assertSame(0, $plan['counts']['create']);
        $this->assertSame(2, $plan['counts']['merge']);
        $this->assertSame(1, $plan['counts']['duplicate']);
        $this->assertSame([']0;ownedPress', ']0;ownedPress / Kit[2J'], $plan['samples']['merge']);
    }

    /**
     * @test
     *
     * S13: the site a file says it came from is printed in the preview's
     * sentence and by the command line.
     */
    public function the_site_a_file_names_is_plain_text(): void
    {
        $document = $this->document();
        $document['site'] = "https://elsewhere.example\x1b]0;owned\x07";

        $source = JsonSource::fromDocument($document);

        $this->assertInstanceOf(JsonSource::class, $source);
        $this->assertSame('https://elsewhere.example]0;owned', $source->facts()['site']);
    }

    // --------------------------------------------------------------- S11

    /**
     * @test
     *
     * S11: a file merges into folders by name, and the preview said how
     * many files would be filed and never where. It names the folders of
     * yours that gain files, and how many each.
     */
    public function the_preview_names_the_folders_of_yours_that_gain_files(): void
    {
        $brand = $this->folder('Brand');
        $logos = $this->folder('Logos', $brand);
        $this->folder('Untouched');

        $here = $this->image();
        $this->service->assignAttachments($logos, [$here]);

        $new = [$this->image(), $this->image()];

        ScriptedSource::$folders = [
            new SourceFolder(1, null, 'Brand'),
            new SourceFolder(2, 1, 'Logos'),
            new SourceFolder(3, null, 'Fresh'),
            new SourceFolder(4, null, 'Untouched'),
        ];
        ScriptedSource::$files = [
            1 => [$new[0]],
            2 => [$here, $new[0], $new[1]],
            3 => [$new[1]],
            4 => [],
        ];

        $plan = (new Planner())->plan(new ScriptedSource())->toArray();

        $this->assertSame(4, $plan['counts']['files']);
        $this->assertSame(1, $plan['counts']['already']);
        $this->assertSame(2, $plan['counts']['receive'], 'Brand and Logos: not the new folder, not the one that gains nothing');
        $this->assertSame(
            [
                ['path' => 'Brand / Logos', 'files' => 2],
                ['path' => 'Brand', 'files' => 1],
            ],
            $plan['samples']['receive'],
            'most files first'
        );
    }

    /**
     * @test
     *
     * S11: a folder is named as it is called here. One an earlier import
     * made and somebody renamed since is still where the files go.
     */
    public function a_receiving_folder_is_named_as_it_is_called_here(): void
    {
        ScriptedSource::$folders = [new SourceFolder(1, null, 'Brand'), new SourceFolder(2, 1, 'Logos')];
        ScriptedSource::$files = [2 => [$this->image()]];

        $runner = new Runner();
        $runner->start(new ScriptedSource());
        $this->assertSame(Run::DONE, $this->finish($runner)->status);

        $ours = $this->service->findByPath('Brand/Logos');
        $this->assertNotNull($ours);
        $this->service->update($ours->id, ['name' => 'Marks']);

        ScriptedSource::$files[2][] = $this->image();

        $plan = (new Planner())->plan(new ScriptedSource())->toArray();

        $this->assertSame(1, $plan['counts']['receive']);
        $this->assertSame([['path' => 'Brand / Marks', 'files' => 1]], $plan['samples']['receive']);
    }

    /**
     * @test
     *
     * S11: eight are named and the count is of all of them.
     */
    public function the_preview_names_eight_and_counts_them_all(): void
    {
        $folders = [];
        $files = [];

        for ($i = 1; $i <= 12; $i++) {
            $this->folder(sprintf('Mine %02d', $i));
            $folders[] = new SourceFolder($i, null, sprintf('Mine %02d', $i));
            $files[$i] = [$this->image()];
        }

        ScriptedSource::$folders = $folders;
        ScriptedSource::$files = $files;

        $plan = (new Planner())->plan(new ScriptedSource())->toArray();

        $this->assertSame(12, $plan['counts']['receive']);
        $this->assertCount(8, $plan['samples']['receive']);
    }
}
