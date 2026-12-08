#!/usr/bin/env bash
#
# What bin/stage-plugin.sh and bin/build-zip.sh refuse to ship, proved by
# trying to ship it.
#
# The two scripts decide what is in the plugin an administrator installs, and
# nothing else in the test suites runs them against a tree that has something
# wrong with it: a clean checkout builds a clean ZIP whether the guards exist
# or not. So this makes a copy of the plugin's own files, plants one wrong
# thing at a time, and expects each build to stop and name it.
#
# The cases are the ones that have happened or nearly did (security audit,
# leads 12, 16 and 17):
#
#   - an iCloud conflict copy in includes/ — untracked, and with a space;
#   - a file that is not code, left in a directory that is copied whole;
#   - the repository's README.md;
#   - a test login, by its name and by what it does.
#
# Usage, from the plugin root:  bash tests/build/zip-guards.sh
# CI runs it after the real ZIP is built. It writes only under a temp dir.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT

failures=0
cases=0

# A tree with the plugin's files and the two scripts, committed, so that
# "untracked" means something in it.
base() {
  local dir="$1"
  mkdir -p "${dir}"
  (cd "${ROOT}" && cp -R folderfolio.php uninstall.php includes blocks languages LICENSE readme.txt README.md bin "${dir}/")
  if [ -d "${ROOT}/assets/build" ]; then
    mkdir -p "${dir}/assets" && cp -R "${ROOT}/assets/build" "${dir}/assets/"
  fi
  # A checkout may itself hold what this is about to plant.
  find "${dir}" -name '* [0-9].*' -delete
  (cd "${dir}" && git init -q . && git add -A . \
    && git -c user.name=guards -c user.email=guards@example.invalid commit -q -m base)
}

commit() {
  (cd "$1" && git add -A . && git -c user.name=guards -c user.email=guards@example.invalid commit -q -m planted)
}

# expect <name> <fail|pass> <text the output must hold, or ''> -- command…
expect() {
  local name="$1" want="$2" text="$3"
  shift 4
  cases=$((cases + 1))

  local out status
  out="$("$@" 2>&1)"
  status=$?

  local got="pass"
  [ "${status}" -ne 0 ] && got="fail"

  if [ "${got}" != "${want}" ]; then
    failures=$((failures + 1))
    echo "NOT OK  ${name}: the build should ${want}, and it did not"
    echo "${out}" | tail -5 | sed 's/^/        /'
    return
  fi

  if [ -n "${text}" ] && ! echo "${out}" | grep -qF -- "${text}"; then
    failures=$((failures + 1))
    echo "NOT OK  ${name}: stopped, but did not say \"${text}\""
    echo "${out}" | tail -5 | sed 's/^/        /'
    return
  fi

  echo "ok      ${name}"
}

build() { (cd "$1" && bash bin/build-zip.sh); }
build_anyway() { (cd "$1" && FF_ALLOW_UNTRACKED=1 bash bin/build-zip.sh); }
stage() { (cd "$1" && bash bin/stage-plugin.sh "$1/staged"); }

# ---------------------------------------------------------------- the control

base "${WORK}/clean"
expect "a clean tree builds" pass "Created dist/folderfolio.zip" -- build "${WORK}/clean"

cases=$((cases + 1))
if zipinfo -1 "${WORK}/clean/dist/folderfolio.zip" 2>/dev/null | grep -q 'README\.md$'; then
  failures=$((failures + 1))
  echo "NOT OK  the repository's README.md is in the ZIP"
else
  echo "ok      the repository's README.md is not in the ZIP"
fi

# ------------------------------------------------------------ a conflict copy

base "${WORK}/conflict"
cp "${WORK}/conflict/includes/Blocks/GalleryQuery.php" "${WORK}/conflict/includes/Blocks/GalleryQuery 2.php"

expect "an untracked conflict copy stops the ZIP" fail "untracked files would ship" -- build "${WORK}/conflict"
expect "…and is named" fail "includes/Blocks/GalleryQuery 2.php" -- build "${WORK}/conflict"
expect "…and stops the staging the browser suite uses" fail "GalleryQuery 2.php" -- stage "${WORK}/conflict"
expect "…and is not let through by FF_ALLOW_UNTRACKED" fail "not the plugin's" -- build_anyway "${WORK}/conflict"

# -------------------------------------------- an untracked file, plainly named

base "${WORK}/untracked"
printf '<?php\n\nif (!defined("ABSPATH")) {\n    exit;\n}\n' > "${WORK}/untracked/includes/Support/Scratch.php"

expect "an untracked PHP file stops the ZIP" fail "includes/Support/Scratch.php" -- build "${WORK}/untracked"
expect "…unless the build is told to take it" pass "" -- build_anyway "${WORK}/untracked"

# ------------------------------------------------------------ not the plugin's

base "${WORK}/notes"
echo "remember to remove this" > "${WORK}/notes/includes/notes.md"
commit "${WORK}/notes"
expect "a committed file that is not PHP, under includes/" fail "includes/notes.md" -- build "${WORK}/notes"

base "${WORK}/backup"
cp "${WORK}/backup/blocks/gallery/render.php" "${WORK}/backup/blocks/gallery/render.php.bak"
commit "${WORK}/backup"
expect "a committed backup beside the block" fail "blocks/gallery/render.php.bak" -- build "${WORK}/backup"

# ----------------------------------------------------------- the README again

base "${WORK}/readme"
(cd "${WORK}/readme" && sed -i.orig 's/^for f in LICENSE readme.txt; do$/for f in LICENSE README.md readme.txt; do/' bin/stage-plugin.sh && rm -f bin/stage-plugin.sh.orig)
expect "README.md, if the staging ever copies it again" fail "README.md" -- build "${WORK}/readme"

# ---------------------------------------------------------------- test logins

base "${WORK}/login-name"
printf '<?php\n\nif (!defined("ABSPATH")) {\n    exit;\n}\n' > "${WORK}/login-name/includes/sec-as.php"
commit "${WORK}/login-name"
expect "a test login by its name" fail "a test login is in" -- build "${WORK}/login-name"

base "${WORK}/login-code"
cat > "${WORK}/login-code/includes/Support/Whoami.php" <<'PHP'
<?php

if (!defined('ABSPATH')) {
    exit;
}

add_filter('determine_current_user', static fn ($id) => $id);
PHP
commit "${WORK}/login-code"
expect "a test login by what it does, under any name" fail "code that signs a request in" -- build "${WORK}/login-code"
expect "…and the line is shown" fail "includes/Support/Whoami.php" -- build "${WORK}/login-code"

# -----------------------------------------------------------------------------

echo
if [ "${failures}" -ne 0 ]; then
  echo "${failures} of ${cases} failed."
  exit 1
fi

echo "All ${cases} passed."
