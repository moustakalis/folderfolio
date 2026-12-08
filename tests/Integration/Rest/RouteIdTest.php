<?php

namespace FolderFolio\Tests\Integration\Rest;

use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Security audit S1 (December 2026): a route's `{id}` is the route's.
 *
 * `$request['id']` answers from the body or the query string before it
 * answers from the route, so a request to `/folders/0?id=40` had two ids. The
 * permission callback asked about one and the handler acted on the other.
 *
 * Three tests, one for each thing that now holds it shut, and each fails on
 * its own reversion:
 *
 * - the argument every `{id}` route is registered with (`RouteId::route()`);
 * - the handlers reading the route (`RouteId::routeId()`), asserted by name
 *   in the source, because with the argument in place no request can reach a
 *   handler to show it;
 * - the scenario itself, end to end, as the audit ran it.
 */
class RouteIdTest extends WP_UnitTestCase
{
    private const NS = '/folderfolio/v1';

    private int $admin;

    public function setUp(): void
    {
        parent::setUp();
        (new Schema())->migrate();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");

        $this->admin = $this->factory->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin);
    }

    public function tearDown(): void
    {
        remove_all_filters('folderfolio_user_can');
        remove_all_filters('folderfolio_user_can_use_folders');
        parent::tearDown();
    }

    private function folder(string $name, string $type = 'attachment'): int
    {
        $request = new WP_REST_Request('POST', self::NS . '/folders');
        $request->set_param('name', $name);
        $request->set_param('object_type', $type);

        return (int) rest_do_request($request)->get_data()['data']['id'];
    }

    /**
     * Every `{id}` route of the namespace, as (path pattern, method, args).
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function idRoutes(): array
    {
        $found = [];

        foreach (rest_get_server()->get_routes('folderfolio/v1') as $route => $endpoints) {
            if (!str_contains($route, '(?P<id>')) {
                continue;
            }

            foreach ($endpoints as $endpoint) {
                foreach (array_keys(array_filter($endpoint['methods'])) as $method) {
                    $found[] = [$route, (string) $method, is_array($endpoint['args'] ?? null) ? $endpoint['args'] : []];
                }
            }
        }

        return $found;
    }

    /**
     * @test
     *
     * Generated from the registered routes, so a route added later with an
     * `{id}` and without `RouteId::route()` fails here until it has one.
     *
     * As the administrator, who may do everything: the refusal is the
     * argument's, not a permission's.
     */
    public function every_route_with_an_id_refuses_a_second_one(): void
    {
        $real = $this->folder('Real');
        $other = $this->folder('Other');
        $routes = $this->idRoutes();

        // The precondition: there is something to walk. Twelve folder routes,
        // one item route and the smart folder's, several with two or three
        // methods — if this drops, the walk below is proving less than it says.
        $this->assertGreaterThanOrEqual(14, count(array_unique(array_column($routes, 0))), 'the {id} routes were found');

        $checked = 0;
        $controls = 0;

        foreach ($routes as [$route, $method, $args]) {
            $path = (string) preg_replace('/\(\?P<id>[^)]+\)/', (string) $real, $route);

            // Give every other required argument something, so that the
            // answer is about `id` and not about a missing `kind`.
            $filler = [];

            foreach ($args as $key => $argument) {
                if ($key === 'id' || empty($argument['required'])) {
                    continue;
                }

                $filler[$key] = match ($argument['type'] ?? 'string') {
                    'boolean' => true,
                    'array' => [],
                    'integer' => 1,
                    default => 'x',
                };
            }

            foreach (['query', 'body'] as $where) {
                if ($where === 'body' && in_array($method, ['GET', 'HEAD'], true)) {
                    continue;
                }

                $request = new WP_REST_Request($method, $path);
                $where === 'query'
                    ? $request->set_query_params($filler + ['id' => $other])
                    : $request->set_body_params($filler + ['id' => $other]);

                $response = rest_do_request($request);
                $data = $response->get_data();
                $label = "{$method} {$route} with a second id in the {$where}";

                $this->assertSame(400, $response->get_status(), $label);
                $this->assertSame('rest_invalid_param', $data['code'] ?? null, $label);
                $this->assertArrayHasKey('id', $data['data']['params'] ?? [], $label);
                $checked++;
            }

            // The positive control, for the reads (a write would be carried
            // out): the same request without the second id is answered.
            if ($method === 'GET') {
                $request = new WP_REST_Request($method, $path);
                $request->set_query_params($filler);
                $this->assertNotSame(400, rest_do_request($request)->get_status(), "{$method} {$route} alone");
                $controls++;
            }
        }

        $this->assertGreaterThanOrEqual(4, $controls, 'the reads were answered without a second id');

        $this->assertGreaterThanOrEqual(30, $checked, 'requests were sent');
        $this->assertSame(
            ['Other', 'Real'],
            array_column((new FolderService())->tree('attachment'), 'name'),
            'neither folder was touched'
        );
    }

    /**
     * @test
     *
     * With the argument in place no request with two ids reaches a handler,
     * so a handler that went back to `$request['id']` would pass every test
     * that sends requests. Asserted by name instead: nothing under
     * includes/Rest reads `id` from the request's parameters.
     */
    public function no_controller_reads_the_id_from_the_parameters(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/includes/Rest/*.php');
        $this->assertNotEmpty($files);

        $offenders = [];
        $controllers = 0;

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            // Code only: the trait's own docblock explains the hazard by name.
            $code = implode('', array_map(
                static fn ($token): string => is_array($token)
                    ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1])
                    : $token,
                token_get_all($source)
            ));

            if (str_contains($code, 'register_rest_route') || str_contains($code, '$this->route(')) {
                $controllers++;
            }

            if (preg_match('/\$request\s*\[\s*[\'"]id[\'"]\s*\]|get_param\(\s*[\'"]id[\'"]\s*\)/', $code)) {
                $offenders[] = basename($file);
            }
        }

        $this->assertGreaterThanOrEqual(5, $controllers, 'the controllers were read');
        $this->assertSame([], $offenders, 'read the route with RouteId::routeId(), never $request[\'id\']');
    }

    /**
     * @test
     *
     * The audit's reproduction. Someone who organises and deletes Posts
     * folders and cannot reach media at all — a Contributor with two boxes
     * ticked — names a media folder in a second `id`.
     */
    public function a_second_id_reaches_no_folder_of_a_type_the_person_cannot(): void
    {
        $media = $this->folder('Media folder');
        $child = (function () use ($media): int {
            $request = new WP_REST_Request('POST', self::NS . '/folders');
            $request->set_param('name', 'Media child');
            $request->set_param('parent_id', $media);

            return (int) rest_do_request($request)->get_data()['data']['id'];
        })();
        $posts = $this->folder('Posts folder', 'post');

        wp_set_current_user($this->factory->user->create(['role' => 'editor']));
        add_filter(
            'folderfolio_user_can',
            static fn (bool $allowed, string $ability, string $type): bool => $type === 'attachment' ? false : $allowed,
            10,
            3
        );
        add_filter(
            'folderfolio_user_can_use_folders',
            static fn (bool $allowed, string $type): bool => $type === 'attachment' ? false : $allowed,
            10,
            2
        );

        $send = function (string $method, string $path, array $query = [], array $body = []): int {
            $request = new WP_REST_Request($method, self::NS . $path);
            $request->set_query_params($query);
            $request->set_body_params($body);

            return rest_do_request($request)->get_status();
        };

        // The preconditions: asked honestly, media is refused; their own is not.
        $this->assertSame(403, $send('GET', "/folders/{$media}"));
        $this->assertSame(403, $send('DELETE', "/folders/{$media}", ['children' => 'cascade']));
        $this->assertSame(200, $send('GET', "/folders/{$posts}"));

        // A route id that names no folder, the type borrowed from object_type.
        $this->assertNotSame(200, $send('GET', '/folders/0', ['id' => $media, 'object_type' => 'post']));
        $this->assertNotSame(200, $send('GET', '/folders/0/attachments', ['id' => $media, 'object_type' => 'post']));
        $this->assertNotSame(200, $send('GET', '/folders/0/ancestors', ['id' => $child, 'object_type' => 'post']));
        $this->assertNotSame(200, $send('POST', '/folders/0', [], ['id' => $media, 'name' => 'Taken', 'object_type' => 'post']));
        $this->assertNotSame(200, $send('DELETE', '/folders/0', ['id' => $media, 'children' => 'cascade', 'object_type' => 'post']));

        // A route id that names a folder of theirs.
        $this->assertNotSame(200, $send('GET', "/folders/{$posts}", ['id' => $media]));
        $this->assertNotSame(200, $send('POST', "/folders/{$posts}", [], ['id' => $media, 'name' => 'Taken']));
        $this->assertNotSame(200, $send('POST', "/folders/{$posts}/move", [], ['id' => $child, 'parent_id' => null]));
        $this->assertNotSame(200, $send('DELETE', "/folders/{$posts}", ['id' => $media, 'children' => 'cascade']));

        remove_all_filters('folderfolio_user_can');
        remove_all_filters('folderfolio_user_can_use_folders');
        wp_set_current_user($this->admin);

        $tree = (new FolderService())->tree('attachment');
        $this->assertSame(['Media folder'], array_column($tree, 'name'), 'the media folder is there, under its own name');
        $this->assertSame(['Media child'], array_column($tree[0]['children'], 'name'), 'and so is its child, where it was');
        $this->assertSame(['Posts folder'], array_column((new FolderService())->tree('post'), 'name'));
    }
}
