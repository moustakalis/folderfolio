#!/usr/bin/env python3
"""
Where the tree stops answering — security audit, phase 6.

    tests/security/edge.py <site-dir> <megabytes> <step> <top> [files]

**The rig only: it adds folders by SQL, `step` at a time up to `top`, past
the limit a tree may hold** (`FolderLimit` is asked when a folder is made
through the plugin, not here). After each step it asks a PHP with
`megabytes` of memory (port 9423) for `GET /folders` and `GET /counts`, and
stops when neither answers. With `files`, the tree starts at 20,000 folders
with that many attachment rows filed in them.

Measured on 9 Dec 2026 at 256 MB, what core gives an admin screen: empty
folders, the tree answers at 70,000 and not at 72,000; with 100,000 files
filed, at 60,000 and not at 70,000 (the counts: 70,000 and not 80,000).
Rebuild the rig afterwards.
"""
import json, os, subprocess, sys, time, urllib.error, urllib.request
sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig
rig = Rig(sys.argv[1]); MB = int(sys.argv[2]); STEP = int(sys.argv[3]); TOP = int(sys.argv[4]); FILES = int(sys.argv[5]) if len(sys.argv) > 5 else 0
API = '/wp-json/folderfolio/v1'; PORT = 9423
srv = subprocess.Popen(['php', '-d', f'memory_limit={MB}M', '-S', f'127.0.0.1:{PORT}', 'router.php'], cwd=rig.dir, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1.5)
def ask(path):
    req = urllib.request.Request(f'http://127.0.0.1:{PORT}{API}{path}', headers={'X-FF-As': 'sec_admin'})
    t = time.time()
    try:
        with urllib.request.urlopen(req, timeout=300) as a:
            body = a.read(); return a.status, len(body), time.time() - t
    except urllib.error.HTTPError as e:
        return e.code, 0, time.time() - t
ADD = r'''
global $wpdb; $f = $wpdb->prefix . 'folderfolio_folders'; $n = %d;
$id = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$f}"); $rows = []; $made = 0;
while ($made < $n) {
    $root = ++$id; $rows[] = "({$root}, NULL, 'E-{$root}', 'e-{$root}', '/{$root}/', 0, 'attachment', 0, 1)"; $made++;
    for ($k = 0; $k < 9 && $made < $n; $k++) {
        $kid = ++$id; $rows[] = "({$kid}, {$root}, 'E-{$kid}', 'e-{$kid}', '/{$root}/{$kid}/', 1, 'attachment', {$k}, 1)"; $made++;
        for ($g = 0; $g < 9 && $made < $n; $g++) { $me = ++$id; $rows[] = "({$me}, {$kid}, 'E-{$me}', 'e-{$me}', '/{$root}/{$kid}/{$me}/', 2, 'attachment', {$g}, 1)"; $made++; }
    }
    if (count($rows) >= 1000) { $wpdb->query("INSERT INTO {$f} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows)); $rows = []; }
}
if ($rows) { $wpdb->query("INSERT INTO {$f} (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES " . implode(',', $rows)); }
wp_cache_flush(); wp_cache_set_last_changed('folderfolio');
echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$f}");
'''
FILE = r'''
global $wpdb; $f = $wpdb->prefix . 'folderfolio_folders'; $a = $wpdb->prefix . 'folderfolio_attachment_folders'; $n = %d;
$all = array_map('intval', $wpdb->get_col("SELECT id FROM {$f} WHERE object_type = 'attachment' ORDER BY id")); $c = count($all);
$first = (int) $wpdb->get_var("SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}") + 1; $posts = []; $files = [];
for ($i = 0; $i < $n; $i++) {
    $pid = $first + $i;
    $posts[] = sprintf("(%%d, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '', 'edge %%d', '', 'inherit', 'closed', 'closed', 'edge-%%d', '2026-01-01 00:00:00', '2026-01-01 00:00:00', '', 0, '', 0, 'attachment', 'image/jpeg', '', '', '')", $pid, $i, $i);
    $files[] = sprintf('(%%d, %%d)', $all[$i %% $c], $pid);
    if (count($posts) >= 2000 || $i === $n - 1) {
        $wpdb->query("INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, to_ping, pinged, post_password) VALUES " . implode(',', $posts));
        $wpdb->query("INSERT INTO {$a} (folder_id, attachment_id) VALUES " . implode(',', $files)); $posts = []; $files = [];
    }
}
wp_cache_flush(); wp_cache_set_last_changed('folderfolio'); echo 'filed';
'''
try:
    have = int(rig.eval(ADD % 0).splitlines()[-1])
    if FILES:
        rig.eval(ADD % max(0, 20000 - have)); rig.eval(FILE % FILES); have = int(rig.eval(ADD % 0).splitlines()[-1])
    print(f'{MB} MB; {FILES:,} files filed; starting at {have:,} folders', flush=True)
    while have < TOP:
        have = int(rig.eval(ADD % STEP).splitlines()[-1])
        tree = ask('/folders'); counts = ask('/counts')
        print(f'  {have:>8,} folders   /folders {tree[0]} {tree[1] / 1048576:6.1f} MB body {tree[2]:5.2f}s   /counts {counts[0]} {counts[2]:5.2f}s', flush=True)
        if tree[0] != 200 and counts[0] != 200:
            break
finally:
    srv.terminate()
