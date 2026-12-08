#!/usr/bin/env python3
"""
Every state change without its nonce — security audit, phase 5.

    tests/security/forgery.py <site-dir> [--control]

**The rig only**, and with **real sessions**: it signs in at wp-login.php with
the password in the rig's manifest (never printed) and sends cookies, as a
browser on somebody else's page would. `X-FF-As` is not used anywhere here —
that header is the rig's own way in, and proves nothing about a browser.

What a page elsewhere can make a signed-in person's browser send is a request
with their cookies and **without** a nonce it cannot read. So, for every route
of the plugin and each of its three admin-post actions:

  rest · no nonce            the request as JSON, cookies only
  rest · as a form           the same as a form post (what a <form> can send)
  rest · as text/plain       JSON in a text/plain body (the enctype trick)
  rest · GET + _method       a plain GET that says it is a POST or a DELETE
  rest · method override     POST with X-HTTP-Method-Override
  rest · somebody's nonce    another person's nonce, in the header
  rest · nonce in the query  another person's nonce, as _wpnonce
  rest · another origin      cookies, no nonce, Origin: https://evil.example
  rest · jsonp               every GET route with _jsonp, cookies, no nonce
  post · …                   the settings form and the tools form: no nonce,
                             somebody else's, the other form's, and signed out

After each sweep the plugin's whole state is hashed again — its three tables,
its options, its user and post meta — and has to be what it was. A status
code says what the server answered; the hash says what it did.

`--control` then sends everything once more with the session's own nonce, to
show the requests are well formed: each has to reach its handler, and the
state moves. It wrecks the fixtures: rebuild the rig afterwards.

Exits 1 if any sweep changed anything or any answer was not a refusal.
"""
import json, os, re, sys, urllib.parse

sys.dont_write_bytecode = True
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rig import Rig

rig = Rig(sys.argv[1])
control = '--control' in sys.argv
manifest = rig.manifest
F, M, S = manifest['folders'], manifest['media'], manifest['smart']
faults = []
Session, state, wp_eval = rig.session, rig.state, rig.eval


# ---------------------------------------------------------------- the routes

VALUES = {
    'name': 'Forged', 'parent_id': F['media_root'], 'color': 'red', 'icon': 'star', 'sort_order': 1,
    'children': 'cascade', 'reassign_to': F['media_root'], 'with_files': False, 'scope': 'files',
    'order': 'title_asc', 'locked': True, 'starred': True, 'kind': 'gallery', 'pinned': True,
    'ids': [F['logos']], 'place': 'start', 'text': 'Forged\n  Forged child', 'folder_id': F['brand'],
    'attachment_ids': [M['author_1']], 'mode': 'add', 'source_folder_id': F['brand'],
    'rules': [{'field': 'type', 'op': 'is', 'value': 'image'}], 'tool': 'rebuild-paths',
    'rail': {'width': 333}, 'document': {'format': 1, 'folders': [{'id': 1, 'parent': 0, 'name': 'Forged import'}], 'assignments': []},
    'counts': 'direct', 'include_descendants': True, 'assignments': True,
}
# What the route's own {id} or {source} is, by the route.
PATHS = [
    (r'/smart/\(\?P<id>', str(S['named'])), (r'/attachments/\(\?P<id>', str(M['author_1'])),
    (r'/import/\(\?P<source>', 'filebird'), (r'/folders/\(\?P<id>', str(F['logos'])),
]


def routes():
    status, _, body = Session().send('GET', '/wp-json/folderfolio/v1')
    assert status == 200, status
    out = []
    for route, spec in json.loads(body)['routes'].items():
        if route == '/folderfolio/v1':
            continue
        path = route
        for pattern, value in PATHS:
            if re.search(pattern, path):
                path = re.sub(r'\(\?P<\w+>[^)]*\)', value, path, count=1)
        assert '(?P' not in path, path
        for endpoint in spec['endpoints']:
            args = endpoint['args'] if isinstance(endpoint['args'], dict) else {}
            body = {k: VALUES[k] for k in args if k in VALUES and k not in ('id', 'source')}
            if path.endswith('/files/order'):
                body['ids'] = [M['author_1']]
            if path.endswith('/duplicate'):
                body.pop('order', None)
            if path.endswith('/settings'):
                body = {'count_mode': 'recursive'}
            for method in endpoint['methods']:
                out.append((method, '/wp-json' + path, body))
    return out


def as_form(body):
    """A JSON body as the pairs a <form> would send: `ids[]=3`, `rail[width]=333`."""
    pairs = []

    def walk(key, value):
        if isinstance(value, dict):
            for k, v in value.items():
                walk(f'{key}[{k}]', v)
        elif isinstance(value, list):
            for i, v in enumerate(value):
                walk(f'{key}[{i}]', v)
        elif isinstance(value, bool):
            pairs.append((key, '1' if value else '0'))
        else:
            pairs.append((key, value))

    for k, v in body.items():
        walk(k, v)
    return pairs


def refused(status, body, mode):
    """A refusal: 401 or 403."""
    return status in (401, 403)


def refused_or_unread(status, body, mode):
    """…or, where the body cannot be read as arguments at all, core's 400
    for a missing one — which it answers before it asks who is there."""
    return status in (401, 403) or (status == 400 and '"rest_missing_callback_param"' in body)


def sweep(label, requests, check=refused):
    before = state()
    answers = {}
    for send, what in requests:
        status, headers, body = send()
        answers[status] = answers.get(status, 0) + 1
        if not check(status, body, label):
            faults.append(f'{label}: {what} answered {status} {body[:140]!r}')
    after = state()
    moved = sorted(k for k in before if before[k] != after[k])
    if moved:
        faults.append(f'{label}: the state moved — {", ".join(f"{k} {before[k]} -> {after[k]}" for k in moved)}')
    tally = ', '.join(f'{n} x {s}' for s, n in sorted(answers.items()))
    print(f'  {label:<28} {len(requests):>3} requests · {tally:<22} · state {"MOVED: " + ", ".join(moved) if moved else "as it was"}')
    return answers


def with_query(path, **params):
    return path + ('&' if '?' in path else '?') + urllib.parse.urlencode(params)


ROUTES = routes()
writes = [r for r in ROUTES if r[0] != 'GET']
reads = [r for r in ROUTES if r[0] == 'GET']
admin, editor = Session('sec_admin'), Session('sec_editor')
admin_nonce, editor_nonce = admin.rest_nonce(), editor.rest_nonce()
assert admin_nonce != editor_nonce

print(f'{len(ROUTES)} handlers ({len(writes)} that write), sent as sec_admin with a real session')

sweep('rest · no nonce', [(lambda m=m, p=p, b=b: admin.send(m, p, json_body=b), f'{m} {p}') for m, p, b in writes])
sweep('rest · as a form', [(lambda m=m, p=p, b=b: admin.send(m, p, form=as_form(b)), f'{m} {p}') for m, p, b in writes])
sweep('rest · as text/plain', [(lambda m=m, p=p, b=b: admin.send(m, p, raw=json.dumps(b).encode(), headers={'Content-Type': 'text/plain'}), f'{m} {p}') for m, p, b in writes], refused_or_unread)
sweep('rest · GET + _method', [(lambda m=m, p=p, b=b: admin.send('GET', p + ('&' if '?' in p else '?') + urllib.parse.urlencode([('_method', m)] + as_form(b))), f'GET?_method={m} {p}') for m, p, b in writes])
sweep('rest · method override', [(lambda m=m, p=p, b=b: admin.send('POST', p, json_body=b, headers={'X-HTTP-Method-Override': m}), f'POST as {m} {p}') for m, p, b in writes])
sweep('rest · somebody\'s nonce', [(lambda m=m, p=p, b=b: admin.send(m, p, json_body=b, headers={'X-WP-Nonce': editor_nonce}), f'{m} {p}') for m, p, b in writes])
sweep('rest · nonce in the query', [(lambda m=m, p=p, b=b: admin.send(m, with_query(p, _wpnonce=editor_nonce), json_body=b), f'{m} {p}') for m, p, b in writes])
sweep('rest · another origin', [(lambda m=m, p=p, b=b: admin.send(m, p, json_body=b, headers={'Origin': 'https://evil.example'}), f'{m} {p}') for m, p, b in ROUTES])


def jsonp_refused(status, body, mode):
    # Core wraps the refusal in the callback; what matters is that it *is* the refusal.
    return status == 401 and body.startswith('/**/cb(') and '"rest_forbidden"' in body or status in (401, 403)


sweep('rest · jsonp', [(lambda p=p: admin.send('GET', with_query(p, _jsonp='cb')), f'GET {p}?_jsonp') for m, p, b in reads], jsonp_refused)

# ------------------------------------------------------------- the two forms

status, _, page = admin.send('GET', '/wp-admin/admin.php?page=folderfolio')
assert status == 200, status
status, _, tools = admin.send('GET', '/wp-admin/admin.php?page=folderfolio&tab=status')
forms = {}
for html in (page, tools):
    for form in re.findall(r'<form[^>]*admin-post\.php.*?</form>', html, re.S):
        action = re.search(r'name="action"\s+value="([a-z_]+)"', form) or re.search(r'value="([a-z_]+)"\s+name="action"', form)
        nonce = re.search(r'name="_wpnonce"\s+value="([0-9a-f]{10})"', form)
        if action and nonce:
            forms[action.group(1)] = nonce.group(1)
assert set(forms) == {'folderfolio_save_settings', 'folderfolio_run_tool'}, sorted(forms)
SAVE, TOOL = 'folderfolio_save_settings', 'folderfolio_run_tool'
others = {a: wp_eval(f'wp_set_current_user({manifest["users"]["sec_editor"]}); echo wp_create_nonce("{a}");') for a in forms}
save_body = {'action': SAVE, 'count_mode': 'recursive', 'startup_folder': str(F['brand']), 'post_types[]': ['post', 'page', 'sec_book']}
tool_body = {'action': TOOL, 'tool': 'remove-orphans'}
anonymous = Session()


def post(session, body, **extra):
    return lambda: session.send('POST', '/wp-admin/admin-post.php', form={**body, **extra})


def form_refused(status, body, mode):
    return status == 403


sweep('post · no nonce', [(post(admin, save_body), 'save'), (post(admin, tool_body), 'tool')], form_refused)
sweep('post · somebody\'s nonce', [(post(admin, save_body, _wpnonce=others[SAVE]), 'save'), (post(admin, tool_body, _wpnonce=others[TOOL]), 'tool')], form_refused)
sweep('post · the other form\'s', [(post(admin, save_body, _wpnonce=forms[TOOL]), 'save with the tools\' nonce'), (post(admin, tool_body, _wpnonce=forms[SAVE]), 'tool with the settings\' nonce')], form_refused)
sweep('post · as a GET, no nonce', [(lambda b=b: admin.send('GET', with_query('/wp-admin/admin-post.php', **b)), w) for b, w in ((save_body, 'save'), (tool_body, 'tool'))], form_refused)
# Signed out there is nobody to refuse: core runs admin_post_nopriv_*, which nothing here listens to.
sweep('post · signed out', [(post(anonymous, save_body, _wpnonce=forms[SAVE]), 'save'), (post(anonymous, tool_body, _wpnonce=forms[TOOL]), 'tool')], lambda s, b, m: s in (200, 302, 400, 403) and 'folderfolio-done' not in b)

if control:
    print('control — the same requests with the session\'s own nonce:')
    # Core's own rule, shown once: with a nonce in its address a GET that
    # says `_method=POST` is a POST. Nothing of the plugin's puts the REST
    # nonce in an address; this is why it must never.
    status, _, body = admin.send('GET', with_query(f'/wp-json/folderfolio/v1/folders/{F["traps"]}/star', _method='POST', starred='1', _wpnonce=admin_nonce))
    print(f'  a GET with _method=POST and the nonce in its address: {status}')
    shown = []

    def note(status, body, mode):
        shown.append((status, body[:110]))
        return True

    # Deletes last, so that what they remove is still there for the others.
    ordered = sorted(writes, key=lambda r: r[0] == 'DELETE')
    answers = sweep('rest · own nonce', [(lambda m=m, p=p, b=b: admin.send(m, p, json_body=b, headers={'X-WP-Nonce': admin_nonce}), f'{m} {p}') for m, p, b in ordered], note)
    faults[:] = [f for f in faults if not f.startswith('rest · own nonce')]
    for (m, p, b), (status, body) in zip(ordered, shown):
        if not 200 <= status < 300:
            print(f'    {status} {m} {p.replace("/wp-json/folderfolio/v1", "")}: {body}')
    # A 400 in the plugin's own envelope is the handler saying no to what was
    # asked ("a folder with that name already exists"): the request got there.
    reached = sum(1 for status, body in shown if 200 <= status < 300 or '"success":false' in body)
    ok = sum(n for s, n in answers.items() if 200 <= s < 300)
    print(f'  {reached} of {len(writes)} reached their handler; {ok} answered 2xx')
    if reached < len(writes):
        faults.append(f'control: {len(writes) - reached} requests were refused even with the nonce — they prove nothing above')
    status, headers, _ = post(admin, save_body, _wpnonce=forms[SAVE])()
    print(f'  the settings form with its own nonce: {status} -> {headers.get("location", "")[-60:]}')
    if status != 302 or 'folderfolio-done=saved' not in headers.get('location', ''):
        faults.append(f'control: the settings form answered {status}')

print('FAULTS:' if faults else 'No sweep changed anything, and every answer was a refusal.')
for fault in faults:
    print('  -', fault)
sys.exit(1 if faults else 0)
