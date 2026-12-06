#!/usr/bin/env bash
#
# One request to the security rig, as one of the audit's people.
#
#   tests/security/req.sh <login|-> <METHOD> <path> [json-body]
#
#   tests/security/req.sh sec_author GET /wp-json/folderfolio/v1/folders
#   tests/security/req.sh - GET /wp-json/folderfolio/v1/health          # anonymous
#   tests/security/req.sh sec_editor POST /wp-json/folderfolio/v1/folders '{"name":"x"}'
#
# Prints the status line, then the body. SEC_URL names the site
# (http://127.0.0.1:9421). Extra curl arguments go in SEC_CURL.

set -euo pipefail

if [ $# -lt 3 ]; then
  echo "Usage: $0 <login|-> <METHOD> <path> [json-body]" >&2
  exit 1
fi

BASE="${SEC_URL:-http://127.0.0.1:9421}"
AS="$1"; METHOD="$2"; ROUTE="$3"; BODY="${4:-}"

ARGS=(-sS -o - -w '\n%{http_code}\n' -X "$METHOD")

if [ "$AS" != "-" ]; then
  ARGS+=(-H "X-FF-As: $AS")
fi

if [ -n "$BODY" ]; then
  ARGS+=(-H 'Content-Type: application/json' --data-binary "$BODY")
fi

# shellcheck disable=SC2086
curl "${ARGS[@]}" ${SEC_CURL:-} "$BASE$ROUTE" | awk '{ line[NR] = $0 } END { print "HTTP " line[NR]; for (i = 1; i < NR; i++) print line[i] }'
