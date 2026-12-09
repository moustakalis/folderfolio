#!/usr/bin/env python3
"""
Reads that write — security audit, phase 5.

    tests/security/reads-that-write.py <site-dir>

**The rig only**, with real sessions (see rig.py). A GET is what a page
elsewhere can make a signed-in person's browser send without knowing
anything: a link, a redirect, an image. So every GET the plugin answers is
sent as a plain GET — no nonce, nothing a foreign page could not write — and
the plugin's whole state is hashed before and after each one.

  1. every admin screen the plugin touches, and the front page
  2. every GET route, with the session's own nonce (what the rail sends):
     which of the plugin's *reads* write at all
  3. `post-new.php?folderfolio_folder=N`, as each person — which filed the
     new auto-draft until G1 was fixed, and must file nothing now; and the
     same address with the nonce the person's own list screen was handed,
     which is how *Add New* inside a folder files it
  4. the ZIP: its summary and the download itself
  5. the schema upgrade on admin_init: who can set it off

It prints what moved. What is *known* to move is listed in KNOWN with the
reason it is allowed to; anything else that moves is a fault and exits 1.
"""
import glob, json, os, re, sys

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig

rig = Rig(sys.argv[1])
F, M, S, P = (rig.manifest[k] for k in ('folders', 'media', 'smart', 'posts'))
faults = []

# A GET that is allowed to change something, and why. The key is matched
# against the request's label; the value is the parts of the state it may move.
KNOWN = {
    'index.php': {'posts'},                     # core's Quick Draft makes an auto-draft
    'GET /': {'posts'},                         # a block theme's navigation fallback, once
    'GET post.php': {'posts'},                  # the block editor's global-styles post, once
    'folderfolio_smart=%d' % S['large']: {'options', 'post meta'},   # the size index, once: FileSizes::backfill()
    'smart/%d' % S['large']: {'options', 'post meta'},
    'smart': {'options', 'post meta'},
    'post-new.php': {'posts'},                  # core's auto-draft, and nothing of the plugin's (G1, fixed)
    'the download': {'post meta'},              # each file's CRC, kept for the next download
}


def watch(label, send, allowed=None):
    before = rig.state()
    status, headers, body = send()
    after = rig.state()
    moved = {k for k in before if before[k] != after[k]}
    allowed = set(allowed or ())
    for key, parts in KNOWN.items():
        if key in label:
            allowed |= parts
    extra = moved - allowed
    if extra:
        faults.append(f'{label}: moved {", ".join(sorted(extra))}')
    print(f'  {label:<64} {status}  {"moved: " + ", ".join(sorted(moved)) if moved else ""}')
    return status, headers, body, moved


admin = rig.session('sec_admin')
nonce = admin.rest_nonce()

print('1. screens, as an administrator, each a plain GET')
for path in [
    '/wp-admin/index.php', '/wp-admin/upload.php', '/wp-admin/upload.php?mode=list', '/wp-admin/upload.php?mode=grid',
    f'/wp-admin/upload.php?mode=list&folderfolio_folder={F["brand"]}',
    f'/wp-admin/upload.php?mode=list&folderfolio_smart={S["images"]}',
    f'/wp-admin/upload.php?mode=list&folderfolio_smart={S["large"]}',
    f'/wp-admin/upload.php?mode=list&folderfolio_smart={S["large"]}&again=1',
    f'/wp-admin/edit.php?folderfolio_folder={F["posts_root"]}', '/wp-admin/edit.php?post_type=page',
    '/wp-admin/admin.php?page=folderfolio', '/wp-admin/admin.php?page=folderfolio&tab=roles',
    '/wp-admin/admin.php?page=folderfolio&tab=status', '/wp-admin/admin.php?page=folderfolio&tab=import',
    '/wp-admin/admin.php?page=folderfolio&folderfolio-done=saved', '/wp-admin/admin.php?page=folderfolio&tab=status&folderfolio-done=orphans&folderfolio-count=7',
    '/wp-admin/plugins.php', '/wp-admin/profile.php', '/wp-admin/media-new.php',
    f'/wp-admin/post.php?post={P["published"]}&action=edit', '/',
]:
    label = 'GET ' + path.replace('/wp-admin/', '')
    if path.endswith('&again=1'):
        watch(label, lambda p=path: admin.send('GET', p), allowed=set())   # the index is built once
        KNOWN.pop('folderfolio_smart=%d' % S['large'], None)
    else:
        watch(label, lambda p=path: admin.send('GET', p))

print('2. the plugin\'s own GET routes, with the session\'s nonce')
status, _, index = rig.session().send('GET', '/wp-json/folderfolio/v1')
for route, spec in json.loads(index)['routes'].items():
    if route == '/folderfolio/v1' or not any('GET' in e['methods'] for e in spec['endpoints']):
        continue
    path = route
    for pattern, value in ((r'/smart/\(\?P<id>', S['large']), (r'/attachments/\(\?P<id>', M['author_1']), (r'/import/\(\?P<source>', 'filebird'), (r'/folders/\(\?P<id>', F['brand'])):
        if re.search(pattern, path):
            path = re.sub(r'\(\?P<\w+>[^)]*\)', str(value), path, count=1)
    locks = set(glob.glob('/tmp/folderfolio-zip-*'))
    watch('GET ' + path.replace('/folderfolio/v1', ''), lambda p=path: admin.send('GET', '/wp-json' + p, headers={'X-WP-Nonce': nonce}))
    made = set(glob.glob('/tmp/folderfolio-zip-*')) - locks
    if made:
        print(f'  {"":<64}      and {len(made)} empty lock file(s) in the temporary directory')

print('3. post-new.php with a folder in its address — lead 18, G1')
FILED = ('global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_attachment_folders a '
         'JOIN {$wpdb->posts} p ON p.ID = a.attachment_id WHERE p.post_status = \'auto-draft\'");')
editor = rig.session('sec_editor')
editor_nonce = editor.rest_nonce()


def tree_count(folder):
    _, _, body = editor.send('GET', '/wp-json/folderfolio/v1/folders?object_type=post&counts=direct', headers={'X-WP-Nonce': editor_nonce})
    found = {}

    def walk(nodes):
        for node in nodes:
            found[node['id']] = node.get('count')
            walk(node.get('children', []))

    walk(json.loads(body)['data'])
    return found.get(folder)


start = int(rig.eval(FILED))
count_before = tree_count(F['posts_root'])
filed_by = {}
for who in ('sec_subscriber', 'sec_contributor', 'sec_author', 'sec_editor', 'sec_admin'):
    session = rig.session(who)
    before = int(rig.eval(FILED))
    watch(f'{who}: GET post-new.php?folderfolio_folder={F["posts_root"]}', lambda s=session: s.send('GET', f'/wp-admin/post-new.php?folderfolio_folder={F["posts_root"]}'))
    filed_by[who] = int(rig.eval(FILED)) - before
author = rig.session('sec_author')
before = int(rig.eval(FILED))
watch('sec_author: the same, at a media folder', lambda: author.send('GET', f'/wp-admin/post-new.php?folderfolio_folder={F["brand"]}'), allowed={'posts'})
watch('sec_author: the same, at a folder that is not', lambda: author.send('GET', '/wp-admin/post-new.php?folderfolio_folder=99999'), allowed={'posts'})
wrong = int(rig.eval(FILED)) - before

# The control: the same address as the rail writes it, with the nonce the
# person's own list screen carries. This one is meant to file.
_, _, screen = author.send('GET', '/wp-admin/edit.php')
handed = re.search(r'"newPostNonce":"([0-9a-f]+)"', screen)
before = int(rig.eval(FILED))
if handed:
    watch('sec_author: with the nonce from their own Posts screen',
          lambda: author.send('GET', f'/wp-admin/post-new.php?folderfolio_folder={F["posts_root"]}&folderfolio_nonce={handed.group(1)}'),
          allowed={'posts', 'folderfolio_attachment_folders'})
with_nonce = int(rig.eval(FILED)) - before
other = rig.session('sec_editor')
before = int(rig.eval(FILED))
if handed:
    watch('sec_editor: with sec_author\'s nonce',
          lambda: other.send('GET', f'/wp-admin/post-new.php?folderfolio_folder={F["posts_root"]}&folderfolio_nonce={handed.group(1)}'),
          allowed={'posts'})
borrowed = int(rig.eval(FILED)) - before
_, _, items = editor.send('GET', f'/wp-json/folderfolio/v1/folders/{F["posts_root"]}/attachments', headers={'X-WP-Nonce': editor_nonce})
print(f'     auto-drafts filed by a plain GET: {filed_by}; at the wrong folder: {wrong}')
print(f'     with the nonce from the person\'s own list screen: {with_nonce}; with somebody else\'s: {borrowed}')
print(f'     the folder\'s count in the tree: {count_before} before, {tree_count(F["posts_root"])} after; '
      f'GET /folders/{F["posts_root"]}/attachments now lists {json.loads(items)["data"]["count"]}')
if wrong:
    faults.append('post-new.php filed a draft into a folder of another type, or one that is not')
if any(filed_by.values()) or borrowed:
    faults.append('post-new.php filed a draft without the nonce of the person it was opened as (G1)')
if not handed:
    faults.append('the Posts screen handed sec_author no newPostNonce')
elif with_nonce != 1:
    faults.append('post-new.php with the list screen\'s own nonce did not file the draft')

print('4. the ZIP')
author_nonce = author.rest_nonce()
_, _, body, _ = watch('sec_author: GET /folders/%d/zip (the summary)' % F['brand'], lambda: author.send('GET', f'/wp-json/folderfolio/v1/folders/{F["brand"]}/zip', headers={'X-WP-Nonce': author_nonce}))
url = json.loads(body)['data']['url'].replace(rig.base, '')
watch('sec_author: the download', lambda: author.send('GET', url))
watch('sec_author: the download, again', lambda: author.send('GET', url), allowed=set())
KNOWN.pop('the download')

print('5. the schema upgrade on admin_init — who can set it off')
version = rig.eval('echo get_option("folderfolio_db_version");')
RESET = 'update_option("folderfolio_db_version", "0.0.1"); delete_transient("folderfolio_upgrading");'
for label, session, path in (
    ('signed out: GET /', rig.session(), '/'),
    ('signed out: GET wp-login.php', rig.session(), '/wp-login.php'),
    ('signed out: GET admin-ajax.php', rig.session(), '/wp-admin/admin-ajax.php?action=nothing'),
    ('signed out: GET admin-post.php', rig.session(), '/wp-admin/admin-post.php?action=nothing'),
    ('subscriber: GET profile.php', rig.session('sec_subscriber'), '/wp-admin/profile.php'),
):
    rig.eval(RESET)
    status, _, _ = session.send('GET', path)
    now = rig.eval('echo get_option("folderfolio_db_version");')
    print(f'  {label:<64} {status}  {"the upgrade ran" if now == version else "nothing"}')
rig.eval(f'update_option("folderfolio_db_version", "{version}"); delete_transient("folderfolio_upgrading");')

print('FAULTS:' if faults else 'Nothing moved that is not listed in KNOWN.')
for fault in faults:
    print('  -', fault)
sys.exit(1 if faults else 0)
