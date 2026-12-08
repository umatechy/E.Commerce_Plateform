#!/bin/sh
# ADR-006 (Phase X5) — runs ON the store's server; remote.sh uploads it to
# ~/<shop>-upload/ and calls it. One action per call:
#
#   preflight                        PHP, extensions and tools (before install), or the full hosting check (after)
#   env                              make ~/shop/shared/.env from the example if it is not there, then open it
#   install <zip> <bundle> [licence] first install (install.sh)
#   update <zip>                     a new release (update.sh)
#   rollback [--with-database]       back to the release before (rollback.sh)
#   status                           release, licence, releases kept, disk space
#   check-dns <domain> [ip] [selectors]  domain and email DNS (domains:check-dns)
#   licence <file>                   put a licence in place (licence:install)
#   logs                             the last lines of the error log
#   images                           make product pictures light (images:optimize), once an update is checked
set -eu
SHOP="${SHOP:-$HOME/shop}"
HERE="$(cd "$(dirname "$0")" && pwd)"
PHP_BIN="${PHP_BIN:-$(cat "$SHOP/shared/php-bin" 2>/dev/null || echo php)}"
export SHOP PHP_BIN
ACTION="${1:-}"
[ $# -gt 0 ] && shift

live() { [ -e "$SHOP/current" ] || { echo "Nothing is installed yet at $SHOP (run Install first)."; exit 1; }; }

case "$ACTION" in
  preflight)
    if [ -e "$SHOP/current" ]; then
      cd "$SHOP/current" && "$PHP_BIN" artisan hosting:preflight
    else
      echo "Not installed yet: the basic checks (the full check runs during Install)."
      FAIL=0
      "$PHP_BIN" -r 'echo "PHP ", PHP_VERSION, PHP_EOL; exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || { echo "  NOT OK: PHP 8.3 or newer is needed. Write the 8.3 path to $SHOP/shared/php-bin."; FAIL=1; }
      for EXT in bcmath ctype curl dom fileinfo gd intl mbstring openssl pdo_mysql sodium tokenizer xml zip; do
        if "$PHP_BIN" -r "exit(extension_loaded('$EXT') ? 0 : 1);"; then echo "  ok      $EXT"; else echo "  MISSING $EXT (switch it on in the hosting panel)"; FAIL=1; fi
      done
      for TOOL in mysqldump mysql; do
        if command -v "$TOOL" >/dev/null 2>&1; then echo "  ok      $TOOL"; else echo "  MISSING $TOOL (backups need it)"; FAIL=1; fi
      done
      df -h "$HOME" | tail -n 1 | awk '{ print "  disk    " $4 " free" }'
      [ -f "$SHOP/shared/.env" ] && echo "  ok      $SHOP/shared/.env" || echo "  TO DO   $SHOP/shared/.env (task: Set up the server settings)"
      exit "$FAIL"
    fi
    ;;
  env)
    mkdir -p "$SHOP/shared"
    chmod 711 "$SHOP" "$SHOP/shared"
    if [ ! -f "$SHOP/shared/.env" ]; then
      cp "$HERE/env.standalone.example" "$SHOP/shared/.env"
      echo "Made $SHOP/shared/.env from the example: fill in every CHANGE."
    fi
    chmod 600 "$SHOP/shared/.env"
    if command -v nano >/dev/null 2>&1; then nano "$SHOP/shared/.env"; else vi "$SHOP/shared/.env"; fi
    grep -n 'CHANGE' "$SHOP/shared/.env" >/dev/null 2>&1 && echo "Still to fill in:" && grep -n 'CHANGE' "$SHOP/shared/.env" | sed 's/=.*$/=…/' || echo "No CHANGE left."
    ;;
  install)
    [ $# -ge 2 ] || { echo "install needs the release ZIP and the store bundle."; exit 1; }
    sh "$HERE/install.sh" "$@"
    ;;
  update)
    [ $# -eq 1 ] || { echo "update needs the release ZIP."; exit 1; }
    sh "$HERE/update.sh" "$1"
    ;;
  rollback)
    live
    sh "$SHOP/current/deploy/standalone/rollback.sh" "$@"
    ;;
  status)
    live
    cd "$SHOP/current"
    echo "Live release: $(cat RELEASE 2>/dev/null || basename "$(pwd -P)") (commit $(cat RELEASE_COMMIT 2>/dev/null || echo '?'))"
    echo "Releases kept: $(ls -1t "$SHOP/releases" | tr '\n' ' ')"
    df -h "$HOME" | tail -n 1 | awk '{ print "Disk: " $4 " free of " $2 }'
    "$PHP_BIN" artisan licence:status || true
    ;;
  check-dns)
    live
    [ $# -ge 1 ] || { echo "check-dns needs the shop's domain."; exit 1; }
    DOMAIN="$1"; IP="${2:-}"; SELECTORS="${3:-}"
    set -- domains:check-dns "$DOMAIN"
    [ -n "$IP" ] && set -- "$@" "--ip=$IP"
    for S in $(printf '%s' "$SELECTORS" | tr ',' ' '); do set -- "$@" "--dkim-selector=$S"; done
    cd "$SHOP/current" && "$PHP_BIN" artisan "$@"
    ;;
  licence)
    live
    [ $# -eq 1 ] || { echo "licence needs the licence file."; exit 1; }
    cd "$SHOP/current" && "$PHP_BIN" artisan licence:install "$1"
    ;;
  images)
    live
    # Phase X7: the old picture files go, so the database from before the
    # update could no longer show them: rolling back with the database stops here.
    if [ -s "$SHOP/shared/previous-snapshot" ]; then
      echo "After this, 'Roll back with the database' is no longer possible for this update (code-only rollback still is)."
      if [ "${YES:-}" != "1" ]; then
        printf 'Type IMAGES to go on: '; read -r ANSWER
        [ "$ANSWER" = "IMAGES" ] || { echo "Nothing changed."; exit 1; }
      fi
      rm -f "$SHOP/shared/previous-snapshot"
    fi
    cd "$SHOP/current" && "$PHP_BIN" artisan images:optimize
    ;;
  logs)
    LOG="$SHOP/shared/storage/logs/laravel.log"
    [ -f "$LOG" ] && tail -n 150 "$LOG" || echo "No error log yet ($LOG)."
    ;;
  *)
    echo "Usage: sh server.sh <preflight|env|install|update|rollback|status|check-dns|licence|logs|images> …"
    exit 1
    ;;
esac
