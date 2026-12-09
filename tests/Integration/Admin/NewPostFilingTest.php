<?php

namespace FolderFolio\Tests\Integration\Admin;

use FolderFolio\Admin\MediaLibraryFilter;
use FolderFolio\Admin\PostFolders;
use FolderFolio\Admin\Rail;
use FolderFolio\Database\Schema;
use FolderFolio\Domain\Folder;
use FolderFolio\Domain\FolderService;
use FolderFolio\Plugin;
use FolderFolio\Support\Settings;
use WP_UnitTestCase;

/**
 * Add New from inside a folder — security audit, G1.
 *
 * `post-new.php?folderfolio_folder=N` files the post that screen makes in
 * folder N. Opening it is a GET, so a link on another site could make a
 * signed-in person's browser file their new draft wherever the link said.
 * The rail's link now carries a nonce of its own and the filing asks for it.
 *
 * Each case goes the way WordPress goes: `$pagenow` is the screen, the
 * address is `$_GET`, and `get_default_post_to_edit()` makes the auto-draft.
 */
class NewPostFilingTest extends WP_UnitTestCase
{
    private FolderService $service;

    private int $author;

    public function setUp(): void
    {
        parent::setUp();
        require_once ABSPATH . 'wp-admin/includes/post.php';

        (new Schema())->migrate();
        update_option('folderfolio_db_version', Plugin::DB_VERSION);
        delete_option(Settings::OPTION);
        $this->service = new FolderService();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");

        remove_all_actions('wp_insert_post');
        (new PostFolders())->register();

        $this->author = self::factory()->user->create(['role' => 'author']);
    }

    public function tearDown(): void
    {
        unset($GLOBALS['pagenow'], $_GET[MediaLibraryFilter::QUERY_VAR], $_GET[PostFolders::NONCE_VAR]);
        parent::tearDown();
    }

    private function folder(string $name, string $type = 'post'): Folder
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $folder = $this->service->create(['name' => $name, 'object_type' => $type]);
        $this->assertInstanceOf(Folder::class, $folder);

        return $folder;
    }

    /**
     * Open Add New as WordPress does, and say where the new post was filed.
     *
     * @return list<int> the folders the auto-draft is in
     */
    private function addNew(int $user, string $type, int $folder, ?string $nonce): array
    {
        wp_set_current_user($user);
        $GLOBALS['pagenow'] = 'post-new.php';
        $_GET[MediaLibraryFilter::QUERY_VAR] = (string) $folder;

        if (null === $nonce) {
            unset($_GET[PostFolders::NONCE_VAR]);
        } else {
            $_GET[PostFolders::NONCE_VAR] = $nonce;
        }

        $post = get_default_post_to_edit($type, true);
        $this->assertSame('auto-draft', $post->post_status);

        return array_map(
            static fn (Folder $folder): int => $folder->id,
            $this->service->foldersOf((int) $post->ID)
        );
    }

    private function nonce(int $user, string $type): string
    {
        wp_set_current_user($user);
        $nonce = PostFolders::nonceFor($type);
        $this->assertIsString($nonce);

        return $nonce;
    }

    /** @test */
    public function the_rails_own_link_files_the_new_post(): void
    {
        $folder = $this->folder('News');

        $this->assertSame([$folder->id], $this->addNew($this->author, 'post', $folder->id, $this->nonce($this->author, 'post')));
    }

    /** @test */
    public function a_link_with_the_folder_and_no_nonce_files_nothing(): void
    {
        $folder = $this->folder('News');

        $this->assertSame([], $this->addNew($this->author, 'post', $folder->id, null));
        $this->assertSame([], $this->addNew($this->author, 'post', $folder->id, ''));
        $this->assertSame([], $this->addNew($this->author, 'post', $folder->id, 'not-a-nonce'));
    }

    /** @test */
    public function somebody_elses_nonce_files_nothing(): void
    {
        $folder = $this->folder('News');
        $other = self::factory()->user->create(['role' => 'author']);

        $this->assertSame([], $this->addNew($this->author, 'post', $folder->id, $this->nonce($other, 'post')));
    }

    /** @test */
    public function a_nonce_made_for_another_type_files_nothing(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        $folder = $this->folder('News');

        $this->assertSame([], $this->addNew($admin, 'post', $folder->id, $this->nonce($admin, 'page')));
        $this->assertSame([$folder->id], $this->addNew($admin, 'post', $folder->id, $this->nonce($admin, 'post')));
    }

    /** @test */
    public function the_rest_nonce_is_not_this_nonce(): void
    {
        $folder = $this->folder('News');
        wp_set_current_user($this->author);

        $this->assertSame([], $this->addNew($this->author, 'post', $folder->id, wp_create_nonce('wp_rest')));
    }

    /** @test */
    public function the_nonce_does_not_widen_what_the_link_may_do(): void
    {
        // The checks that were there before it still decide: a folder of
        // another type, and a type this person cannot make.
        $pages = $this->folder('Landing', 'page');
        $media = $this->folder('Brand', 'attachment');

        $this->assertSame([], $this->addNew($this->author, 'post', $pages->id, $this->nonce($this->author, 'post')));
        $this->assertSame([], $this->addNew($this->author, 'post', $media->id, $this->nonce($this->author, 'post')));
        $this->assertSame([], $this->addNew($this->author, 'post', 999999, $this->nonce($this->author, 'post')));
    }

    /** @test */
    public function the_list_screen_is_handed_the_nonce_only_where_it_has_a_use(): void
    {
        wp_set_current_user($this->author);
        $config = Rail::typeConfig('post');
        $this->assertIsString($config['newPostNonce']);
        $this->assertNotFalse(wp_verify_nonce($config['newPostNonce'], PostFolders::nonceAction('post')));
        $this->assertFalse(wp_verify_nonce($config['newPostNonce'], 'wp_rest'));

        // Media's Add New uploads; there is no link to make.
        $this->assertNull(Rail::typeConfig('attachment')['newPostNonce']);

        // And nobody who cannot file is handed one.
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertNull(Rail::typeConfig('post')['newPostNonce']);
        $this->assertNull(PostFolders::nonceFor('post'));
    }
}
