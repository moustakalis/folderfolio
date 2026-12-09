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

then the files (6 to 10: two arrangements of one folder's files, the same
filing twice, one file moved two ways, files filed in a folder that is being
deleted), and then more than two at once (11 to 13: a ring of four moves,
one name six times, eight writes of every kind).

After each attempt the tree is checked from the database, not from an
answer: every parent exists, every path is its parent's path and its own id,
nobody is their own ancestor, no two siblings share a name, no file is
filed in a folder that does not exist. The script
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
$f = $wpdb->prefix . 'folderfolio_attachment_folders';
$wrong['filed nowhere'] = array_map('intval', $wpdb->get_col("SELECT DISTINCT a.folder_id FROM {$f} a LEFT JOIN {$t} t ON t.id = a.folder_id WHERE t.id IS NULL"));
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
        $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE id <> %d AND (name LIKE 'r1-%%' OR name LIKE 'r2-%%' OR name LIKE 'r3-%%' OR name LIKE 'r4-%%' OR name LIKE 'r5-%%' OR name LIKE 'r6-%%' OR name LIKE '%% copy%%')", $root));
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


# ------------------------------------------------------------------ the files
#
# The filing table: a row is a file in a folder, with its place there. Its
# key is the pair, so one file cannot be in one folder twice; what two
# requests can do is lose one of two arrangements, leave a file in two
# folders after two "move it here", or file into a folder that is going.

FILES = json.loads(rig.eval(r'''
$ids = [];
for ($i = 0; $i < 8; $i++) {
    $ids[] = wp_insert_attachment(['post_title' => "race file {$i}", 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_author' => 1]);
}
echo json_encode($ids);''').splitlines()[-1])


def filed(folder=None, file=None):
    """The filing rows, from the table: a folder's files in order, or a file's folders."""
    if folder is not None:
        php = f"SELECT attachment_id FROM {{$f}} WHERE folder_id = {int(folder)} ORDER BY sort_order, attachment_id"
    else:
        php = f"SELECT folder_id FROM {{$f}} WHERE attachment_id = {int(file)} ORDER BY folder_id"
    out = rig.eval("global $wpdb; $f = $wpdb->prefix . 'folderfolio_attachment_folders'; echo json_encode(array_map('intval', $wpdb->get_col(\"" + php + "\")));")
    return json.loads(out.splitlines()[-1])


def unfile():
    rig.eval("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders WHERE attachment_id IN (" + ','.join(map(str, FILES)) + ")\");")


def observe(label, each, what):
    """Like attempt(), for an outcome that is not a broken table: `each` answers (statuses, happened)."""
    global faults, noted
    happened, statuses, broke, sample = 0, {}, 0, None
    for n in range(ATTEMPTS):
        answer, it = each(n)
        key = ' + '.join(str(a[0]) for a in answer)
        statuses[key] = statuses.get(key, 0) + 1
        happened += 1 if it else 0
        now = wrong()
        if any(now.values()):
            broke += 1
            sample = sample or {k: v[:3] for k, v in now.items() if v}
            repair()
        unfile()
    faults += broke
    noted += happened
    print(f'  {label:<52} {broke:>3} of {ATTEMPTS} left the tables wrong; {happened} of {ATTEMPTS} {what}   answers: {statuses}')
    if sample:
        print(f'  {"":<52}     for instance {sample}')


noted = 0
print()
print(f'{ATTEMPTS} attempts each on the files')


def file_orders(n):
    folder = one.folder(f'r1-files{n}', root)
    assert one.send('POST', '/assignments', {'folder_id': folder, 'attachment_ids': FILES, 'mode': 'add'})[0] == 200
    assert one.send('POST', f'/folders/{folder}/files/order', {'ids': FILES, 'place': 'start'})[0] == 200
    was = filed(folder=folder)
    answer = together(lambda: one.send('POST', f'/folders/{folder}/files/order', {'ids': was[:2], 'place': 'end'}),
                      lambda: two.send('POST', f'/folders/{folder}/files/order', {'ids': was[6:], 'place': 'start'}))
    # Either order of the two, one after the other, is this arrangement.
    both = was[6:] + was[2:6] + was[:2]
    return answer, filed(folder=folder) != both


observe('6. two arrangements of one folder\'s files', file_orders, 'lost one of the two')


def same_filing(n):
    folder = one.folder(f'r2-into{n}', root)
    answer = together(lambda: one.send('POST', '/assignments', {'folder_id': folder, 'attachment_ids': FILES[:4], 'mode': 'add'}),
                      lambda: two.send('POST', '/assignments', {'folder_id': folder, 'attachment_ids': FILES[:4], 'mode': 'add'}))
    return answer, sorted(filed(folder=folder)) != sorted(FILES[:4]) or any(a[0] >= 500 for a in answer)


observe('7. the same files filed in one folder twice', same_filing, 'were not filed once each')


def two_homes(n):
    a, b = one.folder(f'r3-a{n}', root), one.folder(f'r3-b{n}', root)
    answer = together(lambda: one.send('POST', '/assignments', {'folder_id': a, 'attachment_ids': FILES[:1], 'mode': 'move'}),
                      lambda: two.send('POST', '/assignments', {'folder_id': b, 'attachment_ids': FILES[:1], 'mode': 'move'}))
    return answer, len(filed(file=FILES[0])) != 1


observe('8. one file moved into two folders', two_homes, 'left it in both, or in neither')


def from_one_to_two(n):
    src, a, b = (one.folder(f'r4-{k}{n}', root) for k in ('s', 'a', 'b'))
    assert one.send('POST', '/assignments', {'folder_id': src, 'attachment_ids': FILES[:1], 'mode': 'add'})[0] == 200
    answer = together(lambda: one.send('POST', '/assignments/move', {'source_folder_id': src, 'folder_id': a, 'attachment_ids': FILES[:1]}),
                      lambda: two.send('POST', '/assignments/move', {'source_folder_id': src, 'folder_id': b, 'attachment_ids': FILES[:1]}))
    # One after the other these leave it in both: the second finds it gone
    # from the source and files it all the same. What must not happen is the
    # file still in the source, or in neither.
    homes = filed(file=FILES[0])
    return answer, src in homes or not (a in homes or b in homes)


observe('9. one file moved out of a folder, two ways', from_one_to_two, 'left it in the source, or nowhere')


def into_the_going(n):
    folder = one.folder(f'r5-going{n}', root)
    answer = together(lambda: one.send('POST', '/assignments', {'folder_id': folder, 'attachment_ids': FILES, 'mode': 'add'}),
                      lambda: two.send('DELETE', f'/folders/{folder}?children=cascade'))
    return answer, False


observe('10. files filed in a folder being deleted', into_the_going, '—')

# ------------------------------------------------------- more than two at once
#
# Four people, and up to eight requests leaving together. The rig's server
# has four workers, so four run and the rest wait their turn behind them.

three, four = Person('sec_editor'), Person('sec_admin')
people = [one, two, three, four]
print()
print(f'{ATTEMPTS} attempts each, more than two requests at the same instant')


def ring(n):
    ids = [one.folder(f'r1-ring{n}-{k}', root) for k in range(4)]
    return together(*[
        (lambda k=k: people[k].send('POST', f'/folders/{ids[k]}/move', {'parent_id': ids[(k + 1) % 4]}))
        for k in range(4)
    ])


attempt('11. four folders, each moved under the next', ring)


def six_names(n):
    return together(*[
        (lambda k=k: people[k % 4].send('POST', '/folders', {'name': f'r2-six{n}', 'parent_id': root}))
        for k in range(6)
    ])


attempt('12. one name, made six times', six_names)


def everything(n):
    a, b, c, d = (one.folder(f'r6-{k}{n}', root) for k in 'abcd')
    kids = [one.folder(f'r6-{n}-{k}', c) for k in range(3)]
    return together(
        lambda: one.send('POST', f'/folders/{a}/move', {'parent_id': b}),
        lambda: two.send('POST', f'/folders/{b}/move', {'parent_id': a}),
        lambda: three.send('POST', '/folders', {'name': f'r6-new{n}', 'parent_id': d}),
        lambda: four.send('DELETE', f'/folders/{d}?children=cascade'),
        lambda: one.send('POST', '/folders/reorder', {'parent_id': c, 'ids': kids[::-1]}),
        lambda: two.send('POST', f'/folders/{c}/duplicate', {'parent_id': root}),
        lambda: three.send('POST', f'/folders/{kids[0]}/move', {'parent_id': a}),
        lambda: four.send('POST', '/folders/bulk', {'text': f'r6-bulk{n}/x\nr6-bulk{n}/y', 'parent_id': root}),
    )


attempt('13. eight writes of every kind', everything)

rig.eval("foreach (" + json.dumps(FILES) + " as $id) { wp_delete_attachment($id, true); }")
one.send('DELETE', f'/folders/{root}?children=cascade')
end = wrong()
print('The tree at the end:', 'sound' if not any(end.values()) else end)
sys.exit(1 if faults or any(end.values()) else 0)
