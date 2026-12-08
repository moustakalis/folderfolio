<?php

namespace FolderFolio\Tests\Integration\Domain;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderBulk;
use FolderFolio\Domain\FolderService;
use WP_UnitTestCase;

/**
 * `Domain\FolderBulk` against a real database — a standing debt since it
 * shipped (`49fbb68`), paid with tier 2 item 9, which made it the engine of
 * folder upload as well as the Tools tab's list.
 */
class FolderBulkTest extends WP_UnitTestCase
{
    private FolderBulk $bulk;
    private FolderService $service;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();
        $this->bulk = new FolderBulk();
        $this->service = new FolderService();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");
    }

    /**
     * Every row says which folder its line ended at — what folder upload files
     * each dropped file into, by id.
     *
     * @test
     */
    public function run_returns_the_folder_each_line_ends_at(): void
    {
        $result = $this->bulk->run("Brand/Logos\nBrand\n\nBrand/Icons/Line");
        $this->assertIsArray($result);

        $ids = array_column($result['rows'], 'folder_id');
        $this->assertCount(3, $ids, 'one row per line, the blank one excepted');

        $this->assertSame($this->service->findByPath('Brand/Logos')?->id, $ids[0]);
        $this->assertSame($this->service->findByPath('Brand')?->id, $ids[1]);
        $this->assertSame($this->service->findByPath('Brand/Icons/Line')?->id, $ids[2]);
        $this->assertSame(4, $result['counts']['folders']);
    }

    /**
     * Under a parent, and a second time: the same ids, nothing new.
     *
     * With a name the sanitiser changes — a directory off a disk can be
     * called anything — which is the case `getOrCreateByPath()` got wrong.
     *
     * @test
     */
    public function run_twice_under_a_parent_finds_what_the_first_made(): void
    {
        $parent = $this->service->create(['name' => 'Drops']);
        $this->assertNotWPError($parent);

        $first = $this->bulk->run("Shoot  2024/Raw\nShoot  2024", $parent->id);
        $second = $this->bulk->run("Shoot  2024/Raw\nShoot  2024", $parent->id);
        $this->assertIsArray($first);
        $this->assertIsArray($second);

        $this->assertSame(
            array_column($first['rows'], 'folder_id'),
            array_column($second['rows'], 'folder_id')
        );
        $this->assertSame(0, $second['counts']['folders']);
        $this->assertSame(2, $second['counts']['unchanged']);
        $this->assertSame('Shoot 2024', $this->service->findByPath('Drops/Shoot 2024')?->name);
    }

    /**
     * One line past the nesting limit refuses the list, and writes nothing.
     *
     * The plan route marks the line with the reason, which is the sentence
     * folder upload shows; the create route refuses the whole submission.
     *
     * @test
     */
    public function one_line_too_deep_refuses_the_whole_list(): void
    {
        $deep = implode('/', array_map(static fn (int $n): string => 'L' . $n, range(1, 30)));

        $plan = $this->bulk->plan("Fine\n" . $deep);
        $this->assertIsArray($plan);
        $this->assertNull($plan['rows'][0]['error']);
        $this->assertIsString($plan['rows'][1]['error']);

        $this->assertWPError($this->bulk->run("Fine\n" . $deep));
        $this->assertSame([], $this->service->tree(), 'not even the line that was fine');
    }

    /**
     * Security audit, phase 4: a dropped directory's paths become this
     * route's lines, under the folder the drop landed on. `..` and `.` are
     * names here and nothing more — a line cannot climb out of the folder it
     * is run under, start from the top with a leading slash, or reach a
     * folder that already exists beside it.
     *
     * @test
     */
    public function no_line_climbs_out_of_the_folder_it_is_run_under(): void
    {
        $here = $this->service->create(['name' => 'Dropped here']);
        $beside = $this->service->create(['name' => 'Beside']);
        $inside = $this->service->create(['name' => 'Kept', 'parent_id' => $beside->id]);
        $this->assertNotWPError($here);

        $result = $this->bulk->run(
            "../Beside/Climbed\n../../Beside\n./Dot\n..\n/Beside/Kept/Absolute\nC:\\Beside\\Kept\nOk/../Beside",
            $here->id
        );
        $this->assertIsArray($result);
        $this->assertCount(7, $result['rows'], 'every line is answered');

        // Everything made is under the folder it was run under…
        foreach ($this->rows() as $folder) {
            if (in_array((int) $folder['id'], [$here->id, $beside->id, $inside->id], true)) {
                continue;
            }

            $this->assertStringStartsWith($here->path, (string) $folder['path'], "“{$folder['name']}” was made outside.");
        }

        // …each line ended inside it…
        foreach ($result['rows'] as $row) {
            $this->assertStringStartsWith($here->path, (string) $this->service->get((int) $row['folder_id'])?->path, $row['text']);
        }

        // …and what was beside it is as it was: nothing new in it or at the top.
        $this->assertSame(['Beside', 'Dropped here'], $this->names(null));
        $this->assertSame(['Kept'], $this->names($beside->id));
        $this->assertSame([], $this->names($inside->id));
        $this->assertEqualsCanonicalizing(['..', '.', 'Beside', 'C:\\Beside\\Kept', 'Ok'], $this->names($here->id));
    }

    /** @return list<array<string, mixed>> Every folder, as stored. */
    private function rows(): array
    {
        return (new \FolderFolio\Domain\FolderRepository())->all();
    }

    /** @return list<string> The names directly under a folder, sorted. */
    private function names(?int $parentId): array
    {
        $names = [];

        foreach ($this->rows() as $folder) {
            $parent = null === $folder['parent_id'] ? null : (int) $folder['parent_id'];

            if ($parent === $parentId) {
                $names[] = (string) $folder['name'];
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Review L7: `parent_id: 0` is the top level to the preview, and was a
     * missing folder to the run.
     *
     * @test
     */
    public function parent_zero_runs_at_the_top_level_as_it_previews(): void
    {
        $plan = $this->bulk->plan("Zero A\nZero A/Inside", 0);
        $this->assertNotWPError($plan);

        $result = $this->bulk->run("Zero A\nZero A/Inside", 0);
        $this->assertNotWPError($result);

        $names = array_column($this->service->tree(), 'name');
        $this->assertContains('Zero A', $names);
    }
}
