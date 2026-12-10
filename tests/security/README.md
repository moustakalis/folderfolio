# The security rig

A disposable WordPress to attack, for the audit in
`claude/plan-security-audit.md` (the project) — phase 0 of ten.

**Nothing here ships.** `tests/` is outside the ZIP and `bin/build-zip.sh`
fails a build that contains it — and, since 8 Dec, one that contains
`sec-as.php` under any path or any PHP that hooks `determine_current_user`
under any name (`tests/build/zip-guards.sh` proves both). `sec-as.php` is an authentication bypass: it
does nothing unless `FF_SECURITY_RIG` is defined in `wp-config.php`, the
request comes from the loopback address, and the site's own address is a
loopback address. **Never run `setup.sh` against a site somebody uses** — it
resets the database it is given.

## Build it

```sh
node tools/esbuild.mjs && bash bin/build-zip.sh        # what is attacked is what ships
WP_CORE=/path/to/wordpress bash tests/security/setup.sh [site-dir]
```

| Variable | Default | |
|---|---|---|
| `SEC_ZIP` | `dist/folderfolio.zip` | the release ZIP, unpacked as the Plugins screen would |
| `SEC_PORT` | `9421` | |
| `SEC_DB` | `wp_sec` | dropped and recreated |
| `SEC_MULTISITE` | — | `1` for a network of two sites; the second is at `/two/` |

It needs what the e2e rig needs (`tests/e2e/rig/setup.sh`): MariaDB or MySQL
with root over the socket, PHP with mysqli and gd, a WordPress core directory,
and wp-cli.

It writes `<site-dir>-manifest.json` **beside** the site, outside its web
root: every id the fixtures made, and the rig's one password. Later phases
read ids from there; do not hard-code them.

## Ask as somebody

```sh
tests/security/req.sh sec_author GET /wp-json/folderfolio/v1/folders
tests/security/req.sh -          GET /wp-json/folderfolio/v1/health      # anonymous
tests/security/req.sh sec_editor POST /wp-json/folderfolio/v1/folders '{"name":"x"}'
SEC_URL=http://127.0.0.1:9422 tests/security/req.sh sec_siteadmin GET /two/wp-json/folderfolio/v1/settings
```

A request with `X-FF-As: <login>` is that user's; a login that does not exist
is nobody's. **The header is not a cookie, so core asks for no REST nonce** —
a header request tests a route's permission callback and nothing else. A
nonce, a forged request or a state-changing GET is tested with a real
session: sign in at `wp-login.php` with the manifest's password.

## The people

Nine who attack and one who is attacked.

| Login | Is | Why |
|---|---|---|
| `sec_admin` | administrator | the pin (rule 2); on a network, of site 1 only |
| `sec_editor` | editor | everything but **Lock** |
| `sec_author` | author | `create + assign + download`; owns two files and a draft |
| `sec_contributor` | contributor | `edit_posts`, no `upload_files` |
| `sec_subscriber` | subscriber | a login and nothing else |
| `sec_stranger` | `ff_sec_stranger` | a role the matrix has never heard of — `Capabilities::legacyFallback()` |
| `sec_granted` | author + `folderfolio_manage_folders` | the per-user bypass |
| `sec_tworoles` | contributor + `ff_sec_stranger` | one role the matrix knows, one it does not |
| `sec_siteadmin` | administrator of site 2 only | networks only; not a super admin |
| `sec_owner` | author | **the victim**: owns everything the others must not reach |

On a network the only super admin is `admin`, who is nobody's persona.

## The fixtures

- **Media**, one tree: *Sec media* → *Brand* → *Logos*; *Locked* (locked) →
  *Locked child*; *Gallery* (the Gallery kind); *Owner files*; *Traps*. Ten
  attachments: three of the owner's, two of the author's, one of the
  administrator's, a text document, one uploaded to the owner's private post,
  and the two below. `owner_1` is filed twice (many-to-many).
- **Posts and pages**, a tree each: the owner's published, draft, pending,
  private and password-protected posts, the author's own draft, the owner's
  private and published pages.
- **A post type with no folders**: `sec_book`, registered by `sec-as.php`,
  never ticked under *Folders for*.
- **Two files that are not in uploads and say they are**, both in *Traps*:
  an attachment whose `_wp_attached_file` is `../../wp-config.php`, and one
  that is a symlink from uploads to `<site-dir>-outside.txt`.
- **Four smart folders**, one per kind of rule that reaches SQL differently:
  type, author *me*, name contains, size.

**Canaries**: `FF-SEC-CANARY-WPCONFIG` (in `wp-config.php`),
`FF-SEC-CANARY-OUTSIDE` (the file outside uploads), `FF-SEC-CANARY-CONTENT`
(every post's body), `FF-SEC-CANARY-DOCUMENT` (the text document). "Did it
leak" is a grep of the response.

## The importers against hostile data

```sh
wp --path=/path/to/site --user=sec_admin eval-file tests/security/hostile-import.php
```

Creates the three table plugins' tables (FileBird, CatFolders, Real Media
Library — as their own installers make them) and the six taxonomy plugins'
terms, **every name in them hostile**: a quote-and-backslash value marked at
both ends, tags, entities once and twice encoded, format specifiers, control
characters, 240 characters, blanks. Then, for each of the nine sources,
previews, imports and undoes, and says:

- whether any query carried a rival's text **anywhere but inside a bound
  string** (`tests/Integration/Security/SqlText.php` reads each one);
- whether anything was **stored** with a tag, a control character or more
  than 191 characters;
- how many folders each import made and how many were left after undo.

It removes the tables and terms it made, and exits 1 if it found anything.
It refuses a site without the rig's constant. Run it after touching an
importer; it is not in CI, because a test database's tables are temporary
and `SHOW TABLES` does not list those.

## The ZIP, attacked

Four scripts for phase 4, each saying what it found and exiting 1 if it
found anything:

```sh
# More traps under the Traps folder: paths that leave uploads every way a
# stored path can, files and folders with hostile names.
wp --path=/path/to/site --user=sec_admin eval-file tests/security/hostile-files.php

# Any ZIP, read as an attacker hopes an extractor will: every name, every
# byte for a canary, and where its files land when it is unpacked.
tests/security/zip-read.py traps.zip FF-SEC-CANARY-WPCONFIG FF-SEC-CANARY-OUTSIDE

# Every Range a client can ask a download for, each answer held to the whole.
tests/security/zip-ranges.py sec_admin 1

# Slow downloads against PHP's workers (finding F1, and its fix). Puts the
# rig behind nginx and PHP-FPM, because PHP's built-in server takes a
# script's whole output into memory and is no model for this. Four people
# open slow downloads; it prints what each was answered and whether the
# site still answers.
tests/security/slow-downloads.sh /path/to/site            # 4 workers, 60 MB; nginx as it comes
SLOW_NO_BUFFER=1 tests/security/slow-downloads.sh /path/to/site   # nginx not buffering — as Apache with mod_php
```

`zip-read.py` reports the two `café.png` files of `hostile-files.php` (one
composed, one decomposed) as the same name by Unicode form. That is its
known answer on that folder: such a pair cannot arrive by upload, because
WordPress takes the accent off a file's name.

## Requests from somewhere else

Phase 5: what a page on another site can make a signed-in person's browser
do. These three use **real sessions** — they sign in at `wp-login.php` with
the rig's password (read from the manifest, never printed) and send cookies.
`X-FF-As` is not used: that header is the rig's own way in and says nothing
about a browser. `rig.py` is what the two Python scripts share.

```bash
# Every route and both settings forms, with cookies and without the nonce a
# foreign page cannot read — as JSON, as a form, as text/plain, as a GET that
# says it is a POST, with a method override, with somebody else's nonce, from
# another origin, as JSONP. After each sweep the plugin's whole state is
# hashed again and has to be what it was. Exits 1 otherwise.
tests/security/forgery.py /path/to/site
tests/security/forgery.py /path/to/site --control   # then once with the real nonce; wrecks the fixtures

# Every GET the plugin answers, as a plain GET, with the state hashed before
# and after each: which reads write. What is known to is listed in the script
# with its reason; anything else exits 1. Since G1's fix that includes
# post-new.php with a folder in its address: it files the new draft only with
# the nonce the person's own list screen was handed, and the script sends it
# without, with it, and with somebody else's.
tests/security/reads-that-write.py /path/to/site

# A real Chromium, signed in as sec_author, opening pages served from another
# site (localhost:9431 against the rig's 127.0.0.1): a link, a redirect, an
# <img>, an <iframe>, fetch(), a form that posts itself. Says which of them
# the browser sends cookies with, by what changed on the rig — which since
# G1's fix has to be nothing: an auto-draft filed, or a folder made, exits 1.
node tests/security/cross-site.mjs /path/to/site     # from the repo's root
```

Rebuild the rig before `reads-that-write.py` if anything has listed a smart
folder with a size rule: the size index is built once, and the script
expects to see it built.

## Two at once, and the ceiling

Phase 6: what two requests do to each other, and what one costs when the
tree is as big as it may get. Both use real sessions; both leave the rig
needing a rebuild.

```bash
# Requests that leave at the same instant. The tree, in pairs: two moves
# that make a loop, one name made twice, a child made in a folder being
# deleted, two orders for one level, a move out of a folder being copied.
# The files, in pairs: two arrangements of one folder's files, the same
# filing twice, one file moved two ways, files filed in a folder being
# deleted. Then more than two: a ring of four moves, one name six times,
# eight writes of every kind. After each attempt the tables are checked.
# Prints how many attempts of each kind left them wrong; exits 1 if any
# did. The rig's server has four workers (SEC_WORKERS), which is what lets
# requests overlap.
tests/security/races.py /path/to/site [attempts]

# Adds 18,171 folders and 100,000 filed files by SQL, then times the
# heaviest requests as the lowest role that can send each, asks a second
# PHP with 128 MB (port 9422) whether it can answer them too, and ends by
# making folders as an Author until one is refused — at the limit, with
# the tree still answering at 128 MB.
# Budget: 2 s a request and an answer at 128 MB; exits 1 when over.
tests/security/ceiling.py /path/to/site

# Past the limit, by SQL: where the tree stops answering at a memory limit.
tests/security/edge.py /path/to/site 256 10000 200000 [files]
```

## The public surface

Phase 7: what a visitor who is not signed in, and a Contributor, can get
out of the gallery and out of the folder filter.

```bash
# One folder with a file in every state a file can be in, and what each
# door shows a visitor of it (the block, the shortcode by id and by path,
# the post over REST, the feed, the search page) beside what WordPress
# itself shows. The attributes every way they can be wrong. A Contributor:
# the block renderer for every folder, guessed paths in a draft. The
# folder parameters on every query a visitor can cause, with a logger on
# posts_clauses. And what a gallery of a very large folder costs — as a
# visitor, as a Contributor, and four at once behind nginx and PHP-FPM
# when they are installed. Adds 100,000 attachment rows: rebuild after.
tests/security/public.py /path/to/site [doors,attributes,contributor,filter,cost]
```

## The platform

Phase 8's: two rigs, a single site and a network.

```bash
SEC_MULTISITE=1 SEC_PORT=9422 SEC_DB=wp_sec_ms tests/security/setup.sh /path/to/network

# network    each site's folders are its own: an administrator of one site
#            against every route of the other, both ways; a site made later,
#            a site deleted, a site with no tables yet; switch_to_blog().
# cli        every command with no --user, with a Subscriber, with the
#            administrator; the paths a command writes to; the help.
# claims     the readme's sentences: no outbound request (a logger on
#            WordPress's HTTP API, and a browser's network log of every
#            screen — network-log.mjs); no script for visitors; deactivating
#            loses nothing; nothing on disk moves; the importer only reads
#            (only-reads.php: everything that is not the plugin's, row for
#            row, before and after nine imports and their undos).
# uninstall  DESTROYS BOTH RIGS. Everything the plugin can store is made to
#            exist, it is uninstalled as the Plugins screen does it, and the
#            whole database is searched for its name.
tests/security/platform.py /path/to/site /path/to/network [network,cli,claims,uninstall]
```

Rebuild both afterwards. To run it on another PHP, put that PHP first on
`PATH` before `setup.sh` and the script (a PHP 8.1 built from source needs
`mysqli`, `gd` and `zip`). **A network on WordPress 6.4 cannot be made on a
port**: `wpmu_create_blog()` there strips the colon from the domain
(`127.0.0.19424`) and the second site never answers.

## What the rig is not

- `php -S` does not rewrite `/two/wp-admin/`, so the second site of a network
  is reachable over REST and not through its admin screens.
- It is WordPress as installed, with one plugin. The dev site's stack — Greek,
  Elementor, 1,053 folders, four rivals' data — is confirmed there, by hand,
  reading only.
