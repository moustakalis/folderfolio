#!/usr/bin/env bash
#
# Fetch WP-CLI: one release, checked against the checksum its release
# published, or nothing.
#
# The pipeline runs WP-CLI over the checkout to regenerate the POT, and both
# test rigs install WordPress with it. All three used to download
# `wp-cli/builds/gh-pages/phar/wp-cli.phar` — whatever that branch held at
# the moment — and run it unseen (security audit, noticed while pinning the
# pipeline's actions, 8 Dec 2026). A build of a release does not change; a
# branch does, and so does a tag.
#
# To update: take VERSION from https://github.com/wp-cli/wp-cli/releases and
# SHA512 from the `.phar.sha512` file beside that release's phar. Then
# regenerate the POT with it — a new WP-CLI can write the file differently,
# and CI compares the POT with what this version makes.
#
# Usage: bin/fetch-wp-cli.sh <path-to-write>

set -euo pipefail

VERSION="3.0.1"
SHA512="1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d"

TARGET="${1:?Usage: $0 <path-to-write>}"

# Where from can be overridden — a mirror, or a file in a test. What is
# accepted cannot: the bytes are this release's or the script fails.
URL="${FF_WPCLI_URL:-https://github.com/wp-cli/wp-cli/releases/download/v${VERSION}/wp-cli-${VERSION}.phar}"

TMP="$(mktemp)"
trap 'rm -f "${TMP}"' EXIT

curl -fsSL -o "${TMP}" "${URL}"

if command -v sha512sum >/dev/null 2>&1; then
  ACTUAL="$(sha512sum "${TMP}")"
else
  ACTUAL="$(shasum -a 512 "${TMP}")"
fi
ACTUAL="${ACTUAL%% *}"

if [ "${ACTUAL}" != "${SHA512}" ]; then
  echo "FATAL: what came from ${URL} is not WP-CLI ${VERSION}." >&2
  echo "  expected sha512 ${SHA512}" >&2
  echo "  received sha512 ${ACTUAL}" >&2
  exit 1
fi

mkdir -p "$(dirname "${TARGET}")"
mv "${TMP}" "${TARGET}"
trap - EXIT
echo "WP-CLI ${VERSION} at ${TARGET}"
