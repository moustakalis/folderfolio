#!/usr/bin/env python3
"""
What a request costs at the ceiling — security audit, phase 6.

    tests/security/ceiling.py <site-dir>

**The rig only: it adds 18,171 folders, 100,000 attachment rows and 100,000
filings to the site, by SQL.** Rebuild the rig afterwards.

20,000 folders is the most one tree may hold (`FolderLimit`; until the
audit's phase 6 nothing capped a tree at all, and finding L1 was an Author
making one too big to load). This measures, for the lowest role that can reach each one, what the
plugin's heaviest requests cost there: wall time over HTTP with a real
session (the median of three); whether the same request is answered by a PHP
with **128 MB**, PHP's own default (a second server on port 9422, where the
rig's own has 512 MB); and what it adds to the memory and the queries of one
PHP process.

The budget, stated before measuring: **2 seconds a request, and an answer
at 128 MB**, on this rig (php -S, MariaDB on the same machine). Anything
over is printed with OVER and the script exits 1.

Then it does what an Author can: folders through `/folders/bulk`, 500 lines
a request, until one is refused — which has to be at the limit, with the
tree still answering at 128 MB when it is full.
"""
import json, os, statistics, subprocess, sys, time, urllib.error, urllib.request

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig

rig = Rig(sys.argv[1])
API = '/wp-json/folderfolio/v1'
SECONDS, MEGABYTES = 2.0, 128
SMALL = 'http://127.0.0.1:9422'

# The same site behind a PHP with 128 MB. A request there is somebody's by
# the rig's own header: this server is asked only whether it can answer.
small = subprocess.Popen(['php', '-d', f'memory_limit={MEGABYTES}M', '-S', '127.0.0.1:9422', 'router.php'],
                         cwd=rig.dir, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1.5)


def at_128(login, method, path, body=None):
    request = urllib.request.Request(SMALL + API + path, method=method, headers={'X-FF-As': login, 'Content-Type': 'application/json'},
                                     data=json.dumps(body).encode() if body is not None else None)
    try:
        with urllib.request.urlopen(request, timeout=120) as answer:
            answer.read()
            return answer.status
    except urllib.error.HTTPError as error:
        return error.code

FIXTURE = r'''
global $wpdb; $p = $wpdb->prefix; $f = $p . 'folderfolio_folders'; $a = $p . 'folderfolio_attachment_folders';
if ((int) $wpdb->get_var("SELECT COUNT(*) FROM {$f} WHERE name LIKE 'C-%'") > 0) { echo 'there'; return; }
$owner = (int) get_user_by('login', 'sec_owner')->ID;
$id = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$f}") + 1000;
$rows = []; $all = [];
$put = function () use (&$rows, $wpdb, $f) { if ($rows) { $wpdb->query("INSERT INTO {$f} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows)); $rows = []; } };
$add = function (?int $parent, string $path, int $depth, string $name, int $order) use (&$rows, &$id, &$all, $put, $owner) {
    $me = ++$id; $mine = $path . $me . '/';
    $rows[] = sprintf("(%d, %s, '%s', '%s', '%s', %d, 'attachment', %d, %d)", $me, $parent === null ? 'NULL' : $parent, $name, strtolower($name), $mine, $depth, $order, $owner);
    $all[] = $me; if (count($rows) >= 1000) { $put(); }
    return [$me, $mine];
};
for ($r = 0; $r < 170; $r++) {
    [$root, $rp] = $add(null, '/', 0, "C-root-$r", $r);
    for ($k = 0; $k < 10; $k++) {
        [$kid, $kp] = $add($root, $rp, 1, "C-kid-$r-$k", $k);
        for ($g = 0; $g < 9; $g++) { $add($kid, $kp, 2, "C-g-$r-$k-$g", $g); }
    }
}
// One level of 1,000, for the reorder.
[$wide, $wp] = $add(null, '/', 0, 'C-wide', 999);
for ($k = 0; $k < 1000; $k++) { $add($wide, $wp, 1, "C-w-$k", $k); }
$put();
// 100,000 attachment rows, and each filed once.
$first = (int) $wpdb->get_var("SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}") + 1; $posts = []; $files = []; $n = count($all);
for ($i = 0; $i < 100000; $i++) {
    $pid = $first + $i;
    $posts[] = sprintf("(%d, %d, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '', 'ceiling %d', '', 'inherit', 'closed', 'closed', 'ceiling-%d', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '', 0, '', 0, 'attachment', 'image/jpeg', '', '', '')", $pid, $owner, $i, $i);
    $files[] = sprintf('(%d, %d)', $all[$i % $n], $pid);
    if (count($posts) >= 2000) {
        $wpdb->query("INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, to_ping, pinged, post_password) VALUES " . implode(',', $posts));
        $wpdb->query("INSERT INTO {$a} (folder_id, attachment_id) VALUES " . implode(',', $files)); $posts = []; $files = [];
    }
}
wp_cache_flush(); wp_cache_set_last_changed('folderfolio');
echo json_encode(['wide' => $wide, 'root' => $all[0]]);
'''

INSIDE = r'''
wp_set_current_user(get_user_by('login', '%s')->ID);
$r = new WP_REST_Request('%s', '/folderfolio/v1%s');
foreach (json_decode('%s', true) as $k => $v) { $r->set_param($k, $v); }
global $wpdb; $q = $wpdb->num_queries; gc_collect_cycles(); memory_reset_peak_usage(); $base = memory_get_usage();
$out = rest_do_request($r); $json = wp_json_encode(rest_get_server()->response_to_data($out, false));
echo json_encode(['status' => $out->get_status(), 'mb' => (int) round((memory_get_peak_usage() - $base) / 1048576), 'queries' => $wpdb->num_queries - $q]);
'''

print('building the fixture (18,171 folders, 100,000 files filed)…')
made = rig.eval(FIXTURE).splitlines()[-1]
ids = json.loads(rig.eval(r'''global $wpdb; $f = $wpdb->prefix . 'folderfolio_folders';
    echo json_encode(['wide' => (int) $wpdb->get_var("SELECT id FROM {$f} WHERE name = 'C-wide'"), 'root' => (int) $wpdb->get_var("SELECT id FROM {$f} WHERE name = 'C-root-0'"),
    'kids' => array_map('intval', $wpdb->get_col("SELECT id FROM {$f} WHERE name LIKE 'C-w-%' ORDER BY sort_order")), 'folders' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$f}")]);''').splitlines()[-1])
print(f'  {ids["folders"]:,} folders on the site')

people = {}


def person(login):
    if login not in people:
        session = rig.session(login)
        people[login] = (session, session.rest_nonce())
    return people[login]


over = 0


def measure(label, login, method, path, body=None, once=False):
    global over
    session, nonce = person(login)
    walls, status = [], None
    for _ in range(1 if once else 3):
        started = time.time()
        status, _, text = session.send(method, API + path, json_body=body, headers={'X-WP-Nonce': nonce})
        walls.append(time.time() - started)
    wall = statistics.median(walls)
    inside, little = {'mb': '—', 'queries': '—'}, '—'
    if not once:
        route, _, query = path.partition('?')
        params = dict(body or {})
        params.update(dict(pair.split('=') for pair in query.split('&') if pair))
        inside = json.loads(rig.eval(INSIDE % (login, method, route, json.dumps(params).replace("'", "\\'"))).splitlines()[-1])
        little = at_128(login, method, path, body)
    flag = ''
    if wall > SECONDS or (little != '—' and little != status):
        flag, over = '  OVER', over + 1
    print(f'  {label:<46} {login:<12} {status}  {wall:6.2f} s  {str(little):>6}  +{str(inside["mb"]):>3} MB  {str(inside["queries"]):>5} queries  {len(text) / 1024:8.0f} KB{flag}')
    return status, text


print(f'the budget: {SECONDS:.0f} s a request, and an answer from a PHP with {MEGABYTES} MB')
print(f'  {"request":<46} {"as":<12} code    wall  at 128  memory        queries      answer')
measure('GET /folders (the tree, counts as the site has)', 'sec_author', 'GET', '/folders')
measure('GET /folders?counts=inherited', 'sec_author', 'GET', '/folders?counts=inherited')
measure('GET /counts', 'sec_author', 'GET', '/counts')
measure('GET /folders/{root}/attachments + descendants', 'sec_author', 'GET', f'/folders/{ids["root"]}/attachments?include_descendants=1')
measure('GET /folders/{root}/zip (the summary)', 'sec_author', 'GET', f'/folders/{ids["root"]}/zip')
measure('POST /smart/preview, name contains "ceil"', 'sec_author', 'POST', '/smart/preview', {'rules': [{'field': 'name', 'op': 'contains', 'value': 'ceil'}]})
measure('POST /smart/preview, filed nowhere', 'sec_author', 'POST', '/smart/preview', {'rules': [{'field': 'filed', 'op': 'none', 'value': ''}]})
lines = '\n'.join(f'Ceiling bulk/{n // 25}/{n}' for n in range(500))
measure('POST /folders/bulk/plan, 500 lines', 'sec_author', 'POST', '/folders/bulk/plan', {'text': lines})
measure('POST /folders/bulk, 500 lines', 'sec_author', 'POST', '/folders/bulk', {'text': lines}, once=True)
measure('POST /folders/reorder, 1,000 ids', 'sec_editor', 'POST', '/folders/reorder', {'parent_id': ids['wide'], 'ids': ids['kids'][::-1]}, once=True)
measure('POST /folders/{wide}/duplicate (1,001 folders)', 'sec_editor', 'POST', f'/folders/{ids["wide"]}/duplicate', {}, once=True)
measure('POST /folders/{root}/duplicate with files', 'sec_editor', 'POST', f'/folders/{ids["root"]}/duplicate', {'with_files': True}, once=True)

# What an Author can do, with the abilities an Author has by default: folders,
# 500 lines a request and then one at a time, until one is refused. That has
# to be at the limit, and the full tree has to answer at 128 MB.
session, nonce = person('sec_author')
started, requests, status, body = time.time(), 0, 201, ''
while status in (200, 201) and requests < 120:
    lines = '\n'.join(f'Author made {requests}/{n // 20}/{n}' for n in range(500))
    status, _, body = session.send('POST', API + '/folders/bulk', json_body={'text': lines}, headers={'X-WP-Nonce': nonce})
    requests += 1
singles, one = 0, 201
while one in (200, 201) and singles < 2000:
    one, _, body = session.send('POST', API + '/folders', json_body={'name': f'Author one more {singles}'}, headers={'X-WP-Nonce': nonce})
    singles += 1
total = int(rig.eval('global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_folders WHERE object_type = \'attachment\'");'))
print(f'  as sec_author, {requests} requests of 500 lines and {singles} of one, in {time.time() - started:.0f} s: {total:,} media folders; the last answered {one}')
print(f'    {body[:200]}')
tree, counts = at_128('sec_admin', 'GET', '/folders'), at_128('sec_admin', 'GET', '/counts')
print(f'  GET /folders for an administrator at {MEGABYTES} MB with the tree full: {tree}; GET /counts: {counts}')
if tree != 200 or counts != 200 or total > 20000 or 'folderfolio_too_many_folders' not in body:
    over += 1
small.kill()
sys.exit(1 if over else 0)
