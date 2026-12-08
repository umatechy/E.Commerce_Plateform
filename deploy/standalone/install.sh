#!/bin/sh
# ADR-006 (Phase X3) — on the store's own server: the FIRST install.
#
#   sh install.sh umartechy-shop-<version>.zip store-<id>-<slug>-<mode>-<date>.utbundle [licence.json]
#
# The licence file (Phase X4) may be given now or later (php artisan
# licence:install <file>, or the admin's Settings → Licence). Without a valid
# licence the shop still runs; the admin shows a warning.
# Before: ~/shop/shared/.env from env.standalone.example (PLATFORM_MODE=single,
# the store's ID, an EMPTY database, APP_KEY), and the web server's document
# root for both the shop domain and the admin address set to ~/shop/current/public.
# The bundle key: STORE_BUNDLE_KEY in the environment, or typed when asked
# (not shown, not stored). Stops at the first problem; nothing goes live
# until the last step.
set -eu
SHOP="${SHOP:-$HOME/shop}"
PHP_BIN="${PHP_BIN:-$(cat "$SHOP/shared/php-bin" 2>/dev/null || echo php)}"
[ $# -eq 2 ] || [ $# -eq 3 ] || { echo "Usage: sh install.sh <release.zip> <store.utbundle> [licence.json]"; exit 1; }
ZIP="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
BUNDLE="$(cd "$(dirname "$2")" && pwd)/$(basename "$2")"
[ -f "$ZIP" ] || { echo "No release at $ZIP."; exit 1; }
[ -f "$BUNDLE" ] || { echo "No store bundle at $BUNDLE."; exit 1; }
LICENCE=""
if [ $# -eq 3 ]; then
  LICENCE="$(cd "$(dirname "$3")" && pwd)/$(basename "$3")"
  [ -f "$LICENCE" ] || { echo "No licence file at $LICENCE."; exit 1; }
fi
[ -f "$SHOP/shared/.env" ] || { echo "$SHOP/shared/.env is missing: copy env.standalone.example there and fill it in."; exit 1; }
[ ! -e "$SHOP/current" ] || { echo "A release is already live at $SHOP/current: this server is installed. Use the update script."; exit 1; }

"$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "$PHP_BIN is not PHP 8.3 or newer: put the right path in $SHOP/shared/php-bin."; exit 1; }
for EXT in zip sodium pdo_mysql; do
  "$PHP_BIN" -r "exit(extension_loaded('$EXT') ? 0 : 1);" || { echo "PHP's $EXT extension is off: switch it on in the hosting panel (PHP extensions), then run this again."; exit 1; }
done

if [ -f "$ZIP.sha256" ]; then
  (cd "$(dirname "$ZIP")" && sha256sum -c "$(basename "$ZIP").sha256") || { echo "The release does not match its checksum: copy it again."; exit 1; }
fi

NAME="$(basename "$ZIP" .zip)"
RELEASE="$SHOP/releases/$NAME"
# The web server must pass through these folders; .env itself stays 600.
mkdir -p "$SHOP/releases" "$SHOP/shared"
chmod 711 "$SHOP" "$SHOP/shared"
chmod 600 "$SHOP/shared/.env"
rm -rf "$RELEASE" # a half-finished earlier attempt; never the live one (checked above)
mkdir -p "$RELEASE"
# PHP's zip extension (shared hosting often has no unzip); it keeps every file inside the folder.
"$PHP_BIN" -r '$z = new ZipArchive(); if ($z->open($argv[1]) !== true || ! $z->extractTo($argv[2])) { fwrite(STDERR, "The release could not be unpacked.\n"); exit(1); } $z->close();' "$ZIP" "$RELEASE"

mkdir -p "$SHOP/shared/storage/app/public" "$SHOP/shared/storage/app/private" "$SHOP/shared/storage/framework/cache" "$SHOP/shared/storage/framework/sessions" "$SHOP/shared/storage/framework/views" "$SHOP/shared/storage/logs"
rm -rf "$RELEASE/storage"
ln -s "$SHOP/shared/storage" "$RELEASE/storage"
ln -s "$SHOP/shared/.env" "$RELEASE/.env"
rm -f "$RELEASE/public/storage"
ln -s "$SHOP/shared/storage/app/public" "$RELEASE/public/storage"

cd "$RELEASE"
"$PHP_BIN" artisan store:install "$BUNDLE" ${SKIP_PREFLIGHT:+--skip-preflight}
if [ -n "$LICENCE" ]; then
  # Not a reason to stop: the shop runs without it, and the admin says what is wrong.
  "$PHP_BIN" artisan licence:install "$LICENCE" || echo "WARNING: the licence was not installed (see above). Install it later: php artisan licence:install <file>."
fi
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache
"$PHP_BIN" artisan help:sync
# Phase X7: pictures from a store made before X7 are made light (no rollback to keep them for on a first install).
"$PHP_BIN" artisan images:optimize || echo "WARNING: some pictures were not optimized (see above). They still show; run Optimize product pictures later."

ln -sfn "$RELEASE" "$SHOP/current.new"
mv -T "$SHOP/current.new" "$SHOP/current"
"$PHP_BIN" artisan queue:restart
echo "Live: $NAME"
