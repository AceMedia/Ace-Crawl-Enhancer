#!/bin/bash
# Yoast category migration fixture (issue #67).
# Builds a throwaway WordPress with a private MariaDB socket, serves Yoast as the only SEO source,
# switches to one Crawl build as the only source, imports, and records what a signed-out visitor receives.
#
# usage: WP_SRC=/path/to/wordpress YOAST_ZIP=/path/to/wordpress-seo.zip ./run.sh <label> <crawl.zip> <output-dir>
# Nothing here touches a real site. Run it once per build (pinned stable, then the candidate) and compare.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
label=${1:?label}; zip=$(realpath "${2:?crawl zip}"); out=$(realpath -m "${3:?output dir}")
: "${WP_SRC:?path to a WordPress directory}" "${YOAST_ZIP:?path to the Yoast SEO zip}"
PHP=${PHP:-php8.4}; WPCLI=${WPCLI:-/usr/local/bin/wp}; port=${PORT:-8767}
work=$(mktemp -d); mkdir -p "$out"
cleanup() { kill "${web:-0}" 2>/dev/null || true; [ -f "$work/db.pid" ] && kill "$(cat "$work/db.pid")" 2>/dev/null || true; sleep 1; rm -rf -- "$work"; }
trap cleanup EXIT
wp() { "$PHP" "$WPCLI" --path="$work/wp" --skip-themes=false "$@"; }

rsync -a --exclude wp-config.php --exclude 'wp-content/plugins/*' --exclude 'wp-content/uploads/*' --exclude 'wp-content/cache' "$WP_SRC/" "$work/wp/"
mariadb-install-db --no-defaults --datadir="$work/db" --auth-root-authentication-method=normal >"$out/$label-db-init.log" 2>&1
mariadbd --no-defaults --datadir="$work/db" --socket="$work/my.sock" --pid-file="$work/db.pid" --skip-networking >"$out/$label-db.log" 2>&1 &
for _ in $(seq 40); do [ -S "$work/my.sock" ] && break; sleep 0.5; done
mariadb --no-defaults -uroot -S "$work/my.sock" -e 'CREATE DATABASE fixture'
wp config create --dbname=fixture --dbuser=root --dbpass= --dbhost="localhost:$work/my.sock" --skip-check --quiet
wp core install --url="http://127.0.0.1:$port" --title='Migration fixture' --admin_user=fixture --admin_email=fixture@example.org --skip-email --quiet
wp rewrite structure '/%postname%/' --quiet
"$PHP" -S "127.0.0.1:$port" -t "$work/wp" "$here/router.php" >"$out/$label-http.log" 2>&1 & web=$!
sleep 1

unzip -q "$YOAST_ZIP" -d "$work/wp/wp-content/plugins/"
wp plugin activate wordpress-seo --quiet
wp eval-file "$here/seed-yoast.php" >"$out/$label-yoast-seed.json"
slugs='{"explicit":"fixture-explicit","default":"fixture-default","existing":"fixture-existing","canonical":"fixture-canonical"}'
wp cache flush --quiet || true
python3 "$here/capture.py" "http://127.0.0.1:$port" "$slugs" /category-sitemap.xml,/sitemap_index.xml >"$out/$label-1-yoast-only.json"

wp plugin deactivate wordpress-seo --quiet
unzip -q "$zip" -d "$work/wp/wp-content/plugins/"
wp plugin activate ace-crawl-enhancer --quiet
wp eval-file "$here/seed-ace.php" >"$out/$label-ace-seed.json"
maps=/categories.xml,/wp-sitemap-taxonomies-category-1.xml,/wp-sitemap.xml,/sitemap.xml
python3 "$here/capture.py" "http://127.0.0.1:$port" "$slugs" "$maps" >"$out/$label-2-crawl-before-import.json"
wp eval-file "$here/import.php" >"$out/$label-import-1.json"
wp ace-crawl sitemaps dirty >/dev/null 2>&1 || true
wp ace-crawl sitemaps rebuild >/dev/null 2>&1 || true
wp cache flush --quiet || true
python3 "$here/capture.py" "http://127.0.0.1:$port" "$slugs" "$maps" >"$out/$label-3-crawl-after-import.json"
python3 "$here/capture.py" "http://127.0.0.1:$port" "$slugs" "$maps" >"$out/$label-4-crawl-warm.json"
wp eval-file "$here/import.php" >"$out/$label-import-2.json"
python3 "$here/capture.py" "http://127.0.0.1:$port" "$slugs" "$maps" >"$out/$label-5-crawl-after-second-import.json"
wp ace-crawl sitemaps status >"$out/$label-sitemap-status.txt" 2>&1 || true

# Rollback: Yoast back as the only source, with its stored values untouched.
wp plugin deactivate ace-crawl-enhancer --quiet
wp plugin activate wordpress-seo --quiet
python3 "$here/capture.py" "http://127.0.0.1:$port" "$slugs" /category-sitemap.xml >"$out/$label-6-rollback-yoast-only.json"
sha256sum "$zip" "$YOAST_ZIP" >"$out/$label-inputs.sha256"
echo "$label done: $out"
