#!/bin/sh
# ADR-006 (Phase X5) — on the store's own server: go back to the release that
# was live before the last update.
#
#   sh rollback.sh                    the code only (the database stays)
#   sh rollback.sh --with-database    also the database from before the update
#
# The code only is the usual case: migrations add, they do not take away, so
# the older release runs on the newer database. --with-database puts back the
# database written by update.sh: orders and changes made since the update
# are LOST, so it asks first (YES=1 answers for a script).
# Running it twice goes forward again (it remembers where it came from).
set -eu
SHOP="${SHOP:-$HOME/shop}"
PHP_BIN="${PHP_BIN:-$(cat "$SHOP/shared/php-bin" 2>/dev/null || echo php)}"
WITH_DB=0
[ "${1:-}" = "--with-database" ] && WITH_DB=1
[ $# -le 1 ] && { [ $# -eq 0 ] || [ "$WITH_DB" = "1" ]; } || { echo "Usage: sh rollback.sh [--with-database]"; exit 1; }

[ -e "$SHOP/current" ] || { echo "Nothing is live at $SHOP/current."; exit 1; }
[ -f "$SHOP/shared/previous-release" ] || { echo "No earlier release is recorded: nothing to go back to."; exit 1; }
CURRENT="$(cd "$SHOP/current" && pwd -P)"
PREVIOUS="$(cat "$SHOP/shared/previous-release")"
[ -d "$PREVIOUS" ] || { echo "The earlier release ($PREVIOUS) is no longer on the server."; exit 1; }
[ "$PREVIOUS" != "$CURRENT" ] || { echo "The earlier release is already live."; exit 1; }

SNAPSHOT=""
if [ "$WITH_DB" = "1" ]; then
  SNAPSHOT="$(cat "$SHOP/shared/previous-snapshot" 2>/dev/null || true)"
  [ -n "$SNAPSHOT" ] && [ -f "$SNAPSHOT" ] || { echo "No database from before the update is kept: roll back the code only."; exit 1; }
  echo "The database goes back to $(basename "$SNAPSHOT")."
  echo "Orders, customers and changes made since then are LOST."
  if [ "${YES:-0}" != "1" ]; then
    printf 'Type ROLLBACK to go on: '
    read -r ANSWER
    [ "$ANSWER" = "ROLLBACK" ] || { echo "Nothing was changed."; exit 1; }
  fi
fi

cd "$PREVIOUS"
trap '"$PHP_BIN" "$SHOP/current/artisan" up >/dev/null 2>&1 || true' EXIT
"$PHP_BIN" "$CURRENT/artisan" down --retry=15 || true
if [ -n "$SNAPSHOT" ]; then
  "$PHP_BIN" artisan store:db-restore "$SNAPSHOT" --force
fi
# The .env may have changed since that release was live.
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan route:cache
"$PHP_BIN" artisan view:cache

ln -sfn "$PREVIOUS" "$SHOP/current.new"
mv -T "$SHOP/current.new" "$SHOP/current"
printf '%s\n' "$CURRENT" > "$SHOP/shared/previous-release"
# That database belonged to before the update; going forward again must not put it back.
: > "$SHOP/shared/previous-snapshot"
"$PHP_BIN" artisan queue:restart
"$PHP_BIN" artisan up
trap - EXIT
echo "Live again: $(basename "$PREVIOUS") (the release left: $(basename "$CURRENT"); run this again to go forward)."
