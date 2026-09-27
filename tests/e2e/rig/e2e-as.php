<?php
/**
 * Test sites only: act as another user for this request.
 *
 * roles.spec.ts needs an Editor, an Author, a Contributor and a Subscriber,
 * and neither the rig (e2e-login.php) nor Playground (`--login`) signs anyone
 * in but the administrator. So a request carrying the cookie `ff_e2e_as` is
 * answered as that user instead — no password, no login form, no session of
 * its own. The administrator's cookies still carry the request past
 * auth_redirect(); everything after it (capabilities, the REST nonce, what a
 * screen draws) is the other user's.
 *
 * Copied into mu-plugins by tests/e2e/rig/setup.sh and written there by
 * global-setup.ts's Blueprint. Never shipped: tests/ is outside the ZIP.
 */

function folderfolio_e2e_as(): int
{
    $login = isset($_COOKIE['ff_e2e_as']) ? sanitize_user(wp_unslash((string) $_COOKIE['ff_e2e_as'])) : '';

    if ('' === $login || 'admin' === $login) {
        return 0;
    }

    $user = get_user_by('login', $login);

    return $user ? (int) $user->ID : 0;
}

// Every later ask of "who is this" — REST's nonce check included.
add_filter('determine_current_user', function ($id) {
    $as = folderfolio_e2e_as();

    return $as > 0 ? $as : $id;
}, 100);

// And after e2e-login.php, which sets the administrator outright at priority 0.
add_action('plugins_loaded', function () {
    $as = folderfolio_e2e_as();

    if ($as > 0) {
        wp_set_current_user($as);
    }
}, 1);
