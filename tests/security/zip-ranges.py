#!/usr/bin/env python3
"""
Every Range a client can ask a download for — security audit, phase 4.

    tests/security/zip-ranges.py <login> <folder id>      (SEC_URL as req.sh)

Fetches the folder's ZIP whole, then asks for pieces of it and holds each
answer to the whole: a 206 must carry exactly the bytes its Content-Range
names, a 200 the whole file, a 416 nothing; and Content-Length must be what
arrived. Exits 1 on any difference.
"""
import json, os, subprocess, sys, urllib.request, urllib.error

base = os.environ.get('SEC_URL', 'http://127.0.0.1:9421')
login, folder = sys.argv[1], sys.argv[2]

def get(url, headers=None, method='GET'):
    request = urllib.request.Request(url, headers={'X-FF-As': login, **(headers or {})}, method=method)
    try:
        with urllib.request.urlopen(request, timeout=60) as r:
            return r.status, dict((k.lower(), v) for k, v in r.getheaders()), r.read()
    except urllib.error.HTTPError as e:
        return e.code, dict((k.lower(), v) for k, v in e.headers.items()), e.read()

status, _, body = get(f'{base}/wp-json/folderfolio/v1/folders/{folder}/zip')
url = json.loads(body)['data']['url']
status, headers, whole = get(url)
assert status == 200, status
L = len(whole)
etag = headers.get('etag', '')
print(f'whole: {L} bytes, ETag {etag}, Accept-Ranges {headers.get("accept-ranges")}')
assert int(headers['content-length']) == L, 'the whole file is not its Content-Length'

cases = [
    ('bytes=0-0', 206, (0, 0)), ('bytes=0-99', 206, (0, 99)), (f'bytes=100-{L - 1}', 206, (100, L - 1)),
    ('bytes=100-', 206, (100, L - 1)), (f'bytes={L - 1}-', 206, (L - 1, L - 1)), ('bytes=-1', 206, (L - 1, L - 1)),
    ('bytes=-100', 206, (L - 100, L - 1)), (f'bytes=0-{L - 1}', 200, None), (f'bytes=0-{L + 1000}', 200, None),
    (f'bytes=-{L}', 200, None), (f'bytes=-{L + 5}', 200, None), ('bytes=-99999999999999999999999', 200, None),
    (f'bytes={L}-', 416, None), (f'bytes={L + 1}-{L + 2}', 416, None), ('bytes=5-2', 416, None),
    ('bytes=99999999999999999999999-', 416, None), ('bytes=18446744073709551616-18446744073709551620', 416, None),
    ('bytes=-0', 416, None),
    # Not single byte ranges: a server may ignore them and send the file.
    ('bytes=0-1,5-6', 200, None), ('bytes=--5', 200, None), ('bytes=abc-def', 200, None), ('bytes=', 200, None),
    ('items=0-5', 200, None), ('bytes=0x10-0x20', 200, None), ('bytes= 5 - 9 ', 200, None), ('bytes=+5-9', 200, None),
    ('bytes=5-9\r\nX-Injected: 1', 200, None), ('bytes=1e3-', 200, None), ('bytes=-', 200, None), ('BYTES=0-9', None, None),
]
faults = []

for header, want, span in cases:
    try:
        status, h, body = get(url, {'Range': header})
    except Exception as e:  # the client refuses to send it at all
        print(f'  {header!r:52} not sendable: {type(e).__name__}')
        continue
    line = f'  {header!r:52} {status} {h.get("content-range", ""):28} {len(body)} bytes'
    problem = None
    if 'x-injected' in h:
        problem = 'a header was injected'
    if status == 206:
        try:
            unit, rest = h['content-range'].split(' ')
            a, b = rest.split('/')[0].split('-')
            a, b, total = int(a), int(b), int(rest.split('/')[1])
            if total != L or body != whole[a:b + 1] or int(h['content-length']) != len(body):
                problem = 'the bytes are not the ones Content-Range names'
            if span and (a, b) != span:
                problem = f'expected {span}'
        except Exception as e:
            problem = f'unreadable Content-Range ({e})'
    elif status == 200:
        if body != whole:
            problem = 'a 200 that is not the whole file'
    elif status == 416:
        if body.strip() not in (b'',) or h.get('content-range') != f'bytes */{L}':
            problem = '416 with a body or without bytes */length'
    else:
        problem = 'unexpected status'
    if want is not None and status != want and not problem:
        problem = f'expected {want}'
    print(line + (f'   <-- {problem}' if problem else ''))
    if problem:
        faults.append(f'{header!r}: {problem}')

# If-Range: the right validator resumes, a wrong one starts again.
for validator, want in ((etag, 206), ('"something-else"', 200), ('Wed, 21 Oct 2015 07:28:00 GMT', 200), (etag.strip('"'), 200)):
    status, h, body = get(url, {'Range': 'bytes=10-19', 'If-Range': validator})
    ok = (status == want) and (body == (whole[10:20] if want == 206 else whole))
    print(f'  If-Range {validator!r:40} {status}' + ('' if ok else f'   <-- expected {want}'))
    if not ok:
        faults.append(f'If-Range {validator!r}')

status, h, body = get(url, method='HEAD')
ok = status == 200 and body == b'' and int(h['content-length']) == L
print(f'  HEAD {status}, Content-Length {h.get("content-length")}, {len(body)} bytes' + ('' if ok else '   <-- wrong'))
if not ok:
    faults.append('HEAD')

status, h, body = get(url, {'Range': 'bytes=0-9'}, method='HEAD')
print(f'  HEAD with a Range {status} {h.get("content-range", "")} {len(body)} bytes')

print('FAULTS: ' + ('none' if not faults else ''))
for fault in faults:
    print('  ' + fault)
sys.exit(1 if faults else 0)
