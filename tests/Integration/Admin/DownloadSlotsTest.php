<?php

namespace FolderFolio\Tests\Integration\Admin;

use FolderFolio\Admin\FolderDownload;
use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use FolderFolio\Support\DownloadSlots;
use WP_REST_Request;
use WP_UnitTestCase;
use WPDieException;

/**
 * Only so many ZIP downloads stream at once — security audit, F1.
 *
 * A download holds a PHP worker until its reader has all of it. Four slow
 * readers stopped a site with four workers. A download now takes a slot
 * first: a few for the install, fewer for one person.
 *
 * Two `DownloadSlots` in one process stand for two requests: each opens the
 * lock file for itself, and `flock()` is between open files, not processes.
 */
class DownloadSlotsTest extends WP_UnitTestCase
{
    private string $dir;

    /** @var list<DownloadSlots> */
    private array $open = [];

    /** @var list<string> */
    private array $files = [];

    /** @var list<string> Lock files in the real temporary directory before the test. */
    private array $before = [];

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        $this->dir = trailingslashit(get_temp_dir()) . 'folderfolio-slots-' . wp_generate_password(8, false) . '/';
        mkdir($this->dir);
        $this->before = $this->lockFiles();
    }

    /**
     * This install's lock files in the real temporary directory — and only
     * its own. Another suite running beside this one on the same machine has
     * its own files there; removing those in tearDown took its locks from
     * under it (seen: three WordPress versions run at once, and one's
     * "busy" test was told the slots were free).
     *
     * @return list<string>
     */
    private function lockFiles(): array
    {
        $install = new \ReflectionMethod(DownloadSlots::class, 'install');
        $install->setAccessible(true);

        return glob(get_temp_dir() . 'folderfolio-zip-' . $install->invoke(null) . '-*.lock') ?: [];
    }

    public function tearDown(): void
    {
        foreach ($this->open as $slots) {
            $slots->release();
        }

        $this->open = [];
        array_map('unlink', $this->files);
        $this->files = [];
        array_map('unlink', glob($this->dir . '*') ?: []);
        rmdir($this->dir);
        // What the tests that use the real directory left in it.
        array_map('unlink', array_diff($this->lockFiles(), $this->before));

        remove_all_filters('folderfolio_zip_max_open');
        remove_all_filters('folderfolio_zip_max_open_per_user');
        $_GET = [];
        unset($_SERVER['HTTP_RANGE']);

        parent::tearDown();
    }

    /** One more request, holding whatever it gets until the test ends. */
    private function request(?string $directory = null): DownloadSlots
    {
        return $this->open[] = new DownloadSlots($directory ?? $this->dir);
    }

    public function test_the_limits_are_three_for_the_install_and_two_for_one_person(): void
    {
        $this->assertSame(3, DownloadSlots::siteLimit());
        $this->assertSame(2, DownloadSlots::personLimit());
        $this->assertLessThan(DownloadSlots::siteLimit(), DownloadSlots::personLimit(), 'One person cannot hold every slot.');
    }

    public function test_one_person_holds_two_and_is_refused_the_third(): void
    {
        $this->assertNull($this->request()->take(7));
        $this->assertNull($this->request()->take(7));
        $this->assertSame(DownloadSlots::PERSON, $this->request()->take(7));

        // Somebody else is not that person.
        $this->assertNull($this->request()->take(8));
    }

    public function test_the_install_holds_three_whoever_they_are(): void
    {
        $this->assertNull($this->request()->take(7));
        $this->assertNull($this->request()->take(7));
        $this->assertNull($this->request()->take(8));
        $this->assertSame(DownloadSlots::SITE, $this->request()->take(9));

        // A request the install refused holds nothing of that person's either.
        $this->assertSame([], glob($this->dir . '*-u9-*'));
    }

    public function test_a_slot_comes_back_when_its_download_ends(): void
    {
        $first = $this->request();
        $this->assertNull($first->take(7));
        $this->assertNull($this->request()->take(7));
        $this->assertSame(DownloadSlots::PERSON, $this->request()->take(7));

        $first->release();
        $this->assertNull($this->request()->take(7));
    }

    public function test_asking_takes_nothing(): void
    {
        $asked = new DownloadSlots($this->dir);

        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($asked->busy(7));
        }

        $this->assertNull($this->request()->take(7));
        $this->assertNull($this->request()->take(7));
        $this->assertSame(DownloadSlots::PERSON, $asked->busy(7));
        $this->assertSame(DownloadSlots::PERSON, $asked->busy(7), 'and asking twice is the same answer');
    }

    public function test_the_lock_files_are_this_accounts_alone_and_a_persons_go_with_the_slot(): void
    {
        $slots = $this->request();
        $this->assertNull($slots->take(7));

        $files = glob($this->dir . '*') ?: [];
        $this->assertCount(2, $files, 'one for the person, one for the install');

        foreach ($files as $file) {
            $this->assertSame(0, filesize($file));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4), basename($file));
            $this->assertMatchesRegularExpression('/^folderfolio-zip-[0-9a-f]{12}-(s|u7)-\d+\.lock$/', basename($file));
        }

        $slots->release();
        $left = array_map('basename', glob($this->dir . '*') ?: []);
        $this->assertCount(1, $left, 'the person\'s file is gone; the install\'s few stay');
        $this->assertStringContainsString('-s-', $left[0]);
    }

    public function test_a_limit_of_zero_is_no_limit(): void
    {
        add_filter('folderfolio_zip_max_open', '__return_zero');
        add_filter('folderfolio_zip_max_open_per_user', '__return_zero');

        for ($i = 0; $i < 6; $i++) {
            $this->assertNull($this->request()->take(7));
        }

        $this->assertSame([], glob($this->dir . '*'), 'and no file is made');
    }

    public function test_the_limits_are_the_sites_to_change(): void
    {
        add_filter('folderfolio_zip_max_open', static fn (): int => 1);
        add_filter('folderfolio_zip_max_open_per_user', static fn (): int => 5);

        $this->assertNull($this->request()->take(7));
        $this->assertSame(DownloadSlots::SITE, $this->request()->take(7));

        // Junk from a filter is no limit, not a fatal and not a lock-out.
        remove_all_filters('folderfolio_zip_max_open');
        add_filter('folderfolio_zip_max_open', static fn (): string => 'many');
        $this->assertSame(0, DownloadSlots::siteLimit());
        add_filter('folderfolio_zip_max_open_per_user', static fn (): int => -3, 20);
        $this->assertSame(0, DownloadSlots::personLimit());
    }

    public function test_where_no_lock_can_be_made_downloads_go_ahead(): void
    {
        // No such directory: the limit cannot work, and a host's odd
        // configuration must not become "downloads never work".
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->request($this->dir . 'not-here')->take(7));
        }
    }

    public function test_the_summary_says_so_before_the_browser_is_sent_anywhere(): void
    {
        [$user, $folder] = $this->authorWithAFolder();
        $get = static fn (): array => rest_do_request(new WP_REST_Request('GET', "/folderfolio/v1/folders/{$folder}/zip"))->get_data()['data'];

        $this->assertNull($get()['refused']);
        $this->assertIsString($get()['url']);

        // These two hold real slots, where the route looks.
        $a = $this->request(get_temp_dir());
        $b = $this->request(get_temp_dir());
        $this->assertNull($a->take($user));
        $this->assertNull($b->take($user));

        $busy = $get();
        $this->assertSame('You already have 2 downloads running. Wait for one to finish, then try again.', $busy['refused']);
        $this->assertNull($busy['url'], 'no link to a download that would be refused');

        $a->release();
        $this->assertNull($get()['refused']);
        $this->assertIsString($get()['url']);

        // And the install's limit, in its own words: somebody else has its
        // only slot.
        $b->release();
        add_filter('folderfolio_zip_max_open', static fn (): int => 1);
        $this->assertNull($this->request(get_temp_dir())->take($user + 1000));
        $this->assertSame('Too many downloads are running on this site right now. Try again in a minute.', $get()['refused']);
    }

    public function test_the_download_itself_is_refused_429_when_the_slots_are_taken(): void
    {
        [$user, $folder] = $this->authorWithAFolder();

        $this->assertNull($this->request(get_temp_dir())->take($user));
        $this->assertNull($this->request(get_temp_dir())->take($user));

        $_GET = ['folder' => (string) $folder, '_wpnonce' => wp_create_nonce(FolderDownload::ACTION . '-' . $folder)];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        try {
            (new FolderDownload())->handle();
            $this->fail('The download started.');
        } catch (WPDieException $refused) {
            $this->assertSame(429, $refused->getCode());
            $this->assertStringContainsString('You already have 2 downloads running', $refused->getMessage());
        }

        // A resume is a download like any other.
        $_SERVER['HTTP_RANGE'] = 'bytes=10-';

        try {
            (new FolderDownload())->handle();
            $this->fail('The resume started.');
        } catch (WPDieException $refused) {
            $this->assertSame(429, $refused->getCode());
        }
    }

    public function test_deleting_the_plugin_takes_its_lock_files_and_nobody_elses(): void
    {
        // The install's few files stay between downloads; uninstall.php
        // removes them. It runs without the plugin, so it works the files'
        // name out for itself — run here from its own source, so that the
        // two cannot come to disagree.
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/uninstall.php');
        $this->assertSame(1, preg_match('/^function folderfolio_uninstall_lock_files\(\): void\n\{.*?^\}/ms', $source, $function));
        $this->assertStringContainsString("\nfolderfolio_uninstall_lock_files();\n", $source, 'and it is called');

        if (!function_exists('folderfolio_uninstall_lock_files')) {
            eval($function[0]); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the uninstaller's own function, from its file.
        }

        $theirs = get_temp_dir() . 'folderfolio-zip-ffffffffffff-s-0.lock';
        touch($theirs);

        $slots = new DownloadSlots();
        $this->assertNull($slots->take(7));
        $slots->release();

        $ours = array_values(array_diff($this->lockFiles(), $this->before));
        $this->assertCount(1, $ours, 'A download leaves one of the install\'s files behind.');

        folderfolio_uninstall_lock_files();

        $this->assertFileDoesNotExist($ours[0]);
        $this->assertFileExists($theirs, 'Another install\'s file is not ours to remove.');
        unlink($theirs);
    }

    /** @return array{0: int, 1: int} */
    private function authorWithAFolder(): array
    {
        $user = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($user);

        $name = 'folderfolio-slots-' . wp_generate_password(6, false) . '.jpg';
        $path = wp_upload_dir()['basedir'] . '/' . $name;
        file_put_contents($path, str_repeat('x', 2048));
        $this->files[] = $path;

        $file = self::factory()->attachment->create_object([
            'file' => $path,
            'post_mime_type' => 'image/jpeg',
            'post_title' => $name,
            'post_author' => $user,
        ]);
        update_post_meta($file, '_wp_attached_file', $name);

        $service = new FolderService();
        $made = $service->create(['name' => 'Slots ' . wp_generate_password(4, false)]);
        $this->assertNotWPError($made);
        $this->assertNotWPError($service->assignAttachments($made->id, [$file]));

        return [$user, $made->id];
    }
}
