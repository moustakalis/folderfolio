#!/usr/bin/env python3
"""
What the rig's Python scripts share — security audit, phase 5.

    from rig import Rig
    rig = Rig('/path/to/site')          # reads /path/to/site-manifest.json

A `Session` is one browser with a **real** sign-in: wp-login.php, the password
from the rig's manifest (never printed), a cookie jar, and no redirect
followed for it. `X-FF-As` is deliberately not offered here: that header is
the rig's own way in and says nothing about what a browser can be made to do.

`state()` hashes everything the plugin stores — its three tables, its options,
its transients, its user and post meta, and how many posts there are — so a
script can say "the state is as it was" rather than trust a status code.
"""
import http.cookiejar, json, os, re, subprocess, urllib.error, urllib.parse, urllib.request


class Rig:
    def __init__(self, site_dir):
        self.dir = site_dir.rstrip('/')
        self.manifest = json.load(open(self.dir + '-manifest.json'))
        self.base = self.manifest['site']
        self.wp = ['php', os.environ.get('WP_CLI', '/home/claude/wp-cli.phar'), '--allow-root', '--path=' + self.dir]

    def session(self, login=None):
        return Session(self, login)

    def eval(self, php):
        out = subprocess.run(self.wp + ['eval', php], capture_output=True, text=True)
        assert out.returncode == 0, out.stderr[-400:]
        return out.stdout.strip()

    def state(self):
        return json.loads(self.eval(STATE).splitlines()[-1])

    def moved(self, before, after=None):
        """Which parts of the state differ, as text; '' when none."""
        after = after or self.state()
        return ', '.join(f'{k} {before[k]} -> {after[k]}' for k in sorted(before) if before[k] != after[k])


class Session:
    """One browser: a cookie jar, and nothing that follows a redirect for us."""

    def __init__(self, rig, login=None):
        self.rig = rig
        self.jar = http.cookiejar.CookieJar()

        class Stay(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, *a, **k):
                return None

        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), Stay)
        self.login = login
        if login:
            self.send('GET', '/wp-login.php')
            status, _, _ = self.send('POST', '/wp-login.php', form={'log': login, 'pwd': rig.manifest['password'], 'testcookie': '1', 'wp-submit': 'Log In'})
            assert status == 302 and any(c.name.startswith('wordpress_logged_in') for c in self.jar), f'{login} did not sign in ({status})'

    def send(self, method, path, json_body=None, form=None, raw=None, headers=None):
        headers = dict(headers or {})
        data = None
        if json_body is not None:
            data = json.dumps(json_body).encode()
            headers.setdefault('Content-Type', 'application/json')
        elif form is not None:
            data = urllib.parse.urlencode(form, doseq=True).encode()
            headers.setdefault('Content-Type', 'application/x-www-form-urlencoded')
        elif raw is not None:
            data = raw
        request = urllib.request.Request(self.rig.base + path, data=data, headers=headers, method=method)
        try:
            with self.opener.open(request, timeout=60) as r:
                return r.status, dict((k.lower(), v) for k, v in r.getheaders()), r.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as e:
            return e.code, dict((k.lower(), v) for k, v in e.headers.items()), e.read().decode('utf-8', 'replace')

    def rest_nonce(self):
        status, _, body = self.send('GET', '/wp-admin/admin-ajax.php?action=rest-nonce')
        assert status == 200 and re.fullmatch(r'[0-9a-f]{10}', body.strip()), (status, body[:40])
        return body.strip()


STATE = r'''
global $wpdb;
$out = [];
foreach (['folderfolio_folders', 'folderfolio_attachment_folders', 'folderfolio_folder_meta'] as $t) {
    $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$t}", ARRAY_N);
    if ($wpdb->last_error) { $rows = ['no table']; $wpdb->last_error = ''; }
    $out[$t] = count($rows) . ':' . substr(md5(serialize($rows)), 0, 10);
}
$o = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'folderfolio%' ORDER BY option_name", ARRAY_N);
$out['options'] = count($o) . ':' . substr(md5(serialize($o)), 0, 10);
$t = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_folderfolio%' ORDER BY option_name", ARRAY_N);
$out['transients'] = count($t) . ':' . substr(md5(serialize($t)), 0, 10);
$u = $wpdb->get_results("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE '%folderfolio%' ORDER BY umeta_id", ARRAY_N);
$out['user meta'] = count($u) . ':' . substr(md5(serialize($u)), 0, 10);
$p = $wpdb->get_results("SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_folderfolio%' ORDER BY meta_id", ARRAY_N);
$out['post meta'] = count($p) . ':' . substr(md5(serialize($p)), 0, 10);
$out['posts'] = $wpdb->get_var("SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(ID), 0)) FROM {$wpdb->posts}");
echo json_encode($out);
'''
