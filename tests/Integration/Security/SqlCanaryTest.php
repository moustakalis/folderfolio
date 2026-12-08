<?php

namespace FolderFolio\Tests\Integration\Security;

use FolderFolio\Admin\MediaLibraryFilter;
use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use FolderFolio\Domain\SmartFolders;
use FolderFolio\Tests\Integration\Rest\AuthorisationMatrixTest;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

require_once __DIR__ . '/SqlText.php';
require_once dirname(__DIR__) . '/Rest/AuthorisationMatrixTest.php';

/**
 * No text a request carries, and no text already stored, is ever SQL —
 * security audit, phase 3.
 *
 * One hostile value (`SqlText::HOSTILE`: both quotes, a backslash, a backtick,
 * `;`, a comment, format specifiers, both LIKE wildcards, with a mark at each
 * end) is put, one place at a time, into **every parameter of every route**,
 * as a string, as a list, as a map and as a key; into every leaf of every
 * structured parameter; and then into every text column the plugin reads
 * back. Every query that runs is read by `SqlText`, which says where the
 * marks ended up. Inside one quoted string, escaped: bound. Anywhere else:
 * SQL.
 *
 * It asks what reached MySQL, not what the code looks like — so it holds for
 * a query nobody has written yet. The routes come from the server and the
 * requests from the authorisation table's list, which already fails when a
 * route has none.
 *
 * Also caught, per request: a database error, a `wpdb::prepare()` called with
 * the wrong number of arguments (what a `%s` glued into a format string does),
 * and anything thrown.
 *
 * `FF_SWEEP_REPORT=1` prints how many requests were sent, which routes
 * carried the value as far as MySQL, and each distinct fault.
 */
class SqlCanaryTest extends WP_UnitTestCase
{
    /** Every parameter name a handler reads, declared or not. A new one is added by `every_parameter_a_handler_reads_is_swept`. */
    private const NAMES = [
        'anchor', 'assignments', 'attachment_ids', 'children', 'counts', 'document', 'folder_id', 'id', 'ids',
        'include_descendants', 'kind', 'locked', 'mode', 'name', 'object_type', 'order', 'parent_id', 'pinned',
        'place', 'rail', 'reassign_to', 'rules', 'scope', 'source', 'starred', 'text', 'tool', 'with_files',
        // Core's own, and ones a list route might grow.
        'search', 'orderby', 'per_page', 'page', 'context', '_fields', 'color', 'icon', 'sort', 'sort_order',
        'source_folder_id', 'undo_window', 'roles', 'post_types', 'count_mode', 'startup',
    ];

    /**
     * Findings not yet fixed: the id, and the words its fault is known by.
     *
     * @var array<string, string>
     */
    private const PENDING = [
        // Q1: `sort_order` is declared with `'sanitize_callback' => 'intval'`.
        // Core calls it with three arguments and PHP 8 refuses the third, so
        // any request that carries `sort_order` dies.
        'Q1' => 'intval() expects at most 2 arguments',
        // Q2: a list where a word is expected is turned into text ("Array")
        // with a PHP warning, on /folders/{id}/sort's `order` and on the
        // import routes' `source`.
        'Q2' => 'Array to string conversion',
    ];

    private const TABLES = ['folderfolio_attachment_folders', 'folderfolio_folder_meta', 'folderfolio_folders'];

    /** @var list<string> */
    private array $queries = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $snapshot = [];

    /** @var array<string, array{type: string, a: int, b: int, c: int, items: list<int>, smart: int}> */
    private array $fixtures = [];

    private int $admin;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;

        foreach (self::TABLES as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }

        delete_option(SmartFolders::OPTION);
        update_option('folderfolio_settings', ['post_types' => ['post']]);

        $this->admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin);

        foreach (['attachment', 'post'] as $type) {
            $this->fixtures[$type] = $this->fixture($type);
        }

        $this->snapshot = $this->tables();

        add_filter('query', [$this, 'record'], 99);
    }

    public function tearDown(): void
    {
        remove_filter('query', [$this, 'record'], 99);

        foreach (['folderfolio_import_file', 'folderfolio_import_run', 'folderfolio_import_stop'] as $option) {
            delete_option($option);
        }

        parent::tearDown();
    }

    public function record(string $sql): string
    {
        $this->queries[] = $sql;

        return $sql;
    }

    // ------------------------------------------------------------ the fixture

    /** @return array{type: string, a: int, b: int, c: int, items: list<int>, smart: int} */
    private function fixture(string $type): array
    {
        $service = new FolderService();
        $ids = [];

        foreach (['a' => null, 'b' => 'a', 'c' => null] as $key => $parent) {
            $folder = $service->create([
                'name' => "{$type} {$key}",
                'parent_id' => null === $parent ? null : $ids[$parent],
                'object_type' => $type,
            ]);
            $this->assertNotInstanceOf(\WP_Error::class, $folder);
            $ids[$key] = $folder->id;
        }

        $items = 'attachment' === $type
            ? [self::factory()->attachment->create(['post_mime_type' => 'image/png']), self::factory()->attachment->create(['post_mime_type' => 'image/png'])]
            : [self::factory()->post->create(['post_status' => 'publish']), self::factory()->post->create(['post_status' => 'publish'])];

        $this->assertNotInstanceOf(\WP_Error::class, $service->assignAttachments($ids['a'], [$items[0]]));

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

        foreach (self::TABLES as $table) {
            $rows[$table] = (array) $wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$table} ORDER BY 1, 2", ARRAY_A);
        }

        $rows['smart'] = [['value' => get_option(SmartFolders::OPTION, [])]];

        return $rows;
    }

    private function restore(): void
    {
        global $wpdb;

        foreach (self::TABLES as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");

            foreach ($this->snapshot[$table] as $row) {
                $wpdb->insert($wpdb->prefix . $table, $row);
            }
        }

        update_option(SmartFolders::OPTION, $this->snapshot['smart'][0]['value'], true);
        update_option('folderfolio_settings', ['post_types' => ['post']]);

        foreach (['folderfolio_import_file', 'folderfolio_import_run', 'folderfolio_import_stop'] as $option) {
            delete_option($option);
        }

        delete_user_option($this->admin, 'folderfolio_rail');
        wp_cache_flush();
    }

    // ------------------------------------------------------------- the sweep

    /**
     * Every way of putting the hostile value into one request.
     *
     * @param array<string, mixed> $params
     * @return iterable<string, array<string, mixed>>
     */
    private function variants(array $params): iterable
    {
        $h = SqlText::HOSTILE;

        foreach (array_unique(array_merge(array_keys($params), self::NAMES)) as $name) {
            yield "{$name} = text" => [$name => $h] + $params;
            yield "{$name} = [text]" => [$name => [$h]] + $params;
            yield "{$name} = {text: text}" => [$name => [$h => $h]] + $params;

            if (isset($params[$name]) && is_array($params[$name])) {
                foreach ($this->leaves($params[$name]) as $where => $changed) {
                    yield "{$name}{$where}" => [$name => $changed] + $params;
                }
            }
        }

        // A parameter nobody declared, named by the value itself.
        yield 'a key that is the text' => [$h => $h] + $params;
    }

    /**
     * A structure with one leaf, or one key, replaced by the hostile value —
     * once for each of them.
     *
     * @param array<int|string, mixed> $value
     * @return iterable<string, array<int|string, mixed>>
     */
    private function leaves(array $value, string $at = ''): iterable
    {
        foreach ($value as $key => $inner) {
            $here = "{$at}[{$key}]";

            if (is_array($inner)) {
                foreach ($this->leaves($inner, $here) as $where => $changed) {
                    yield $where => [$key => $changed] + $value;
                }
            } else {
                yield "{$here} = text" => [$key => SqlText::HOSTILE] + $value;
            }

            if (is_string($key)) {
                $renamed = $value;
                unset($renamed[$key]);

                yield "{$here} renamed to the text" => $renamed + [SqlText::HOSTILE => $inner];
            }
        }
    }

    /**
     * Send it, and say everything that was wrong with what it did.
     *
     * @param array<string, mixed> $params
     * @return array{faults: list<string>, reached: bool, status: int}
     */
    private function send(string $method, string $path, array $params): array
    {
        global $wpdb;

        $request = new WP_REST_Request($method, '/folderfolio/v1' . $path);

        if ('GET' === $method || 'DELETE' === $method) {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }

        $this->queries = [];
        $this->caught_doing_it_wrong = [];
        $wpdb->last_error = '';
        $shown = $wpdb->suppress_errors(true);
        $faults = [];
        $status = 0;

        try {
            $status = rest_do_request($request)->get_status();
        } catch (\Throwable $thrown) {
            $faults[] = 'threw ' . get_class($thrown) . ': ' . $thrown->getMessage() . ' at ' . basename($thrown->getFile()) . ':' . $thrown->getLine();
        }

        $wpdb->suppress_errors($shown);

        if ('' !== $wpdb->last_error) {
            $faults[] = 'database error: ' . $wpdb->last_error;
        }

        foreach ($this->caught_doing_it_wrong as $function => $message) {
            $faults[] = "misuse of {$function}: " . wp_strip_all_tags((string) $message);
        }

        $this->caught_doing_it_wrong = [];
        $reached = false;

        foreach ($this->queries as $sql) {
            if (!SqlText::mentions($sql)) {
                continue;
            }

            $reached = true;

            foreach (SqlText::faults($sql) as $fault) {
                $faults[] = $fault;
            }
        }

        if ('GET' !== $method && $status < 400) {
            $this->restore();
        }

        return ['faults' => array_values(array_unique($faults)), 'reached' => $reached, 'status' => $status];
    }

    /**
     * Requests the authorisation table's list has no reason to hold: the
     * same routes, carrying the text-bearing forms of their parameters — a
     * rule that searches names, a document with every field, every setting.
     *
     * @param array{type: string, a: int, b: int, c: int, items: list<int>, smart: int} $f
     * @return list<array{0: string, 1: string, 2: string, 3: array<string, mixed>}> key, method, path, params
     */
    private function richer(array $f): array
    {
        $rules = [
            ['field' => 'name', 'op' => 'contains', 'value' => 'report'],
            ['field' => 'date', 'op' => 'after', 'value' => '2026-01-01'],
            ['field' => 'date', 'op' => 'last', 'value' => 7],
            ['field' => 'author', 'op' => 'is', 'value' => 'me'],
            ['field' => 'size', 'op' => 'gt', 'value' => 1024],
            ['field' => 'filed', 'op' => 'in', 'value' => $f['a']],
        ];

        $document = [
            'folderfolio' => \FolderFolio\Domain\FolderExport::FORMAT,
            'plugin' => '1.0.0',
            'generated_at' => '2026-12-08T00:00:00+00:00',
            'site' => 'https://elsewhere.example',
            'object_type' => 'attachment',
            'folders' => [
                ['id' => 1, 'parent_id' => null, 'name' => 'From a file', 'slug' => 'from-a-file', 'color' => 'blue', 'icon' => 'folder', 'sort_order' => 0, 'sort_folders' => 'name-asc', 'sort_files' => 'newest', 'kind' => 'gallery'],
                ['id' => 2, 'parent_id' => 1, 'name' => 'Inside', 'slug' => null, 'color' => null, 'icon' => null, 'sort_order' => 1, 'sort_folders' => null, 'sort_files' => null, 'kind' => null],
            ],
            'assignments' => [['folder' => 1, 'attachments' => array_slice($f['items'], 0, 1)]],
        ];

        $out = [
            ['POST /smart/preview', 'POST', '/smart/preview', ['rules' => $rules, 'object_type' => $f['type']]],
            ['POST /smart', 'POST', '/smart', ['name' => 'Made', 'rules' => $rules, 'object_type' => $f['type']]],
            ['PATCH /smart/{id}', 'PATCH', '/smart/' . ($f['smart'] ?: 999999), ['name' => 'Renamed', 'rules' => $rules, 'object_type' => $f['type']]],
            ['POST /folders', 'POST', '/folders', ['name' => 'Made', 'parent_id' => $f['a'], 'color' => 'blue', 'icon' => 'folder', 'object_type' => $f['type']]],
            ['PATCH /folders/{id}', 'PATCH', "/folders/{$f['a']}", ['name' => 'Renamed', 'color' => 'blue', 'icon' => 'folder']],
            ['POST /folders/{id}/sort', 'POST', "/folders/{$f['a']}/sort", ['scope' => 'folders', 'order' => 'name-asc']],
            ['POST /folders/{id}/duplicate', 'POST', "/folders/{$f['a']}/duplicate", ['with_files' => true, 'name' => 'Copy', 'parent_id' => $f['c']]],
            ['DELETE /folders/{id}', 'DELETE', "/folders/{$f['c']}", ['children' => 'delete', 'reassign_to' => $f['a']]],
            ['GET /folders/{id}/attachments', 'GET', "/folders/{$f['a']}/attachments", ['include_descendants' => true, 'page' => 1, 'per_page' => 10]],
        ];

        if ('attachment' === $f['type']) {
            $out[] = ['POST /import/file', 'POST', '/import/file', ['document' => $document]];
            $out[] = ['POST /settings', 'POST', '/settings', \FolderFolio\Support\Settings::defaults()];
            $out[] = ['POST /preferences', 'POST', '/preferences', ['rail' => ['open' => true, 'width' => 300, 'startup' => $f['a'], 'stars' => [$f['a'], $f['c']]]]];
        }

        return $out;
    }

    /** @return list<array{path: string, method: string, key: string}> */
    private function handlers(): array
    {
        $requests = AuthorisationMatrixTest::requests();
        $handlers = [];

        foreach (rest_get_server()->get_routes('folderfolio/v1') as $route => $registered) {
            $path = (string) preg_replace('/\(\?P<(\w+)>[^)]*\)/', '{$1}', (string) preg_replace('#^/folderfolio/v1#', '', $route));

            if ('' === $path || '/' === $path) {
                continue;
            }

            foreach ($registered as $handler) {
                foreach (array_keys(array_filter((array) $handler['methods'])) as $method) {
                    // PUT and PATCH are one handler; the list writes PATCH.
                    $key = isset($requests["{$method} {$path}"]) ? "{$method} {$path}" : null;

                    if (null === $key) {
                        continue;
                    }

                    $handlers["{$key}"] = ['path' => $path, 'method' => $method, 'key' => $key];
                }
            }
        }

        return array_values($handlers);
    }

    // ---------------------------------------------------------------- tests

    /** @test */
    public function the_reader_tells_a_bound_value_from_a_glued_one(): void
    {
        global $wpdb;

        $h = SqlText::HOSTILE;

        $bound = (string) $wpdb->prepare('SELECT 1 FROM t WHERE name = %s AND x LIKE %s', $h, '%' . $wpdb->esc_like($h) . '%');
        $bound = $wpdb->remove_placeholder_escape($bound);
        $this->assertSame([], SqlText::faults($bound), 'bound, and its LIKE escaped: nothing to say');

        $this->assertNotSame([], SqlText::faults("SELECT 1 FROM t WHERE name = '{$h}'"), 'glued between quotes: its own quote ends the string');
        $this->assertNotSame([], SqlText::faults("SELECT 1 FROM t WHERE id IN ({$h})"), 'glued in the open');
        $this->assertNotSame([], SqlText::faults('SELECT 1 FROM t ORDER BY `' . $h . '`'), 'glued into a name');
        $this->assertNotSame([], SqlText::faults("SELECT 1 /* {$h} */"), 'glued into a comment');

        $unescapedLike = $wpdb->remove_placeholder_escape((string) $wpdb->prepare('SELECT 1 FROM t WHERE x LIKE %s', '%' . $h . '%'));
        $this->assertNotSame([], SqlText::faults($unescapedLike), 'bound, but its wildcards live in a LIKE');

        // And what addslashes() alone leaves: the backslash-quote pair that
        // re-opens the string under some character sets is not this test's;
        // the doubled backslash before a quote is.
        $this->assertNotSame([], SqlText::faults("SELECT 1 FROM t WHERE name = 'zqa\\\\' OR 1=1 -- zqc'"));
    }

    /** @test */
    public function every_parameter_a_handler_reads_is_swept(): void
    {
        $read = [];

        foreach (glob(dirname(__DIR__, 3) . '/includes/Rest/*.php') ?: [] as $file) {
            preg_match_all("/get_param\\(\\s*'([a-z_]+)'\\s*\\)/", (string) file_get_contents($file), $found);
            $read = array_merge($read, $found[1]);
        }

        foreach (rest_get_server()->get_routes('folderfolio/v1') as $route => $registered) {
            if ('/folderfolio/v1' === $route) {
                continue; // the namespace's index, which is core's
            }

            foreach ($registered as $handler) {
                $read = array_merge($read, array_keys((array) ($handler['args'] ?? [])));
            }
        }

        $this->assertSame([], array_values(array_diff(array_unique($read), self::NAMES)), 'a parameter the sweep does not know: add it to NAMES');
    }

    /** @test */
    public function no_parameter_of_any_route_reaches_a_query_as_anything_but_a_bound_string(): void
    {
        $requests = AuthorisationMatrixTest::requests();
        $handlers = $this->handlers();
        $sent = 0;
        $reached = [];
        $wrong = [];

        $this->assertGreaterThanOrEqual(40, count($handlers), 'the routes were found');

        foreach ($handlers as $handler) {
            foreach ($this->fixtures as $type => $fixture) {
                $written = $requests[$handler['key']][0]($fixture);
                $typeless = $requests[$handler['key']][1] ?? false;

                if ($typeless && 'attachment' !== $type) {
                    continue;
                }

                foreach ($this->variants($written['params'] ?? []) as $what => $params) {
                    $result = $this->send($handler['method'], $written['path'], $params);
                    $sent++;

                    if ($result['reached']) {
                        $reached[$handler['key']] = true;
                    }

                    foreach ($result['faults'] as $fault) {
                        $wrong[] = "{$handler['key']} ({$type}), {$what} → {$result['status']}: {$fault}";
                    }
                }

                // The route's own {id}, {source}: the text in the address.
                if (str_contains($handler['path'], '{')) {
                    $address = (string) preg_replace('#/\d+(/|$)#', '/' . rawurlencode(SqlText::HOSTILE) . '$1', $written['path'], 1);
                    $result = $this->send($handler['method'], $address, $written['params'] ?? []);
                    $sent++;

                    foreach ($result['faults'] as $fault) {
                        $wrong[] = "{$handler['key']} ({$type}), the address → {$result['status']}: {$fault}";
                    }
                }
            }
        }

        foreach ($this->fixtures as $type => $fixture) {
            foreach ($this->richer($fixture) as [$key, $method, $path, $base]) {
                foreach ($this->variants($base) as $what => $params) {
                    $result = $this->send($method, $path, $params);
                    $sent++;

                    if ($result['reached']) {
                        $reached[$key] = true;
                    }

                    foreach ($result['faults'] as $fault) {
                        $wrong[] = "{$key} ({$type}, the fuller request), {$what} → {$result['status']}: {$fault}";
                    }
                }
            }
        }

        if (getenv('FF_SWEEP_REPORT')) {
            fwrite(STDERR, "\nsent {$sent}; reached MySQL through: " . implode(', ', array_keys($reached)) . "\n" . implode("\n", array_unique(array_map(static fn (string $l): string => (string) preg_replace('/ \((attachment|post)[^)]*\)/', '', $l), $wrong))) . "\n");
        }

        // Found by this sweep and waiting for Nick's pick. None is SQL: each
        // is a request that is answered with a PHP error instead of a 400.
        // An entry that stops happening fails the test — take it out then.
        $waiting = [];

        foreach (self::PENDING as $finding => $sign) {
            $seen = array_filter($wrong, static fn (string $line): bool => str_contains($line, $sign));
            $this->assertNotSame([], $seen, "{$finding} no longer happens: take it out of PENDING");
            $waiting[$finding] = count($seen);
            $wrong = array_values(array_diff($wrong, $seen));
        }

        $this->assertSame([], $wrong, count($wrong) . " of {$sent} requests:\n" . implode("\n", array_slice($wrong, 0, 40)));

        // The sweep is only worth its name if the value got as far as MySQL
        // somewhere: a name, a search, a document.
        $this->assertGreaterThan(2000, $sent);

        foreach (['POST /folders', 'PATCH /folders/{id}', 'POST /folders/bulk', 'POST /smart/preview', 'POST /import/file'] as $must) {
            $this->assertArrayHasKey($must, $reached, "{$must}: the value never reached a query, so nothing was proved about it");
        }
    }

    /** @test */
    public function nothing_already_stored_reaches_a_query_as_anything_but_a_bound_string(): void
    {
        global $wpdb;

        $h = SqlText::HOSTILE;
        $folders = $wpdb->prefix . 'folderfolio_folders';

        // Written past every sanitiser: what an importer, another plugin or a
        // restored backup could leave. Names, slugs, colours, icons; meta
        // values; titles, file names, authors.
        $wpdb->query($wpdb->prepare('UPDATE %i SET name = CONCAT(%s, id), slug = CONCAT(%s, id), color = %s, icon = %s', $folders, $h, $h, substr($h, 0, 20), $h));
        $wpdb->query($wpdb->prepare('UPDATE %i SET meta_value = %s', $wpdb->prefix . 'folderfolio_folder_meta', $h));

        foreach ($this->fixtures as $fixture) {
            foreach (['sort_files' => $h, 'sort_folders' => $h, 'kind' => $h, 'locked' => $h, 'pinned' => $h] as $key => $value) {
                $wpdb->replace($wpdb->prefix . 'folderfolio_folder_meta', ['folder_id' => $fixture['a'], 'meta_key' => $key, 'meta_value' => $value]);
            }

            foreach ($fixture['items'] as $item) {
                $wpdb->update($wpdb->posts, ['post_title' => $h, 'post_name' => $h, 'post_excerpt' => $h, 'post_mime_type' => $h], ['ID' => $item]);
                update_post_meta($item, '_wp_attached_file', wp_slash("2026/12/{$h}.png"));
            }
        }

        // The smart folder: its name, and a rule that searches for the text
        // — read back from the option into a LIKE every time it is opened.
        $smart = (array) get_option(SmartFolders::OPTION, []);

        foreach ($smart['items'] as &$item) {
            $item['name'] = $h;
            $item['rules'] = [['field' => 'name', 'op' => 'contains', 'value' => $h]];
        }

        unset($item);
        update_option(SmartFolders::OPTION, $smart, true);
        $wpdb->update($wpdb->users, ['display_name' => $h, 'user_nicename' => $h], ['ID' => $this->admin]);
        wp_cache_flush();

        $this->snapshot = $this->tables();

        $requests = AuthorisationMatrixTest::requests();
        $wrong = [];
        $reached = 0;

        foreach ($this->handlers() as $handler) {
            foreach ($this->fixtures as $type => $fixture) {
                if (($requests[$handler['key']][1] ?? false) && 'attachment' !== $type) {
                    continue;
                }

                $written = $requests[$handler['key']][0]($fixture);
                $result = $this->send($handler['method'], $written['path'], $written['params'] ?? []);
                $reached += $result['reached'] ? 1 : 0;

                foreach ($result['faults'] as $fault) {
                    $wrong[] = "{$handler['key']} ({$type}) → {$result['status']}: {$fault}";
                }
            }
        }

        // And the lists themselves: the folder filter, Unassigned, a smart
        // folder, and a folder's own order — the way the library asks.
        set_current_screen('upload');

        foreach ([
            [MediaLibraryFilter::QUERY_VAR => $this->fixtures['attachment']['a']],
            [MediaLibraryFilter::QUERY_VAR => 0],
            [MediaLibraryFilter::SMART_VAR => $this->fixtures['attachment']['smart']],
        ] as $vars) {
            $this->queries = [];
            $wpdb->last_error = '';
            new WP_Query(['post_type' => 'attachment', 'post_status' => 'inherit', 'suppress_filters' => false] + $vars);

            foreach ($this->queries as $sql) {
                foreach (SqlText::faults($sql) as $fault) {
                    $wrong[] = 'the library, ' . wp_json_encode($vars) . ": {$fault}";
                }
            }

            if ('' !== $wpdb->last_error) {
                $wrong[] = 'the library, ' . wp_json_encode($vars) . ": database error: {$wpdb->last_error}";
            }
        }

        $this->assertSame([], $wrong, implode("\n", array_slice($wrong, 0, 40)));
        $this->assertGreaterThan(3, $reached, 'the stored text was read back into a query somewhere');
    }

    /** @test */
    public function a_query_somebody_else_builds_cannot_bring_sql_in_through_ours(): void
    {
        global $wpdb;

        // Any code on the site may hand WP_Query our variables. What each
        // holds is cast or bound, whatever it is.
        $h = SqlText::HOSTILE;
        $wrong = [];

        $shapes = [
            [MediaLibraryFilter::QUERY_VAR => $h],
            [MediaLibraryFilter::QUERY_VAR => "1 OR 1=1 -- {$h}"],
            [MediaLibraryFilter::QUERY_VAR => [$h]],
            [MediaLibraryFilter::SMART_VAR => $h],
            [MediaLibraryFilter::ORDER_VAR => $h, MediaLibraryFilter::QUERY_VAR => $this->fixtures['attachment']['a']],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => 'name', 'op' => 'contains', 'value' => $h]]],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => 'date', 'op' => 'after', 'value' => $h]]],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => 'date', 'op' => $h, 'value' => $h]]],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => 'size', 'op' => $h, 'value' => $h]]],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => 'author', 'op' => 'is', 'value' => $h]]],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => 'filed', 'op' => $h, 'value' => $h]]],
            [MediaLibraryFilter::SMART_RULES_VAR => [['field' => $h, 'op' => $h, 'value' => $h]]],
        ];

        foreach ($shapes as $vars) {
            $this->queries = [];
            $wpdb->last_error = '';
            $shown = $wpdb->suppress_errors(true);

            try {
                new WP_Query(['post_type' => 'attachment', 'post_status' => 'inherit', 'suppress_filters' => false] + $vars);
            } catch (\Throwable $thrown) {
                $wrong[] = wp_json_encode($vars) . ': threw ' . get_class($thrown) . ': ' . $thrown->getMessage();
            }

            $wpdb->suppress_errors($shown);

            foreach ($this->queries as $sql) {
                foreach (SqlText::faults($sql) as $fault) {
                    $wrong[] = wp_json_encode($vars) . ": {$fault}";
                }
            }

            if ('' !== $wpdb->last_error) {
                $wrong[] = wp_json_encode($vars) . ": database error: {$wpdb->last_error}";
            }
        }

        $this->assertSame([], $wrong, implode("\n", $wrong));
    }
}
