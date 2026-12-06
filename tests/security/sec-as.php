<?php
/**
 * Security rig only: answer a request as one of the audit's people.
 *
 * Copied into mu-plugins by tests/security/setup.sh and by nothing else.
 * Never shipped: tests/ is outside the ZIP, and bin/build-zip.sh fails a
 * build that contains it.
 *
 * A request carrying the header `X-FF-As: <login>` is that user's. A login
 * that does not exist is nobody's — the request is anonymous, so a typo in a
 * test fails closed rather than quietly running as whoever the cookies say.
 * Without the header nothing changes, and a real session (wp-login.php, its
 * cookies, its nonces) behaves exactly as on any site — which is what the
 * forgery tests need.
 *
 * Because the identity does not come from a cookie, core's REST cookie check
 * asks for no nonce (`rest_cookie_check_errors()` only guards cookie
 * sessions). So a header request tests a route's permission callback and
 * nothing else; a nonce is tested with a real session.
 *
 * Three locks, all of which must hold, because this file is an
 * authentication bypass:
 * - `FF_SECURITY_RIG` is defined in wp-config.php (setup.sh writes it);
 * - the request comes from the loopback address;
 * - the site's own address is a loopback address.
 */

if (!defined('FF_SECURITY_RIG') || true !== FF_SECURITY_RIG) {
    return;
}

/**
 * @return int|null The user id to answer as, 0 for nobody, null when the
 *                  request does not ask.
 */
function folderfolio_sec_as(): ?int
{
    $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

    if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
        return null;
    }

    $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);

    if (!in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
        return null;
    }

    if (!isset($_SERVER['HTTP_X_FF_AS'])) {
        return null;
    }

    $login = sanitize_user(wp_unslash((string) $_SERVER['HTTP_X_FF_AS']), true);
    $user = '' !== $login ? get_user_by('login', $login) : false;

    return $user ? (int) $user->ID : 0;
}

add_filter('determine_current_user', static function ($id) {
    $as = folderfolio_sec_as();

    if (null === $as) {
        return $id;
    }

    return $as > 0 ? $as : false;
}, 100);

/*
 * A post type FolderFolio is never told about: public, with its own screen,
 * and not ticked under Settings → Folders for. "A type that exists and has
 * no folders" is one of the four the authorisation table asks about.
 */
add_action('init', static function (): void {
    register_post_type('sec_book', [
        'label' => 'Sec books',
        'public' => true,
        'show_ui' => true,
        'show_in_rest' => true,
        'supports' => ['title', 'editor', 'author'],
    ]);
});
