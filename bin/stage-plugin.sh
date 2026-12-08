#!/usr/bin/env bash
#
# Stage the plugin's runtime files into a directory.
#
# One allowlist, three callers: bin/build-zip.sh zips what this produces, the
# end-to-end suite mounts it into WordPress Playground, and `mise run dev:zip`
# reaches both through them. A second copy of the list would be a second thing
# to keep in step, and the one that drifted would be the one nobody ran.
#
# Mounting the staged plugin rather than the checkout is not only faster — the
# checkout is ~700MB of node_modules — it also means the suite exercises the
# same file set the ZIP ships. A packaging mistake shows up as a failing test
# rather than as a broken download.
#
# Usage: bin/stage-plugin.sh <target-dir>
#
# Assets must already be built. Everything under the target is replaced.

set -euo pipefail

if [ $# -lt 1 ]; then
  echo "Usage: $0 <target-dir>" >&2
  exit 1
fi

STAGE_DIR="$1"

rm -rf "${STAGE_DIR}"
mkdir -p "${STAGE_DIR}"

# Runtime allowlist. Nothing is copied that is not named here.
cp folderfolio.php "${STAGE_DIR}/"
cp uninstall.php "${STAGE_DIR}/"
cp -R includes "${STAGE_DIR}/"

# The gallery block's metadata and its template. `register_block_type()` reads
# block.json from this path at runtime, so a ZIP without it is a plugin whose
# block silently does not exist.
cp -R blocks "${STAGE_DIR}/"

if [ -d assets/build ]; then
  mkdir -p "${STAGE_DIR}/assets"
  cp -R assets/build "${STAGE_DIR}/assets/"
  # Source maps are a development aid; they double the payload.
  find "${STAGE_DIR}/assets" -name '*.map' -delete
fi

if [ -d languages ]; then
  cp -R languages "${STAGE_DIR}/"
fi

# `readme.txt` is the plugin's readme — it is what WordPress.org reads and what
# an administrator is shown. `README.md` is the repository's: how to build,
# test and contribute. It shipped beside the other until the security audit
# (phase 1, Notes; Nick, 8 Dec 2026), telling every site about a toolchain it
# does not have.
for f in LICENSE readme.txt; do
  if [ -f "$f" ]; then
    cp "$f" "${STAGE_DIR}/"
  fi
done

find "${STAGE_DIR}" -name '.DS_Store' -delete

# The list above is of directories, and a directory holds whatever was left in
# it. On 8 Dec 2026 iCloud put six conflict copies — `GalleryQuery 2.php`, old
# versions of files a commit had just replaced — into includes/, minutes after
# a release ZIP was built; one build later they would have shipped (security
# audit, leads 16 and 12). So every staged file is checked, by name:
#
#   - letters, digits, `_`, `-`, `.` and `/` only — a conflict copy, a backup
#     and an editor's swap file all fail on a space, a `~` or a `#`;
#   - of a kind the plugin has: PHP, JS, CSS, JSON, the translation files, the
#     readme and the licence;
#   - and under includes/, PHP and nothing else.
#
# A file that fails stops the staging. It is not skipped: a file somebody
# meant to ship and misnamed should be heard about too.
STRAY="$(
  cd "${STAGE_DIR}" && find . -type f | sed 's#^\./##' | LC_ALL=C sort | while IFS= read -r staged; do
    case "${staged}" in
      *[!A-Za-z0-9_./-]*) echo "${staged}"; continue ;;
    esac
    case "${staged}" in
      includes/*.php) ;;
      includes/*) echo "${staged}" ;;
      *.php|*.js|*.css|*.json|*.pot|*.po|*.mo|readme.txt|LICENSE) ;;
      *) echo "${staged}" ;;
    esac
  done
)"

if [ -n "${STRAY}" ]; then
  echo "FATAL: files that are not the plugin's were staged — remove them from the checkout:" >&2
  echo "${STRAY}" | sed 's/^/  /' >&2
  exit 1
fi

# The activation fatal this project already hit once was a ZIP without the
# autoloader. Fail here rather than ship that again — and, since the e2e suite
# stages through this script too, fail in a test run rather than in a release.
for required in includes/Autoloader.php includes/api.php includes/Plugin.php uninstall.php \
                blocks/gallery/block.json blocks/gallery/render.php; do
  if [ ! -f "${STAGE_DIR}/${required}" ]; then
    echo "FATAL: ${required} missing from the staged plugin." >&2
    exit 1
  fi
done
