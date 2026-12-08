<?php

namespace FolderFolio\Tests\Integration\Rest;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderExport;
use FolderFolio\Domain\FolderService;
use FolderFolio\Domain\SmartFolders;
use FolderFolio\Support\Capabilities;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Who may call what, on whose folders — every route, nine people, five kinds
 * of content (security audit, phase 2).
 *
 * ## Where the expectation comes from
 *
 * Not from the code under test. Three things are written down independently
 * of `Support\Capabilities` and of the controllers:
 *
 * - **what each route needs** is the *Ability* column of the REST table in
 *   `docs/api/README.md` — the public contract. `RouteDocsTest` already holds
 *   that table to the registered routes, both ways;
 * - **what each person has** is `PEOPLE` below: capabilities and roles, typed
 *   out, as WordPress gives them;
 * - **the rules** are `allowed()` below, a few lines restating the documented
 *   ones: a tree is reached through its content's own capability; an
 *   administrator, or somebody holding `folderfolio_manage_folders`, has
 *   every ability on a tree they reach; anybody else has what the roles
 *   matrix gives one of their roles; a role the matrix does not know has
 *   Assign and Download, the structural abilities only with
 *   `edit_others_posts`, and never Lock.
 *
 * ## What is observed
 *
 * The request is dispatched for real. "Denied" is the permission check's own
 * answer — 401 for a visitor, 403 `rest_forbidden` for somebody signed in.
 * Anything else means the handler was reached. A request the arguments'
 * validation stops (400) says nothing about permission, so every request
 * written here is valid, and the test fails on one that is not.
 *
 * ## A route added later
 *
 * has no request written for it in `REQUESTS`, and the test fails saying so.
 */
class AuthorisationMatrixTest extends WP_UnitTestCase
{
    private const BOOK = 'ff_matrix_book';
    private const UNKNOWN_ROLE = 'ff_matrix_stranger';

    /** The kinds of content: three with folders by default, one registered and switched off, one that does not exist. */
    private const TYPES = ['attachment', 'post', 'page', self::BOOK, 'nope'];

    /**
     * upload_files, edit_posts, edit_pages, edit_others_posts, manage_options,
     * folderfolio_manage_folders, and the roles the matrix is asked about
     * (`?` is a role it has never heard of).
     */
    private const PEOPLE = [
        'visitor' => [false, false, false, false, false, false, []],
        'subscriber' => [false, false, false, false, false, false, ['subscriber']],
        'contributor' => [false, true, false, false, false, false, ['contributor']],
        'author' => [true, true, false, false, false, false, ['author']],
        'editor' => [true, true, true, true, false, false, ['editor']],
        'administrator' => [true, true, true, true, true, false, ['administrator']],
        'stranger' => [true, true, false, false, false, false, ['?']],
        'two roles' => [true, true, false, false, false, false, ['contributor', '?']],
        'granted' => [true, true, false, false, false, true, ['author']],
    ];

    private const ALL = ['create', 'rename', 'delete', 'assign', 'lock', 'download'];

    /**
     * Three roles matrices: as it ships; every box ticked for every role —
     * where rule 1 is all that stands between a Subscriber and the tree; and
     * every box cleared, the administrator's too — where the pin is all that
     * keeps an administrator in.
     */
    private const MATRICES = [
        'as shipped' => [
            'administrator' => self::ALL,
            'editor' => ['create', 'rename', 'delete', 'assign', 'download'],
            'author' => ['create', 'assign', 'download'],
            'contributor' => ['assign'],
            'subscriber' => [],
        ],
        'every box ticked' => [
            'administrator' => self::ALL,
            'editor' => self::ALL,
            'author' => self::ALL,
            'contributor' => self::ALL,
            'subscriber' => self::ALL,
        ],
        'every box cleared' => [
            'administrator' => [],
            'editor' => [],
            'author' => [],
            'contributor' => [],
            'subscriber' => [],
        ],
    ];

    /** @var array<string, list<string>> the matrix the site has saved, for this run */
    private array $matrix = self::MATRICES['as shipped'];

    /** The Ability column's wordings, and what each asks of the person. */
    private const NEEDS = [
        'use' => ['use'],
        'create' => ['create'],
        'rename' => ['rename'],
        'rename (Organise)' => ['rename'],
        'delete (+ assign with reassign_to)' => ['delete'],
        'create + rename (+ assign with files)' => ['create', 'rename'],
        'lock' => ['lock'],
        'download' => ['download'],
        'assign, and edit_post per item' => ['assign'],
        "use, for the item's type" => ['use'],
        'manage_options' => ['manage_options'],
    ];

    /**
     * Where the behaviour is known to differ from the contract and the
     * finding is with Nick: "METHOD /route" => [finding, [person => [types]]].
     * A cell listed here must still differ — when the finding is fixed the
     * entry has to go, and the test says so.
     *
     * @var array<string, array{0: string, 1: array<string, list<string>>}>
     */
    private const PENDING = [
        // A1: the rail's preferences ask for the media library's capability,
        // so somebody who reaches only the Posts tree is refused their own.
        'GET /preferences' => ['A1', ['contributor' => ['attachment']]],
        'POST /preferences' => ['A1', ['contributor' => ['attachment']]],
    ];

    /** @var array<string, int> */
    private array $users = [];

    /** @var array<string, array{type: string, a: int, b: int, c: int, items: list<int>, smart: int}> */
    private array $fixtures = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $snapshot = [];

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

        register_post_type(self::BOOK, ['public' => true, 'show_ui' => true, 'show_in_rest' => true]);
        add_role(self::UNKNOWN_ROLE, 'Stranger', ['read' => true, 'upload_files' => true, 'edit_posts' => true]);

        $make = fn (string $role): int => self::factory()->user->create(['role' => $role]);

        $this->users = [
            'visitor' => 0,
            'subscriber' => $make('subscriber'),
            'contributor' => $make('contributor'),
            'author' => $make('author'),
            'editor' => $make('editor'),
            'administrator' => $make('administrator'),
            'stranger' => $make(self::UNKNOWN_ROLE),
            'two roles' => $make('contributor'),
            'granted' => $make('author'),
        ];

        (new \WP_User($this->users['two roles']))->add_role(self::UNKNOWN_ROLE);
        (new \WP_User($this->users['granted']))->add_cap(Capabilities::MANAGE);

        wp_set_current_user($this->users['administrator']);

        foreach (self::TYPES as $type) {
            $this->fixtures[$type] = $this->fixture($type);
        }

        $this->snapshot = $this->tables();
    }

    public function tearDown(): void
    {
        unregister_post_type(self::BOOK);
        remove_role(self::UNKNOWN_ROLE);
        delete_option('folderfolio_import_file');
        delete_option('folderfolio_import_run');
        delete_option('folderfolio_import_stop');

        parent::tearDown();
    }

    // ----------------------------------------------------------- the fixture

    /**
     * Two top-level folders (`a`, `c`), one inside `a` (`b`), two items of
     * the type with the first filed in `a`, and for media a smart folder.
     *
     * @return array{type: string, a: int, b: int, c: int, items: list<int>, smart: int}
     */
    private function fixture(string $type): array
    {
        global $wpdb;

        $service = new FolderService();
        $real = in_array($type, ['attachment', 'post', 'page'], true);
        $made = $real ? $type : 'attachment';

        $ids = [];

        foreach (['a' => null, 'b' => 'a', 'c' => null] as $key => $parent) {
            $folder = $service->create([
                'name' => "{$type} {$key}",
                'parent_id' => null === $parent ? null : $ids[$parent],
                'object_type' => $made,
            ]);
            $this->assertNotInstanceOf(\WP_Error::class, $folder);
            $ids[$key] = $folder->id;
        }

        $items = [];

        if ('attachment' === $type) {
            $items = [
                self::factory()->attachment->create(['post_mime_type' => 'image/png']),
                self::factory()->attachment->create(['post_mime_type' => 'image/png']),
            ];
        } elseif ('nope' !== $type) {
            $items = [
                self::factory()->post->create(['post_type' => $type, 'post_status' => 'publish']),
                self::factory()->post->create(['post_type' => $type, 'post_status' => 'publish']),
            ];
        }

        if ($real) {
            $this->assertNotInstanceOf(\WP_Error::class, $service->assignAttachments($ids['a'], [$items[0]]));
        } else {
            // A tree of a kind that has no folders: rows left from when it
            // had, or written by something else.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}folderfolio_folders SET object_type = %s WHERE id IN (%d, %d, %d)",
                $type,
                $ids['a'],
                $ids['b'],
                $ids['c']
            ));
        }

        $smart = 0;

        if ('attachment' === $type) {
            $created = (new SmartFolders())->create('Images', 'attachment', [['field' => 'type', 'op' => 'is', 'value' => 'image']]);
            $this->assertIsArray($created);
            $smart = (int) $created['id'];
        }

        return ['type' => $type, 'a' => $ids['a'], 'b' => $ids['b'], 'c' => $ids['c'], 'items' => $items, 'smart' => $smart];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function tables(): array
    {
        global $wpdb;

        $rows = [];

        foreach (['folderfolio_folders', 'folderfolio_attachment_folders', 'folderfolio_folder_meta'] as $table) {
            $rows[$table] = (array) $wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$table} ORDER BY 1, 2", ARRAY_A);
        }

        $rows['smart'] = [['value' => get_option(SmartFolders::OPTION, [])]];

        return $rows;
    }

    /** Put the fixture back as it was — after a request that was let through and could have changed it. */
    private function restore(): void
    {
        global $wpdb;

        foreach (['folderfolio_attachment_folders', 'folderfolio_folder_meta', 'folderfolio_folders'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");

            foreach ($this->snapshot[$table] as $row) {
                $wpdb->insert($wpdb->prefix . $table, $row);
            }
        }

        update_option(SmartFolders::OPTION, $this->snapshot['smart'][0]['value'], true);
        delete_option('folderfolio_import_file');
        delete_option('folderfolio_import_run');
        delete_option('folderfolio_import_stop');
        $this->saveMatrix();
        wp_cache_flush();
    }

    /**
     * The site's saved settings hold this run's matrix, and the list of
     * abilities it was saved knowing — which is what a save writes. Without
     * that list a matrix reads as one saved before Download existed, and
     * Download is filled in from its default: Authors and Editors kept it
     * with every box cleared, the first time this ran.
     */
    private function saveMatrix(): void
    {
        update_option('folderfolio_settings', ['roles' => $this->matrix, 'abilities' => self::ALL]);
    }

    // -------------------------------------------------------------- the rules

    /**
     * May this person do this, to this kind of content? The documented
     * rules, restated — see the class comment.
     */
    private function allowed(string $person, string $need, string $type): bool
    {
        [$upload, $posts, $pages, $others, $admin, $granted, $roles] = self::PEOPLE[$person];

        if ('manage_options' === $need) {
            return $admin;
        }

        $reaches = match ($type) {
            'attachment' => $upload,
            'post' => $posts,
            'page' => $pages,
            default => false, // switched off, or not a kind of content at all
        };

        if (!$reaches) {
            return false;
        }

        if ('use' === $need) {
            return true;
        }

        if ('download' === $need && 'attachment' !== $type) {
            return false;
        }

        if ($admin || $granted) {
            return true;
        }

        foreach ($roles as $role) {
            if (isset($this->matrix[$role])) {
                if (in_array($need, $this->matrix[$role], true)) {
                    return true;
                }

                continue;
            }

            // A role the matrix has never heard of.
            if (in_array($need, ['assign', 'download'], true) || ('lock' !== $need && $others)) {
                return true;
            }
        }

        return false;
    }

    // ----------------------------------------------------------- the requests

    /**
     * One valid request per route, about the given fixture. `typeless` routes
     * name no folder and no kind of content.
     *
     * @return array<string, array{0: callable(array): array{path: string, params?: array<string, mixed>}, 1?: bool}>
     */
    private static function requests(): array
    {
        $image = [['field' => 'type', 'op' => 'is', 'value' => 'image']];
        $smart = static fn (array $f): string => '/smart/' . ($f['smart'] ?: 999999);

        $document = [
            'folderfolio' => FolderExport::FORMAT,
            'site' => 'https://elsewhere.example',
            'folders' => [['id' => 1, 'parent_id' => null, 'name' => 'From a file', 'sort_order' => 0]],
            'assignments' => [],
        ];

        return [
            'GET /folders' => [static fn (array $f): array => ['path' => '/folders', 'params' => ['object_type' => $f['type']]]],
            'POST /folders' => [static fn (array $f): array => ['path' => '/folders', 'params' => ['name' => 'Made', 'object_type' => $f['type']]]],
            'GET /folders/{id}' => [static fn (array $f): array => ['path' => "/folders/{$f['a']}"]],
            'PATCH /folders/{id}' => [static fn (array $f): array => ['path' => "/folders/{$f['a']}", 'params' => ['name' => 'Renamed']]],
            'DELETE /folders/{id}' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}", 'params' => ['children' => 'reparent']]],
            'POST /folders/{id}/move' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}/move", 'params' => ['parent_id' => $f['a']]]],
            'POST /folders/reorder' => [static fn (array $f): array => ['path' => '/folders/reorder', 'params' => ['ids' => [$f['c'], $f['a']]]]],
            'POST /folders/{id}/duplicate' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}/duplicate"]],
            'POST /folders/{id}/sort' => [static fn (array $f): array => ['path' => "/folders/{$f['a']}/sort", 'params' => ['scope' => 'files', 'order' => 'newest']]],
            'POST /folders/{id}/files/order' => [static fn (array $f): array => ['path' => "/folders/{$f['a']}/files/order", 'params' => ['ids' => array_slice($f['items'] ?: [999999], 0, 1), 'place' => 'start']]],
            'POST /folders/{id}/lock' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}/lock", 'params' => ['locked' => true]]],
            'POST /folders/{id}/pin' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}/pin", 'params' => ['pinned' => true]]],
            'POST /folders/{id}/kind' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}/kind", 'params' => ['kind' => 'gallery']]],
            'POST /folders/{id}/star' => [static fn (array $f): array => ['path' => "/folders/{$f['c']}/star", 'params' => ['starred' => true]]],
            'GET /folders/{id}/zip' => [static fn (array $f): array => ['path' => "/folders/{$f['a']}/zip"]],
            'POST /folders/bulk/plan' => [static fn (array $f): array => ['path' => '/folders/bulk/plan', 'params' => ['text' => "One\nOne/Two", 'object_type' => $f['type']]]],
            'POST /folders/bulk' => [static fn (array $f): array => ['path' => '/folders/bulk', 'params' => ['text' => "One\nOne/Two", 'object_type' => $f['type']]]],
            'GET /folders/{id}/ancestors' => [static fn (array $f): array => ['path' => "/folders/{$f['b']}/ancestors"]],
            'GET /folders/{id}/attachments' => [static fn (array $f): array => ['path' => "/folders/{$f['a']}/attachments"]],
            'GET /counts' => [static fn (array $f): array => ['path' => '/counts', 'params' => ['object_type' => $f['type']]]],

            'POST /assignments' => [static fn (array $f): array => ['path' => '/assignments', 'params' => ['attachment_ids' => array_slice($f['items'] ?: [999999], -1), 'folder_id' => $f['c'], 'mode' => 'add']]],
            'DELETE /assignments' => [static fn (array $f): array => ['path' => '/assignments', 'params' => ['attachment_ids' => array_slice($f['items'] ?: [999999], 0, 1), 'folder_id' => $f['a']]]],
            'POST /assignments/move' => [static fn (array $f): array => ['path' => '/assignments/move', 'params' => ['attachment_ids' => array_slice($f['items'] ?: [999999], 0, 1), 'source_folder_id' => $f['a'], 'folder_id' => $f['c']]]],
            'GET /attachments/{id}/folders' => [static fn (array $f): array => ['path' => '/attachments/' . ($f['items'][0] ?? 999999) . '/folders']],

            'GET /smart' => [static fn (array $f): array => ['path' => '/smart', 'params' => ['object_type' => $f['type']]]],
            'POST /smart' => [static fn (array $f): array => ['path' => '/smart', 'params' => ['name' => 'Made', 'rules' => $image, 'object_type' => $f['type']]]],
            'PATCH /smart/{id}' => [static fn (array $f): array => ['path' => $smart($f), 'params' => ['name' => 'Renamed', 'object_type' => $f['type']]]],
            'DELETE /smart/{id}' => [static fn (array $f): array => ['path' => $smart($f), 'params' => ['object_type' => $f['type']]]],
            'POST /smart/preview' => [static fn (array $f): array => ['path' => '/smart/preview', 'params' => ['rules' => $image, 'object_type' => $f['type']]]],

            'GET /export' => [static fn (): array => ['path' => '/export'], true],
            'POST /import/file' => [static fn (): array => ['path' => '/import/file', 'params' => ['document' => $document]], true],
            'DELETE /import/file' => [static fn (): array => ['path' => '/import/file'], true],
            'GET /import/sources' => [static fn (): array => ['path' => '/import/sources'], true],
            'GET /import/{source}/plan' => [static fn (): array => ['path' => '/import/filebird/plan'], true],
            'POST /import/{source}/start' => [static fn (): array => ['path' => '/import/filebird/start'], true],
            'POST /import/run' => [static fn (): array => ['path' => '/import/run'], true],
            'POST /import/stop' => [static fn (): array => ['path' => '/import/stop'], true],
            'POST /import/undo' => [static fn (): array => ['path' => '/import/undo'], true],

            'GET /settings' => [static fn (): array => ['path' => '/settings'], true],
            'POST /settings' => [static fn (): array => ['path' => '/settings', 'params' => ['undo_window' => 8]], true],
            'POST /repair' => [static fn (): array => ['path' => '/repair', 'params' => ['tool' => 'rebuild-paths']], true],
            'GET /preferences' => [static fn (): array => ['path' => '/preferences'], true],
            'POST /preferences' => [static fn (): array => ['path' => '/preferences', 'params' => ['rail' => ['open' => true]]], true],
            'GET /health' => [static fn (): array => ['path' => '/health'], true],
        ];
    }

    /** @return array<string, string> "METHOD /route" => the Ability cell, plain */
    private static function documented(): array
    {
        $docs = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/api/README.md');
        preg_match_all('/^\| `(GET|POST|PATCH|PUT|DELETE)` \| `([^`?\s]+)[^|]*(?:\\\\\|[^|]*)*\| ([^|]+) \|$/m', $docs, $rows, PREG_SET_ORDER);

        $abilities = [];

        foreach ($rows as $row) {
            $abilities[$row[1] . ' ' . $row[2]] = trim(str_replace('`', '', $row[3]));
        }

        return $abilities;
    }

    private static function spelled(string $route): string
    {
        $route = (string) preg_replace('#^/folderfolio/v1#', '', $route);

        return (string) preg_replace('/\(\?P<(\w+)>[^)]*\)/', '{$1}', $route);
    }

    /**
     * Every handler the plugin registers: its methods, and the one of them
     * the page documents and a request is written for.
     *
     * @return list<array{path: string, methods: list<string>, key: string, args: array<string, mixed>}>
     */
    private function handlers(): array
    {
        $documented = self::documented();
        $requests = self::requests();
        $handlers = [];
        $seen = [];

        foreach (rest_get_server()->get_routes('folderfolio/v1') as $route => $registered) {
            $path = self::spelled($route);

            if ('' === $path || '/' === $path) {
                continue;
            }

            foreach ($registered as $handler) {
                $methods = array_keys(array_filter((array) $handler['methods']));
                $named = array_values(array_filter(
                    $methods,
                    static fn (string $m): bool => isset($documented["{$m} {$path}"])
                ));

                $this->assertNotSame([], $named, implode('|', $methods) . " {$path} is not in the REST table of docs/api/README.md");

                $key = "{$named[0]} {$path}";
                $this->assertArrayHasKey($key, $requests, "no request is written for {$key} in " . self::class . '::requests()');
                $this->assertArrayHasKey($documented[$key], self::NEEDS, "{$key}: the Ability \"{$documented[$key]}\" is a wording this test has not been told the meaning of");

                if (isset($seen[$key . implode('', $methods)])) {
                    continue; // rest_get_server() can register a route twice
                }

                $seen[$key . implode('', $methods)] = true;
                $handlers[] = ['path' => $path, 'methods' => $methods, 'key' => $key, 'args' => (array) ($handler['args'] ?? [])];
            }
        }

        return $handlers;
    }

    /**
     * @param array{path: string, params?: array<string, mixed>} $written
     * @return array{0: string, 1: int, 2: string} denied|allowed|invalid, status, code
     */
    private function send(string $method, array $written): array
    {
        $request = new WP_REST_Request($method, '/folderfolio/v1' . $written['path']);
        $params = $written['params'] ?? [];

        if ('GET' === $method || 'DELETE' === $method) {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }

        $response = rest_do_request($request);
        $status = $response->get_status();
        $data = $response->get_data();
        $code = is_array($data) ? (string) ($data['code'] ?? ($data['error']['code'] ?? '')) : '';

        if (in_array($code, ['rest_invalid_param', 'rest_missing_callback_param', 'rest_no_route'], true)) {
            return ['invalid', $status, $code];
        }

        if (401 === $status || (403 === $status && 'rest_forbidden' === $code)) {
            return ['denied', $status, $code];
        }

        return ['allowed', $status, $code];
    }

    // ---------------------------------------------------------------- the test

    /** @return array<string, array{0: string}> */
    public function matrices(): array
    {
        return array_map(static fn (string $name): array => [$name], array_combine(array_keys(self::MATRICES), array_keys(self::MATRICES)));
    }

    /**
     * @test
     * @dataProvider matrices
     */
    public function every_route_answers_each_person_as_the_page_says(string $saved): void
    {
        $this->matrix = self::MATRICES[$saved];
        $this->saveMatrix();
        wp_cache_flush();

        $documented = self::documented();
        $requests = self::requests();
        $handlers = $this->handlers();

        $this->assertGreaterThan(40, count($handlers), 'the routes are registered');

        $wrong = [];
        $pendingSeen = [];
        $cells = 0;

        foreach ($handlers as $handler) {
            $key = $handler['key'];
            [$write, $typeless] = $requests[$key] + [1 => false];
            $needs = self::NEEDS[$documented[$key]];

            foreach ($typeless ? ['attachment'] : self::TYPES as $type) {
                $written = $write($this->fixtures[$type]);

                foreach ($handler['methods'] as $method) {
                    foreach (self::PEOPLE as $person => $unused) {
                        $expected = true;

                        foreach ($needs as $need) {
                            if ($typeless && 'use' === $need) {
                                // A person's own rail: theirs if they reach any tree at all.
                                $expected = $expected && ($this->allowed($person, 'use', 'attachment')
                                    || $this->allowed($person, 'use', 'post')
                                    || $this->allowed($person, 'use', 'page'));

                                continue;
                            }

                            $expected = $expected && $this->allowed($person, $need, $type);
                        }

                        wp_set_current_user($this->users[$person]);
                        [$outcome, $status, $code] = $this->send($method, $written);
                        ++$cells;

                        $cell = "[{$saved}] {$method} {$handler['path']} · {$person} · {$type}";

                        if ('invalid' === $outcome) {
                            $wrong[] = "{$cell}: the request written for it is not valid ({$status} {$code})";

                            continue;
                        }

                        if ('denied' === $outcome && ('visitor' === $person) !== (401 === $status)) {
                            $wrong[] = "{$cell}: refused with {$status} — a visitor is 401, somebody signed in is 403";
                        }

                        $pending = in_array($type, self::PENDING[$key][1][$person] ?? [], true);

                        if (('allowed' === $outcome) !== $expected) {
                            if ($pending) {
                                $pendingSeen["{$key}|{$person}|{$type}"] = true;
                            } else {
                                $wrong[] = sprintf(
                                    '%s: the page says %s (%s), the server %s (%d %s)',
                                    $cell,
                                    $expected ? 'yes' : 'no',
                                    $documented[$key],
                                    'allowed' === $outcome ? 'let it through' : 'refused',
                                    $status,
                                    $code
                                );
                            }
                        } elseif ($pending) {
                            $wrong[] = "{$cell}: listed as a pending finding (" . self::PENDING[$key][0] . ') and no longer differs — take it off the list';
                        }

                        if ('allowed' === $outcome && 'GET' !== $method) {
                            wp_set_current_user($this->users['administrator']);
                            $this->restore();
                        }
                    }
                }
            }
        }

        $this->assertSame([], $wrong, count($wrong) . " of {$cells} cells");
        $this->assertGreaterThan(1500, $cells);
    }

    // ------------------------------------------------------------ two trees

    /**
     * @test
     *
     * "Every folder a request names must be of one type: two types in one
     * request are refused (403), whichever parameter carried the second."
     *
     * Every route that can name more than one folder — in its path, in
     * `folder_id`, `parent_id`, `source_folder_id`, `reassign_to`, or in a
     * list — is sent every way of pointing some of those at one tree and the
     * rest at another. The administrator sends them too: they hold every
     * ability on both trees, so what refuses them is the rule and nothing
     * else. And a request about a tree somebody cannot reach is sent with
     * `object_type` naming one they can, which was finding S1's shape.
     */
    public function no_request_reaches_into_two_trees(): void
    {
        $requests = self::requests();
        $scalars = ['parent_id', 'folder_id', 'source_folder_id', 'reassign_to'];

        // who, the tree the request is "about", the tree it reaches into
        $passes = [
            ['administrator', 'attachment', 'post'],
            ['administrator', 'post', 'page'],
            ['administrator', 'attachment', self::BOOK],
            ['granted', 'attachment', 'page'],
            ['granted', 'post', 'page'],
        ];

        $wrong = [];
        $sent = 0;
        $before = serialize($this->snapshot);

        foreach ($this->handlers() as $handler) {
            $names = [];

            if (str_starts_with($handler['path'], '/folders/{id}')) {
                $names[] = 'id';
            }

            foreach ($handler['args'] as $name => $argument) {
                if (in_array($name, $scalars, true) || (is_array($argument) && !empty($argument['folderfolio_names_folders']))) {
                    $names[] = (string) $name;
                }
            }

            if ([] === $names) {
                continue;
            }

            foreach ($passes as [$person, $ownType, $otherType]) {
                $own = $this->fixtures[$ownType];
                $other = $this->fixtures[$otherType];
                $written = $requests[$handler['key']][0]($own);
                $base = $written['params'] ?? [];
                unset($base['object_type']);

                $value = static function (string $name, array $f, ?array $mixedWith = null): mixed {
                    if (!in_array($name, ['id', 'parent_id', 'folder_id', 'source_folder_id', 'reassign_to'], true)) {
                        return null === $mixedWith ? [$f['c'], $f['a']] : [$mixedWith['c'], $f['a']];
                    }

                    return in_array($name, ['id', 'folder_id'], true) ? $f['c'] : $f['a'];
                };

                $variants = [];

                // Every way of sending some, but not all, of the folders from the other tree.
                for ($mask = 1; $mask < (1 << count($names)) - 1; $mask++) {
                    $params = $base;
                    $label = [];

                    foreach ($names as $bit => $name) {
                        $foreign = (bool) ($mask & (1 << $bit));
                        $params[$name] = $value($name, $foreign ? $other : $own);

                        if ($foreign) {
                            $label[] = $name;
                        }
                    }

                    $variants[implode('+', $label) . " from the {$otherType} tree"] = $params;
                }

                // A list that is itself of two trees.
                foreach ($names as $name) {
                    if (in_array($name, ['id', ...$scalars], true)) {
                        continue;
                    }

                    $params = $base;

                    foreach ($names as $every) {
                        $params[$every] = $value($every, $own);
                    }

                    $params[$name] = $value($name, $other, $own);
                    $variants["one id of `{$name}` from the {$otherType} tree"] = $params;
                }

                // The other tree whole, with object_type naming the reachable one (S1's shape).
                if ('granted' === $person) {
                    $params = $base;

                    foreach ($names as $name) {
                        $params[$name] = $value($name, $other);
                    }

                    $params['object_type'] = $ownType;
                    $variants["all of it from the {$otherType} tree, object_type={$ownType}"] = $params;
                }

                foreach ($variants as $label => $params) {
                    $id = $params['id'] ?? null;
                    unset($params['id']);
                    $path = null === $id ? $handler['path'] : str_replace('{id}', (string) $id, $handler['path']);

                    foreach ($handler['methods'] as $method) {
                        wp_set_current_user($this->users[$person]);
                        [$outcome, $status, $code] = $this->send($method, ['path' => $path, 'params' => $params]);
                        ++$sent;

                        if ('denied' !== $outcome || 403 !== $status) {
                            $wrong[] = "{$method} {$handler['path']} as {$person}, about the {$ownType} tree, {$label}: {$outcome} ({$status} {$code})";
                        }

                        wp_set_current_user($this->users['administrator']);

                        if (serialize($this->tables()) !== $before) {
                            $wrong[] = "{$method} {$handler['path']} as {$person}, {$label}: something was written";
                            $this->restore();
                        }
                    }
                }
            }
        }

        $this->assertSame([], $wrong, count($wrong) . " of {$sent} requests");
        $this->assertGreaterThan(150, $sent, "sent {$sent}");
    }
}
