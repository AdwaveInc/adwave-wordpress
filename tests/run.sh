#!/usr/bin/env bash
# Runs inside the container that scripts/check.sh starts.
set -euo pipefail
wp() { php -d memory_limit=1G /cache/wp.phar --allow-root --path=/var/www/html "$@"; }
for _ in $(seq 60); do
  [ -s wp-config.php ] && php -r 'exit(@mysqli_connect(getenv("WORDPRESS_DB_HOST"), "root", "", "wp") ? 0 : 1);' 2>/dev/null && break
  sleep 1
done
wp core install --url=http://shop.test --title=Shop --admin_user=admin --admin_password=admin --admin_email=a@example.com --skip-email
cp -r /src wp-content/plugins/adwave
wp plugin activate adwave
wp plugin install /cache/woocommerce.zip /cache/plugin-check.zip --activate --quiet
# WooCommerce ends the first request after it is activated.
wp eval 'echo 1;' >/dev/null
wp plugin is-active adwave
wp plugin is-active woocommerce
wp option update woocommerce_custom_orders_table_enabled yes
wp option update woocommerce_coming_soon no
wp option patch insert woocommerce_cod_settings enabled yes 2>/dev/null ||
  wp option update woocommerce_cod_settings '{"enabled":"yes"}' --format=json
echo "== PHPUnit"
php -d memory_limit=1G -d sendmail_path=/bin/true -d auto_prepend_file=/tests/bootstrap.php /cache/phpunit.phar --do-not-cache-result --testdox /tests
echo "== Plugin Check"
wp plugin check adwave --format=table | tee /tmp/check.txt
if grep -qE "ERROR|WARNING" /tmp/check.txt; then exit 1; fi
echo "ok: tests and Plugin Check passed"
