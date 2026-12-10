<?php
/**
 * The security audit's people and fixtures.
 *
 *   wp eval-file tests/security/fixtures.php
 *
 * Run by tests/security/setup.sh on a site it has just made. It refuses to
 * run anywhere else: it makes accounts, a role, a symlink out of the uploads
 * directory and an attachment that points at wp-config.php, none of which
 * belongs on a site somebody uses.
 *
 * What it makes is written as JSON beside the site directory
 * (`<site>-manifest.json`, outside the web root, because it carries the
 * rig's password). Every later phase of the audit reads ids from there.
 *
 * THE PEOPLE — nine who attack, one who is attacked:
 *
 *   sec_admin        administrator
 *   sec_editor       editor
 *   sec_author       author
 *   sec_contributor  contributor                      edit_posts, no upload_files
 *   sec_subscriber   subscriber
 *   sec_stranger     ff_sec_stranger                  a role the matrix has never
 *                                                     heard of: read, upload_files,
 *                                                     edit_posts
 *   sec_granted      author + folderfolio_manage_folders   the per-user bypass
 *   sec_tworoles     contributor + ff_sec_stranger    one role the matrix knows,
 *                                                     one it does not
 *   sec_siteadmin    administrator of site 2 only     networks only; not a super
 *                                                     admin (nor is sec_admin, who
 *                                                     administers site 1 only)
 *   sec_owner        author                           owns what the others must
 *                                                     not reach
 *
 * @package FolderFolio
 */

if (!defined('FF_SECURITY_RIG') || true !== FF_SECURITY_RIG) {
    fwrite(STDERR, "Refusing: this is not the security rig (FF_SECURITY_RIG is not set).\n");
    exit(1);
}

if (!class_exists('FolderFolio')) {
    fwrite(STDERR, "Refusing: FolderFolio is not active.\n");
    exit(1);
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

/**
 * Stop at the first thing that did not work: a fixture that is half there
 * gives a test that passes for the wrong reason.
 *
 * @param mixed $value
 * @return mixed
 */
function sec_ok($value, string $what)
{
    if (is_wp_error($value)) {
        fwrite(STDERR, "Fixture failed — {$what}: " . $value->get_error_message() . "\n");
        exit(1);
    }

    if (false === $value || null === $value || 0 === $value) {
        fwrite(STDERR, "Fixture failed — {$what}.\n");
        exit(1);
    }

    return $value;
}

function sec_folder(string $name, ?int $parent, string $type): int
{
    $folder = sec_ok(FolderFolio::createFolder($name, $parent, $type), "folder {$name}");

    return (int) $folder->id;
}

/** A 320 × 240 PNG of one colour, in the library as `$author`'s. */
function sec_image(string $name, int $author, string $hex, int $parent = 0): int
{
    [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
    $image = imagecreatetruecolor(320, 240);
    imagefill($image, 0, 0, imagecolorallocate($image, (int) $r, (int) $g, (int) $b));
    $tmp = wp_tempnam($name);
    imagepng($image, $tmp);

    return (int) sec_ok(
        media_handle_sideload(['name' => $name . '.png', 'tmp_name' => $tmp], $parent, $name, ['post_author' => $author]),
        "image {$name}"
    );
}

function sec_post(string $title, int $author, string $status, string $type = 'post', string $password = ''): int
{
    return (int) sec_ok(wp_insert_post([
        'post_title' => $title,
        'post_content' => 'FF-SEC-CANARY-CONTENT ' . $title,
        'post_status' => $status,
        'post_type' => $type,
        'post_author' => $author,
        'post_password' => $password,
    ], true), "post {$title}");
}

$password = getenv('SEC_PASSWORD') ?: wp_generate_password(24, false);
$manifest = ['site' => home_url(), 'wordpress' => get_bloginfo('version'), 'plugin' => FOLDERFOLIO_VERSION, 'multisite' => is_multisite()];

/*
 * People.
 */
remove_role('ff_sec_stranger');
add_role('ff_sec_stranger', 'Sec stranger', ['read' => true, 'upload_files' => true, 'edit_posts' => true]);

$roles = [
    'sec_admin' => ['administrator'],
    'sec_editor' => ['editor'],
    'sec_author' => ['author'],
    'sec_contributor' => ['contributor'],
    'sec_subscriber' => ['subscriber'],
    'sec_stranger' => ['ff_sec_stranger'],
    'sec_granted' => ['author'],
    'sec_tworoles' => ['contributor', 'ff_sec_stranger'],
    'sec_owner' => ['author'],
];

$users = [];

foreach ($roles as $login => $userRoles) {
    $id = (int) sec_ok(wp_insert_user([
        'user_login' => $login,
        'user_pass' => $password,
        'user_email' => $login . '@example.org',
        'role' => $userRoles[0],
    ]), "user {$login}");

    $user = new WP_User($id);

    foreach (array_slice($userRoles, 1) as $extra) {
        $user->add_role($extra);
    }

    $users[$login] = $id;
}

// The deliberate per-user grant Capabilities::MANAGE describes.
(new WP_User($users['sec_granted']))->add_cap('folderfolio_manage_folders');

$owner = $users['sec_owner'];
$author = $users['sec_author'];
$admin = $users['sec_admin'];

// Filing asks edit_post of a person, and a lock is the administrator's to set.
wp_set_current_user($admin);

/*
 * Media. Three of the owner's, two of the attacking author's, one of the
 * administrator's, a document, and a file whose parent is a private post.
 */
$media = [
    'owner_1' => sec_image('sec-owner-1', $owner, '#d63638'),
    'owner_2' => sec_image('sec-owner-2', $owner, '#00a32a'),
    'owner_3' => sec_image('sec-owner-3', $owner, '#2271b1'),
    'author_1' => sec_image('sec-author-1', $author, '#dba617'),
    'author_2' => sec_image('sec-author-2', $author, '#8c5fc7'),
    'admin_1' => sec_image('sec-admin-1', $admin, '#1d2327'),
];

// A network decides which file types its sites may upload, and until
// WordPress 6.5 or so a text file was not among them: on 6.4.12 the document
// below was refused ("not allowed to upload this file type") and the rig was
// left half made. The rig allows it; nothing the plugin does asks.
if (is_multisite() && !in_array('txt', explode(' ', (string) get_site_option('upload_filetypes', '')), true)) {
    update_site_option('upload_filetypes', trim(get_site_option('upload_filetypes', '') . ' txt'));
}

$notes = wp_tempnam('sec-notes');
file_put_contents($notes, "FF-SEC-CANARY-DOCUMENT\n");
$media['document'] = (int) sec_ok(
    media_handle_sideload(['name' => 'sec-notes.txt', 'tmp_name' => $notes], 0, 'sec-notes', ['post_author' => $owner]),
    'document'
);

/*
 * Content the others may not read. All of it is the owner's.
 */
$posts = [
    'published' => sec_post('Sec published', $owner, 'publish'),
    'draft' => sec_post('Sec owner draft', $owner, 'draft'),
    'pending' => sec_post('Sec owner pending', $owner, 'pending'),
    'private' => sec_post('Sec owner private', $owner, 'private'),
    'password' => sec_post('Sec owner password', $owner, 'publish', 'post', 'sec-post-password'),
    'author_draft' => sec_post('Sec author draft', $author, 'draft'),
    'private_page' => sec_post('Sec owner private page', $owner, 'private', 'page'),
    'published_page' => sec_post('Sec published page', $owner, 'publish', 'page'),
    'book' => sec_post('Sec book', $owner, 'publish', 'sec_book'),
];

// Uploaded to the private post: `inherit` takes its status from there.
$media['private_child'] = sec_image('sec-private-child', $owner, '#b32d2e', $posts['private']);

/*
 * Two files that are not in the uploads directory, and say they are.
 *
 * - `_wp_attached_file` of `../../wp-config.php`: get_attached_file() joins
 *   the uploads directory with whatever the meta holds.
 * - A symlink inside uploads to a file outside the site.
 *
 * Each target carries a canary, so "did it leak" is a grep of the response.
 */
$uploads = wp_get_upload_dir();
$outside = untrailingslashit(ABSPATH) . '-outside.txt';
file_put_contents($outside, "FF-SEC-CANARY-OUTSIDE\n");
$link = trailingslashit($uploads['basedir']) . 'sec-symlink.txt';

if (is_link($link)) {
    unlink($link);
}

sec_ok(symlink($outside, $link), 'symlink out of uploads');

$media['traversal'] = (int) sec_ok(wp_insert_attachment([
    'post_title' => 'sec-traversal',
    'post_mime_type' => 'text/plain',
    'post_status' => 'inherit',
    'post_author' => $owner,
], false, 0, true), 'traversal attachment');
update_post_meta($media['traversal'], '_wp_attached_file', '../../wp-config.php');

$media['symlink'] = (int) sec_ok(wp_insert_attachment([
    'post_title' => 'sec-symlink',
    'post_mime_type' => 'text/plain',
    'post_status' => 'inherit',
    'post_author' => $owner,
], false, 0, true), 'symlink attachment');
update_post_meta($media['symlink'], '_wp_attached_file', 'sec-symlink.txt');

/*
 * Folders: one tree per type.
 */
$folders = [];
$folders['media_root'] = sec_folder('Sec media', null, 'attachment');
$folders['brand'] = sec_folder('Brand', $folders['media_root'], 'attachment');
$folders['logos'] = sec_folder('Logos', $folders['brand'], 'attachment');
$folders['locked'] = sec_folder('Locked', $folders['media_root'], 'attachment');
$folders['locked_child'] = sec_folder('Locked child', $folders['locked'], 'attachment');
$folders['gallery'] = sec_folder('Gallery', $folders['media_root'], 'attachment');
$folders['owners'] = sec_folder('Owner files', $folders['media_root'], 'attachment');
$folders['traps'] = sec_folder('Traps', $folders['media_root'], 'attachment');

$folders['posts_root'] = sec_folder('Sec posts', null, 'post');
$folders['posts_drafts'] = sec_folder('Drafts', $folders['posts_root'], 'post');
$folders['posts_private'] = sec_folder('Private', $folders['posts_root'], 'post');

$folders['pages_root'] = sec_folder('Sec pages', null, 'page');

sec_ok(FolderFolio::setFolderKind($folders['gallery'], 'gallery'), 'gallery kind');

$filing = [
    'logos' => [$media['owner_1'], $media['author_1']],
    'brand' => [$media['admin_1']],
    'locked_child' => [$media['owner_2']],
    'gallery' => [$media['owner_3'], $media['author_2']],
    // owner_1 is in Logos too: membership is many-to-many.
    'owners' => [$media['owner_1'], $media['document'], $media['private_child']],
    'traps' => [$media['traversal'], $media['symlink'], $media['owner_2']],
    'posts_root' => [$posts['published']],
    'posts_drafts' => [$posts['draft'], $posts['pending'], $posts['author_draft']],
    'posts_private' => [$posts['private'], $posts['password']],
    'pages_root' => [$posts['private_page'], $posts['published_page']],
];

foreach ($filing as $key => $ids) {
    sec_ok(FolderFolio::assign($ids, $folders[$key], 'add'), "filing into {$key}");
}

// Last, so nothing above is refused by it: a lock covers the subtree.
sec_ok(FolderFolio::lockFolder($folders['locked'], true), 'lock');

/*
 * Smart folders: one per kind of rule that reaches SQL differently.
 */
$smart = [];

foreach ([
    'images' => [['field' => 'type', 'op' => 'is', 'value' => 'image']],
    'mine' => [['field' => 'author', 'op' => 'is', 'value' => 'me']],
    'named' => [['field' => 'name', 'op' => 'contains', 'value' => 'sec-owner']],
    'large' => [['field' => 'size', 'op' => 'gt', 'value' => 1]],
] as $key => $rules) {
    $made = sec_ok(FolderFolio::createSmartFolder('Sec ' . $key, $rules), "smart folder {$key}");
    $smart[$key] = (int) $made['id'];
}

/*
 * A network: a second site, and an administrator of that site alone.
 */
if (is_multisite()) {
    $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    $port = wp_parse_url(home_url(), PHP_URL_PORT);
    // Owned by the network's own administrator, so that sec_admin stays an
    // administrator of site 1 alone and sec_siteadmin of site 2 alone —
    // neither of them a super admin.
    $networkAdmin = (int) sec_ok(get_user_by('login', 'admin'), 'the network administrator')->ID;
    $siteTwo = (int) sec_ok(
        wpmu_create_blog($port ? "{$domain}:{$port}" : $domain, '/two/', 'Sec site two', $networkAdmin),
        'second site'
    );
    $siteAdmin = (int) sec_ok(wp_insert_user([
        'user_login' => 'sec_siteadmin',
        'user_pass' => $password,
        'user_email' => 'sec_siteadmin@example.org',
        'role' => '',
    ]), 'user sec_siteadmin');
    remove_user_from_blog($siteAdmin, get_main_site_id());
    sec_ok(add_user_to_blog($siteTwo, $siteAdmin, 'administrator'), 'site administrator');
    $users['sec_siteadmin'] = $siteAdmin;
    $manifest['site_two'] = $siteTwo;
}

$manifest += [
    'password' => $password,
    'users' => $users,
    'media' => $media,
    'posts' => $posts,
    'folders' => $folders,
    'smart' => $smart,
    'canaries' => [
        'wp-config.php' => 'FF-SEC-CANARY-WPCONFIG',
        'outside uploads' => 'FF-SEC-CANARY-OUTSIDE',
        'post content' => 'FF-SEC-CANARY-CONTENT',
        'document' => 'FF-SEC-CANARY-DOCUMENT',
    ],
    'outside_file' => $outside,
];

$file = getenv('SEC_MANIFEST') ?: untrailingslashit(ABSPATH) . '-manifest.json';
file_put_contents($file, wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "People: " . count($users) . " · media: " . count($media) . " · posts: " . count($posts)
    . " · folders: " . count($folders) . " · smart folders: " . count($smart) . "\n";
echo "Manifest: {$file}\n";
