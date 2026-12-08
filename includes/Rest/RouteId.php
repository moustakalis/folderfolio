<?php

declare(strict_types=1);

namespace FolderFolio\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use WP_REST_Request;

/**
 * The id a route names, and nothing else by that name.
 *
 * `$request['id']` is `get_param('id')`, and core answers that from the JSON
 * body, then the form body, then the query string, and only then from the
 * route. So on `/folders/12`, a request that also sends `id=40` has two ids:
 * the route's, and the one every `$request['id']` reads.
 *
 * The security audit of December 2026 (S1) found what that costs when two
 * pieces of code read different ones: the permission callback asked about the
 * route's folder — which review M1 had rightly pinned to the route — and the
 * handler then renamed, moved or deleted the other one. On the audit's test
 * site a Contributor who could not open the media library, given Organise and
 * Delete for Posts folders, deleted a media folder that way.
 *
 * Two things hold it shut, and either alone would:
 *
 * - `routeId()` is the only way this namespace reads a route's id, in a
 *   permission callback and in a handler alike. It reads the route.
 * - `route()` registers every `{id}` route with an `id` argument whose
 *   validation refuses a request whose `id`, wherever it was put, is not the
 *   route's. Core validates arguments before it asks for permission, so such
 *   a request is answered 400 and reaches neither.
 *
 * `RouteIdTest` walks every registered route of the namespace that has an
 * `{id}` and sends it a second one; a route added later without `route()`
 * fails there.
 */
trait RouteId
{
    /**
     * The `{id}` in the route's own path; 0 when the route has none.
     */
    protected function routeId(WP_REST_Request $request): int
    {
        $id = $request->get_url_params()['id'] ?? 0;

        return is_scalar($id) ? absint($id) : 0;
    }

    /**
     * `register_rest_route()`, with the route's `{id}` pinned.
     *
     * @param array<int|string, mixed> $args One endpoint, or a list of them —
     *                                       the two shapes core accepts.
     */
    protected function route(string $namespace, string $route, array $args): void
    {
        if (str_contains($route, '(?P<id>')) {
            $args = isset($args['callback'])
                ? $this->pinRouteId($args)
                : array_map(
                    fn (mixed $endpoint): mixed => is_array($endpoint) && isset($endpoint['callback'])
                        ? $this->pinRouteId($endpoint)
                        : $endpoint,
                    $args
                );
        }

        register_rest_route($namespace, $route, $args);
    }

    /**
     * Validation for the `id` argument: the request's `id` is the route's.
     *
     * With no second `id` in the request, `$value` *is* the route's, and this
     * is a comparison of a thing with itself.
     */
    public function isRouteId(mixed $value, WP_REST_Request $request): bool
    {
        return is_scalar($value)
            && ctype_digit((string) $value)
            && (int) $value === $this->routeId($request);
    }

    /**
     * @param array<string, mixed> $endpoint
     * @return array<string, mixed>
     */
    private function pinRouteId(array $endpoint): array
    {
        $args = is_array($endpoint['args'] ?? null) ? $endpoint['args'] : [];
        $args['id'] = ['required' => true, 'validate_callback' => [$this, 'isRouteId']];
        $endpoint['args'] = $args;

        return $endpoint;
    }
}
