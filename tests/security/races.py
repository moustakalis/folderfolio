#!/usr/bin/env python3
"""
Two requests at once — security audit, phase 6.

    tests/security/races.py <site-dir> [attempts]

**The rig only.** Every structural write of the plugin asks its questions
first and writes afterwards. This sends pairs of requests that each pass
their own questions and together break what the questions were for, with
real sessions and nothing but timing: both leave at the same instant from
two threads, to a server with several workers (the rig starts four).

  1. two moves that make a cycle      A under B, and B under A
  2. two creates of one name          the same name, the same parent
  3. a create under a folder that is being deleted
  4. two orders for one level
  5. a move out of a folder that is being copied

After each attempt the tree is checked from the database, not from an
answer: every parent exists, every path is its parent's path and its own id,
nobody is their own ancestor, no two siblings share a name. The script
prints how many attempts of each kind left the tree wrong, and exits 1 if
any did.
"""
import json, sys, threading

sys.dont_write_bytecode = True
import os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig

rig = Rig(sys.argv[1])
ATTEMPTS = int(sys.argv[2]) if len(sys.argv) > 2 else 40
API = '/wp-json/folderfolio/v1'

# What is wrong with the tree, read from the tables.
CHECK = r'''
global $wpdb;
$t = $wpdb->prefix . 'folderfolio_folders';
$rows = $wpdb->get_results("SELECT id, parent_id, name, path, depth, object_type FROM {$t}", OBJECT_K);
$wrong = ['orphan' => [], 'path' => [], 'cycle' => [], 'twin' => []];
foreach ($rows as $id => $r) {
    $p = $r->parent_id === null ? null : (int) $r->parent_id;
    if ($p !== null && !isset($rows[$p])) { $wrong['orphan'][] = (int) $id; continue; }
    $expect = ($p === null ? '' : rtrim($rows[$p]->path, '/')) . '/' . $id . '/';
    if (rtrim($r->path, '/') !== rtrim($expect, '/')) { $wrong['path'][] = (int) $id; }
    $seen = []; $at = $p;
    while ($at !== null && isset($rows[$at])) {
        if ($at === (int) $id || isset($seen[$at])) { $wrong['cycle'][] = (int) $id; break; }
        $seen[$at] = true;
        $at = $rows[$at]->parent_id === null ? null : (int) $rows[$at]->parent_id;
    }
}
$twins = $wpdb->get_results("SELECT COALESCE(parent_id, 0) AS p, object_type, name, COUNT(*) AS n, GROUP_CONCAT(id) AS ids FROM {$t} GROUP BY COALESCE(parent_id, 0), object_type, name HAVING n > 1");
foreach ($twins as $twin) { $wrong['twin'][] = $twin->ids; }
echo json_encode($wrong);
'''


def wrong():
    return json.loads(rig.eval(CHECK).splitlines()[-1])


class Person:
    def __init__(self, login):
        self.session = rig.session(login)
        self.nonce = self.session.rest_nonce()

    def send(self, method, path, body=None):
        status, _, text = self.session.send(method, API + path, json_body=body, headers={'X-WP-Nonce': self.nonce})
        try:
            data = json.loads(text)
        except ValueError:
            data = {'raw': text[:200]}
        return status, data.get('data', data) if isinstance(data, dict) else data

    def folder(self, name, parent=None):
        status, data = self.send('POST', '/folders', {'name': name, **({'parent_id': parent} if parent else {})})
        assert status in (200, 201), (status, data)
        return data['id']


def together(*calls):
    """Run the calls at the same instant; their answers, in order."""
    gate = threading.Barrier(len(calls))
    answers = [None] * len(calls)

    def go(at, call):
        gate.wait()
        answers[at] = call()

    threads = [threading.Thread(target=go, args=(at, call)) for at, call in enumerate(calls)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    return answers


one, two = Person('sec_editor'), Person('sec_admin')
base = wrong()
assert not any(base.values()), f'the rig is not clean to begin with: {base}'
root = one.folder('Races')
faults = 0


def attempt(label, each):
    """Run `each(n)` ATTEMPTS times; it answers the statuses. Count what it broke."""
    global faults
    broke, statuses, sample = 0, {}, None
    for n in range(ATTEMPTS):
        answer = each(n)
        key = ' + '.join(str(a[0]) for a in answer)
        statuses[key] = statuses.get(key, 0) + 1
        now = wrong()
        if any(now.values()):
            broke += 1
            sample = sample or {k: v[:3] for k, v in now.items() if v}
            repair()
    faults += broke
    print(f'  {label:<52} {broke:>3} of {ATTEMPTS} left the tree wrong   answers: {statuses}')
    if sample:
        print(f'  {"":<52}     for instance {sample}')


def repair():
    """Take what the last attempt made back out, so the next starts clean."""
    rig.eval(r'''global $wpdb; $t = $wpdb->prefix . 'folderfolio_folders';
        $root = (int) $wpdb->get_var("SELECT id FROM {$t} WHERE name = 'Races' AND parent_id IS NULL");
        $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE id <> %d AND (name LIKE 'r1-%%' OR name LIKE 'r2-%%' OR name LIKE 'r3-%%' OR name LIKE 'r4-%%' OR name LIKE 'r5-%%' OR name LIKE '%% copy%%')", $root));
        wp_cache_set_last_changed('folderfolio');''')


print(f'{ATTEMPTS} attempts each, two requests at the same instant, as sec_editor and sec_admin')


def cycle(n):
    a, b = one.folder(f'r1-a{n}', root), one.folder(f'r1-b{n}', root)
    return together(lambda: one.send('POST', f'/folders/{a}/move', {'parent_id': b}),
                    lambda: two.send('POST', f'/folders/{b}/move', {'parent_id': a}))


attempt('1. A under B while B goes under A', cycle)


def twins(n):
    return together(lambda: one.send('POST', '/folders', {'name': f'r2-same{n}', 'parent_id': root}),
                    lambda: two.send('POST', '/folders', {'name': f'r2-same{n}', 'parent_id': root}))


attempt('2. one name, made twice', twins)


def orphan(n):
    parent = one.folder(f'r3-parent{n}', root)
    return together(lambda: one.send('POST', '/folders', {'name': f'r3-child{n}', 'parent_id': parent}),
                    lambda: two.send('DELETE', f'/folders/{parent}?children=cascade'))


attempt('3. a child made in a folder being deleted', orphan)


def orders(n):
    level = one.folder(f'r4-level{n}', root)
    ids = [one.folder(f'r4-{n}-{k}', level) for k in range(5)]
    return together(lambda: one.send('POST', '/folders/reorder', {'parent_id': level, 'ids': ids[::-1]}),
                    lambda: two.send('POST', '/folders/reorder', {'parent_id': level, 'ids': ids[2:] + ids[:2]}))


attempt('4. two orders for one level', orders)


def copy(n):
    source = one.folder(f'r5-src{n}', root)
    kids = [one.folder(f'r5-{n}-{k}', source) for k in range(4)]
    deep = one.folder(f'r5-{n}-deep', kids[0])
    return together(lambda: one.send('POST', f'/folders/{source}/duplicate', {}),
                    lambda: two.send('POST', f'/folders/{deep}/move', {'parent_id': root}))


attempt('5. a folder moved out of one being copied', copy)

one.send('DELETE', f'/folders/{root}?children=cascade')
end = wrong()
print('The tree at the end:', 'sound' if not any(end.values()) else end)
sys.exit(1 if faults or any(end.values()) else 0)
