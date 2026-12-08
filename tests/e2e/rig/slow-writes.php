<?php
/**
 * Rig only: every FolderFolio write answers late.
 *
 * A browser test that clicks and then looks at the server — reads a folder
 * back, or reloads — is racing the write its click started. On a fast machine
 * the write wins every time and the test is green; on a slow runner it loses
 * now and then, and the failure is put down to the runner. Two tests in the
 * suite did that (rail.spec's keyboard menu, marks.spec's lock) and one of
 * them failed in CI on 8 Dec 2026, passing on its retry.
 *
 * With every write this many milliseconds late the race is lost every time,
 * so the suite finds such a test by failing it:
 *
 *   E2E_SLOW_WRITES=700 WP_CORE=… bash tests/e2e/rig/setup.sh
 *   WP_BASE_URL=http://127.0.0.1:9411 npx playwright test --retries=0
 *
 * Nothing but tests/e2e/rig/setup.sh installs this, and only when asked.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_filter('rest_pre_dispatch', static function ($result, $server, $request) {
    if ('GET' !== $request->get_method() && str_starts_with($request->get_route(), '/folderfolio/v1/')) {
        usleep(1000 * __MS__);
    }

    return $result;
}, 10, 3);
