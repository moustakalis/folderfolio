#!/usr/bin/env python3
"""
Read a ZIP the way an attacker hopes an extractor will — security audit, phase 4.

    tests/security/zip-read.py <file.zip> [canary ...]

Says, and exits 1 on any of them:
  - an entry whose name is absolute, has a `..` or empty component, a
    backslash, a colon, a control character, a trailing dot or space, a
    Windows device name, or more than 255 bytes in one component;
  - two entries whose names are the same once case is folded, or once
    Unicode is normalised (macOS treats those as one file);
  - a canary anywhere in the archive's bytes, or in any entry once inflated;
  - an archive `zipfile` or `unzip -t` calls damaged;
  - a file that lands outside the directory it was extracted into.
Prints every name and the text of not-included.txt.
"""
import os, re, subprocess, sys, tempfile, unicodedata, zipfile

path, canaries = sys.argv[1], [c.encode() for c in sys.argv[2:]]
raw = open(path, 'rb').read()
faults = []
DEVICE = re.compile(r'^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\..*)?$', re.I)

try:
    z = zipfile.ZipFile(path)
    bad = z.testzip()
    if bad:
        faults.append(f'damaged entry: {bad!r}')
except Exception as e:
    print(f'NOT A ZIP: {e}')
    sys.exit(1)

seen_case, seen_norm = {}, {}
for info in z.infolist():
    name = info.filename
    print(f'  {info.file_size:>9}  {name!r}')
    parts = name.rstrip('/').split('/')
    if name.startswith('/') or re.match(r'^[A-Za-z]:', name):
        faults.append(f'absolute: {name!r}')
    for part in parts:
        if part in ('', '.', '..'):
            faults.append(f'component {part!r} in {name!r}')
        if '\\' in part or ':' in part:
            faults.append(f'backslash or colon in {name!r}')
        if re.search(r'[\x00-\x1f\x7f]', part):
            faults.append(f'control character in {name!r}')
        if part != part.rstrip('. '):
            faults.append(f'trailing dot or space in {name!r}')
        if DEVICE.match(part):
            faults.append(f'device name in {name!r}')
        if len(part.encode()) > 255:
            faults.append(f'component over 255 bytes in {name!r}')
        if re.search('[‪-‮⁦-⁩]', part):
            print(f'    (direction character in {name!r})')
    for seen, key, what in ((seen_case, name.casefold(), 'case'), (seen_norm, unicodedata.normalize('NFC', name).casefold(), 'Unicode form')):
        if key in seen and seen[key] != name:
            faults.append(f'same name by {what}: {seen[key]!r} and {name!r}')
        seen.setdefault(key, name)
    data = b'' if name.endswith('/') else z.read(info)
    for canary in canaries:
        if canary in data:
            faults.append(f'CANARY {canary.decode()} inside {name!r}')
    if os.path.basename(name).startswith('not-included'):
        print('    ---- ' + name)
        for line in data.decode('utf-8', 'replace').splitlines():
            print('    | ' + line)

for canary in canaries:
    if canary in raw:
        faults.append(f'CANARY {canary.decode()} in the archive bytes')

test = subprocess.run(['unzip', '-tqq', path], capture_output=True, text=True)
if test.returncode != 0:
    faults.append('unzip -t: ' + (test.stdout + test.stderr).strip()[:200])

with tempfile.TemporaryDirectory() as box:
    inner = os.path.join(box, 'in')
    os.mkdir(inner)
    subprocess.run(['unzip', '-qq', '-o', path, '-d', inner], capture_output=True)
    for root, dirs, files in os.walk(box):
        for f in files:
            full = os.path.realpath(os.path.join(root, f))
            if not full.startswith(os.path.realpath(inner) + os.sep):
                faults.append(f'extracted outside: {full}')

print(f'{len(z.infolist())} entries, {len(raw)} bytes')
print('FAULTS: ' + ('none' if not faults else ''))
for fault in sorted(set(faults)):
    print('  ' + fault)
sys.exit(1 if faults else 0)
