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
}
