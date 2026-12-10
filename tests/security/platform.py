#!/usr/bin/env python3
"""
The platform — security audit, phase 8.

    tests/security/platform.py <site-dir> <network-dir> [parts]

**The rig only**, and two of them: a single site and a network of two
(`SEC_MULTISITE=1 SEC_PORT=9422 SEC_DB=wp_sec_ms … setup.sh <network-dir>`).

  network    Each site's folders are its own. An administrator of one site
             (not a super admin) against every route of the other, and the
             other way round; everything they may do on their own site, with
             the other site's state hashed before and after; a site made
             after activation; a site deleted; a site with no tables yet;
             a call made under switch_to_blog(); what the Status report
             tells a site administrator.
  cli        Every command with no --user and with a Subscriber as --user:
             which run. The paths a command writes to and reads from. What
             the help says about locks.
  claims     The readme's sentences, each as a test: no outbound request
             (a logger on WordPress's HTTP API, with everything the plugin
             can be asked to do run under it); the gallery ships no script;
             deactivating loses nothing; nothing on disk moves; the importer
             only reads (everything in the database that is not the
             plugin's, hashed before and after an import and its undo, for
             all nine sources).
  uninstall  **Destroys both rigs.** Everything the plugin can store is made
             to exist, the plugin is uninstalled the way the Plugins screen
             does it, and the whole database is searched for its name; the
             temporary directory and wp-content too.

Parts: network, cli, claims, uninstall — default all, uninstall last.
**Rebuild both rigs afterwards.** `P8_SINGLE_ONLY=1` leaves the network
alone in the uninstall part (for a second run on another WordPress, where
only the single site was rebuilt).

Exits 1 when a site reaches another's folders, when a command writes
through a link, when a request leaves the server, when the importer writes
outside the plugin's own tables, or when the uninstaller leaves something
behind — and when a site administrator on a network is told the server's
PHP version, or an Author who made a folder. Until the fixes of 10 Dec 2026
it exited 1 on the link (Y1) and on what a deleted site left in the user
meta (X1).
"""
import glob, hashlib, json, os, re, subprocess, sys, tempfile, urllib.error, urllib.request

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig

single = Rig(sys.argv[1])
network = Rig(sys.argv[2])
ONLY = set(sys.argv[3].split(',')) if len(sys.argv) > 3 else None
API = '/wp-json/folderfolio/v1'
problems = []
notes = []


def want(part):
    return ONLY is None or part in ONLY


def last(out):
    return json.loads(out.splitlines()[-1])


def wp(rig, *args, url=None, user=None, check=False, stdin=None, cwd=None):
    cmd = list(rig.wp)
    if url:
        cmd.append('--url=' + url)
    if user:
        cmd.append('--user=' + user)
    out = subprocess.run(cmd + list(args), capture_output=True, text=True, input=stdin, cwd=cwd)
    if check:
        assert out.returncode == 0, (args, out.stderr[-600:])
    return out.returncode, out.stdout.strip(), out.stderr.strip()


def ev(rig, php, url=None, user=None):
    code, out, err = wp(rig, 'eval', php, url=url, user=user)
    assert code == 0, err[-800:]
    return out


PLAIN = {}


def plain(rig):
    """Whether a second site's pretty REST address answers on this rig.

    Under `php -S` it does on WordPress 7.1 and does not on 6.4 (the router
    hands every request to the root index.php, and 6.4 does not find the
    second site's rules from there). `?rest_route=` answers on both.
    """
    if rig.dir not in PLAIN:
        PLAIN[rig.dir] = False
        if rig.manifest.get('multisite'):
            PLAIN[rig.dir] = req(rig, None, 'GET', '/two/wp-json/')[0] == 404
    return PLAIN[rig.dir]


def req(rig, who, method, path, body=None):
    if rig.dir in PLAIN and PLAIN[rig.dir]:
        match = re.match(r'^(/[a-z]+)/wp-json(/[^?]*)(?:\?(.*))?$', path)
        if match:
            path = f'{match.group(1)}/?rest_route={match.group(2)}' + (f'&{match.group(3)}' if match.group(3) else '')
    headers = {}
    if who:
        headers['X-FF-As'] = who
    data = None
    if body is not None:
        data = json.dumps(body).encode()
        headers['Content-Type'] = 'application/json'
    request = urllib.request.Request(rig.base + path, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(request, timeout=120) as r:
            return r.status, r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace')


def state_of(rig, url=None):
    """rig.py's hash of everything the plugin stores, for one site."""
    from rig import STATE
    return last(ev(rig, STATE, url=url))


def moved(before, after, but=()):
    return ', '.join(f'{k} {before[k]} -> {after[k]}' for k in sorted(before) if before[k] != after[k] and k not in but)


def routes(rig, prefix=''):
    status, body = req(rig, 'admin', 'GET', prefix + API)
    assert status == 200, status
    out = []
    for route, spec in sorted(json.loads(body)['routes'].items()):
        for method in sorted(set(m for e in spec['endpoints'] for m in e['methods'])):
            out.append((method, route))
    return out


def fill(route, folder, smart=1, attachment=1):
    route = route.replace('/folderfolio/v1', '', 1)
    route = re.sub(r'/attachments/\(\?P<id>[^)]*\)', f'/attachments/{attachment}', route)
    route = re.sub(r'/smart/\(\?P<id>[^)]*\)', f'/smart/{smart}', route)
    route = re.sub(r'\(\?P<id>[^)]*\)', str(folder), route)
    route = re.sub(r'\(\?P<source>[^)]*\)', 'filebird', route)
    return route


# ------------------------------------------------------------------ network
if want('network'):
    print('1. A network of two sites')
    one, two = network.base, network.base + '/two/'
    assert network.manifest.get('multisite'), 'the second directory is not a network'
    if plain(network):
        print('   (this rig answers a second site\'s REST API at ?rest_route= only; asked for that way)')

    tables = ev(network, r'''global $wpdb; echo wp_json_encode($wpdb->get_col("SHOW TABLES LIKE '%folderfolio%'"));''')
    print('   tables:', ', '.join(json.loads(tables)))

    ids = last(ev(network, r'''global $wpdb; $o = [];
        foreach ([1, 2] as $b) { switch_to_blog($b);
            $o[$b] = ['folders' => array_map('intval', $wpdb->get_col("SELECT id FROM {$wpdb->prefix}folderfolio_folders ORDER BY id")),
                      'version' => get_option('folderfolio_db_version'), 'media' => (int) $wpdb->get_var("SELECT MIN(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment'")];
            restore_current_blog(); }
        echo wp_json_encode($o);'''))
    print(f'   site 1: {len(ids["1"]["folders"])} folders, schema {ids["1"]["version"]}; site 2: {len(ids["2"]["folders"])} folders, schema {ids["2"]["version"]}')

    # Site 2 gets a tree of its own to work on, made by its administrator.
    made = []
    stamp = hashlib.md5(os.urandom(8)).hexdigest()[:5]
    for name in (f'P8 two {stamp}', f'P8 two inner {stamp}'):
        status, body = req(network, 'sec_siteadmin', 'POST', '/two' + API + '/folders', {'name': name, 'parent_id': made[0] if made else None})
        assert status in (200, 201), (status, body[:200])
        made.append(json.loads(body)['data']['id'])
    f1 = ids['1']['folders'][0]

    # The user meta table is the network's, so rig.py's hash of it moves
    # when anybody on any site moves their rail: it is read by key below.
    SHARED = ('user meta',)

    # (a) the administrator of site 2 against every route of site 1, and
    # (b) the administrator of site 1 against every route of site 2.
    for who, prefix, label, folder in (
        ('sec_siteadmin', '', 'the administrator of site 2, on site 1', f1),
        ('sec_admin', '/two', 'the administrator of site 1, on site 2', made[0]),
        ('sec_editor', '/two', 'an Editor of site 1, on site 2', made[0]),
        ('sec_granted', '/two', 'the user granted folderfolio_manage_folders on site 1, on site 2', made[0]),
    ):
        before1, before2 = state_of(network), state_of(network, two)
        let_in = []
        for method, route in routes(network, prefix):
            if route == '/folderfolio/v1':
                continue
            path = prefix + API + fill(route, folder, attachment=ids['1' if prefix == '' else '2']['media'] or 1)
            status, body = req(network, who, method, path, {} if method != 'GET' else None)
            if status < 400 and not (method == 'GET' and route.endswith('/preferences')):
                let_in.append(f'{method} {route} -> {status}')
        change = moved(before1, state_of(network), SHARED) or moved(before2, state_of(network, two), SHARED)
        print(f'   {label}: {len(routes(network, prefix)) - 1} requests, let in {len(let_in)}' + (f' — {let_in}' if let_in else '') + (f'; STATE MOVED: {change}' if change else '; both sites as they were'))
        if let_in or change:
            problems.append(f'{label}: {let_in or change}')

    # (c) everything a site administrator may do, on their own site.
    before1 = state_of(network)
    done = {}
    def two_do(label, method, path, body=None, ok=(200, 201)):
        status, text = req(network, 'sec_siteadmin', method, '/two' + API + path, body)
        done[label] = status
        return status, text
    two_do('settings read', 'GET', '/settings')
    status, text = two_do('settings write', 'POST', '/settings', {'undo_window': 9})
    two_do('bulk folders', 'POST', '/folders/bulk', {'text': f'P8 bulk {stamp}/a\nP8 bulk {stamp}/b'})
    status, exported = two_do('export', 'GET', '/export')
    two_do('repair', 'POST', '/repair', {'tool': 'rebuild-paths'})
    two_do('import sources', 'GET', '/import/sources')
    document = json.loads(exported)
    status, filed = two_do('import file', 'POST', '/import/file', {'document': document.get('data', document)})
    key = re.search(r'ff-file-[a-z0-9]+', filed)
    two_do('import from it', 'POST', f'/import/{key.group(0) if key else "ff-file-none"}/start', {})
    two_do('import run', 'POST', '/import/run', {})
    two_do('import undo', 'POST', '/import/undo', {})
    two_do('import file away', 'DELETE', '/import/file')
    two_do('smart folder', 'POST', '/smart', {'name': f'P8 smart {stamp}', 'rules': [{'field': 'type', 'op': 'is', 'value': 'image'}]})
    two_do('preferences', 'POST', '/preferences', {'rail': {'width': 301}})
    two_do('lock', 'POST', f'/folders/{made[1]}/lock', {'locked': True})
    two_do('unlock', 'POST', f'/folders/{made[1]}/lock', {'locked': False})
    status, text = two_do('delete', 'DELETE', f'/folders/{made[1]}?children=cascade')
    if status >= 400:
        print('     (the delete:', text[:200], ')')
    change = moved(before1, state_of(network), SHARED)
    print('   the administrator of site 2, on site 2:', ', '.join(f'{k} {v}' for k, v in done.items()))
    print('   site 1 after all of that:', f'MOVED: {change}' if change else 'as it was')
    if change:
        problems.append(f'site 2\'s administrator moved site 1: {change}')

    # A folder id that exists on site 1 only, asked for on site 2.
    only_one = max(ids['1']['folders']) + 1000
    ev(network, f'''global $wpdb; $wpdb->query("INSERT INTO {{$wpdb->prefix}}folderfolio_folders (id, parent_id, name, slug, path, depth, object_type, sort_order, created_by) VALUES ({only_one}, NULL, 'P8 only on one', 'p8-only-on-one', '/{only_one}/', 0, 'attachment', 99, 1)"); wp_cache_flush();''')
    status, body = req(network, 'sec_siteadmin', 'GET', '/two' + API + f'/folders/{only_one}')
    status2, _ = req(network, 'sec_siteadmin', 'DELETE', '/two' + API + f'/folders/{only_one}')
    still = ev(network, f'''global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {{$wpdb->prefix}}folderfolio_folders WHERE id = {only_one}");''')
    print(f'   a folder id of site 1, asked for on site 2: GET {status}, DELETE {status2}; still on site 1: {still}')
    if status < 400 or status2 < 400 or still != '1':
        problems.append('a folder of site 1 was reached from site 2')
    ev(network, f'''global $wpdb; $wpdb->query("DELETE FROM {{$wpdb->prefix}}folderfolio_folders WHERE id = {only_one}"); wp_cache_flush();''')

    # A rival's rows on site 1: can site 2's importer see them?
    ev(network, r'''global $wpdb; $p = $wpdb->prefix;
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fbv (id int(11) unsigned NOT NULL AUTO_INCREMENT, name varchar(250) NOT NULL, parent int(11) NOT NULL DEFAULT '0', type int(2) NOT NULL DEFAULT '0', ord int(11) DEFAULT '0', created_by int(11) DEFAULT '0', PRIMARY KEY (id))");
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fbv_attachment_folder (folder_id int(11) unsigned NOT NULL, attachment_id bigint(20) unsigned NOT NULL, PRIMARY KEY (folder_id, attachment_id))");
        $wpdb->query("INSERT INTO {$p}fbv (name) VALUES ('P8 of site one'), ('P8 of site one too')");''')
    s1, b1 = req(network, 'sec_admin', 'GET', API + '/import/sources')
    s2, b2 = req(network, 'sec_siteadmin', 'GET', '/two' + API + '/import/sources')
    def sees(body):
        rows = json.loads(body)['data']
        rows = rows.get('sources', rows) if isinstance(rows, dict) else rows
        return {r['key']: r.get('folders') for r in rows if r.get('has_data')}
    print(f'   a rival\'s folders in site 1\'s tables — site 1\'s importer sees {sees(b1)}, site 2\'s sees {sees(b2)}')
    s3, b3 = req(network, 'sec_siteadmin', 'GET', '/two' + API + '/import/filebird/plan')
    print(f'     site 2 asking for that plan: {s3} {b3[:110]}')
    if sees(b2):
        problems.append('site 2\'s importer reads site 1\'s rival tables')
    ev(network, r'''global $wpdb; $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}fbv, {$wpdb->prefix}fbv_attachment_folder");''')

    # One person, two sites: the rail's preferences.
    req(network, 'admin', 'POST', API + '/preferences', {'rail': {'width': 311}})
    req(network, 'admin', 'POST', '/two' + API + '/preferences', {'rail': {'width': 322}})
    keys = last(ev(network, r'''global $wpdb; echo wp_json_encode($wpdb->get_results("SELECT u.user_login, m.meta_key, m.meta_value FROM {$wpdb->usermeta} m JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.meta_key LIKE '%folderfolio%' ORDER BY m.umeta_id", ARRAY_N));'''))
    print('   the rail\'s preferences, as stored:', '; '.join(f'{u} {k} = {v[:60]}' for u, k, v in keys))

    # A call under switch_to_blog().
    out = last(ev(network, r'''global $wpdb; wp_set_current_user((int) get_user_by('login', 'admin')->ID);
        $one = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->base_prefix}folderfolio_folders");
        switch_to_blog(2); $made = \FolderFolio::createFolder('P8 under switch ' . wp_generate_password(5, false)); restore_current_blog();
        $after = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->base_prefix}folderfolio_folders");
        $there = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->base_prefix}2_folderfolio_folders WHERE name LIKE 'P8 under switch%'");
        echo wp_json_encode(['made' => is_wp_error($made) ? $made->get_error_code() : 'yes', 'site 1 folders' => [$one, $after], 'on site 2' => $there, 'lock' => [\FolderFolio\Database\TreeLock::name()]]);'''))
    print('   the facade under switch_to_blog(2):', out)
    if out['site 1 folders'][0] != out['site 1 folders'][1] or out['on site 2'] < 1 or out['made'] != 'yes':
        problems.append('a call under switch_to_blog() landed on the wrong site')
    locks = last(ev(network, r'''$a = \FolderFolio\Database\TreeLock::name(); switch_to_blog(2); $b = \FolderFolio\Database\TreeLock::name(); restore_current_blog();
        $r = new ReflectionMethod(\FolderFolio\Support\DownloadSlots::class, 'install'); $r->setAccessible(true); $x = $r->invoke(null); switch_to_blog(2); $y = $r->invoke(null); restore_current_blog();
        echo wp_json_encode(['tree lock differs by site' => $a !== $b, 'download slots shared by the network' => $x === $y]);'''))
    print('  ', locks)

    # A site made after activation, and a site deleted.
    for old in wp(network, 'site', 'list', '--field=blog_id')[1].split():
        if int(old) > 2:
            wp(network, 'site', 'delete', old, '--yes')
    code, out, err = wp(network, 'site', 'create', '--slug=three', '--porcelain')
    three = int(out.split()[-1])
    made3 = last(ev(network, f'''global $wpdb; switch_to_blog({three}); $p = $wpdb->prefix;
        $t = $wpdb->get_col("SHOW TABLES LIKE '" . $wpdb->esc_like($p) . "folderfolio%'");
        update_user_option(1, 'folderfolio_rail', ['width' => 333]); set_transient('folderfolio_elsewhere', 'none', 3600);
        \\FolderFolio::createFolder('P8 three'); (new \\FolderFolio\\Domain\\SmartFolders())->create('P8 smart three', 'attachment', [['field' => 'type', 'op' => 'is', 'value' => 'image']]);
        echo wp_json_encode(['tables' => $t, 'version' => get_option('folderfolio_db_version')]); restore_current_blog();''', user='admin'))
    print(f'   a site made afterwards (id {three}): tables {made3["tables"]}, schema {made3["version"]}')
    if len(made3['tables']) != 3:
        problems.append('a site made after network activation has no tables')

    # A site whose tables are not there yet (a network too large to install
    # in one request leaves them for the first admin page).
    ev(network, f'''global $wpdb; switch_to_blog({three}); foreach (['folderfolio_attachment_folders', 'folderfolio_folder_meta', 'folderfolio_folders'] as $t) {{ $wpdb->query("DROP TABLE {{$wpdb->prefix}}{{$t}}"); }} delete_option('folderfolio_db_version'); restore_current_blog();''')
    bare = {}
    for label, who, method, path in (('the tree, signed in', 'admin', 'GET', '/three' + API + '/folders'), ('the block renderer', 'admin', 'GET', '/three/wp-json/wp/v2/block-renderer/folderfolio/gallery?context=edit&attributes[folderIds][]=1'),
                                     ('a new folder', 'admin', 'POST', '/three' + API + '/folders'), ('the front page, a visitor', None, 'GET', '/three/')):
        status, body = req(network, who, method, path, {'name': 'P8 bare'} if method == 'POST' else None)
        bare[label] = f'{status}' + (' and SQL in the answer' if re.search(r'folderfolio_folders|doesn\'t exist|WordPress database error', body) else '') + (f' {body[:140]}' if status >= 400 or label.startswith('the tree') else '')
    log = open(network.dir + '/wp-content/debug.log', errors='replace').read() if os.path.exists(network.dir + '/wp-content/debug.log') else ''
    print(f'   a site with no tables yet: {bare}; database errors in the log: {len(re.findall(r"WordPress database error", log))}')
    if any('SQL' in v for v in bare.values()):
        notes.append(f'a site with no tables answers with SQL in the body: {bare}')
    wp(network, 'eval', '\\FolderFolio\\Plugin::install();', url=network.base + '/three/', check=True)

    ev(network, f'''switch_to_blog({three}); update_user_option(1, 'folderfolio_rail', ['width' => 333]); restore_current_blog();''')
    wp(network, 'site', 'delete', str(three), '--yes', check=True)
    left = last(ev(network, f'''global $wpdb; echo wp_json_encode(['tables' => $wpdb->get_col("SHOW TABLES LIKE '{{$wpdb->base_prefix}}{three}\\_%'"),
        'user meta' => $wpdb->get_col("SELECT meta_key FROM {{$wpdb->usermeta}} WHERE meta_key LIKE '{{$wpdb->base_prefix}}{three}\\_%'")]);'''))
    print(f'   that site deleted: tables left {left["tables"]}; user meta left {left["user meta"]}')
    if left['tables']:
        problems.append(f'a deleted site left tables: {left["tables"]}')
    if any('folderfolio' in k for k in left['user meta']):
        notes.append(f'a deleted site leaves each person\'s rail preferences for it in the user meta: {[k for k in left["user meta"] if "folderfolio" in k]}')

    # What the Status report tells a site administrator.
    text = ev(network, r'''echo (new \FolderFolio\Database\StatusReport())->text();''', url=two, user='sec_siteadmin')
    health = req(network, 'sec_siteadmin', 'GET', '/two' + API + '/health')
    print('   the Status report, for the administrator of site 2 — its first lines:', ' | '.join(text.splitlines()[:3]))
    print('   /health for them:', health[0], health[1][:160])
    # H1: the server's PHP is for a super admin, on a network.
    php = ev(network, 'echo PHP_VERSION;')
    if php in text or json.loads(health[1])['data'].get('php') is not None:
        problems.append('a site administrator on a network is told the server\'s PHP version')
    top = req(network, 'admin', 'GET', API + '/health')
    print('   and for the network\'s super admin:', top[1][:160])
    if json.loads(top[1])['data'].get('php') != php:
        problems.append('the super admin is not told the PHP version')
    doctor = wp(network, 'folderfolio', 'doctor', url=two)
    print('   wp folderfolio doctor --url=…/two/:', doctor[0], doctor[1].splitlines()[-1][:120] if doctor[1] else doctor[2][:120])
    print()

# ---------------------------------------------------------------------- cli
if want('cli'):
    print('2. WP-CLI, on the single site')
    m = single.manifest
    F = m['folders']
    media = m['media']

    def fresh(name):
        code, out, err = wp(single, 'folderfolio', 'folder', 'create', name, '--porcelain')
        assert code == 0, err
        return out.split()[-1]

    in_brand = ev(single, f'''global $wpdb; echo (int) $wpdb->get_var("SELECT attachment_id FROM {{$wpdb->prefix}}folderfolio_attachment_folders WHERE folder_id = {F['brand']} LIMIT 1");''')
    scratch = tempfile.mkdtemp(prefix='p8-cli-')
    stamp = hashlib.md5(os.urandom(8)).hexdigest()[:5]

    # Every command three ways: nobody, a Subscriber, an administrator.
    def commands():
        tag = os.urandom(3).hex()
        a, b, c = fresh(f'P8 cli {stamp} {tag} a'), fresh(f'P8 cli {stamp} {tag} b'), fresh(f'P8 cli {stamp} {tag} c')
        k1, k2 = fresh(f'P8 cli {stamp} {tag} a/one'), fresh(f'P8 cli {stamp} {tag} a/two')
        return [
            ('folder list', ['folder', 'list', '--format=ids']),
            ('folder get', ['folder', 'get', a, '--field=name']),
            ('folder create', ['folder', 'create', f'P8 cli {stamp} made {os.urandom(3).hex()}', '--porcelain']),
            ('folder rename', ['folder', 'rename', a, f'P8 cli {stamp} renamed {os.urandom(3).hex()}']),
            ('folder move', ['folder', 'move', b, f'--parent={a}']),
            ('folder reorder', ['folder', 'reorder', f'{k2},{k1},{b}', f'--parent={a}']),
            ('folder duplicate', ['folder', 'duplicate', c, '--porcelain']),
            ('folder duplicate --with-files', ['folder', 'duplicate', str(F['brand']), f'--parent={a}', '--with-files', '--porcelain']),
            ('folder color', ['folder', 'color', a, 'teal']),
            ('folder sort', ['folder', 'sort', a, 'files', 'name-asc']),
            ('folder kind', ['folder', 'kind', a, 'gallery']),
            ('folder pin', ['folder', 'pin', a]),
            ('folder lock', ['folder', 'lock', a]),
            ('rename a locked folder', ['folder', 'rename', str(F['locked']), f'P8 locked renamed {os.urandom(3).hex()}']),
            ('folder unlock', ['folder', 'unlock', a]),
            ('assign', ['assign', str(media['owner_1']), f'--folder={c}']),
            ('order-files', ['folder', 'order-files', str(F['brand']), in_brand]),
            ('unassign', ['unassign', str(media['owner_1']), f'--folder={c}']),
            ('folder zip', ['folder', 'zip', str(F['brand']), f'--output={scratch}/z-{os.urandom(3).hex()}.zip', '--porcelain']),
            ('folder delete', ['folder', 'delete', c, '--children=cascade', '--yes']),
            ('smart list', ['smart', 'list', '--format=ids']),
            ('smart create', ['smart', 'create', f'P8 cli smart {os.urandom(3).hex()}', '--rules=[{"field":"type","op":"is","value":"image"}]', '--porcelain']),
            ('smart files', ['smart', 'files', str(m['smart']['mine'])]),
            ('export', ['export', f'--file={scratch}/e-{os.urandom(3).hex()}.json']),
            ('export --assignments', ['export', '--assignments', f'--file={scratch}/ea-{os.urandom(3).hex()}.json']),
            ('import list', ['import', 'list', '--format=json']),
            ('import status', ['import', 'status']),
            ('settings get', ['settings', 'get', 'undo_window']),
            ('settings set', ['settings', 'set', 'undo_window', '8']),
            ('rebuild-paths', ['rebuild-paths']),
            ('remove-orphans', ['remove-orphans']),
            ('doctor', ['doctor']),
        ]

    table = {}
    for who in (None, 'sec_subscriber', 'sec_admin'):
        for label, args in commands():
            code, out, err = wp(single, 'folderfolio', *args, user=who)
            said = (err or out).splitlines()[-1][:110] if (err or out) else ''
            table.setdefault(label, {})[who or 'nobody'] = ('ran' if code == 0 else 'refused', said)
    ran_for_nobody = [k for k, v in table.items() if v['nobody'][0] == 'ran']
    ran_for_subscriber = [k for k, v in table.items() if v['sec_subscriber'][0] == 'ran']
    refused_for_admin = [k for k, v in table.items() if v['sec_admin'][0] != 'ran']
    print(f'   {len(table)} commands. With no --user, ran: {len(ran_for_nobody)} — refused: {[k for k in table if k not in ran_for_nobody]}')
    for k in table:
        if k not in ran_for_nobody:
            print(f'     {k}: {table[k]["nobody"][1]}')
    print(f'   With --user=<a Subscriber>, ran: {len(ran_for_subscriber)} — refused: {[k for k in table if k not in ran_for_subscriber]}')
    for k in table:
        if k not in ran_for_subscriber:
            print(f'     {k}: {table[k]["sec_subscriber"][1]}')
    print(f'   With --user=<the administrator>, refused: {refused_for_admin or "none"}')
    for k in refused_for_admin:
        print(f'     {k}: {table[k]["sec_admin"][1]}')

    # What the help says about that.
    helps = {}
    for cmd in (['folder'], ['folder', 'lock'], ['folder', 'rename'], ['folder', 'delete'], ['assign'], ['import', 'run'], ['settings', 'set'], []):
        code, out, err = wp(single, 'help', 'folderfolio', *cmd)
        text = (out + err).split('GLOBAL PARAMETERS')[0]
        helps[' '.join(cmd) or '(the root)'] = {'says --user': '--user' in text, 'says a lock does not stop it': bool(re.search(r'not stopped by a lock|lock[^.]*does not stop|whatever the lock', text, re.I)),
                                                'says who may': bool(re.search(r'role|permission|capabilit|administrator|whoever can run', text, re.I))}
    print('   the help:')
    for k, v in helps.items():
        print(f'     wp help folderfolio {k}: {v}')

    # The paths. export --file: an existing file, a link to nowhere, a
    # directory that is not there. zip --output: the same.
    target = scratch + '/elsewhere.txt'
    link = scratch + '/link.json'
    os.symlink(target, link)
    existing = scratch + '/there.json'
    open(existing, 'w').write('mine')
    paths = {}
    for label, path in (('a file that is there', existing), ('a link to a file that is not', link), ('a directory that is not there', scratch + '/no/such/e.json')):
        code, out, err = wp(single, 'folderfolio', 'export', '--file=' + path)
        paths['export, ' + label] = ('wrote' if code == 0 else 'refused') + (': the link\'s target now exists' if label.startswith('a link') and os.path.exists(target) else '')
    if os.path.exists(target):
        os.remove(target)
    for label, path in (('a file that is there', existing), ('a link to a file that is not', link)):
        code, out, err = wp(single, 'folderfolio', 'folder', 'zip', str(F['brand']), '--output=' + path, user='sec_admin')
        paths['zip, ' + label] = ('wrote' if code == 0 else 'refused: ' + (err.splitlines()[-1][:90] if err else '')) + (': the link\'s target now exists' if label.startswith('a link') and os.path.exists(target) else '')
    print('   paths:')
    for k, v in paths.items():
        print(f'     {k}: {v}')
    through = [k for k, v in paths.items() if 'target now exists' in v]
    if through:
        problems.append(f'a command wrote through a link to a file that was not there: {through}')
    print('     and what is left of "a file that is there":', repr(open(existing).read()[:20]))
    if open(existing).read() != 'mine':
        problems.append('a command wrote over a file that was there')

    # import run <file>: a file that is not an export, and one outside.
    not_ours = scratch + '/passwd.json'
    open(not_ours, 'w').write(open('/etc/hostname').read() + 'P8-CANARY-LINE\n')
    code, out, err = wp(single, 'folderfolio', 'import', 'run', not_ours, '--yes', user='sec_admin')
    print('   import run <a file that is not an export>:', 'ran' if code == 0 else 'refused', '—', (err or out).splitlines()[-1][:140], '— its text in the answer:', 'P8-CANARY' in out + err)
    # A file named as a source is.
    code, out, err = wp(single, 'folderfolio', 'import', 'preview', 'filebird', user='sec_admin', cwd=scratch)
    open(scratch + '/filebird', 'w').write('{}')
    code2, out2, err2 = wp(single, 'folderfolio', 'import', 'preview', 'filebird', user='sec_admin', cwd=scratch)
    print('   a file called "filebird" in the directory the command is run from: the answer is', 'the same' if (code, out, err) == (code2, out2, err2) else f'DIFFERENT: {(err2 or out2)[:120]}')

    # A network: which site a command lands on.
    code, out, err = wp(network, 'folderfolio', 'folder', 'list', '--format=ids')
    code2, out2, err2 = wp(network, 'folderfolio', 'folder', 'list', '--format=ids', url=network.base + '/two/')
    print(f'   on the network: with no --url the command lists {len(out.split())} folders (site 1), with --url=…/two/ {len(out2.split())}')

    for f in glob.glob(scratch + '/*'):
        os.remove(f)
    os.rmdir(scratch)
    print()

# ------------------------------------------------------------------- claims
def uploads_hash(rig):
    root = rig.dir + '/wp-content/uploads'
    digest, count = hashlib.md5(), 0
    for folder, _, files in sorted(os.walk(root)):
        for name in sorted(files):
            path = os.path.join(folder, name)
            # The rig's uploads hold a link (phase 4's trap): where it points is its content.
            content = os.readlink(path).encode() if os.path.islink(path) else open(path, 'rb').read()
            digest.update(os.path.relpath(path, root).encode() + b'\0' + hashlib.md5(content).digest())
            count += 1
    return f'{count}:{digest.hexdigest()[:12]}'


HTTP_MU = r'''<?php
// Security audit, phase 8: every request WordPress's HTTP API is asked to
// make is written down, with whether the plugin's code is in the call, and
// is not sent.
add_filter('pre_http_request', function ($pre, $args, $url) {
    $ours = false;
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (isset($frame['file']) && false !== strpos($frame['file'], 'plugins/folderfolio/')) { $ours = true; break; }
    }
    file_put_contents(WP_CONTENT_DIR . '/p8-http.log', wp_json_encode(['url' => $url, 'ours' => $ours, 'on' => $_SERVER['REQUEST_URI'] ?? 'cli']) . "\n", FILE_APPEND);
    return new WP_Error('p8_not_sent', 'Not sent: the audit is listening.');
}, 1, 3);
'''

if want('claims'):
    print('3. The readme, sentence by sentence — on the single site')
    m = single.manifest
    F = m['folders']
    mu = single.dir + '/wp-content/mu-plugins/p8.php'
    log = single.dir + '/wp-content/p8-http.log'
    open(mu, 'w').write(HTTP_MU)
    if os.path.exists(log):
        os.remove(log)

    disk_before = uploads_hash(single)

    def heard():
        return [json.loads(line) for line in open(log)] if os.path.exists(log) else []

    # The logger hears a request, and tells the plugin's from another's.
    ev(single, r'''wp_remote_get('http://example.invalid/p8-control-core');''')
    control = single.dir + '/wp-content/plugins/folderfolio/p8-control.php'
    open(control, 'w').write("<?php wp_remote_get('http://example.invalid/p8-control-ours');\n")
    ev(single, f"require '{control}';")
    os.remove(control)
    c = heard()
    ok = len(c) == 2 and c[0]['ours'] is False and c[1]['ours'] is True
    print(f'   the logger: a request from elsewhere is heard as not the plugin\'s, one from a file in the plugin\'s directory as the plugin\'s — {"yes" if ok else "NO: " + str(c)}')
    assert ok
    os.remove(log)

    # "The plugin makes no outbound network requests of any kind."
    did = []
    wp(single, 'plugin', 'deactivate', 'folderfolio', check=True)
    wp(single, 'plugin', 'activate', 'folderfolio', check=True)
    did.append('deactivated and activated')
    admin = single.session('sec_admin')
    screens = ['/wp-admin/', '/wp-admin/upload.php?mode=grid', '/wp-admin/upload.php?mode=list', f'/wp-admin/upload.php?mode=list&folderfolio_folder={F["brand"]}', '/wp-admin/edit.php', '/wp-admin/edit.php?post_type=page',
               '/wp-admin/admin.php?page=folderfolio', '/wp-admin/admin.php?page=folderfolio&tab=import', '/wp-admin/admin.php?page=folderfolio&tab=status', '/wp-admin/post-new.php', '/wp-admin/media-new.php',
               '/wp-admin/plugins.php', '/wp-admin/admin-ajax.php?action=query-attachments', '/wp-admin/update-core.php']
    statuses = [admin.send('GET', path)[0] for path in screens]
    did.append(f'{len(screens)} admin screens as the administrator ({sorted(set(statuses))})')
    swept = 0
    for method, route in routes(single):
        if method == 'GET':
            req(single, 'sec_admin', 'GET', API + fill(route, F['brand'], smart=m['smart']['images'], attachment=m['media']['owner_1']))
            swept += 1
    did.append(f'every GET route ({swept}), a ZIP download among them')
    status, body = req(single, 'sec_admin', 'POST', API + '/folders', {'name': 'P8 claims ' + os.urandom(3).hex()})
    made = json.loads(body)['data']['id']
    req(single, 'sec_admin', 'POST', API + '/assignments', {'folder_id': made, 'attachment_ids': [m['media']['admin_1']]})
    req(single, 'sec_admin', 'POST', API + f'/folders/{made}/duplicate', {'with_files': True})
    req(single, 'sec_admin', 'POST', API + '/assignments/move', {'folder_id': F['brand'], 'from_folder_id': made, 'attachment_ids': [m['media']['admin_1']]})
    req(single, 'sec_admin', 'POST', API + f'/folders/{made}/kind', {'kind': 'gallery'})
    req(single, 'sec_admin', 'POST', API + '/smart/preview', {'rules': [{'field': 'size', 'op': 'gt', 'value': 1}]})
    req(single, 'sec_admin', 'POST', API + '/settings', {'undo_window': 7})
    req(single, 'sec_admin', 'POST', API + '/repair', {'tool': 'rebuild-paths'})
    req(single, 'sec_admin', 'DELETE', API + f'/folders/{made}?children=cascade')
    did.append('folders made, filed in, copied with their files, made a gallery, deleted; a smart rule by size; settings saved; a repair')
    code, out, err = wp(single, 'eval-file', os.path.dirname(os.path.abspath(__file__)) + '/only-reads.php', user='sec_admin')
    assert code == 0, err[-500:]
    reads = last(out)
    did.append('nine imports and nine undos')
    for args in (['doctor'], ['export'], ['rebuild-paths'], ['remove-orphans'], ['import', 'list'], ['settings', 'get']):
        wp(single, 'folderfolio', *args)
    wp(single, 'cron', 'event', 'run', '--all')
    did.append('six commands; every cron event')
    page = last(ev(single, f'''$id = wp_insert_post(['post_title' => 'p8 gallery', 'post_name' => 'p8-gallery-' . wp_generate_password(5, false), 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1,
        'post_content' => '<!-- wp:folderfolio/gallery {{"folderIds":[{F['brand']}],"includeDescendants":true,"lightbox":true}} /-->' . "\\n\\n" . '[folderfolio_gallery id="{F['gallery']}"]']); echo wp_json_encode(['id' => $id, 'path' => wp_parse_url(get_permalink($id), PHP_URL_PATH)]);'''))
    for who in (None, 'sec_admin'):
        req(single, who, 'GET', page['path'])
    did.append('a page with a gallery, as a visitor and signed in')

    lines = heard()
    ours = [l for l in lines if l['ours']]
    hosts = {}
    for l in lines:
        host = re.sub(r'^https?://([^/]+).*', r'\1', l['url'])
        hosts[host] = hosts.get(host, 0) + 1
    print('   "no outbound network requests of any kind" — under the logger:', '; '.join(did) + '.')
    print(f'     requests WordPress was asked to make: {len(lines)} ({hosts}); from the plugin\'s code: {len(ours)}' + (f' — {ours[:4]}' if ours else ''))
    if ours:
        problems.append(f'the plugin asked for {len(ours)} outbound requests: {ours[:3]}')

    # The browser.
    browser = subprocess.run(['node', os.path.dirname(os.path.abspath(__file__)) + '/network-log.mjs', single.dir, page['path']], capture_output=True, text=True,
                             cwd=os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))), env=dict(os.environ, CHROMIUM_PATH=os.environ.get('CHROMIUM_PATH', '/opt/pw-browsers/chromium-1243/chrome-linux64/chrome')))
    if browser.stdout.strip():
        seen = last(browser.stdout)
        away, total, mine = {}, 0, 0
        for name, row in seen['screens'].items():
            total += row['total']; mine += row['ours']
            for host, n in row['away'].items():
                away.setdefault(host, []).append(name)
        from_ours = [u for row in seen['screens'].values() for u in row['awayFromOurs']]
        print(f'   the same in a browser, {len(seen["screens"])} screens: {total} requests, {mine} for the plugin\'s files and routes; to another host: {away or "none"}; of those asked for by a file of the plugin\'s: {from_ours or "none"}')
        v = seen['visitorScripts']
        print(f'   "ships no JavaScript of ours to visitors — one small stylesheet": a visitor\'s page with a gallery ({v["items"]} pictures) loads scripts of the plugin\'s {v["scripts"] or "none"}, inline ones naming it {v["inline"]} (the data WordPress keeps for its lightbox names a class of ours: {v["data"] or "no"}), stylesheets {v["styles"]}')
        if from_ours or v['scripts'] or v['inline'] or len(v['styles']) != 1:
            problems.append(f'the browser: {from_ours or v}')
    else:
        print('   the browser could not be run:', browser.stderr.strip()[-300:])
        notes.append('the browser\'s network log was not taken')

    # "It adds, never moves: your existing plugin's data is read and left untouched."
    bad = {k: v for k, v in reads['sources'].items() if v['moved outside the plugin'] or not v['ran'] or not v['undone'] or v['folders left after undo'] or not v['the tree is what it was'] or v['folders made'] < 1}
    print(f'   "the importer only reads … undo removes exactly what that run created": nine sources, {reads["tables compared"]} tables that are not the plugin\'s compared row for row '
          f'(a renamed rival row is seen: {reads["a renamed rival row is seen"]}); folders made {[v["folders made"] for v in reads["sources"].values()]}; anything outside moved, or left after undo: {bad or "nothing"}')
    if bad or not reads['a renamed rival row is seen']:
        problems.append(f'the importer wrote outside the plugin, or undo left something: {bad}')

    # "What happens if I deactivate the plugin? Nothing is lost."
    kept = single.state()
    wp(single, 'plugin', 'deactivate', 'folderfolio', check=True)
    off = single.state()
    off_page = req(single, None, 'GET', page['path'])
    wp(single, 'plugin', 'activate', 'folderfolio', check=True)
    on = single.state()
    print(f'   "deactivate … nothing is lost": the plugin\'s state switched off {"as it was" if not moved(kept, off) else "MOVED: " + moved(kept, off)}, and on again {"as it was" if not moved(kept, on) else "MOVED: " + moved(kept, on)}; '
          f'the page with the gallery while it is off: {off_page[0]}, {"the shortcode shown as text" if "[folderfolio_gallery" in off_page[1] else "no shortcode text"}')
    if moved(kept, off) or moved(kept, on):
        problems.append('deactivating changed what the plugin stores')

    # "Nothing on disk moves, no file is renamed."
    disk_after = uploads_hash(single)
    print(f'   "nothing on disk moves": the uploads directory, every file by path and content, before all of the above {disk_before} and after {disk_after}')
    if disk_before != disk_after:
        problems.append('the uploads directory changed')

    # B1: who made a folder is for those who may list users.
    def creators(data):
        found = []
        if isinstance(data, dict):
            for k, v in data.items():
                found += [v] if k == 'created_by' else creators(v)
        elif isinstance(data, list):
            for v in data:
                found += creators(v)
        return found
    told = {}
    for who in ('sec_admin', 'sec_editor', 'sec_author'):
        named = [c for path in ('/folders', '/smart', f'/folders/{F["brand"]}') for c in creators(json.loads(req(single, who, 'GET', API + path)[1])) if c is not None]
        told[who] = len(named)
    print(f'   who made a folder, in the tree, the smart folders and one folder — times somebody is named: {told}')
    if told['sec_author'] or told['sec_editor'] or not told['sec_admin']:
        problems.append(f'created_by: {told}')

    # "The shortcode resolves a path that already exists and never creates one."
    count = lambda: ev(single, r'''global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_folders");''')
    n = count()
    ev(single, r'''echo strlen(do_shortcode('[folderfolio_gallery folder="P8 no/such/path"]'));''')
    print(f'   "the shortcode … never creates one": folders before {n}, after {count()}')
    if n != count():
        problems.append('the shortcode made a folder')

    os.remove(mu)
    if os.path.exists(log):
        os.remove(log)
    print()

# ---------------------------------------------------------------- uninstall
EVERYTHING = r'''
// Everything the plugin can store, made to exist — through the plugin where
// it has a door, by name where the door needs a state the rig is not in.
global $wpdb;
$admin = (int) get_user_by('login', is_multisite() ? 'admin' : 'sec_admin')->ID; wp_set_current_user($admin);
$made = [];
$f = \FolderFolio::createFolder('P8 uninstall ' . wp_generate_password(5, false)); $made[] = 'a folder';
$media = array_map('intval', get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 3, 'fields' => 'ids']));
if ($media) { \FolderFolio::assign($media, $f->id); $made[] = 'files filed'; }
\FolderFolio::lockFolder($f->id, true); \FolderFolio::pinFolder($f->id, true); $made[] = 'a lock and a pin (folder meta)';
(new \FolderFolio\Domain\SmartFolders())->create('P8 uninstall smart', 'attachment', [['field' => 'size', 'op' => 'gt', 'value' => 1]]); $made[] = 'a smart folder';
(new \FolderFolio\Domain\SmartFolders())->count([['field' => 'size', 'op' => 'gt', 'value' => 1]]); $made[] = 'the size index (' . (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_folderfolio_filesize'") . ' rows)';
\FolderFolio::updateSettings(['undo_window' => 6]); $made[] = 'settings';
\FolderFolio\Admin\RailPreferences::save($admin, ['width' => 345, 'stars' => [$f->id], 'startup' => $f->id]); $made[] = 'a rail of somebody\'s';
if ($media) { $zip = tempnam(sys_get_temp_dir(), 'p8z'); unlink($zip); \FolderFolio::zipFolder($f->id, $zip); @unlink($zip); $made[] = 'the ZIP\'s checksums (' . (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_folderfolio_crc32'") . ' rows)'; }
// By name: what needs an import in flight, an empty tree, an update or an older version.
update_option('folderfolio_import_file', ['folderfolio' => 1, 'folders' => []], false); update_option('folderfolio_import_run', ['id' => 'p8'], false); update_option('folderfolio_import_stop', 'p8', false);
set_transient('folderfolio_upgrading', time(), 300); set_transient('folderfolio_elsewhere', 'none', 3600);
$wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}folderfolio_user_preferences (id int unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (id))");
$made[] = 'by name: a stored import file, a run and its stop flag, both transients, the retired table';
echo wp_json_encode($made);
'''


def names_it(rig):
    """Every row of the database that names the plugin, by table."""
    creds = last(ev(rig, r'''echo wp_json_encode([DB_NAME, DB_USER, DB_PASSWORD]);'''))
    dump = subprocess.run(['mysqldump', '--skip-extended-insert', '--skip-comments', '--no-tablespaces', '-u' + creds[1], '-p' + creds[2], creds[0]], capture_output=True, text=True).stdout
    found = {}
    for line in dump.splitlines():
        if re.search('folderfolio', line, re.I):
            table = re.search(r'`([^`]+)`', line)
            found.setdefault(table.group(1) if table else '?', []).append(line)
    return found


def what(table, line):
    """A row that names the plugin, in a few words."""
    if 'CREATE TABLE' in line or 'DROP TABLE' in line or 'LOCK TABLES' in line or 'ALTER TABLE' in line:
        return 'a table'
    if table.endswith('options'):
        return 'option ' + (re.search(r"VALUES \(\d+,'([^']+)'", line) or re.search(r"'([^']+)'", line)).group(1)
    if table.endswith('usermeta'):
        return 'user meta ' + re.search(r"VALUES \(\d+,\d+,'([^']+)'", line).group(1)
    if table.endswith('postmeta'):
        return 'post meta ' + re.search(r"VALUES \(\d+,\d+,'([^']+)'", line).group(1)
    if table.endswith('posts'):
        return 'a post\'s own text (a block or a shortcode somebody placed)'
    return line[:80]


def temp_locks(rig):
    """This install's download-slot lock files (other rigs on the machine have their own)."""
    install = ev(rig, r'''global $wpdb; echo substr(wp_hash('folderfolio-zip|' . DB_NAME . '|' . $wpdb->base_prefix), 0, 12), '|', get_temp_dir();''')
    name, folder = install.split('|')
    return sorted(glob.glob(os.path.join(folder, f'folderfolio-zip-{name}-*.lock')))


if want('uninstall'):
    print('4. Uninstall — the plugin deleted the way the Plugins screen deletes it')
    for rig, label, flag in ((single, 'the single site', []), (network, 'the network', ['--network'])):
        if rig is network and os.environ.get('P8_SINGLE_ONLY'):
            continue
        sites = [None]
        if rig is network:
            # A third site, used and then deleted, before the uninstall.
            code, out, err = wp(rig, 'site', 'create', '--slug=gone', '--porcelain')
            gone = out.split()[-1]
            ev(rig, EVERYTHING, url=rig.base + '/gone/')
            wp(rig, 'site', 'delete', gone, '--yes', check=True)
            sites = [None, rig.base + '/two/']
        for url in sites:
            made = last(ev(rig, EVERYTHING, url=url))
        # A download, for its slot's lock file.
        brand = rig.manifest['folders']['brand']
        req(rig, 'admin' if rig is network else 'sec_admin', 'GET', API + f'/folders/{brand}/zip')
        status, link = req(rig, 'admin' if rig is network else 'sec_admin', 'GET', API + f'/folders/{brand}/zip')
        href = re.search(r'"url":"([^"]+)"', link)
        if href:
            admin = rig.session('admin' if rig is network else 'sec_admin') if rig is single else None
            if admin:
                admin.send('GET', href.group(1).replace('\\/', '/').replace(rig.base, ''))
        before = names_it(rig)
        locks_before = temp_locks(rig)
        disk = uploads_hash(rig)
        print(f'   {label}: made to exist — {"; ".join(made)}.')
        print(f'     before: rows naming the plugin in {len(before)} tables ({sum(len(v) for v in before.values())} rows); the lock files of this install in the temporary directory: {len(locks_before)}')

        wp(rig, 'plugin', 'deactivate', 'folderfolio', *flag, check=True)
        code, out, err = wp(rig, 'plugin', 'uninstall', 'folderfolio')
        print('     wp plugin uninstall:', (out or err).splitlines()[-1][:120])

        after = names_it(rig)
        left = {}
        for table, lines in after.items():
            for line in lines:
                left.setdefault(what(table, line), []).append(table)
        # Not the plugin's to remove: WordPress's own note of what was
        # switched off, a block or shortcode in somebody's post, and the
        # capability folderfolio_manage_folders where a site gave it to
        # somebody (the rig's fixture does; the plugin never grants it).
        ours_left = {k: sorted(set(v)) for k, v in left.items() if not k.startswith('a post\'s own text')
                     and not re.match(r'option (recently_activated|_site_transient_update_plugins|_transient_plugin_slugs|uninstall_plugins|active_plugins|_site_transient_timeout)', k)
                     and not re.match(r'user meta \w+capabilities$', k)}
        core_left = {k: len(v) for k, v in left.items() if k not in ours_left}
        print(f'     after: the plugin\'s directory is {"gone" if not os.path.exists(rig.dir + "/wp-content/plugins/folderfolio") else "STILL THERE"}; the lock files of this install in the temporary directory: {len(temp_locks(rig))}; uploads {"as they were" if uploads_hash(rig) == disk else "CHANGED"}')
        print(f'     rows that still name it — WordPress\'s own and people\'s content: {core_left or "none"}')
        print(f'     rows that still name it — the plugin\'s: {ours_left or "none"}')
        if ours_left or temp_locks(rig):
            problems.append(f'uninstall on {label} left: {ours_left or temp_locks(rig)}')
    print()

print('Unexpected:', '; '.join(problems) if problems else 'nothing')
if notes:
    print('Noted:', '; '.join(notes))
sys.exit(1 if problems else 0)
