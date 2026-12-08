#!/bin/sh
# ADR-006 (Phase X5) — on the store's own server: put a NEW release live.
#
#   sh update.sh umartechy-shop-<version>.zip
#
# 1. Checks the ZIP (checksum), PHP and the licence (the new release reads
#    it: `licence:status --for-update`). A missing or invalid licence stops
#    the update (ADR-006 §3.5). FORCE_UPDATE=1 goes on anyway: only for a
#    security fix the owner agreed to, and it is said on screen.
# 2. Unpacks the release next to the live one; the shop keeps running.
# 3. Writes the database to ~/shop/shared/updates/ (for rollback.sh --with-database).
# 4. Shop in maintenance for the migrations only (a few seconds), then the
#    switch to the new release, caches, queue restart, back open.
# If a step after the database snapshot fails, the live release stays (the
# switch is the last step) and the shop is opened again.
# Keeps the live release, the one before and one more; older ones are removed.
set -eu
SHOP="${SHOP:-$HOME/shop}"
PHP_BIN="${PHP_BIN:-$(cat "$SHOP/shared/php-bin" 2>/dev/null || echo php)}"
[ $# -eq 1 ] || { echo "Usage: sh update.sh <release.zip>"; exit 1; }
ZIP="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
[ -f "$ZIP" ] || { echo "No release at $ZIP."; exit 1; }
[ -e "$SHOP/current" ] || { echo "Nothing is live at $SHOP/current: this is a first install (install.sh)."; exit 1; }
CURRENT="$(cd "$SHOP/current" && pwd -P)"

"$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "$PHP_BIN is not PHP 8.3 or newer: put the right path in $SHOP/shared/php-bin."; exit 1; }
if [ -f "$ZIP.sha256" ]; then
  (cd "$(dirname "$ZIP")" && sha256sum -c "$(basename "$ZIP").sha256") || { echo "The release does not match its checksum: copy it again."; exit 1; }
fi

NAME="$(basename "$ZIP" .zip)"
RELEASE="$SHOP/releases/$NAME"
[ "$RELEASE" != "$CURRENT" ] || { echo "$NAME is already live. Nothing to do."; exit 0; }
rm -rf "$RELEASE" # an earlier, unfinished attempt (never the live one: checked above)
mkdir -p "$RELEASE"
"$PHP_BIN" -r '$z = new ZipArchive(); if ($z->open($argv[1]) !== true || ! $z->extractTo($argv[2])) { fwrite(STDERR, "The release could not be unpacked.\n"); exit(1); } $z->close();' "$ZIP" "$RELEASE"
rm -rf "$RELEASE/storage"
ln -s "$SHOP/shared/storage" "$RELEASE/storage"
ln -s "$SHOP/shared/.env" "$RELEASE/.env"
rm -f "$RELEASE/public/storage"
ln -s "$SHOP/shared/storage/app/public" "$RELEASE/public/storage"
cd "$RELEASE"

if ! "$PHP_BIN" artisan licence:status --for-update; then
  if [ "${FORCE_UPDATE:-0}" = "1" ]; then
    echo "WARNING: updating without a licence that covers this release (FORCE_UPDATE=1)."
  else
    rm -rf "$RELEASE"
    echo "Update stopped: the licence is missing, not valid, or does not cover this release (see above)."
    echo "Install the licence first (php artisan licence:install <file>). The live release is unchanged."
    exit 1
  fi
fi
"$PHP_BIN" artisan hosting:preflight || { rm -rf "$RELEASE"; echo "Update stopped: the hosting check failed (see above). The live release is unchanged."; exit 1; }

mkdir -p "$SHOP/shared/updates"
chmod 700 "$SHOP/shared/updates"
SNAPSHOT="$SHOP/shared/updates/before-$NAME-$(date -u +%Y%m%d%H%M%S).sql"
"$PHP_BIN" artisan store:db-snapshot "$SNAPSHOT"

# From here the shop is in maintenance; whatever happens, it opens again.
SWITCHED=0
reopen() {
  if [ "$SWITCHED" = "1" ]; then
    "$PHP_BIN" "$SHOP/current/artisan" up >/dev/null 2>&1 || true
  else
    "$PHP_BIN" "$CURRENT/artisan" up >/dev/null 2>&1 || true
    echo "Update failed (see above). The live release ($(basename "$CURRENT")) is unchanged and the shop is open."
    echo "The database before the update is in $SNAPSHOT (rollback.sh --with-database puts it back if the migrations changed it)."
  fi
}
trap reopen EXIT
"$PHP_BIN" artisan down --retry=15 || true
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache
"$PHP_BIN" artisan help:sync

printf '%s\n' "$CURRENT" > "$SHOP/shared/previous-release"
printf '%s\n' "$SNAPSHOT" > "$SHOP/shared/previous-snapshot"
ln -sfn "$RELEASE" "$SHOP/current.new"
mv -T "$SHOP/current.new" "$SHOP/current"
SWITCHED=1
"$PHP_BIN" artisan queue:restart
"$PHP_BIN" artisan up
trap - EXIT

# Keep the live release, the one before and one more.
KEEP_PREV="$(basename "$CURRENT")"
for OLD in $(ls -1t "$SHOP/releases" | tail -n +4); do
  [ "$OLD" = "$NAME" ] || [ "$OLD" = "$KEEP_PREV" ] || rm -rf "$SHOP/releases/$OLD"
done
# The last three database snapshots.
for OLD in $(ls -1t "$SHOP/shared/updates" | grep '^before-.*\.sql$' | tail -n +4); do
  rm -f "$SHOP/shared/updates/$OLD"
done
echo "Live: $NAME (before: $KEEP_PREV). To go back: sh $SHOP/current/deploy/standalone/rollback.sh"
