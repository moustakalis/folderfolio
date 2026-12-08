#!/usr/bin/env bash
#
# Build the distributable plugin ZIP.
#
# Single packaging path: both `mise run dev:zip` and CI call this script, so a
# release artifact cannot differ from what a developer builds locally. The
# allowlist itself lives in bin/stage-plugin.sh, which the end-to-end suite
# also uses — so the files the tests run against and the files that ship are
# the same files by construction.
#
# Assets must already be built (mise's dev:zip depends on assets:build).

set -euo pipefail

PLUGIN_SLUG="folderfolio"
DIST_DIR="dist"
STAGE_DIR="${DIST_DIR}/${PLUGIN_SLUG}"
ZIP_FILE="${DIST_DIR}/${PLUGIN_SLUG}.zip"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Always start from a clean distribution folder: no artifact from a previous
# build may survive into this one.
rm -rf "${DIST_DIR}"
mkdir -p "${DIST_DIR}"

# A release is built from what is committed. An untracked file under a
# directory that is copied whole is in nobody's review and in no commit — the
# ZIP would be the only place it exists. Modified files are let through: a
# build of work in progress is what `mise run dev:zip` is for.
#
# FF_ALLOW_UNTRACKED=1 builds anyway, for a new file not committed yet.
if [ "${FF_ALLOW_UNTRACKED:-0}" != "1" ] && git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  UNTRACKED="$(git ls-files --others --exclude-standard -- folderfolio.php uninstall.php includes blocks languages)"

  if [ -n "${UNTRACKED}" ]; then
    echo "FATAL: untracked files would ship — commit or remove them (FF_ALLOW_UNTRACKED=1 to build anyway):" >&2
    echo "${UNTRACKED}" | sed 's/^/  /' >&2
    exit 1
  fi
fi

bash "${HERE}/stage-plugin.sh" "${STAGE_DIR}"

(
  cd "${DIST_DIR}"
  zip -qr "${PLUGIN_SLUG}.zip" "${PLUGIN_SLUG}"
)

rm -rf "${STAGE_DIR}"

# Development files must never reach a user-facing archive.
FORBIDDEN='(^|/)(node_modules|vendor|tests|\.git|\.github|assets/src|src/|phpstan|phpunit|playwright|vite\.config|tsconfig|package(-lock)?\.json|yarn\.lock|\.yarnrc|\.yarn/|composer\.(json|lock)|Makefile|\.mise|var/|coverage|README\.md$)'

# `zipinfo -1` prints one name per line, whole. This used to read the fourth
# column of `unzip -l`, which is the name only until the name has a space in
# it — then the check saw the first word and missed the rest (review item #29).
#
# The names are read into a variable first, and searched there. As
# `zipinfo … | grep -q` the check could pass on a ZIP it should have refused:
# `grep -q` leaves at its first match, `zipinfo` is killed writing to a pipe
# nobody reads, and under `pipefail` a killed `zipinfo` makes the pipeline
# false — so a match read as "nothing found". Whether it happened was a race
# between the two; on the Mac's Linux VM it did, on 8 Dec 2026, in the test
# that plants `sec-as.php`. No check here ends a pipe in a quiet grep.
NAMES="$(zipinfo -1 "${ZIP_FILE}")"

if grep -Eq "${FORBIDDEN}" <<<"${NAMES}"; then
  echo "FATAL: development files found in ${ZIP_FILE}:" >&2
  grep -E "${FORBIDDEN}" <<<"${NAMES}" >&2
  exit 1
fi

# The repository tracks three files that sign a request in as somebody else:
# tests/e2e/rig/e2e-login.php and e2e-as.php, and tests/security/sec-as.php.
# They are out of the ZIP because tests/ is — a side effect. This says it of
# them by name, and of their mechanism by what it is made of, wherever such a
# file might turn up and whatever it might be called (security audit, lead 12).
# The plugin itself never decides who the current user is.
#
# And the three that fill a site with hostile data for the audit's phases 3
# and 4: tests/e2e/rig/e2e-hostile.php, and tests/security/hostile-import.php
# and hostile-files.php. Not logins — they change no one's identity — but
# nothing a site should carry.
LOGINS='(^|/)(e2e-login|e2e-as|sec-as|e2e-hostile|hostile-import|hostile-files)\.php$'

if grep -Eq "${LOGINS}" <<<"${NAMES}"; then
  echo "FATAL: a test login or a test's hostile data is in ${ZIP_FILE}:" >&2
  grep -E "${LOGINS}" <<<"${NAMES}" >&2
  exit 1
fi

CHECK_DIR="$(mktemp -d)"
trap 'rm -rf "${CHECK_DIR}"' EXIT
unzip -q "${ZIP_FILE}" -d "${CHECK_DIR}"

MARKS='determine_current_user|wp_set_auth_cookie|wp_set_current_user|X-FF-As|FF_SECURITY_RIG|ff_e2e_as|folderfolio-e2e/v1|__ffx'

if grep -rlE --include='*.php' "${MARKS}" "${CHECK_DIR}" >/dev/null; then
  echo "FATAL: code that signs a request in, or a test's hostile data, is in ${ZIP_FILE}:" >&2
  (cd "${CHECK_DIR}" && grep -rnE --include='*.php' "${MARKS}" . | cut -c1-160) >&2
  exit 1
fi

echo "Created ${ZIP_FILE}"
unzip -l "${ZIP_FILE}"
