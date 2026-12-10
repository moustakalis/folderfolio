#!/usr/bin/env python3
"""
The public surface — security audit, phase 7.

    tests/security/public.py <site-dir>

**The rig only.** What a visitor who is not signed in, and a Contributor, can
get out of the plugin: the gallery (block, shortcode, and the block renderer
the editor uses), and the folder filter on WordPress's own queries.

  1. One folder holding an image in every state a file can be in — loose,
     attached to a published post, a draft, a pending, a private, a
     password-protected, a scheduled and a binned one, itself private,
     itself binned, itself behind a password, attached to a post of a type
     that is not public, to a parent that is gone — and what each door shows
     of it to a visitor: the block in a post, the shortcode by id and by
     path, the post's rendered content over REST, the feed, the search page.
     Beside it, what WordPress itself shows a visitor of the same files.
  2. The attributes, every way they can be wrong.
  3. A Contributor: the block renderer for every folder, and a shortcode
     with a guessed path in a draft of their own.
  4. The filter: every query a visitor can cause, with the folder
     parameters on it every way a request can carry them, and a logger on
     `posts_clauses` that writes a line whenever the filter would act.
  5. What a page with a gallery of a very large folder costs a visitor,
     what the same costs when a Contributor asks the block renderer for it,
     and — behind nginx and PHP-FPM, when they are installed — whether the
     site answers while four of those run.

**It adds 100,000 attachment rows and 2,000 folders by SQL.** Rebuild the
rig afterwards. A part can be run alone: `public.py <site> doors,filter`
(doors, attributes, contributor, filter, cost).

Exits 1 when a door shows a visitor a file WordPress would not, when the
filter acts for a visitor, or when a page is over the budget.
"""
import json, os, re, statistics, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig

rig = Rig(sys.argv[1])
ONLY = set(sys.argv[2].split(',')) if len(sys.argv) > 2 else None
API = '/wp-json'
SECONDS = 2.0
problems = []


def last(out):
    return json.loads(out.splitlines()[-1])


def want(part):
    return ONLY is None or part in ONLY


# A post type that is not public, and the logger. Written beside the rig's
# own mu-plugin, and taken away at the end.
MU = rig.dir + '/wp-content/mu-plugins/p7.php'
LOG = rig.dir + '/wp-content/p7-reach.log'
open(MU, 'w').write(r'''<?php
add_action('init', function () {
    register_post_type('p7_hidden', ['label' => 'P7 hidden', 'public' => false, 'supports' => ['title', 'editor']]);
});
add_filter('posts_clauses', function ($clauses, $query) {
    $sql = $clauses['join'] . $clauses['where'] . $clauses['orderby'];
    $set = [];
    foreach (['folderfolio_folder', 'folderfolio_smart', 'folderfolio_smart_rules', 'folderfolio_order'] as $var) {
        $value = $query->get($var);
        if ('' !== $value && null !== $value && [] !== $value) { $set[$var] = $value; }
    }
    if ($set || false !== strpos($sql, 'folderfolio_') || false !== strpos($sql, 'ff_size') || false !== strpos($sql, 'ff_file')) {
        file_put_contents(WP_CONTENT_DIR . '/p7-reach.log', wp_json_encode(['how' => $_SERVER['REQUEST_METHOD'] ?? 'cli', 'uri' => $_SERVER['REQUEST_URI'] ?? '', 'user' => get_current_user_id(), 'vars' => $set]) . "\n", FILE_APPEND);
    }
    return $clauses;
}, 99, 2);
''')

FIXTURE = r'''
global $wpdb;
$admin = (int) get_user_by('login', 'sec_admin')->ID; wp_set_current_user($admin);
$f = $wpdb->prefix . 'folderfolio_folders';
if ((int) $wpdb->get_var("SELECT COUNT(*) FROM {$f} WHERE name = 'P7 public'") > 0) { echo get_option('p7_fixture'); return; }
$src = %d; $file = get_post_meta($src, '_wp_attached_file', true); $meta = wp_get_attachment_metadata($src); $mime = get_post_mime_type($src);
$svc = new FolderFolio\Domain\FolderService();
$root = $svc->create(['name' => 'P7 public'])->id; $inner = $svc->create(['name' => 'P7 inner', 'parent_id' => $root])->id;
$nothing = $svc->create(['name' => 'P7 nothing public'])->id; $many = $svc->create(['name' => 'P7 many'])->id;
$parent = fn (string $status, string $type = 'post', array $extra = []): int => (int) wp_insert_post(['post_title' => "p7 parent {$status} {$type}", 'post_status' => $status, 'post_type' => $type, 'post_content' => 'x', 'post_author' => $admin] + $extra);
$image = function (string $name, int $on = 0, array $extra = []) use ($file, $meta, $mime, $admin): int {
    $id = (int) wp_insert_attachment(['post_title' => $name, 'post_excerpt' => "caption of {$name}", 'post_mime_type' => $mime, 'post_status' => 'inherit', 'post_author' => $admin] + $extra, $file, $on);
    wp_update_attachment_metadata($id, $meta); update_post_meta($id, '_wp_attachment_image_alt', $name);
    return $id;
};
$binned = $parent('publish'); $binnedDraft = $parent('draft');
$ids = [
    'p7-loose' => $image('p7-loose'),
    'p7-on-publish' => $image('p7-on-publish', $parent('publish')),
    'p7-on-draft' => $image('p7-on-draft', $parent('draft')),
    'p7-on-pending' => $image('p7-on-pending', $parent('pending')),
    'p7-on-private' => $image('p7-on-private', $parent('private')),
    'p7-on-password' => $image('p7-on-password', $parent('publish', 'post', ['post_password' => 'p7pw'])),
    'p7-on-future' => $image('p7-on-future', $parent('future', 'post', ['post_date' => '2031-01-01 00:00:00', 'post_date_gmt' => '2031-01-01 00:00:00'])),
    'p7-on-binned' => $image('p7-on-binned', $binned),
    'p7-on-binned-draft' => $image('p7-on-binned-draft', $binnedDraft),
    'p7-on-hidden-type-draft' => $image('p7-on-hidden-type-draft', $parent('draft', 'p7_hidden')),
    'p7-on-private-page' => $image('p7-on-private-page', $parent('private', 'page')),
    'p7-on-book' => $image('p7-on-book', $parent('publish', 'sec_book')),
    'p7-on-hidden-type' => $image('p7-on-hidden-type', $parent('publish', 'p7_hidden')),
    'p7-own-password' => $image('p7-own-password', 0, ['post_password' => 'p7pw']),
    'p7-own-private' => $image('p7-own-private'),
    'p7-own-binned' => $image('p7-own-binned'),
    'p7-on-gone' => $image('p7-on-gone'),
    'p7-hostile' => $image('p7-hostile'),
];
wp_trash_post($binned); wp_trash_post($binnedDraft);
$wpdb->update($wpdb->posts, ['post_status' => 'private'], ['ID' => $ids['p7-own-private']]);
$wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => $ids['p7-own-binned']]);
$wpdb->update($wpdb->posts, ['post_parent' => 99999999], ['ID' => $ids['p7-on-gone']]);
$wpdb->update($wpdb->posts, ['post_excerpt' => 'P7CAPTION <script>p7xss()</script><img src=x onerror=p7xss()> "\' <b>bold</b>', 'post_title' => 'p7-hostile "><svg onload=p7xss()>'], ['ID' => $ids['p7-hostile']]);
update_post_meta($ids['p7-hostile'], '_wp_attachment_image_alt', 'p7-hostile');
clean_post_cache($ids['p7-hostile']);
$doc = (int) wp_insert_attachment(['post_title' => 'p7-document', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit', 'post_author' => $admin], get_post_meta(%d, '_wp_attached_file', true), 0);
$ids['p7-document'] = $doc;
$ids['p7-inner'] = $image('p7-inner');
foreach ($ids as $name => $id) { $svc->assignAttachments('p7-inner' === $name ? $inner : $root, [$id]); }
$svc->assignAttachments($nothing, [$ids['p7-on-draft'], $ids['p7-on-private'], $ids['p7-own-private'], $ids['p7-on-password']]);
// 520 more, for the cap: rows by SQL, the same file.
$first = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}") + 1; $posts = []; $metas = []; $files = [];
for ($i = 0; $i < 520; $i++) {
    $id = $first + $i;
    $posts[] = sprintf("(%%d, %%d, '2026-02-01 00:00:00', '2026-02-01 00:00:00', '', 'p7-many-%%d', '', 'inherit', 'closed', 'closed', 'p7-many-%%d', '2026-02-01 00:00:00', '2026-02-01 00:00:00', '', 0, '', 0, 'attachment', '%%s', '', '', '')", $id, $admin, $i, $i, esc_sql($mime));
    $metas[] = sprintf("(%%d, '_wp_attached_file', '%%s')", $id, esc_sql($file));
    $metas[] = sprintf("(%%d, '_wp_attachment_metadata', '%%s')", $id, esc_sql(serialize($meta)));
    $files[] = sprintf('(%%d, %%d, %%d)', $many, $id, $i);
}
$wpdb->query("INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, to_ping, pinged, post_password) VALUES " . implode(',', $posts));
$wpdb->query("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode(',', $metas));
$wpdb->query("INSERT INTO {$wpdb->prefix}folderfolio_attachment_folders (folder_id, attachment_id, sort_order) VALUES " . implode(',', $files));
wp_cache_flush(); wp_cache_set_last_changed('folderfolio');
$page = fn (string $title, string $content): int => (int) wp_insert_post(['post_title' => $title, 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => $admin, 'post_content' => $content]);
$pages = [
    'the block' => $page('p7page block', '<!-- wp:folderfolio/gallery {"folderIds":[' . $root . '],"includeDescendants":true} /-->'),
    'the block, expanding on click' => $page('p7page lightbox', '<!-- wp:folderfolio/gallery {"folderIds":[' . $root . '],"includeDescendants":true,"lightbox":true} /-->'),
    'the block, linked to the files' => $page('p7page linked', '<!-- wp:folderfolio/gallery {"folderIds":[' . $root . '],"includeDescendants":true,"linkTo":"media"} /-->'),
    'the block, in folder order' => $page('p7page ordered', '<!-- wp:folderfolio/gallery {"folderIds":[' . $root . '],"includeDescendants":true,"orderBy":"folder"} /-->'),
    'the shortcode, by id' => $page('p7page byid', '[folderfolio_gallery id="' . $root . '" subfolders="yes"]'),
    'the shortcode, by path' => $page('p7page bypath', '[folderfolio_gallery folder="P7 public" subfolders="yes" link="attachment"]'),
    'the shortcode, without subfolders' => $page('p7page flat', '[folderfolio_gallery folder="P7 public"]'),
    'a folder with nothing public' => $page('p7page nothing', '<p>P7NOTHING</p>[folderfolio_gallery folder="P7 nothing public" subfolders="yes"]'),
    'a folder of posts' => $page('p7page posts', '<p>P7POSTS</p>[folderfolio_gallery id="%d" subfolders="yes"]'),
];
$out = wp_json_encode(['root' => $root, 'inner' => $inner, 'nothing' => $nothing, 'many' => $many, 'ids' => $ids, 'pages' => $pages]);
update_option('p7_fixture', $out, false);
echo $out;
'''

media, folders = rig.manifest['media'], rig.manifest['folders']
fx = last(rig.eval(FIXTURE % (media['owner_1'], media['document'], folders['posts_drafts'])))
NAMES = {int(v): k for k, v in fx['ids'].items()}
anon = rig.session()


def get(session, path, headers=None):
    """GET, following the site's own redirects (a post's short address to its pretty one)."""
    answer = session.send('GET', path, headers=headers)
    for _ in range(3):
        to = answer[1].get('location', '')
        if answer[0] not in (301, 302) or not to.startswith(rig.base):
            break
        answer = session.send('GET', to[len(rig.base):], headers=headers)
    return answer


def shown(html):
    """The fixture's files an answer shows, by the alt text each carries."""
    return sorted(set(re.findall(r'alt=\\?"(p7-[a-z-]+)\\?"', html)))


def per_user(login):
    s = rig.session(login)
    return s, s.rest_nonce()


# ------------------------------------------------------------- 1. the doors
if want('doors'):
    print('1. One folder, a file in every state, and what a visitor is shown')
    status, _, body = get(anon, f'{API}/wp/v2/media?per_page=100&include=' + ','.join(map(str, NAMES)))
    core = sorted(NAMES[m['id']] for m in json.loads(body)) if status == 200 else []
    single = sorted(name for id_, name in NAMES.items() if get(anon, f'{API}/wp/v2/media/{id_}')[0] == 200)
    doors = {}
    for label, page in fx['pages'].items():
        status, _, html = get(anon, f'/?p={page}')
        doors[label] = shown(html)
        if 'nothing public' in label or 'of posts' in label:
            marker = 'P7NOTHING' if 'nothing' in label else 'P7POSTS'
            assert marker in html, label
            leaked = 'wp-block-folderfolio-gallery' in html
            print(f'   {label:<34} the page is there, and holds {"A GALLERY" if leaked else "no gallery, no folder name"}')
            if leaked or 'P7 nothing' in html.replace('P7NOTHING', ''):
                problems.append(f'{label}: something of the folder is on the page')
    status, _, body = get(anon, f'{API}/wp/v2/posts/{fx["pages"]["the block"]}')
    doors['the post over REST (content.rendered)'] = shown(json.loads(body)['content']['rendered'])
    doors['the feed'] = shown(get(anon, '/?feed=rss2')[2])
    doors['the search page'] = shown(get(anon, '/?s=p7page')[2])
    expected = doors['the block']
    for label, names in doors.items():
        if 'nothing' in label or 'of posts' in label:
            continue
        flat = 'without subfolders' in label
        same = names == ([n for n in expected if n != 'p7-inner'] if flat else expected) or names == []
        print(f'   {label:<34} {len(names):>2} files' + ('' if same else f'   NOT what the block shows: {sorted(set(names) ^ set(expected))}'))
    print('   the gallery shows:      ', ', '.join(expected))
    print('   it does not show:       ', ', '.join(sorted(set(fx['ids']) - set(expected))))
    print('   WordPress lists (REST): ', ', '.join(core))
    print('   WordPress, one by one:  ', ', '.join(single))
    rig.eval("update_option('wp_attachment_pages_enabled', 1);")
    pages = sorted(name for id_, name in NAMES.items() if (lambda r: r[0] == 200 and 'p7-' in r[2])(get(anon, f'/?attachment_id={id_}')))
    rig.eval("update_option('wp_attachment_pages_enabled', 0);")
    print('   WordPress, a page each: ', ', '.join(pages), '  (attachment pages switched on for the question, and off again)')
    beyond = sorted(set(expected) - set(single))
    print('   shown by the gallery and not readable over REST by a visitor:', beyond or 'none')
    nowhere = sorted(set(expected) - set(single) - set(pages))
    print('   shown by the gallery and by neither:', nowhere or 'none')
    if nowhere:
        problems.append(f'the gallery shows a visitor what WordPress would not, by REST or by a page: {nowhere}')
    print('   readable from WordPress and not in the gallery:', sorted(set(single) - set(expected) - {'p7-document'}) or 'none')
    plain = get(anon, f'/?p={rig.manifest["posts"]["published"]}')[2]
    with_one = get(anon, f'/?p={fx["pages"]["the shortcode, by id"]}')[2]
    carries = sorted(set(re.findall(r'folderfolio[A-Za-z0-9_./-]*', with_one)))
    secrets = [w for w in ('folderFolio', 'restUrl', 'nonce', 'P7 public', 'P7 inner', 'data-folder') if w in with_one and w not in plain]
    print(f'   a page with no gallery carries the plugin\'s name {plain.count("folderfolio")} times; one with a gallery carries:', ', '.join(c for c in carries if 'p7' not in c)[:300])
    print('   and of a nonce, the REST address, a folder\'s name or id:', secrets or 'nothing')
    if secrets:
        problems.append(f'a public page carries {secrets}')
    html = ''.join(get(anon, f'/?p={p}')[2] for p in fx['pages'].values())
    raw = [needle for needle in ('<script>p7xss', 'onerror=p7xss', 'onload=p7xss') if needle in html]
    print('   the hostile caption and title, on every page:', 'escaped or removed' if not raw else f'RAW: {raw}', '(its text is there)' if 'P7CAPTION' in html else '(its caption is not on a page)')
    if raw:
        problems.append(f'a caption reached a page as markup: {raw}')
    print()

# -------------------------------------------------------- 2. the attributes
if want('attributes'):
    print('2. The attributes, every way they can be wrong (as a visitor, through the shortcode and the block)')
    FUZZ = r'''
    wp_set_current_user(0);
    $root = %d; $many = %d; $out = [];
    $see = function (string $label, callable $render) use (&$out) {
        try { $html = (string) $render(); } catch (\Throwable $e) { $out[] = [$label, 'THREW ' . get_class($e) . ': ' . $e->getMessage()]; return; }
        preg_match('/<ul[^>]*\sstyle="([^"]*)"/', $html, $style); preg_match('/<ul[^>]*\sclass="([^"]*)"/', $html, $class);
        $ok = '' === $html || (1 === preg_match('/^(margin-top:1px;)?--ff-gallery-columns:([1-8]);--ff-gallery-gap:(\d|[1-8]\d|9[0-6])px;?( margin-top:1px;)?$/', $style[1] ?? '') && '' !== ($class[1] ?? ''));
        // (Core writes a block's own margin before the plugin's two
        // properties on WordPress 7 and after them on 6.4; what it lets
        // through of a hostile one is `margin-top:1px` on both.)
        // Parsed, not searched: an attribute's escaped text is not an attribute.
        $raw = [];
        if ('' !== $html) {
            $dom = new DOMDocument(); @$dom->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
            foreach ($dom->getElementsByTagName('*') as $el) {
                if ('script' === strtolower($el->nodeName)) { $raw[] = 'script'; }
                foreach ($el->attributes as $at) {
                    if (0 === stripos($at->name, 'on')) { $raw[] = $at->name; }
                    if (in_array(strtolower($at->name), ['href', 'src'], true) && 0 === stripos(trim($at->value), 'javascript:')) { $raw[] = $at->name . '=javascript'; }
                }
            }
        }
        $out[] = [$label, substr_count($html, '<li '), $style[1] ?? '', $ok ? 'ok' : 'ODD', $raw ? 'RAW ' . implode(',', array_unique($raw)) : ''];
    };
    $block = fn (array $a) => fn () => FolderFolio\Blocks\Gallery::render($a + ['folderIds' => [$root]]);
    $code = fn (string $atts) => fn () => do_shortcode('[folderfolio_gallery id="' . $root . '" ' . $atts . ']');
    foreach ([
        'columns -5' => ['columns' => -5], 'columns 999' => ['columns' => 999], 'columns "x"' => ['columns' => 'x'], 'columns [1]' => ['columns' => [1]],
        'gap -1' => ['gap' => -1], 'gap 1e9' => ['gap' => 1000000000], 'gap "1;color:red"' => ['gap' => '1;color:red'],
        'limit -1' => ['limit' => -1], 'limit 2' => ['limit' => 2], 'limit 1e12' => ['limit' => 1000000000000], 'limit "x"' => ['limit' => 'x'],
        'orderBy sql' => ['orderBy' => 'post_title; DROP TABLE x'], 'orderBy array' => ['orderBy' => ['rand']], 'orderBy rand' => ['orderBy' => 'rand'],
        'order sql' => ['order' => 'asc, (SELECT 1)'], 'layout markup' => ['layout' => 'x" onload="p7xss()'],
        'linkTo script' => ['linkTo' => 'javascript:p7xss()'], 'linkTo array' => ['linkTo' => ['media']],
        'lightbox with a link' => ['lightbox' => true, 'linkTo' => 'media'],
        'folderIds strings' => ['folderIds' => ["{$root}", "{$root} OR 1=1", '-1', '1e3', 'x']],
        'folderIds nested' => ['folderIds' => [[$root], ['a' => $root]]], 'folderIds a string' => ['folderIds' => "{$root}"],
        'folderIds 10,000' => ['folderIds' => range(1, 10000)], 'folderIds none' => ['folderIds' => []],
        'className markup' => ['className' => 'x" onmouseover="p7xss()'], 'align markup' => ['align' => 'full" onload="p7xss()'],
        'style markup' => ['style' => ['spacing' => ['margin' => ['top' => '1px;background:url(javascript:p7xss())']]]],
    ] as $label => $attributes) { $see('block: ' . $label, $block($attributes)); }
    foreach ([
        'columns="-5"', 'columns="999"', 'gap="1;color:red"', 'limit="-1"', 'limit="2"', 'orderby="post_title; DROP"', 'order="x"',
        'layout="x&quot; onload=&quot;p7xss()"', 'link="javascript:p7xss()"', 'lightbox="yes" link="media"', 'subfolders="maybe"',
    ] as $atts) { $see('shortcode: ' . $atts, $code($atts)); }
    foreach (['folder="../../etc/passwd"', 'id="-1"', 'id="0"', 'id="' . $root . ' OR 1=1"', 'folder="P7 public" id="x"', 'folder=""', ''] as $atts) {
        $see('shortcode alone: ' . $atts, fn () => do_shortcode('[folderfolio_gallery ' . $atts . ']'));
    }
    $see('the cap: a folder of 520', fn () => FolderFolio\Blocks\Gallery::render(['folderIds' => [$many]]));
    $see('the cap, limit 9999', fn () => FolderFolio\Blocks\Gallery::render(['folderIds' => [$many], 'limit' => 9999]));
    $see('the cap, random', fn () => FolderFolio\Blocks\Gallery::render(['folderIds' => [$many], 'orderBy' => 'rand']));
    echo wp_json_encode($out);
    '''
    rows = last(rig.eval(FUZZ % (fx['root'], fx['many'])))
    odd = [r for r in rows if isinstance(r[1], str) or r[3] != 'ok' or r[4]]
    over = [r for r in rows if isinstance(r[1], int) and r[1] > 500]
    for r in rows:
        if r in odd or r in over or r[0].startswith('the cap') or 'limit' in r[0]:
            print(f'   {r[0]:<46} {r[1:]}')
    print(f'   {len(rows)} shapes: {len(rows) - len(odd)} rendered or rendered nothing, with a style of two whole numbers in range; {len(odd)} odd; {len(over)} over 500')
    if odd or over:
        problems.append(f'attributes: {[r[0] for r in odd + over]}')
    print()

# -------------------------------------------------------- 3. a Contributor
if want('contributor'):
    print('3. A Contributor (may write posts; may not upload, and has no folders)')
    con, con_nonce = per_user('sec_contributor')
    sub, sub_nonce = per_user('sec_subscriber')
    head = lambda nonce: {'X-WP-Nonce': nonce}
    print('   GET /folderfolio/v1/folders:', get(con, f'{API}/folderfolio/v1/folders', head(con_nonce))[0],
          '  GET /wp/v2/media?context=edit:', get(con, f'{API}/wp/v2/media?context=edit', head(con_nonce))[0])
    render = lambda s, n, q: get(s, f'{API}/wp/v2/block-renderer/folderfolio/gallery?context=edit&' + q, head(n) if n else None)
    q = lambda folder, deep=True: f'attributes[folderIds][0]={folder}' + ('&attributes[includeDescendants]=true' if deep else '')
    print('   the block renderer: a visitor', render(anon, None, q(fx['root']))[0], ' a Subscriber', render(sub, sub_nonce, q(fx['root']))[0],
          ' a Contributor', render(con, con_nonce, q(fx['root']))[0])
    status, _, body = render(con, con_nonce, q(fx['root']))
    names = shown(json.loads(body)['rendered']) if status == 200 else []
    print(f'   what it renders a Contributor of the folder: {len(names)} files, the same a visitor is shown' if names == shown(get(anon, f'/?p={fx["pages"]["the block"]}')[2]) else f'   NOT the visitor\'s set: {names}')
    all_folders = last(rig.eval("global $wpdb; echo wp_json_encode($wpdb->get_results(\"SELECT id, name, object_type FROM {$wpdb->prefix}folderfolio_folders ORDER BY id\", ARRAY_A));"))
    told = []
    for folder in all_folders:
        status, _, body = render(con, con_nonce, q(folder['id'], False))
        html = json.loads(body).get('rendered', '') if status == 200 else ''
        told.append((folder['name'], folder['object_type'], html.count('<li '), folder['name'] in html))
    some = [t for t in told if t[2]]
    print(f'   every folder by its id ({len(told)}): {len(some)} render files, {len(told) - len(some)} render nothing; a folder\'s name in what is rendered: {sum(1 for t in told if t[3])}')
    print('     render files:  ', ', '.join(f'{t[0]} ({t[2]})' for t in some))
    print('     render nothing:', ', '.join(t[0] for t in told if not t[2]))
    status, _, body = con.send('POST', f'{API}/wp/v2/posts', json_body={'title': 'p7 guesses', 'status': 'draft', 'content':
        '<p>G1</p>[folderfolio_gallery folder="P7 public"]<p>G2</p>[folderfolio_gallery folder="P7 nothing public"]<p>G3</p>[folderfolio_gallery folder="No such folder"]<p>G4</p>[folderfolio_gallery folder="P7 public/P7 inner"]<p>END</p>'},
        headers=head(con_nonce))
    assert status == 201, (status, body[:200])
    draft = json.loads(body)['id']
    html = get(con, f'/?p={draft}&preview=true')[2]
    parts = re.split(r'<p>(?:G\d|END)</p>', html)
    guesses = [len(shown(p)) for p in parts[1:5]] if len(parts) >= 6 else None
    print('   a draft of their own with four guessed paths, previewed — files under each:', dict(zip(['a folder with public files', 'a folder with nothing public', 'no such folder', 'a folder inside a folder'], guesses)) if guesses else 'the preview did not show the draft')
    visitor = get(anon, f'/?p={draft}&preview=true')
    print('   the same draft, asked for by a visitor:', visitor[0], 'and', len(shown(visitor[2])), 'files')
    con.send('DELETE', f'{API}/wp/v2/posts/{draft}?force=true', headers=head(con_nonce))
    print()

# ------------------------------------------------------------ 4. the filter
if want('filter'):
    print('4. The folder filter, on every query a visitor can cause')
    open(LOG, 'w').close()
    admin = rig.session('sec_admin')
    admin.send('GET', f'/wp-admin/upload.php?mode=list&folderfolio_folder={fx["root"]}')
    proof = open(LOG).read()
    print('   the logger, on an administrator\'s list filtered by a folder:', 'wrote' if 'folderfolio_folder' in proof else 'WROTE NOTHING', f'({len(proof.splitlines())} lines)')
    get(anon, f'/?p={fx["pages"]["the block, in folder order"]}')
    own = [json.loads(l) for l in open(LOG).read().splitlines()[len(proof.splitlines()):]]
    print('   and on a visitor\'s view of a gallery in folder order — the plugin\'s own use of it:', len(own), 'lines, for folders', sorted({str(e['vars'].get('folderfolio_folder')) for e in own}))
    assert 'folderfolio_folder' in proof, 'the logger does not see the filter act'
    open(LOG, 'w').close()
    rules = 'folderfolio_smart_rules[0][field]=name&folderfolio_smart_rules[0][op]=contains&folderfolio_smart_rules[0][value]=p7'
    # The plugin files by this variable itself: a gallery in folder order
    # asks WordPress for its folder's files through the same filter. So the
    # visitor's requests name a folder no page shows in folder order, and
    # only a query carrying *that* folder, Unassigned (0) or a smart
    # variable is the visitor's doing.
    theirs = fx['nothing']
    carried = [
        f'folderfolio_folder={theirs}', 'folderfolio_folder=0', 'folderfolio_smart=1', rules, f'folderfolio_order=custom&folderfolio_folder={theirs}',
        f'query[folderfolio_folder]={theirs}', f'filter[folderfolio_folder]={theirs}', f'folderfolio_folder[]={theirs}',
        f'post_type=attachment&folderfolio_folder={theirs}', f'post_type[]=attachment&folderfolio_folder={theirs}&post_status=inherit',
    ]

    def caused(lines):
        out = []
        for line in lines:
            entry = json.loads(line)
            v = entry['vars']
            if str(v.get('folderfolio_folder', '')) in (str(theirs), '0') or any(k in v for k in ('folderfolio_smart', 'folderfolio_smart_rules')):
                out.append(entry)
        return out
    places = ['/', '/?s=p7', '/?feed=rss2', '/?feed=comments-rss2', f'/?p={fx["pages"]["the block"]}', f'/?attachment_id={fx["ids"]["p7-loose"]}', '/?author=2', '/?m=2026',
              '/?post_type=sec_book', '/?post_type=attachment', '/wp-sitemap.xml', '/wp-sitemap-posts-post-1.xml', '/?rest_route=/wp/v2/media',
              f'{API}/wp/v2/media', f'{API}/wp/v2/posts', f'{API}/wp/v2/pages', f'{API}/wp/v2/search?search=p7', f'{API}/wp/v2/sec_book',
              '/wp-admin/admin-ajax.php?action=query-attachments', '/wp-admin/admin-ajax.php?action=folderfolio', '/wp-login.php', '/xmlrpc.php',
              '/wp-admin/upload.php', '/wp-admin/admin-post.php?action=folderfolio_download']
    sent, base = 0, {}
    for place in places:
        base[place] = get(anon, place)
        for extra in carried:
            joined = place + ('&' if '?' in place else '?') + extra
            status, _, body = get(anon, joined)
            sent += 1
            if place.startswith(f'{API}/wp/v2/media') and status == 200 and base[place][0] == 200:
                if [m['id'] for m in json.loads(body)] != [m['id'] for m in json.loads(base[place][2])]:
                    problems.append(f'the media list changed with {extra}')
            anon.send('POST', place, form=dict(urllib.parse.parse_qsl(extra)))
            anon.send('GET', place, headers={'Cookie': extra.replace('&', '; ')})
            sent += 2
    lines = open(LOG).read().splitlines()
    acted = caused(lines)
    print(f'   {sent} requests from a visitor — {len(places)} places, {len(carried)} ways to carry the parameters, in the address, the body and a cookie:')
    print(f'     the filter acted on a visitor\'s parameter {len(acted)} times ({len(lines)} lines in all, the rest the galleries on the pages asked for)')
    for entry in acted[:5]:
        print('     ', json.dumps(entry)[:200])
    if acted:
        problems.append(f'the filter acted on a visitor\'s parameter {len(acted)} times')
    # A Contributor, signed in, in the admin: the lists they can open.
    open(LOG, 'w').close()
    con = rig.session('sec_contributor')
    seen = {}
    for place in ['/wp-admin/edit.php', '/wp-admin/upload.php?mode=list', '/wp-admin/edit.php?post_type=page', '/wp-admin/edit.php?post_type=sec_book']:
        status = con.send('GET', place + ('&' if '?' in place else '?') + f'folderfolio_folder={folders["posts_drafts"]}')[0]
        seen[place] = status
    con.send('POST', '/wp-admin/admin-ajax.php', form={'action': 'query-attachments', f'query[folderfolio_folder]': str(fx['root'])})
    acted = [json.loads(l) for l in open(LOG).read().splitlines()]
    print('   a Contributor in the admin:', seen, '— the filter acted', len(acted), 'times', [a['uri'][:60] for a in acted][:3])
    # Rules that were never sanitised, put straight on a query: what reaches the database.
    RAW = r'''
    global $wpdb; $out = [];
    foreach ([
        'a name with a quote' => [['field' => 'name', 'op' => 'contains', 'value' => "P7CANARY' OR '1'='1"]],
        'a date with a quote' => [['field' => 'date', 'op' => 'after', 'value' => "2026-01-01' OR '1'='1"]],
        'a size that is not a number' => [['field' => 'size', 'op' => "> 0 OR 1=1 --", 'value' => '1 OR 1=1']],
        'an author that is not a number' => [['field' => 'author', 'op' => 'is', 'value' => '1 OR 1=1']],
        'a type nobody knows' => [['field' => 'type', 'op' => 'is', 'value' => "x' OR '1'='1"]],
        'a field nobody knows' => [['field' => "x' OR '1'='1", 'op' => 'is', 'value' => 'y']],
        'not a rule at all' => ['P7CANARY', 7, null],
        'filed, with a quote' => [['field' => 'filed', 'op' => "in' OR '1'='1", 'value' => "1 OR 1=1"]],
    ] as $label => $rules) {
        try {
            $q = new WP_Query(['post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 5, 'folderfolio_smart_rules' => $rules]);
            $sql = $q->request; $bad = (bool) preg_match("/OR '1'='1(?!\\\\)|OR 1=1/", preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $sql));
            $out[] = [$label, $bad ? 'IN THE SQL, UNQUOTED' : 'quoted, cast or dropped', $wpdb->last_error ? 'db error' : ''];
        } catch (\Throwable $e) { $out[] = [$label, 'threw ' . get_class($e), '']; }
    }
    echo wp_json_encode($out);
    '''
    for label, verdict, note in last(rig.eval(RAW)):
        print(f'   rules never sanitised — {label:<32} {verdict} {note}')
        if 'UNQUOTED' in verdict:
            problems.append(f'unsanitised rules reach SQL: {label}')
    print()

# -------------------------------------------------------------- 5. the cost
if want('cost'):
    print(f'5. What a page with a gallery of a large folder costs a visitor (budget {SECONDS:.0f} s, and an answer at 128 MB)')
    small = subprocess.Popen(['php', '-d', 'memory_limit=128M', '-S', '127.0.0.1:9422', 'router.php'], cwd=rig.dir, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(1.5)
    GROW = r'''
    global $wpdb; $want = %d; $admin = 1;
    $f = $wpdb->prefix . 'folderfolio_folders'; $a = $wpdb->prefix . 'folderfolio_attachment_folders';
    $big = (int) $wpdb->get_var("SELECT id FROM {$f} WHERE name = 'P7 large'");
    if (!$big) { wp_set_current_user((int) get_user_by('login', 'sec_admin')->ID); $big = (new FolderFolio\Domain\FolderService())->create(['name' => 'P7 large'])->id;
        $many = (int) $wpdb->get_var("SELECT id FROM {$f} WHERE name = 'P7 many'");
        $wpdb->query("INSERT INTO {$a} (folder_id, attachment_id, sort_order) SELECT {$big}, attachment_id, sort_order FROM {$a} WHERE folder_id = {$many}");
        wp_insert_post(['post_title' => 'p7page large', 'post_name' => 'p7page-large', 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1, 'post_content' => '<!-- wp:folderfolio/gallery {"folderIds":[' . $big . ']} /-->']);
        wp_insert_post(['post_title' => 'p7page large ordered', 'post_name' => 'p7page-large-ordered', 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1, 'post_content' => '<!-- wp:folderfolio/gallery {"folderIds":[' . $big . '],"orderBy":"folder"} /-->']);
        wp_insert_post(['post_title' => 'p7page large random', 'post_name' => 'p7page-large-random', 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1, 'post_content' => '<!-- wp:folderfolio/gallery {"folderIds":[' . $big . '],"orderBy":"rand","limit":12} /-->']);
    }
    $have = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$a} WHERE folder_id = {$big}");
    $first = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}") + 1; $posts = []; $files = [];
    for ($i = 0; $have + $i < $want; $i++) {
        $id = $first + $i;
        $posts[] = sprintf("(%%d, 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00', '', 'p7-large-%%d', '', 'inherit', 'closed', 'closed', 'p7-large-%%d', '2020-01-01 00:00:00', '2020-01-01 00:00:00', '', 0, '', 0, 'attachment', 'image/jpeg', '', '', '')", $id, $id, $id);
        $files[] = sprintf('(%%d, %%d, %%d)', $big, $id, 1000 + $have + $i);
        if (count($posts) >= 2000 || $have + $i + 1 >= $want) {
            $wpdb->query("INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, to_ping, pinged, post_password) VALUES " . implode(',', $posts));
            $wpdb->query("INSERT INTO {$a} (folder_id, attachment_id, sort_order) VALUES " . implode(',', $files)); $posts = []; $files = [];
        }
    }
    wp_cache_flush(); wp_cache_set_last_changed('folderfolio');
    echo wp_json_encode(['files' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$a} WHERE folder_id = {$big}"),
        'pages' => array_map('intval', $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_name LIKE 'p7page-large%%' ORDER BY ID"))]);
    '''

    def timed(base, path):
        runs = []
        for _ in range(3):
            start = time.time()
            try:
                with urllib.request.urlopen(base + path, timeout=300) as answer:
                    body = answer.read().decode('utf-8', 'replace'); status = answer.status
            except urllib.error.HTTPError as error:
                body, status = '', error.code
            runs.append(time.time() - start)
        return status, statistics.median(runs), body.count('wp-block-folderfolio-gallery__item')

    try:
        base_time = timed(rig.base, f'/?p={fx["pages"]["a folder with nothing public"]}')[1]
        print(f'   a page with no gallery on it: {base_time:.2f} s')
        for size in (520, 5000, 20000, 100000):
            state = last(rig.eval(GROW % size))
            for label, page in zip(('newest first', 'in folder order', 'twelve at random'), state['pages']):
                status, seconds, items = timed(rig.base, f'/?p={page}')
                at128 = timed('http://127.0.0.1:9422', f'/?p={page}')[0]
                over = seconds > SECONDS or status != 200 or at128 != 200
                print(f'   {state["files"]:>7,} files, {label:<17} {status} {seconds:5.2f} s, {items:>3} shown; at 128 MB: {at128}' + ('   OVER' if over else ''))
                if over:
                    problems.append(f'a gallery of {state["files"]:,} files, {label}: {seconds:.2f} s, {status}, {at128} at 128 MB')

        # The same, asked for by a Contributor: the block renderer takes any
        # folder, and up to fifty of them. And a folder of 2,000 subfolders.
        WIDE = r'''
        global $wpdb; $f = $wpdb->prefix . 'folderfolio_folders'; $a = $wpdb->prefix . 'folderfolio_attachment_folders';
        $big = (int) $wpdb->get_var("SELECT id FROM {$f} WHERE name = 'P7 large'"); $wide = (int) $wpdb->get_var("SELECT id FROM {$f} WHERE name = 'P7 wide'");
        if (!$wide) { wp_set_current_user((int) get_user_by('login', 'sec_admin')->ID); $wide = (new FolderFolio\Domain\FolderService())->create(['name' => 'P7 wide'])->id;
            $id = (int) $wpdb->get_var("SELECT MAX(id) FROM {$f}"); $rows = []; $files = []; $some = $wpdb->get_col("SELECT attachment_id FROM {$a} WHERE folder_id = {$big} LIMIT 2000");
            for ($i = 0; $i < 2000; $i++) { $me = ++$id; $rows[] = "({$me}, {$wide}, 'W-{$i}', 'w-{$i}', '/{$wide}/{$me}/', 1, 'attachment', {$i}, 1)"; $files[] = "({$me}, {$some[$i]}, 0)"; }
            $wpdb->query("INSERT INTO {$f} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows));
            $wpdb->query("INSERT INTO {$a} (folder_id, attachment_id, sort_order) VALUES " . implode(',', $files)); wp_cache_flush(); wp_cache_set_last_changed('folderfolio'); }
        echo wp_json_encode(['big' => $big, 'wide' => $wide]);
        '''
        ids = last(rig.eval(WIDE))

        def as_contributor(base, query, timeout=400):
            request = urllib.request.Request(f'{base}/wp-json/wp/v2/block-renderer/folderfolio/gallery?context=edit&{query}', headers={'X-FF-As': 'sec_contributor'})
            start = time.time()
            try:
                with urllib.request.urlopen(request, timeout=timeout) as answer:
                    return answer.status, time.time() - start, answer.read().decode('utf-8', 'replace').count('wp-block-folderfolio-gallery__item')
            except urllib.error.HTTPError as error:
                return error.code, time.time() - start, 0
            except Exception as error:
                return type(error).__name__, time.time() - start, 0

        print('   a Contributor, through the block renderer:')
        for label, query in (('2,000 subfolders, newest first', f'attributes[folderIds][0]={ids["wide"]}&attributes[includeDescendants]=true'),
                             ('2,000 subfolders, in folder order', f'attributes[folderIds][0]={ids["wide"]}&attributes[includeDescendants]=true&attributes[orderBy]=folder'),
                             ('100,000 files, in folder order', f'attributes[folderIds][0]={ids["big"]}&attributes[orderBy]=folder')):
            status, seconds, items = as_contributor(rig.base, query)
            print(f'     {label:<36} {status} {seconds:5.2f} s, {items} shown' + ('   OVER' if seconds > SECONDS else ''))
            if seconds > SECONDS:
                problems.append(f'a Contributor\'s render of {label}: {seconds:.2f} s')

        # Four of them at once, behind nginx and PHP-FPM with four workers
        # (PHP's own server does not hold a visitor back the way a pool does).
        import shutil, tempfile, threading
        if shutil.which('nginx') and shutil.which('php-fpm8.3'):
            work = tempfile.mkdtemp()
            open(work + '/fpm.conf', 'w').write(f'[global]\npid = {work}/fpm.pid\nerror_log = {work}/fpm.log\ndaemonize = yes\n[www]\nuser = {os.popen("id -un").read().strip()}\ngroup = {os.popen("id -gn").read().strip()}\nlisten = 127.0.0.1:9440\npm = static\npm.max_children = 4\nphp_admin_value[memory_limit] = 256M\n')
            open(work + '/nginx.conf', 'w').write('worker_processes 1;\npid %s/nginx.pid;\nerror_log %s/nginx.log;\nevents { worker_connections 256; }\nhttp {\n access_log off;\n client_body_temp_path %s/body; fastcgi_temp_path %s/fcgi; proxy_temp_path %s/proxy; uwsgi_temp_path %s/uwsgi; scgi_temp_path %s/scgi;\n server {\n  listen 127.0.0.1:9441; root %s; index index.php;\n  location / { try_files $uri $uri/ /index.php?$args; }\n  location ~ \\.php$ { include /etc/nginx/fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_param HTTP_HOST 127.0.0.1:9421; fastcgi_read_timeout 600; fastcgi_pass 127.0.0.1:9440; }\n }\n}\n' % (work, work, work, work, work, work, work, rig.dir))
            subprocess.run(['php-fpm8.3', '-R', '-y', work + '/fpm.conf'], stderr=subprocess.DEVNULL)
            subprocess.run(['nginx', '-c', work + '/nginx.conf'])
            time.sleep(1)
            pool = 'http://127.0.0.1:9441'

            def login_page(timeout):
                start = time.time()
                try:
                    with urllib.request.urlopen(pool + '/wp-login.php', timeout=timeout) as answer:
                        answer.read()
                        return f'{answer.status} after {time.time() - start:.1f} s'
                except Exception as error:
                    return f'NO ANSWER in {time.time() - start:.0f} s'

            try:
                print('   behind nginx and PHP-FPM, four workers — the login page, alone:', login_page(15))
                out = []
                heavy = f'attributes[folderIds][0]={ids["big"]}&attributes[orderBy]=folder'
                threads = [threading.Thread(target=lambda: out.append(as_contributor(pool, heavy))) for _ in range(4)]
                [t.start() for t in threads]
                time.sleep(3)
                during = login_page(15)
                [t.join() for t in threads]
                print('     while four of the Contributor\'s last request run:', during, '— the four took', ', '.join(f'{o[1]:.0f} s' for o in out))
                print('     afterwards:', login_page(15))
                if 'NO ANSWER' in during:
                    problems.append('four renders of a gallery in folder order stop a site with four workers')
            finally:
                for name in ('nginx.pid', 'fpm.pid'):
                    if os.path.exists(f'{work}/{name}'):
                        os.kill(int(open(f'{work}/{name}').read()), 15)
                shutil.rmtree(work, ignore_errors=True)
        else:
            print('   (nginx and php-fpm8.3 are not here: four at once was not sent)')
    finally:
        small.terminate()
    print()

for path in (MU, LOG):
    if os.path.exists(path):
        os.remove(path)
print('Unexpected:', problems or 'nothing')
sys.exit(1 if problems else 0)
