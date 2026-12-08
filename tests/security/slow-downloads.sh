#!/usr/bin/env bash
#
# Slow downloads against the site's PHP workers — security audit, phase 4,
# finding F1, and its fix.
#
#   tests/security/slow-downloads.sh <site-dir> [workers] [megabytes]
#
# **The rig only.** PHP's built-in server is no model for this: it takes a
# script's whole output into memory and lets the script end, so a slow reader
# holds nothing. A site runs PHP-FPM or mod_php, where `echo` into a full
# socket waits for the reader. This puts the rig's site behind nginx and
# PHP-FPM with a fixed number of workers (4), gives sec_author a folder with
# one large file (60 MB), and has four people open downloads of it that read
# 4 KB a second.
#
# It prints what each download was answered — the summary the rail asks
# first, and the link itself — and how long an ordinary request takes with
# nothing open, with the slow downloads open, and after the readers have gone.
#
# Two servers to model:
#
#   (default)          nginx as it comes: it buffers PHP's output, so PHP is
#                      done in a second and the slow reader is nginx's.
#   SLOW_NO_BUFFER=1   nginx told not to buffer — what Apache with mod_php
#                      does anyway, and what the plugin's own
#                      `X-Accel-Buffering: no` did to nginx until F1's fix.
#                      Here each slow download is a held worker, and the
#                      limit on open downloads is what keeps the site up.
#
# Before the fix (2cd7710): four slow downloads, no answer in 15 s. After:
# three stream, the rest are told 429, and the site answers.
#
# Needs nginx and php-fpm8.3 on the PATH (apt-get install nginx-light
# php8.3-fpm) and the rig already built on port 9421 by setup.sh.

set -euo pipefail

SITE="${1:?site directory}"
WORKERS="${2:-4}"
MB="${3:-60}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORK="$(mktemp -d)"
FPM_PORT=9440
PORT=9441
REQ="$ROOT/tests/security/req.sh"

grep -q FF_SECURITY_RIG "$SITE/wp-config.php" || { echo "Not the security rig." >&2; exit 1; }

cleanup() {
  pkill -f "limit-rate 4k" 2>/dev/null || true
  [ -f "$WORK/nginx.pid" ] && kill "$(cat "$WORK/nginx.pid")" 2>/dev/null || true
  [ -f "$WORK/fpm.pid" ] && kill "$(cat "$WORK/fpm.pid")" 2>/dev/null || true
  rm -rf "$WORK"
}
trap cleanup EXIT

cat > "$WORK/fpm.conf" <<CONF
[global]
pid = $WORK/fpm.pid
error_log = $WORK/fpm.log
daemonize = yes
[www]
user = $(id -un)
group = $(id -gn)
listen = 127.0.0.1:$FPM_PORT
pm = static
pm.max_children = $WORKERS
php_admin_value[memory_limit] = 256M
CONF

cat > "$WORK/nginx.conf" <<CONF
worker_processes 1;
pid $WORK/nginx.pid;
error_log $WORK/nginx.log;
events { worker_connections 256; }
http {
  access_log off;
  client_body_temp_path $WORK/body; fastcgi_temp_path $WORK/fcgi; proxy_temp_path $WORK/proxy; uwsgi_temp_path $WORK/uwsgi; scgi_temp_path $WORK/scgi;
  server {
    listen 127.0.0.1:$PORT;
    root $SITE;
    index index.php;
    location / { try_files \$uri \$uri/ /index.php?\$args; }
    location ~ \.php\$ {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
      # The site knows itself as :9421; its links and nonces are for that.
      fastcgi_param HTTP_HOST 127.0.0.1:9421;
      ${SLOW_NO_BUFFER:+fastcgi_buffering off;}
      fastcgi_pass 127.0.0.1:$FPM_PORT;
    }
  }
}
CONF

php-fpm8.3 -R -y "$WORK/fpm.conf"
nginx -c "$WORK/nginx.conf"
sleep 1

WP="php ${WP_CLI:-$(dirname "$SITE")/wp-cli.phar} --allow-root --path=$SITE"
FILE="$SITE/wp-content/uploads/ff-slow.png"
head -c "$((MB * 1000000))" /dev/urandom > "$FILE"

FOLDER="$($WP --user=sec_author eval '
  $id = wp_insert_attachment(["post_title" => "slow", "post_mime_type" => "image/png", "post_status" => "inherit"]);
  update_post_meta($id, "_wp_attached_file", "ff-slow.png");
  $folder = FolderFolio::createFolder("Slow " . wp_generate_password(4, false));
  (new FolderFolio\Domain\FolderService())->assignAttachments($folder->id, [$id]);
  echo $folder->id;' | tail -1)"

export SEC_URL="http://127.0.0.1:$PORT"
PEOPLE="sec_author sec_editor sec_owner sec_admin"

# What the rail is told first: the link, or the sentence that refuses it.
summary() {
  bash "$REQ" "$1" GET "/wp-json/folderfolio/v1/folders/$FOLDER/zip" | tail -1 | python3 -c "
import sys, json
d = json.load(sys.stdin)['data']
print(d['url'].replace(':9421', ':$PORT') if d['url'] else 'REFUSED ' + str(d['refused']))"
}

# Each person's own link, asked while nothing is open: its nonce is theirs.
for who in $PEOPLE; do summary "$who" > "$WORK/url-$who"; done

ask() { curl -sS -o /dev/null -m 15 -w '%{http_code} in %{time_total}s' -H 'X-FF-As: sec_editor' "http://127.0.0.1:$PORT/wp-json/folderfolio/v1/folders" 2>/dev/null || true; }

N=0
open() {
  local who="$1" said; N=$((N + 1))
  said="$(summary "$who")"
  (curl -sS -H "X-FF-As: $who" --limit-rate 4k -m 300 -D "$WORK/head-$N" -o /dev/null "$(cat "$WORK/url-$who")" > /dev/null 2>&1 &)
  sleep 2
  local status retry
  status="$(head -1 "$WORK/head-$N" 2>/dev/null | awk '{ print $2 }')"
  retry="$(grep -i '^retry-after' "$WORK/head-$N" 2>/dev/null | tr -d '\r' || true)"
  case "$said" in
    REFUSED*) printf '  %-12s download %d: the link %s%s — and the rail was told: %s\n' "$who" "$N" "${status:-no answer}" "${retry:+, $retry}" "${said#REFUSED }" ;;
    *)        printf '  %-12s download %d: the link %s%s\n' "$who" "$N" "${status:-no answer}" "${retry:+, $retry}" ;;
  esac
}

echo "$WORKERS PHP workers, a $MB MB folder, readers at 4 KB a second${SLOW_NO_BUFFER:+, nginx not buffering (as Apache with mod_php)}"
echo "  nothing open:                 $(ask)"

open sec_author
open sec_author
open sec_author
open sec_editor
open sec_owner
open sec_admin

echo "  with those open:              $(ask)"

pkill -f "limit-rate 4k" || true
sleep 2
echo "  the readers gone:             $(ask)"
open sec_owner
pkill -f "limit-rate 4k" || true

rm -f "$FILE"
