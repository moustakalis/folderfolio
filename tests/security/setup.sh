#!/usr/bin/env bash
#
# A disposable WordPress to attack: the security audit's rig.
#
# It differs from the e2e rig (tests/e2e/rig/setup.sh) in the three ways that
# matter to an audit:
#
# - **It installs the release ZIP**, unpacked as an administrator's upload
#   would unpack it — not the checkout and not a staged copy. What is attacked
#   is what ships.
# - **Nobody is signed in.** The e2e rig makes every request the
#   administrator's; here a request is anonymous unless it says who it is
#   (`X-FF-As`, see sec-as.php) or carries a real session's cookies.
# - **It has the audit's people and fixtures** (fixtures.php), and writes what
#   it made to `<site>-manifest.json`, beside the site and outside its web
#   root.
#
# Usage, from the plugin root, after `bash bin/build-zip.sh`:
#
#   WP_CORE=/path/to/wordpress bash tests/security/setup.sh [site-dir]
#
#   SEC_ZIP        the release ZIP              (dist/folderfolio.zip)
#   SEC_PORT       the port                     (9421)
#   SEC_DB         the database, reset          (wp_sec)
#   SEC_MULTISITE  1 for a network of two sites (subdirectories)
#
# Needs a running MariaDB/MySQL whose root logs in over the socket, php with
# mysqli and gd, a WordPress core directory to copy, and wp-cli (fetched
# beside the site if missing).
#
# NEVER point this at a site somebody uses: it resets the database it is
# given, and it installs an authentication bypass.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SITE="${1:-$HOME/wp-sec}"
PORT="${SEC_PORT:-9421}"
DB="${SEC_DB:-wp_sec}"
ZIP="${SEC_ZIP:-$ROOT/dist/folderfolio.zip}"
WP_CORE="${WP_CORE:?set WP_CORE to a WordPress core directory}"
WPCLI="$(dirname "$SITE")/wp-cli.phar"
URL="http://127.0.0.1:$PORT"

if [ ! -f "$ZIP" ]; then
  echo "No release ZIP at $ZIP — run bin/build-zip.sh, or set SEC_ZIP." >&2
  exit 1
fi

if [ ! -f "$WPCLI" ]; then
  curl -sSL -o "$WPCLI" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
fi
WP="php $WPCLI --allow-root --path=$SITE"

# A server from an earlier run would keep answering for the old site. Only
# processes named php, picked by the exact argument and killed by PID: a
# pattern kill (`pkill -f`) can match the shell that is running this script.
for pid in $(pgrep -x php -a | grep -F -- "-S 127.0.0.1:$PORT" | awk '{ print $1 }' || true); do
  kill "$pid" 2>/dev/null || true
done

mysql -uroot -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\`;
  CREATE USER IF NOT EXISTS 'wp'@'localhost' IDENTIFIED BY 'wp';
  GRANT ALL ON \`$DB\`.* TO 'wp'@'localhost'; FLUSH PRIVILEGES;"

rm -rf "$SITE"
cp -r "$WP_CORE" "$SITE"

# The canary is what a leaked wp-config.php is recognised by.
$WP config create --dbname="$DB" --dbuser=wp --dbpass=wp --dbhost=localhost --skip-check \
  --extra-php <<'PHP'
define('FF_SECURITY_RIG', true);
define('FF_SEC_CANARY', 'FF-SEC-CANARY-WPCONFIG');
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', true);
define('WP_DEBUG_DISPLAY', false);
define('SAVEQUERIES', true);
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
PHP

if [ "${SEC_MULTISITE:-}" = "1" ]; then
  $WP core multisite-install --url="$URL" --title="Sec network" --admin_user=admin \
    --admin_password="$(openssl rand -hex 16)" --admin_email=admin@example.org --skip-email --skip-config
  $WP config set WP_ALLOW_MULTISITE true --raw
  $WP config set MULTISITE true --raw
  $WP config set SUBDOMAIN_INSTALL false --raw
  $WP config set DOMAIN_CURRENT_SITE "127.0.0.1:$PORT"
  $WP config set PATH_CURRENT_SITE /
  $WP config set SITE_ID_CURRENT_SITE 1 --raw
  $WP config set BLOG_ID_CURRENT_SITE 1 --raw
else
  $WP core install --url="$URL" --title="Sec rig" --admin_user=admin \
    --admin_password="$(openssl rand -hex 16)" --admin_email=admin@example.org --skip-email
fi

$WP option update siteurl "$URL"
$WP option update home "$URL"
$WP rewrite structure '/%postname%/'

# The ZIP, as the Plugins screen would unpack it.
unzip -q "$ZIP" -d "$SITE/wp-content/plugins/"
mkdir -p "$SITE/wp-content/mu-plugins"
cp "$ROOT/tests/security/sec-as.php" "$SITE/wp-content/mu-plugins/"
cp "$ROOT/tests/e2e/rig/router.php" "$SITE/"

if [ "${SEC_MULTISITE:-}" = "1" ]; then
  $WP plugin activate folderfolio --network
else
  $WP plugin activate folderfolio
fi

$WP eval-file "$ROOT/tests/security/fixtures.php"

# Detached, with every descriptor pointed away (see the e2e rig).
cd "$SITE"
PHP_CLI_SERVER_WORKERS="${SEC_WORKERS:-4}" setsid nohup php -d upload_max_filesize=64M -d post_max_size=64M \
  -d memory_limit=512M -S "127.0.0.1:$PORT" router.php > "/tmp/php-sec-$PORT.log" 2>&1 < /dev/null &

echo "Security rig on $URL — $(unzip -Z1 "$ZIP" | grep -vc '/$') files from $(basename "$ZIP")."
