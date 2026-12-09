<?php

declare(strict_types=1);

namespace FolderFolio\Admin;

if (!defined('ABSPATH')) {
    exit;
}

use FolderFolio\Domain\FolderService;
use FolderFolio\Support\Capabilities;
use FolderFolio\Support\ClientConfig;
use FolderFolio\Support\Plurals;
use FolderFolio\Support\PostTypes;

/**
 * Filing a post from the editor — tier 3 item 12, Nick's 12d.
 *
 * Two halves:
 *
 * - **The Folders panel** in the block editor's document sidebar
 *   (assets/src/apps/post-folders.tsx), for a type with folders and a person
 *   who can reach them. Its config is its own global, `folderFolioPost`: the
 *   same page loads the media picker's bundle, whose `folderFolio` is media's.
 * - **Add New from inside a folder.** The rail on a post list adds the folder
 *   being viewed to the *Add New* link (`folderfolio_folder`), and the post
 *   that screen creates — the auto-draft `post-new.php` inserts before the
 *   editor opens — is filed there. The panel then opens with that folder
 *   ticked, and it can be unticked like any other. FileBird does the same
 *   from the referrer; a parameter in the link says it without guessing.
 *   The link carries a nonce of its own beside the folder (`NONCE_VAR`), and
 *   the filing asks for it: opening that address is a GET, and a link on
 *   another site could otherwise file a signed-in person's new draft in a
 *   folder of its choosing (security audit, G1).
 */
final class PostFolders
{
    /**
     * The parameter the *Add New* link carries its nonce in. Its own name
     * and its own action: the REST nonce is never put in an address, where
     * core would read `?_method=POST&_wpnonce=…` as a write.
     */
    public const NONCE_VAR = 'folderfolio_nonce';

    public function __construct(
        private readonly FolderService $folders = new FolderService()
    ) {
    }

    public function register(): void
    {
        add_action('enqueue_block_editor_assets', [$this, 'enqueueAssets']);
        add_action('wp_insert_post', [$this, 'fileNewPost'], 10, 3);
    }

    /**
     * The nonce action for filing a new post of one type. Per type, so a
     * link made on the Pages list opens nothing on Posts.
     */
    public static function nonceAction(string $type): string
    {
        return 'folderfolio_new_post-' . $type;
    }

    /**
     * The nonce the rail writes into *Add New* on this type's list screen,
     * or null where there is nothing for it to open: media's Add New uploads,
     * and a person who cannot file has no link to make.
     */
    public static function nonceFor(string $type): ?string
    {
        if (PostTypes::MEDIA === $type || !Capabilities::can('assign', $type)) {
            return null;
        }

        return wp_create_nonce(self::nonceAction($type));
    }

    public function enqueueAssets(): void
    {
        $type = self::editorType();

        if (null === $type) {
            return;
        }

        $manifest = FOLDERFOLIO_PLUGIN_DIR . 'assets/build/apps/post-folders.asset.php';

        if (!file_exists($manifest)) {
            return;
        }

        /** @var array{dependencies: list<string>, version: string} $asset */
        $asset = require $manifest;

        wp_enqueue_script(
            'folderfolio-post-folders',
            FOLDERFOLIO_PLUGIN_URL . 'assets/build/apps/post-folders.js',
            array_merge(
                $asset['dependencies'],
                ['wp-api-fetch', 'wp-plugins', 'wp-editor', 'wp-data', 'wp-components']
            ),
            $asset['version'],
            ['in_footer' => true]
        );

        wp_add_inline_script(
            'folderfolio-post-folders',
            'window.folderFolioPost = ' . ClientConfig::encode($this->config($type)) . ';',
            'before'
        );

        // Four rules; not worth a stylesheet request.
        wp_register_style('folderfolio-post-folders', false, [], FOLDERFOLIO_VERSION);
        wp_enqueue_style('folderfolio-post-folders');
        wp_add_inline_style(
            'folderfolio-post-folders',
            '.folderfolio-post-folders__list{margin:0 0 8px;padding:0;list-style:none;max-height:260px;overflow:auto}'
            . '.folderfolio-post-folders__list li{margin:0 0 6px}'
            . '.folderfolio-post-folders__note{margin:0 0 10px;color:#757575}'
            . '.folderfolio-post-folders__manage{margin:0}'
        );
    }

    /**
     * The post type being edited, when it has folders this person can reach.
     */
    private static function editorType(): ?string
    {
        if (!function_exists('get_current_screen')) {
            return null;
        }

        $screen = get_current_screen();

        if (!$screen || 'post' !== $screen->base) {
            return null;
        }

        $type = (string) $screen->post_type;

        if ('' === $type || PostTypes::MEDIA === $type || !Capabilities::canUseFolders($type)) {
            return null;
        }

        return $type;
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $type): array
    {
        return [
            'objectType' => $type,
            'canAssign' => Capabilities::can('assign', $type),
            'manageUrl' => esc_url_raw(
                PostTypes::MEDIA === $type ? admin_url('upload.php') : add_query_arg('post_type', $type, admin_url('edit.php'))
            ),
            // Picks among a counted label's forms — see Support\Plurals.
            'pluralRule' => Plurals::rule(),
            'i18n' => [
                'panel' => __('Folders', 'folderfolio'),
                'inNoFolder' => __('Not in any folder.', 'folderfolio'),
                /* translators: %s: a number of folders. */
                'inOneFolder' => Plurals::forms(_n_noop('In %s folder.', 'In %s folders.', 'folderfolio')),
                'noFolders' => __('There are no folders here yet.', 'folderfolio'),
                'manage' => __('Make one on the list screen', 'folderfolio'),
                'manageAll' => __('Manage folders', 'folderfolio'),
                'loadFailed' => __('The folders could not be loaded.', 'folderfolio'),
                'saveFailed' => __('The folder could not be changed.', 'folderfolio'),
            ],
        ];
    }

    /**
     * File the post *Add New* just made into the folder its link named.
     *
     * Only the auto-draft `post-new.php` inserts, only on that screen, only
     * with the parameter present, only with the link's own nonce beside it,
     * and only through `assignAttachments()` — so the address has to be one
     * this person's own list screen made, the folder has to be this type's,
     * the person has to be allowed to file into it and to edit this post,
     * and a lock, a stale id or a missing nonce fails quietly rather than
     * stopping a new post from opening.
     *
     * @param int   $postId
     * @param mixed $post
     * @param bool  $update
     */
    public function fileNewPost($postId, $post, $update): void
    {
        global $pagenow;

        if ($update || 'post-new.php' !== $pagenow || !$post instanceof \WP_Post || 'auto-draft' !== $post->post_status) {
            return;
        }

        // Opening this screen is a GET, and anybody can write a link to it.
        // Without the nonce the rail put in *Add New*, the editor opens and
        // nothing is filed.
        $nonce = isset($_GET[self::NONCE_VAR]) ? sanitize_text_field(wp_unslash($_GET[self::NONCE_VAR])) : '';

        if (false === wp_verify_nonce($nonce, self::nonceAction($post->post_type))) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalizeFolderId() is the sanitiser, an int or null
        $raw = wp_unslash($_GET[MediaLibraryFilter::QUERY_VAR] ?? null);
        $folderId = MediaLibraryFilter::normalizeFolderId($raw);

        if (null === $folderId || $folderId <= 0) {
            return;
        }

        $folder = $this->folders->get($folderId);

        if (null === $folder || $folder->objectType !== $post->post_type || !Capabilities::can('assign', $post->post_type)) {
            return;
        }

        $this->folders->assignAttachments($folderId, [(int) $postId]);
    }
}
