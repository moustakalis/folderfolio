#!/usr/bin/env bash
#
# How many slow downloads until the site stops answering — security audit,
# phase 4, finding F1.
#
#   tests/security/slow-downloads.sh <site-dir> [workers] [megabytes]
#
# **The rig only.** PHP's built-in server is no model for this: it takes a
# script's whole output into memory and lets the script end, so a slow reader
# holds nothing. A site runs PHP-FPM or mod_php, where `echo` into a full
# socket waits for the reader. This puts the rig's site behind nginx and
# PHP-FPM with a fixed number of workers (4), gives sec_author a folder with
# one large file (60 MB), and opens downloads of it that read 4 KB a second.
#
# It prints how long an ordinary request takes with 0, workers-1 and
# `workers` slow downloads open, and after the readers have gone.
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
      ${SLOW_IGNORE_HEADER:+fastcgi_ignore_headers X-Accel-Buffering;}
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

URL="$(bash "$REQ" sec_author GET "/wp-json/folderfolio/v1/folders/$FOLDER/zip" | tail -1 | python3 -c "import sys, json; print(json.load(sys.stdin)['data']['url'])" | sed "s/:9421/:$PORT/")"

ask() { curl -sS -o /dev/null -m 15 -w '%{http_code} in %{time_total}s' -H 'X-FF-As: sec_editor' "http://127.0.0.1:$PORT/wp-json/folderfolio/v1/folders" 2>/dev/null || true; }
slow() { (curl -sS -H 'X-FF-As: sec_author' --limit-rate 4k -m 300 -o /dev/null "$URL" > /dev/null 2>&1 &); }

echo "$WORKERS PHP workers, a $MB MB folder${SLOW_IGNORE_HEADER:+, with the buffering of nginx left on}"
echo "  nothing open:               $(ask)"

for _ in $(seq 1 $((WORKERS - 1))); do slow; done
sleep 4
echo "  $((WORKERS - 1)) slow downloads open:     $(ask)"

slow
sleep 4
echo "  $WORKERS slow downloads open:     $(ask)"

pkill -f "limit-rate 4k" || true
sleep 2
echo "  the readers gone:           $(ask)"

rm -f "$FILE"
