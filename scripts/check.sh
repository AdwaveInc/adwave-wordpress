#!/usr/bin/env bash
# Every check for the plugin, on this machine: PHPUnit in a real WordPress
# with WooCommerce, then WordPress.org's Plugin Check. Needs Docker. Nothing
# is kept: the database and the site live in memory.
set -euo pipefail
cd "$(dirname "$0")/.."
id="adwave-wp-$$"
cache="${CACHE_DIR:-$PWD/.cache}"
mkdir -p "$cache"

get() { [ -s "$cache/$1" ] || { curl -fsSL -o "$cache/$1.part" "$2" && mv "$cache/$1.part" "$cache/$1"; }; }
get wp.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar &
get phpunit.phar https://phar.phpunit.de/phpunit-9.phar &
get woocommerce.zip https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip &
get plugin-check.zip https://downloads.wordpress.org/plugin/plugin-check.latest-stable.zip &
wait

cleanup() {
  docker rm -f "$id" "$id-db" >/dev/null 2>&1 || true
  docker network rm "$id" >/dev/null 2>&1 || true
}
trap cleanup EXIT
docker network create "$id" >/dev/null
docker run -d --name "$id-db" --network "$id" --tmpfs /var/lib/mysql \
  -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e MARIADB_DATABASE=wp mariadb:11 >/dev/null
docker run -d --name "$id" --network "$id" --tmpfs /var/www/html:exec \
  -v "$PWD/adwave:/src:ro" -v "$PWD/tests:/tests:ro" -v "$cache:/cache:ro" \
  -e WORDPRESS_DB_HOST="$id-db" -e WORDPRESS_DB_USER=root -e WORDPRESS_DB_PASSWORD= \
  -e WORDPRESS_DB_NAME=wp wordpress:php8.3-apache >/dev/null

docker exec "$id" bash /tests/run.sh
