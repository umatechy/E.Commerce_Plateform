#!/bin/sh
# ADR-006 (Phase X3) — the whole Standalone Edition path, end to end, as CI
# runs it on MySQL 8 and MariaDB 11.8 (and as a developer can run it locally):
#
#   1. build the release ZIP from HEAD (production packages only);
#   2. on a platform database: make a store with a custom domain and export
#      it as a "new store" bundle;
#   3. on a second, EMPTY database: install the release with install.sh and
#      the bundle, as the team does on a customer's server;
#   4. serve it and check the shop on its own domain, the admin sign-in, that
#      platform surfaces answer 404, and that a second install is refused.
#
#   DB_HOST=127.0.0.1 DB_USERNAME=root DB_PASSWORD= PHP=php sh deploy/standalone/install-test.sh
#
# Uses (and empties) the databases ut_x3_platform and ut_x3_shop, and the
# folder build/x3. Never point it at a real database.
set -eu
PHP="${PHP:-php}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USERNAME="${DB_USERNAME:-root}"
DB_PASSWORD="${DB_PASSWORD:-}"
PORT="${X3_PORT:-8099}"
WORK="$(pwd)/build/x3"
SHOP_HOST="shop.example.test"
ADMIN_HOST="admin.example.test"
sql() { MYSQL_PWD="$DB_PASSWORD" mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" -N -B "$@"; }
fail() { echo "X3 FAILED: $*"; exit 1; }

rm -rf "$WORK"
mkdir -p "$WORK"
sql -e "DROP DATABASE IF EXISTS ut_x3_platform; CREATE DATABASE ut_x3_platform; DROP DATABASE IF EXISTS ut_x3_shop; CREATE DATABASE ut_x3_shop;"

echo "== 1. Release"
ALLOW_DIRTY="${ALLOW_DIRTY:-0}" PHP="$PHP" sh deploy/standalone/build-release.sh "$WORK/release" > "$WORK/build.log" 2>&1 || { tail -30 "$WORK/build.log"; fail "the release did not build"; }
ZIP="$(ls "$WORK"/release/umartechy-shop-*.zip)"
echo "$ZIP ($(du -h "$ZIP" | cut -f1))"

echo "== 2. A store on the platform, exported"
platform() {
  APP_ENV=local APP_DEBUG=false PLATFORM_MODE=platform DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE=ut_x3_platform DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" \
    CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync "$PHP" artisan "$@"
}
platform migrate --force --no-interaction > /dev/null
platform db:seed --force --no-interaction > /dev/null
platform demo:store --email=x3.owner@example.com --customer-email=x3.customer@example.com --name="X3 Install Test" --package=premium --theme=default --no-pictures > /dev/null
STORE_ID="$(sql ut_x3_platform -e "SELECT MAX(id) FROM stores")"
sql ut_x3_platform -e "INSERT INTO domains (public_id, store_id, hostname, normalized_hostname, domain_type, status, is_primary, ssl_status, created_at, updated_at) VALUES ('01HZX300000000000000000000', $STORE_ID, '$SHOP_HOST', '$SHOP_HOST', 'custom_domain', 'pending', 0, 'none', NOW(), NOW())"
# --force: a demo store is not finished (no payment method, policies…); the readiness checks have their own tests.
platform stores:export "$STORE_ID" --mode=new --force --out="$WORK/bundles" > "$WORK/export.log" 2>&1 || { cat "$WORK/export.log"; fail "export"; }
BUNDLE="$(sed -n 's/^Bundle written: //p' "$WORK/export.log")"
KEY="$(grep -A1 'Bundle key' "$WORK/export.log" | tail -1)"
[ -f "$BUNDLE" ] && [ ${#KEY} -eq 43 ] || { cat "$WORK/export.log"; fail "no bundle or key"; }
echo "Store $STORE_ID → $(basename "$BUNDLE")"

echo "== 3. Install on an empty database"
SHOP="$WORK/server"
mkdir -p "$SHOP/shared"
sed -e "s#^APP_KEY=.*#APP_KEY=base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));')#" \
    -e "s#^APP_URL=.*#APP_URL=http://$ADMIN_HOST#" \
    -e "s#^PLATFORM_STORE_ID=.*#PLATFORM_STORE_ID=$STORE_ID#" \
    -e "s#^DB_HOST=.*#DB_HOST=$DB_HOST#" -e "s#^DB_PORT=.*#DB_PORT=$DB_PORT#" \
    -e "s#^DB_DATABASE=.*#DB_DATABASE=ut_x3_shop#" -e "s#^DB_USERNAME=.*#DB_USERNAME=$DB_USERNAME#" -e "s#^DB_PASSWORD=.*#DB_PASSWORD=$DB_PASSWORD#" \
    -e "s#^SANCTUM_STATEFUL_DOMAINS=.*#SANCTUM_STATEFUL_DOMAINS=$ADMIN_HOST#" \
    -e "s#^PLATFORM_BASE_DOMAIN=.*#PLATFORM_BASE_DOMAIN=example.test#" -e "s#^STOREFRONT_BASE_URL=.*#STOREFRONT_BASE_URL=http://$SHOP_HOST#" \
    -e "s#^BACKUP_ENCRYPTION_KEY=.*#BACKUP_ENCRYPTION_KEY=$("$PHP" -r 'echo base64_encode(random_bytes(32));')#" \
    -e "s#^SESSION_SECURE_COOKIE=.*#SESSION_SECURE_COOKIE=false#" -e "s#^SECURITY_HSTS_ENABLED=.*#SECURITY_HSTS_ENABLED=false#" \
    -e "s#^MAIL_MAILER=.*#MAIL_MAILER=log#" \
    "$WORK/release/env.standalone.example" > "$SHOP/shared/.env"
echo "$PHP" > "$SHOP/shared/php-bin"
STORE_BUNDLE_KEY="$KEY" SHOP="$SHOP" sh "$WORK/release/install.sh" "$ZIP" "$BUNDLE" > "$WORK/install.log" 2>&1 || { cat "$WORK/install.log"; fail "install.sh"; }
grep -q '^Live: ' "$WORK/install.log" || { cat "$WORK/install.log"; fail "not live"; }
sed -n '/\[6\/6\]/,$p' "$WORK/install.log"

PRODUCTS="$(sql ut_x3_shop -e "SELECT COUNT(*) FROM products WHERE store_id = $STORE_ID")"
CUSTOMERS="$(sql ut_x3_shop -e "SELECT COUNT(*) FROM customers")"
[ "$PRODUCTS" -gt 0 ] || fail "no products on the new server"
[ "$CUSTOMERS" -eq 0 ] || fail "a new store carries no customers ($CUSTOMERS found)"
PRIMARY="$(sql ut_x3_shop -e "SELECT hostname FROM domains WHERE status = 'active' AND is_primary = 1")"
[ "$PRIMARY" = "$SHOP_HOST" ] || fail "the active primary domain is '$PRIMARY', not $SHOP_HOST (the platform subdomain must be switched off)"
echo "Shop database: $PRODUCTS products, $CUSTOMERS customers, domain $PRIMARY"

echo "== 4. Served"
(cd "$SHOP/current/public" && exec "$PHP" -S "127.0.0.1:$PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > "$WORK/server.log" 2>&1) &
SERVER=$!
trap 'kill $SERVER 2>/dev/null || true' EXIT
for _ in 1 2 3 4 5 6 7 8 9 10; do curl -s -o /dev/null -H "Host: $ADMIN_HOST" "http://127.0.0.1:$PORT/login" && break; sleep 1; done
get() { curl -s -o "$WORK/body" -w '%{http_code}' -H "Host: $1" -H 'Accept: text/html' "http://127.0.0.1:$PORT$2"; }
api() { curl -s -o "$WORK/body" -w '%{http_code}' -X "$1" -H "Host: $ADMIN_HOST" -H 'Accept: application/json' "http://127.0.0.1:$PORT$2"; }

CODE="$(get "$SHOP_HOST" /)"; [ "$CODE" = 200 ] && grep -q 'X3 Install Test' "$WORK/body" || fail "the shop on $SHOP_HOST answered $CODE"
echo "PASS shop on its own domain"
CODE="$(get "$ADMIN_HOST" /login)"; [ "$CODE" = 200 ] || fail "admin sign-in answered $CODE"
echo "PASS admin sign-in"
CODE="$(get "$ADMIN_HOST" /)"; [ "$CODE" = 302 ] || fail "the admin home answered $CODE, not a redirect to sign-in"
echo "PASS admin home goes to sign-in"
CODE="$(api GET /api/v1/super-admin/stores)"; [ "$CODE" = 404 ] && grep -q not_in_this_edition "$WORK/body" || fail "Super Admin answered $CODE"
CODE="$(api POST /api/v1/auth/register)"; [ "$CODE" = 404 ] || fail "sign-up answered $CODE"
echo "PASS platform surfaces are not there"

if STORE_BUNDLE_KEY="$KEY" SHOP="$SHOP" sh "$WORK/release/install.sh" "$ZIP" "$BUNDLE" > "$WORK/again.log" 2>&1; then fail "a second install was not refused"; fi
grep -q 'already live' "$WORK/again.log" || { cat "$WORK/again.log"; fail "second install refused for the wrong reason"; }
echo "PASS a second install is refused"

echo "== 5. Update and roll back (Phase X5)"
kill $SERVER 2>/dev/null || true
trap - EXIT
FIRST="$(basename "$(cd "$SHOP/current" && pwd -P)")"
NEXT_ZIP="${ZIP%.zip}-next.zip"
cp "$ZIP" "$NEXT_ZIP"
(cd "$(dirname "$NEXT_ZIP")" && sha256sum "$(basename "$NEXT_ZIP")" > "$(basename "$NEXT_ZIP").sha256")
live_release() { basename "$(cd "$SHOP/current" && pwd -P)"; }

# This release has no licence key yet (none is invented), so the licence cannot be valid: the update stops.
if SHOP="$SHOP" sh "$WORK/release/update.sh" "$NEXT_ZIP" > "$WORK/update-refused.log" 2>&1; then fail "an update without a valid licence was not stopped"; fi
grep -q 'Update stopped' "$WORK/update-refused.log" || { cat "$WORK/update-refused.log"; fail "update stopped for the wrong reason"; }
[ "$(live_release)" = "$FIRST" ] || fail "a stopped update changed the live release"
echo "PASS an update without a valid licence is stopped, the live release stays"

FORCE_UPDATE=1 SHOP="$SHOP" sh "$WORK/release/update.sh" "$NEXT_ZIP" > "$WORK/update.log" 2>&1 || { cat "$WORK/update.log"; fail "update.sh"; }
NEXT="$(basename "$NEXT_ZIP" .zip)"
[ "$(live_release)" = "$NEXT" ] || fail "after the update $(live_release) is live, not $NEXT"
[ ! -f "$SHOP/shared/storage/framework/down" ] || fail "the shop stayed in maintenance after the update"
SNAPSHOT="$(cat "$SHOP/shared/previous-snapshot")"
[ -f "$SNAPSHOT" ] && tail -c 300 "$SNAPSHOT" | grep -q 'Dump completed' || fail "no complete database snapshot before the update"
echo "PASS update: $NEXT live, database written first"

sql ut_x3_shop -e "UPDATE stores SET name = 'Changed after the update' WHERE id = $STORE_ID"
YES=1 SHOP="$SHOP" sh "$SHOP/current/deploy/standalone/rollback.sh" --with-database > "$WORK/rollback-db.log" 2>&1 || { cat "$WORK/rollback-db.log"; fail "rollback.sh --with-database"; }
[ "$(live_release)" = "$FIRST" ] || fail "after the rollback $(live_release) is live, not $FIRST"
NAME_NOW="$(sql ut_x3_shop -e "SELECT name FROM stores WHERE id = $STORE_ID")"
[ "$NAME_NOW" = "X3 Install Test" ] || fail "the database was not put back (store name '$NAME_NOW')"
[ "$(sql ut_x3_shop -e "SELECT COUNT(*) FROM products WHERE store_id = $STORE_ID")" = "$PRODUCTS" ] || fail "products differ after the database rollback"
echo "PASS rollback with the database: $FIRST live, data from before the update"

SHOP="$SHOP" sh "$SHOP/current/deploy/standalone/rollback.sh" > "$WORK/forward.log" 2>&1 || { cat "$WORK/forward.log"; fail "rollback.sh (forward again)"; }
[ "$(live_release)" = "$NEXT" ] || fail "rolling back twice did not go forward to $NEXT"
if YES=1 SHOP="$SHOP" sh "$SHOP/current/deploy/standalone/rollback.sh" --with-database > "$WORK/rollback-again.log" 2>&1; then fail "the old database could be put back a second time"; fi
echo "PASS rolling back again goes forward; the old database is not put back twice"

SHOP="$SHOP" sh deploy/standalone/team/server.sh status > "$WORK/status.log" 2>&1 || { cat "$WORK/status.log"; fail "server.sh status"; }
grep -q "Live release" "$WORK/status.log" || { cat "$WORK/status.log"; fail "server.sh status said nothing"; }
if (cd "$SHOP/current" && "$PHP" artisan domains:check-dns "$SHOP_HOST" --ip=192.0.2.10 --json > "$WORK/dns.json" 2>&1); then fail "a domain that points nowhere passed the DNS check"; fi
grep -q '"ok": false' "$WORK/dns.json" || { cat "$WORK/dns.json"; fail "the DNS check gave no answer"; }
echo "PASS team tasks: status and the domain check"

# --- X5b: the health report builds on a real install, and goes nowhere without the owner's consent --
(cd "$SHOP/current" && "$PHP" artisan standalone:health-report --show > "$WORK/report.json" 2>&1) || { cat "$WORK/report.json"; fail "the health report did not build"; }
grep -q '"overall"' "$WORK/report.json" || { cat "$WORK/report.json"; fail "the health report has no overall result"; }
(cd "$SHOP/current" && "$PHP" artisan standalone:health-report > "$WORK/report-send.log" 2>&1) || { cat "$WORK/report-send.log"; fail "the health report command failed"; }
grep -q "Skipped" "$WORK/report-send.log" || { cat "$WORK/report-send.log"; fail "a health report was sent without consent"; }
echo "PASS health report: builds, not sent without consent"
echo "X3/X5 install test passed."
