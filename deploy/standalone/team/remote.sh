#!/bin/sh
# ADR-006 (Phase X5) — runs on the TEAM's computer, in the customer's folder
# (VS Code: Terminal → Run Task…). It copies what an action needs to the
# server over SSH and runs it there with server.sh.
#
#   sh remote.sh <preflight|env|install|update|rollback|rollback-db|status|check-dns|licence|logs|images|ssh>
#
# The server comes from customer.env (copy customer.env.example). Files are
# taken from this folder: the newest umartechy-shop-*.zip (+ .sha256), the
# newest *.utbundle, the newest licence-*.json. The bundle key is typed on
# the server when it is asked for; it never goes into a file here.
set -eu
cd "$(dirname "$0")"
[ -f customer.env ] || { echo "customer.env is missing: copy customer.env.example to customer.env and fill it in."; exit 1; }
if grep -q '=CHANGE' customer.env; then
  echo "Fill in customer.env first; still CHANGE:"; grep -n '=CHANGE' customer.env | sed 's/=CHANGE//'
  exit 1
fi
. ./customer.env
: "${SSH_HOST:?Set SSH_HOST in customer.env}" "${SSH_USER:?Set SSH_USER in customer.env}"
SSH_PORT="${SSH_PORT:-22}"
SHOP_DIR="${SHOP_DIR:-shop}"
UPLOAD="$SHOP_DIR-upload"
TARGET="$SSH_USER@$SSH_HOST"
ACTION="${1:-}"

newest() { ls -1t $1 2>/dev/null | head -n 1 || true; }
need() { [ -n "$2" ] && [ -f "$2" ] || { echo "No $1 in this folder."; exit 1; }; }
on_server() { ssh -p "$SSH_PORT" -t "$TARGET" "SHOP=\$HOME/$SHOP_DIR sh \$HOME/$UPLOAD/server.sh $*"; }
send() {
  ssh -p "$SSH_PORT" "$TARGET" "mkdir -p \$HOME/$UPLOAD && chmod 700 \$HOME/$UPLOAD"
  scp -P "$SSH_PORT" -q "$@" "$TARGET:$UPLOAD/"
}
# Always the kit of this folder, so the server runs the same scripts as the team.
kit() { send server.sh install.sh update.sh env.standalone.example "$@"; }

case "$ACTION" in
  preflight) kit; on_server preflight ;;
  env) kit; on_server env ;;
  install)
    ZIP="$(newest 'umartechy-shop-*.zip')"; BUNDLE="$(newest '*.utbundle')"; LICENCE="$(newest 'licence-*.json')"
    need "release ZIP (umartechy-shop-*.zip)" "$ZIP"; need "store bundle (*.utbundle)" "$BUNDLE"
    echo "Release: $ZIP"; echo "Bundle:  $BUNDLE"; echo "Licence: ${LICENCE:-none yet (the admin shows a warning until it is installed)}"
    kit "$ZIP" "$ZIP.sha256" "$BUNDLE" ${LICENCE:+"$LICENCE"}
    on_server install "\$HOME/$UPLOAD/$ZIP" "\$HOME/$UPLOAD/$BUNDLE" ${LICENCE:+"\$HOME/$UPLOAD/$LICENCE"}
    # The bundle holds the store's data: it is not left on the server.
    ssh -p "$SSH_PORT" "$TARGET" "rm -f \$HOME/$UPLOAD/$BUNDLE"
    ;;
  update)
    ZIP="$(newest 'umartechy-shop-*.zip')"; need "release ZIP (umartechy-shop-*.zip)" "$ZIP"
    echo "Release: $ZIP"
    kit "$ZIP" "$ZIP.sha256"
    on_server update "\$HOME/$UPLOAD/$ZIP"
    ;;
  rollback) kit; on_server rollback ;;
  rollback-db) kit; on_server rollback --with-database ;;
  status) kit; on_server status ;;
  check-dns)
    : "${SHOP_DOMAIN:?Set SHOP_DOMAIN in customer.env}"
    kit; on_server check-dns "$SHOP_DOMAIN" "${SERVER_IP:-}" "${DKIM_SELECTORS:-}"
    ;;
  licence)
    LICENCE="$(newest 'licence-*.json')"; need "licence file (licence-*.json)" "$LICENCE"
    kit "$LICENCE"; on_server licence "\$HOME/$UPLOAD/$LICENCE"
    ;;
  logs) kit; on_server logs ;;
  images) kit; on_server images ;;
  ssh) exec ssh -p "$SSH_PORT" -t "$TARGET" "cd \$HOME/$SHOP_DIR 2>/dev/null; exec \$SHELL -l" ;;
  *)
    echo "Usage: sh remote.sh <preflight|env|install|update|rollback|rollback-db|status|check-dns|licence|logs|images|ssh>"
    exit 1
    ;;
esac
