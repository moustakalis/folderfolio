<?php

namespace FolderFolio\Tests\Integration\Rest;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use FolderFolio\Modules\Import\Source;
use FolderFolio\Modules\Import\SourceFolder;
use ReflectionFunction;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A request of the wrong shape is refused, not broken on — security audit,
 * Q1 and Q2.
 *
 * Q1: `sort_order` was declared with `'sanitize_callback' => 'intval'`. Core
 * calls a sanitise callback with `( $value, $request, $key )`; `intval()` is
 * a PHP built-in that takes two, and PHP 8 throws on the third. Every request
 * to create or change a folder that carried `sort_order` — `3` as much as
 * anything hostile — was a 500.
 *
 * Q2: a list where a word is expected (`order` on a folder's sort, `source`
 * on the import routes) became the text "Array" with a PHP warning; and the
 * import routes took their source from the request's body before the
 * address.
 */
class RequestShapesTest extends WP_UnitTestCase
{
    private FolderService $service;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;

        foreach (['folderfolio_attachment_folders', 'folderfolio_folders', 'folderfolio_folder_meta'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }

        delete_option('folderfolio_settings');
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->service = new FolderService();
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: int, 1: mixed}
     */
    private function send(string $method, string $path, array $params = [], bool $query = false): array
    {
        $request = new WP_REST_Request($method, '/folderfolio/v1' . $path);

        if ($query || 'GET' === $method) {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }

        $response = rest_do_request($request);

        return [$response->get_status(), $response->get_data()];
    }

    // -------------------------------------------------------------------- Q1

    /** @test */
    public function no_callback_of_any_route_is_a_function_core_cannot_call(): void
    {
        $checked = 0;

        foreach (rest_get_server()->get_routes('folderfolio/v1') as $route => $handlers) {
            foreach ($handlers as $handler) {
                foreach ((array) ($handler['args'] ?? []) as $name => $arg) {
                    foreach (['sanitize_callback' => 3, 'validate_callback' => 3] as $kind => $given) {
                        $callback = $arg[$kind] ?? null;

                        if (!is_string($callback) || !function_exists($callback)) {
                            continue;
                        }

                        $function = new ReflectionFunction($callback);
                        $checked++;

                        // A PHP built-in refuses an argument it has no
                        // parameter for; a function written in PHP does not.
                        $this->assertTrue(
                            !$function->isInternal() || $function->isVariadic() || $function->getNumberOfParameters() >= $given,
                            "{$route}: `{$name}`'s {$kind} is `{$callback}()`, a PHP built-in that takes "
                            . $function->getNumberOfParameters() . " arguments; core calls it with {$given} and PHP 8 throws"
                        );
                    }
                }
            }
        }

        $this->assertGreaterThan(3, $checked, 'the callbacks were found');
    }

    /** @test */
    public function a_folder_is_made_and_changed_with_a_place_in_its_level(): void
    {
        $first = $this->service->create(['name' => 'First'])->id;

        [$status, $data] = $this->send('POST', '/folders', ['name' => 'Made', 'sort_order' => 7]);
        $this->assertSame(201, $status, 'a whole number');
        $this->assertSame(7, (int) $data['data']['folder']['sort_order']);

        [$status, $data] = $this->send('POST', '/folders', ['name' => 'Made as text', 'sort_order' => '9']);
        $this->assertSame(201, $status, 'a whole number, as a form sends it');
        $this->assertSame(9, (int) $data['data']['folder']['sort_order']);

        [$status] = $this->send('PATCH', "/folders/{$first}", ['sort_order' => 4]);
        $this->assertSame(200, $status);
        $this->assertSame(4, $this->service->get($first)->sortOrder);

        foreach (['x', '3 OR 1=1', 3.5, [3], ['a' => 3], true] as $not) {
            [$status, $data] = $this->send('POST', '/folders', ['name' => 'Not made', 'sort_order' => $not]);
            $this->assertSame(400, $status, wp_json_encode($not) . ' is refused');
            $this->assertSame('rest_invalid_param', $data['code']);

            [$status] = $this->send('PATCH', "/folders/{$first}", ['sort_order' => $not]);
            $this->assertSame(400, $status, wp_json_encode($not) . ' is refused on a change');
        }

        $this->assertSame(4, $this->service->get($first)->sortOrder, 'and nothing moved');
    }

    /**
     * `null` is the top level, and core counts a JSON `null` as a required
     * argument left out: the rail's cut and paste beside a root was refused
     * with "Missing parameter(s): parent_id" (security audit, phase 6,
     * noticed).
     *
     * @test
     */
    public function a_move_to_the_top_level_is_spelled_null_and_a_move_says_where(): void
    {
        $parent = $this->service->create(['name' => 'Parent'])->id;
        $child = $this->service->create(['name' => 'Child', 'parent_id' => $parent])->id;

        [$status, $data] = $this->send('POST', "/folders/{$child}/move", ['parent_id' => null]);
        $this->assertSame(200, $status, wp_json_encode($data));
        $this->assertNull($this->service->get($child)->parentId, 'null is the top level');

        [$status] = $this->send('POST', "/folders/{$child}/move", ['parent_id' => $parent]);
        $this->assertSame(200, $status);
        $this->assertSame($parent, $this->service->get($child)->parentId);

        [$status] = $this->send('POST', "/folders/{$child}/move", ['parent_id' => '']);
        $this->assertSame(200, $status, 'and so is an empty string, as a form sends it');
        $this->assertNull($this->service->get($child)->parentId);

        $this->service->move($child, $parent);

        [$status, $data] = $this->send('POST', "/folders/{$child}/move", []);
        $this->assertSame(400, $status, 'a move that does not say where is refused');
        $this->assertSame('folderfolio_missing_parent', $data['error']['code']);
        $this->assertSame($parent, $this->service->get($child)->parentId, 'and nothing moved');
    }

    /** @test */
    public function the_place_of_a_locked_folder_is_still_the_locks(): void
    {
        // The route now reaches the service, which has always refused this
        // (review L1). An Editor organises everything and holds no Lock.
        $locked = $this->service->create(['name' => 'Locked'])->id;
        $inside = $this->service->create(['name' => 'Inside', 'parent_id' => $locked])->id;
        // Locked over REST, as a person locks it: the routes' own service
        // remembers the list of locks for as long as it lives, which is one
        // request on a site and this whole class in a test run.
        $this->assertSame(200, $this->send('POST', "/folders/{$locked}/lock", ['locked' => true])[0]);

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        foreach ([$locked, $inside] as $folder) {
            $before = $this->service->get($folder)->sortOrder;

            [$status, $data] = $this->send('PATCH', "/folders/{$folder}", ['sort_order' => $before + 5]);

            $this->assertSame('folderfolio_locked', $data['error']['code'] ?? $data['code'] ?? null, "folder {$folder}: {$status}");
            $this->assertSame($before, $this->service->get($folder)->sortOrder);
        }
    }

    // -------------------------------------------------------------------- Q2

    /** @test */
    public function a_folders_order_is_a_word_or_nothing(): void
    {
        $folder = $this->service->create(['name' => 'Sorted'])->id;

        [$status] = $this->send('POST', "/folders/{$folder}/sort", ['scope' => 'files', 'order' => 'newest']);
        $this->assertSame(200, $status, 'a word sets it');

        // A list was turned into "Array" with a warning — which this suite
        // would have thrown as an error.
        foreach ([['newest'], ['a' => 'newest'], [[]]] as $list) {
            [$status, $data] = $this->send('POST', "/folders/{$folder}/sort", ['scope' => 'files', 'order' => $list]);
            $this->assertSame(400, $status, wp_json_encode($list));
            $this->assertSame('rest_invalid_param', $data['code']);
        }

        [$status, $data] = $this->send('POST', "/folders/{$folder}/sort", ['scope' => 'files', 'order' => 'no-such-order']);
        $this->assertSame(400, $status);
        $this->assertSame('folderfolio_sort_order', $data['error']['code'], 'a word that is no order is still the plugin\'s to refuse');

        // Clearing it: the empty string a form sends.
        [$status] = $this->send('POST', "/folders/{$folder}/sort", ['scope' => 'files', 'order' => '']);
        $this->assertSame(200, $status, 'the empty word clears it');
    }

    /** @test */
    public function an_import_is_from_the_source_its_address_names(): void
    {
        $source = static fn (string $key, int $folders): Source => new class ($key, $folders) extends Source {
            public function __construct(string $key, private readonly int $count)
            {
                parent::__construct($key, "Source {$key}", "{$key}/{$key}.php");
            }

            public function hasData(): bool
            {
                return true;
            }

            public function folderCount(): int
            {
                return $this->count;
            }

            public function assignmentCount(): int
            {
                return 0;
            }

            public function folders(): array
            {
                $count = $this->count;

                return array_map(static fn (int $i): SourceFolder => new SourceFolder($i, null, "{$i} of {$count}"), range(1, $count));
            }

            public function attachmentIdsFor(int $sourceFolderId): array
            {
                return [];
            }
        };

        $add = static fn (array $sources): array => array_merge($sources, [$source('one-folder', 1), $source('three-folders', 3)]);
        add_filter('folderfolio_import_sources', $add);

        try {
            [$status, $plain] = $this->send('GET', '/import/one-folder/plan');
            $this->assertSame(200, $status);
            $this->assertSame(1, $plain['data']['plan']['counts']['create'] ?? null, wp_json_encode($plain));

            // In the query, and in a body: the address is what is planned.
            foreach ([['source' => 'three-folders'], ['source' => ['three-folders']], ['source' => "x'\"; -- "]] as $other) {
                [$status, $data] = $this->send('GET', '/import/one-folder/plan', $other);
                $this->assertSame(200, $status, wp_json_encode($other));
                $this->assertSame($plain['data']['plan']['counts'], $data['data']['plan']['counts'], wp_json_encode($other));
            }

            [$status, $data] = $this->send('POST', '/import/one-folder/start', ['source' => 'three-folders']);
            $this->assertSame(200, $status, wp_json_encode($data));
            $this->assertSame('one-folder', $data['data']['run']['source'] ?? null, 'the run is the address\'s');

            [$status] = $this->send('POST', '/import/stop');
        } finally {
            remove_filter('folderfolio_import_sources', $add);
            delete_option('folderfolio_import_run');
            delete_option('folderfolio_import_stop');
        }
    }

    // -------------------------------------------------------------------- P1

    /** @test */
    public function a_name_typed_with_a_direction_override_is_stored_without_it(): void
    {
        [$status, $data] = $this->send('POST', '/folders', ['name' => "rtl \u{202E}gnp.exe"]);

        $this->assertSame(201, $status);
        $this->assertSame('rtl gnp.exe', $data['data']['folder']['name']);

        $id = (int) $data['data']['id'];

        [$status] = $this->send('PATCH', "/folders/{$id}", ['name' => "\u{2067}Brand\u{2069} \u{200F}שלום"]);
        $this->assertSame(200, $status);
        $this->assertSame("Brand \u{200F}שלום", $this->service->get($id)->name, 'the mark stays; the isolates go');
    }
}
