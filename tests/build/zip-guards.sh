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

  if [ -n "${text}" ] && ! grep -qF -- "${text}" <<<"${out}"; then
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
names="$(zipinfo -1 "${WORK}/clean/dist/folderfolio.zip" 2>/dev/null)"
if [ -z "${names}" ] || grep -q 'README\.md$' <<<"${names}"; then
  failures=$((failures + 1))
  echo "NOT OK  the repository's README.md is in the ZIP, or the ZIP could not be read"
else
  echo "ok      the repository's README.md is not in the ZIP"
fi

# A check written `producer | grep -q pattern` under `pipefail` can read a
# match as a miss: grep leaves at the first match, the producer is killed on
# the closed pipe, and the pipeline is false. It is a race, so no case here
# can be made to lose it every time — the name check lost it on one machine
# and never on another. What can be checked every time is that no such line
# is written: the scripts search a variable instead.
cases=$((cases + 1))
quiet="$(grep -nE '[^|]\|[[:space:]]*grep[[:space:]]+(-[A-Za-z]+[[:space:]]+)*-[A-Za-z]*q' \
  "${ROOT}/bin/build-zip.sh" "${ROOT}/bin/stage-plugin.sh" "${BASH_SOURCE[0]}" | grep -vE '^[^:]+:[0-9]+:[[:space:]]*#' || true)"
if [ -n "${quiet}" ]; then
  failures=$((failures + 1))
  echo "NOT OK  a check ends a pipe in a quiet grep, which pipefail can turn into a pass:"
  echo "${quiet}" | sed 's/^/        /'
else
  echo "ok      no check ends a pipe in a quiet grep"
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
expect "a test login by its name" fail "a test login or a test's hostile data is in" -- build "${WORK}/login-name"

base "${WORK}/hostile-name"
printf '<?php\n\nif (!defined("ABSPATH")) {\n    exit;\n}\n' > "${WORK}/hostile-name/includes/e2e-hostile.php"
commit "${WORK}/hostile-name"
expect "the hostile-names seeder by its name" fail "a test login or a test's hostile data is in" -- build "${WORK}/hostile-name"

base "${WORK}/hostile-code"
cat > "${WORK}/hostile-code/includes/Support/Seeder.php" <<'PHP'
<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('rest_api_init', static function (): void {
    register_rest_route('folderfolio-e2e/v1', '/hostile', ['methods' => 'POST', 'callback' => '__return_true', 'permission_callback' => '__return_false']);
});
PHP
commit "${WORK}/hostile-code"
expect "…and by what it registers, under any name" fail "or a test's hostile data, is in" -- build "${WORK}/hostile-code"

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

# ------------------------------------------------- what the pipeline downloads

# bin/fetch-wp-cli.sh accepts one release's bytes and no others. Given another
# file from wherever it is told to look, it stops and writes nothing. (That it
# accepts the real release is proved by every run that uses it: CI's POT check
# and both rigs' setup.)
printf '<?php echo "not WP-CLI";\n' > "${WORK}/impostor.phar"

fetch() { (cd "${ROOT}" && FF_WPCLI_URL="file://${WORK}/impostor.phar" bash bin/fetch-wp-cli.sh "${WORK}/fetched/wp-cli.phar"); }
expect "a download that is not the release is refused" fail "is not WP-CLI" -- fetch

cases=$((cases + 1))
if [ -e "${WORK}/fetched/wp-cli.phar" ]; then
  failures=$((failures + 1))
  echo "NOT OK  …and the refused file was left where it would be run"
else
  echo "ok      …and nothing is written"
fi

cases=$((cases + 1))
branches="$(grep -nE 'wp-cli/builds|gh-pages' "${ROOT}/.github/workflows/"*.yml "${ROOT}/tests/e2e/rig/setup.sh" "${ROOT}/tests/security/setup.sh" 2>/dev/null || true)"
if [ -n "${branches}" ]; then
  failures=$((failures + 1))
  echo "NOT OK  WP-CLI is fetched from a branch again:"
  echo "${branches}" | sed 's/^/        /'
else
  echo "ok      nothing fetches WP-CLI from a branch"
fi

# -----------------------------------------------------------------------------

echo
if [ "${failures}" -ne 0 ]; then
  echo "${failures} of ${cases} failed."
  exit 1
fi

echo "All ${cases} passed."
