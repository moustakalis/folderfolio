<?php

namespace FolderFolio\Tests\Integration\Support;

use FolderFolio\Support\NewFile;
use WP_UnitTestCase;

/**
 * Security audit Y1. `wp folderfolio export --file=` and `folder zip
 * --output=` asked `file_exists()` of the path they were given, which is
 * false for a link to a file that is not there — and then wrote through
 * the link: `file_put_contents()` follows one, and so does `fopen('xb')`.
 * Both now open their file here.
 */
class NewFileTest extends WP_UnitTestCase
{
    private string $dir;

    public function setUp(): void
    {
        parent::setUp();
        (new \FolderFolio\Database\Schema())->migrate();

        $this->dir = get_temp_dir() . 'ff-newfile-' . wp_generate_password(8, false);
        wp_mkdir_p($this->dir);
    }

    public function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            unlink($path);
        }

        // A link to a file that is not there is not found by glob().
        foreach (['link', 'link-to-file'] as $name) {
            if (is_link("{$this->dir}/{$name}")) {
                unlink("{$this->dir}/{$name}");
            }
        }

        rmdir($this->dir);

        parent::tearDown();
    }

    /** @test */
    public function a_new_file_is_made_and_written(): void
    {
        $handle = NewFile::open("{$this->dir}/new.json");

        $this->assertIsResource($handle);
        fwrite($handle, 'ours');
        fclose($handle);
        $this->assertSame('ours', file_get_contents("{$this->dir}/new.json"));
    }

    /** @test */
    public function a_file_that_is_there_is_left_as_it_is(): void
    {
        file_put_contents("{$this->dir}/there.json", 'theirs');

        $refused = NewFile::open("{$this->dir}/there.json", 'export');

        $this->assertWPError($refused);
        $this->assertSame('folderfolio_export_exists', $refused->get_error_code());
        $this->assertSame('theirs', file_get_contents("{$this->dir}/there.json"));
    }

    /**
     * The finding: the link's target did not exist before the command, and
     * did after it.
     *
     * @test
     */
    public function a_link_to_a_file_that_is_not_there_is_not_written_through(): void
    {
        $target = "{$this->dir}/elsewhere.txt";
        $this->assertTrue(symlink($target, "{$this->dir}/link"));
        $this->assertFalse(file_exists("{$this->dir}/link"), 'Precondition: file_exists() says no for such a link.');

        $refused = NewFile::open("{$this->dir}/link", 'zip');

        $this->assertWPError($refused);
        $this->assertSame('folderfolio_zip_is_link', $refused->get_error_code());
        $this->assertFileDoesNotExist($target, 'the file was written through the link');
    }

    /** @test */
    public function a_link_to_a_file_that_is_there_is_refused_as_a_link(): void
    {
        file_put_contents("{$this->dir}/real.txt", 'theirs');
        $this->assertTrue(symlink("{$this->dir}/real.txt", "{$this->dir}/link-to-file"));

        $refused = NewFile::open("{$this->dir}/link-to-file");

        $this->assertWPError($refused);
        $this->assertSame('folderfolio_file_is_link', $refused->get_error_code());
        $this->assertSame('theirs', file_get_contents("{$this->dir}/real.txt"));
    }

    /** @test */
    public function a_directory_that_is_not_there_is_said_so(): void
    {
        $refused = NewFile::open("{$this->dir}/no/such/place.json");

        $this->assertWPError($refused);
        $this->assertSame('folderfolio_file_unwritable', $refused->get_error_code());
    }

    /**
     * Both commands, as they are: the ZIP through the facade, and the
     * export by what its command calls — neither asks the path anything
     * itself any more.
     *
     * @test
     */
    public function the_zip_and_the_export_both_open_their_file_here(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $folder = \FolderFolio::createFolder('Y1 kit');
        $this->assertNotWPError($folder);

        $target = "{$this->dir}/elsewhere.txt";
        $this->assertTrue(symlink($target, "{$this->dir}/link"));

        $refused = \FolderFolio::zipFolder($folder->id, "{$this->dir}/link");
        $this->assertWPError($refused);
        $this->assertSame('folderfolio_zip_is_link', $refused->get_error_code());
        $this->assertFileDoesNotExist($target);

        $root = dirname(__DIR__, 3);
        $export = (string) file_get_contents($root . '/includes/Cli/RootCommand.php');
        $this->assertStringContainsString("NewFile::open(\$file, 'export')", $export);
        $this->assertStringNotContainsString('file_put_contents', $export, 'the export writes through NewFile and nothing else');
        $this->assertStringNotContainsString("fopen(", (string) file_get_contents($root . '/includes/Domain/FolderArchive.php'), 'the ZIP opens its file through NewFile');
    }
}
