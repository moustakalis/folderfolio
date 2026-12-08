<?php
/**
 * Test sites only: fill the site with names nobody should ever have.
 *
 * hostile.spec.ts (security audit, phase 3) visits every screen that prints a
 * folder's name, a smart folder's, a file's title or a person's, and asserts
 * that none of it is ever markup or script. For that the names have to be in
 * the database **as an attacker would want them, not as the plugin would
 * store them** — `sanitize_text_field()` takes the tags out of anything typed
 * in, so the dangerous names can only arrive past it: from another plugin's
 * rows, a restored backup, an importer that forgot. This writes them
 * straight into the tables.
 *
 *   POST   /wp-json/folderfolio-e2e/v1/hostile   writes them; answers the ids
 *   DELETE /wp-json/folderfolio-e2e/v1/hostile   takes them out again
 *
 * It also offers one more import source, through the plugin's own
 * `folderfolio_import_sources` filter, whose folders carry the same names —
 * the way a rival plugin's table would.
 *
 * Administrators only, and it changes no one's identity: it is data, not a
 * way in. Copied into mu-plugins by tests/e2e/rig/setup.sh and written there
 * by global-setup.ts's Blueprint. Never shipped: tests/ is outside the ZIP,
 * and bin/build-zip.sh refuses a ZIP that holds this file's name.
 */

/**
 * The vocabulary. Each name that could run says so by calling `__ffx(id)`,
 * which the spec defines before any page script runs.
 *
 * `typed` names survive `sanitize_text_field()` unchanged, so anybody who can
 * name a folder can store them. The rest need the database.
 *
 * @return array<string, array{0: string, 1: bool}> id => [name, typed]
 */
function folderfolio_e2e_hostile_names(): array
{
    return [
        'img' => ['<img src=x onerror="__ffx(\'img\')">', false],
        'svg' => ['"><svg onload="__ffx(\'svg\')">', false],
        'script' => ['</script><script>__ffx(\'script\')</script>', false],
        'comment' => ['<!--<script>__ffx(\'comment\')</script>-->', false],
        'break' => ['</title></textarea></option></select><img src=x onerror="__ffx(\'break\')">', false],
        'wptmpl' => ['<# __ffx(\'wptmpl\') #>{{{ __ffx(\'wptmpl3\') }}}', false],
        'dq' => ['dq" onmouseover="__ffx(\'dq\')" autofocus onfocus="__ffx(\'dqf\')" x="', true],
        'sq' => ['sq\' onmouseover=\'__ffx("sq")\' autofocus onfocus=\'__ffx("sqf")\' x=\'', true],
        'entity' => ['&lt;img src=x onerror=__ffx(&#39;entity&#39;)&gt;', true],
        'entity2' => ['&amp;lt;img src=x onerror=__ffx(&amp;#39;entity2&amp;#39;)&amp;gt;', true],
        'format' => ['format %s %1$s %d %2$s 100% % $& $\' $`', true],
        'href' => ['javascript:__ffx(\'href\')', true],
        'tmpl' => ['{{ __ffx(\'tmpl\') }} ${__ffx(\'lit\')} #{__ffx(\'hash\')}', true],
        'js' => ['js\';__ffx(\'js1\');// \\";__ffx(\'js2\');//', true],
        // Typed in, this one loses its override (security audit, P1).
        'rtl' => ["rtl \u{202E}gnp.exe", false],
        'long' => [str_repeat('W', 191), true],
    ];
}

add_filter('folderfolio_import_sources', static function ($sources) {
    if (!get_option('folderfolio_e2e_hostile') || !class_exists('FolderFolio\\Modules\\Import\\Source')) {
        return $sources;
    }

    $source = new class () extends FolderFolio\Modules\Import\Source {
        public function __construct()
        {
            // The label is a rival's too, and is printed on the first step.
            parent::__construct('hostile', 'Hostile <img src=x onerror="__ffx(\'label\')">', 'hostile/hostile.php');
        }

        public function hasData(): bool
        {
            return true;
        }

        public function folderCount(): int
        {
            return count(folderfolio_e2e_hostile_names());
        }

        public function assignmentCount(): int
        {
            return 0;
        }

        public function folders(): array
        {
            $folders = [];
            $id = 0;

            foreach (folderfolio_e2e_hostile_names() as [$name]) {
                $id++;
                // Each inside the one before every third, so paths are printed too.
                $folders[] = new FolderFolio\Modules\Import\SourceFolder($id, 0 === $id % 3 ? $id - 1 : null, $name, $id);
            }

            return $folders;
        }

        public function attachmentIdsFor(int $sourceFolderId): array
        {
            return [];
        }
    };

    $sources[] = $source;

    return $sources;
});

add_action('rest_api_init', static function (): void {
    $admin = static fn (): bool => current_user_can('manage_options');

    register_rest_route('folderfolio-e2e/v1', '/hostile', [
        [
            'methods' => 'POST',
            'permission_callback' => $admin,
            'callback' => static function (): array {
                global $wpdb;

                folderfolio_e2e_hostile_clear();

                $table = $wpdb->prefix . 'folderfolio_folders';
                $now = current_time('mysql', true);
                $made = ['attachment' => [], 'post' => []];
                $names = folderfolio_e2e_hostile_names();

                foreach (array_keys($made) as $type) {
                    $wpdb->insert($table, ['parent_id' => null, 'path' => '', 'depth' => 0, 'object_type' => $type, 'name' => 'Hostile', 'sort_order' => 9000, 'created_at' => $now, 'updated_at' => $now]);
                    $parent = (int) $wpdb->insert_id;
                    $wpdb->update($table, ['path' => "/{$parent}/"], ['id' => $parent]);
                    $made[$type]['parent'] = $parent;
                    $order = 0;

                    foreach ($names as $id => [$name]) {
                        // Colour, icon and slug are stored by name from closed
                        // lists; here they hold what no list has.
                        $wpdb->insert($table, [
                            'parent_id' => $parent,
                            'path' => '',
                            'depth' => 1,
                            'object_type' => $type,
                            'name' => $name,
                            'slug' => mb_substr($name, 0, 191),
                            'color' => 'img' === $id ? '"><img/src=x/o' : ('dq' === $id ? 'red" onload="x' : null),
                            'icon' => 'img' === $id ? mb_substr($name, 0, 50) : null,
                            'sort_order' => $order++,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $folder = (int) $wpdb->insert_id;
                        $wpdb->update($table, ['path' => "/{$parent}/{$folder}/"], ['id' => $folder]);
                        $made[$type][$id] = $folder;
                    }
                }

                // Two files, each in every hostile media folder, wearing the
                // names as title, caption, description and alternative text.
                $files = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 2, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC']);
                $kept = [];
                $pairs = ['img' => 'dq', 'svg' => 'entity'];
                $i = 0;

                foreach ($files as $file) {
                    $post = get_post($file);
                    $kept[$file] = [
                        'post_title' => $post->post_title,
                        'post_excerpt' => $post->post_excerpt,
                        'post_content' => $post->post_content,
                        'alt' => get_post_meta($file, '_wp_attachment_image_alt', true),
                    ];
                    $raw = array_keys($pairs)[$i];
                    $typed = $pairs[$raw];
                    $i++;

                    $wpdb->update($wpdb->posts, [
                        'post_title' => $names[$raw][0],
                        'post_excerpt' => $names[$typed][0] . ' ' . $names['script'][0],
                        'post_content' => $names['break'][0],
                    ], ['ID' => $file]);
                    update_post_meta($file, '_wp_attachment_image_alt', wp_slash($names[$typed][0] . $names[$raw][0]));
                    clean_post_cache($file);

                    foreach ($made['attachment'] as $folder) {
                        $wpdb->replace($wpdb->prefix . 'folderfolio_attachment_folders', ['folder_id' => $folder, 'attachment_id' => $file, 'sort_order' => 0, 'assigned_at' => $now]);
                    }
                }

                // A post, filed in every hostile post folder.
                $post = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Hostile post']);
                $wpdb->update($wpdb->posts, ['post_title' => $names['img'][0] . $names['dq'][0]], ['ID' => $post]);
                clean_post_cache($post);

                foreach ($made['post'] as $folder) {
                    $wpdb->replace($wpdb->prefix . 'folderfolio_attachment_folders', ['folder_id' => $folder, 'attachment_id' => $post, 'sort_order' => 0, 'assigned_at' => $now]);
                }

                // Smart folders: made the plugin's way, then renamed past it.
                $smart = [];

                if (class_exists('FolderFolio\\Domain\\SmartFolders')) {
                    $store = new FolderFolio\Domain\SmartFolders();

                    foreach (['img', 'dq', 'entity'] as $id) {
                        $created = $store->create("hostile {$id}", 'attachment', [['field' => 'type', 'op' => 'is', 'value' => 'image']]);

                        if (is_array($created)) {
                            $smart[$id] = (int) $created['id'];
                        }
                    }

                    $stored = get_option(FolderFolio\Domain\SmartFolders::OPTION, []);

                    foreach ($stored['items'] as &$item) {
                        $id = array_search((int) $item['id'], $smart, true);

                        if (false !== $id) {
                            $item['name'] = $names[$id][0];
                        }
                    }

                    unset($item);
                    update_option(FolderFolio\Domain\SmartFolders::OPTION, $stored, true);
                }

                // Somebody whose name is one: authors are listed by name.
                $person = wp_insert_user(['user_login' => 'ff_hostile', 'user_pass' => wp_generate_password(32), 'role' => 'author', 'user_email' => 'ff_hostile@example.test']);

                if (!is_wp_error($person)) {
                    $wpdb->update($wpdb->users, ['display_name' => $names['img'][0] . $names['dq'][0]], ['ID' => $person]);
                    clean_user_cache($person);
                }

                update_option('folderfolio_e2e_hostile', ['folders' => $made, 'files' => $kept, 'post' => $post, 'smart' => $smart, 'person' => is_wp_error($person) ? 0 : $person], false);
                wp_cache_set_last_changed('folderfolio');
                wp_cache_flush();

                return ['folders' => $made, 'files' => array_keys($kept), 'post' => $post, 'smart' => $smart, 'names' => array_map(static fn (array $n): string => $n[0], $names), 'typed' => array_keys(array_filter($names, static fn (array $n): bool => $n[1]))];
            },
        ],
        [
            'methods' => 'DELETE',
            'permission_callback' => $admin,
            'callback' => static function (): array {
                folderfolio_e2e_hostile_clear();

                return ['cleared' => true];
            },
        ],
    ]);
});

function folderfolio_e2e_hostile_clear(): void
{
    global $wpdb;

    $state = get_option('folderfolio_e2e_hostile');

    if (!is_array($state)) {
        return;
    }

    $ids = [];

    foreach ((array) ($state['folders'] ?? []) as $made) {
        $ids = array_merge($ids, array_map('intval', array_values((array) $made)));
    }

    foreach ($ids as $id) {
        $wpdb->delete($wpdb->prefix . 'folderfolio_attachment_folders', ['folder_id' => $id]);
        $wpdb->delete($wpdb->prefix . 'folderfolio_folder_meta', ['folder_id' => $id]);
        $wpdb->delete($wpdb->prefix . 'folderfolio_folders', ['id' => $id]);
    }

    foreach ((array) ($state['files'] ?? []) as $file => $was) {
        $wpdb->update($wpdb->posts, ['post_title' => $was['post_title'], 'post_excerpt' => $was['post_excerpt'], 'post_content' => $was['post_content']], ['ID' => (int) $file]);
        update_post_meta((int) $file, '_wp_attachment_image_alt', wp_slash((string) $was['alt']));
        clean_post_cache((int) $file);
    }

    if (!empty($state['post'])) {
        wp_delete_post((int) $state['post'], true);
    }

    if (class_exists('FolderFolio\\Domain\\SmartFolders')) {
        $stored = get_option(FolderFolio\Domain\SmartFolders::OPTION, []);

        if (is_array($stored) && is_array($stored['items'] ?? null)) {
            $gone = array_map('intval', array_values((array) ($state['smart'] ?? [])));
            $stored['items'] = array_values(array_filter($stored['items'], static fn ($item): bool => !in_array((int) ($item['id'] ?? 0), $gone, true)));
            update_option(FolderFolio\Domain\SmartFolders::OPTION, $stored, true);
        }
    }

    if (!empty($state['person'])) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user((int) $state['person']);
    }

    delete_option('folderfolio_e2e_hostile');
    wp_cache_set_last_changed('folderfolio');
    wp_cache_flush();
}
