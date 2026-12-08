#!/bin/sh
# ADR-006 (Phase X5) — in the Umar Techy repository, on the team's computer:
# make a customer's folder for VS Code, or refresh its scripts.
#
#   sh deploy/standalone/new-customer.sh ../customers/ali-traders
#
# It copies the scripts and tasks, and customer.env.example. An existing
# customer.env, release, bundle or licence in the folder is never touched.
# The newest release from build/releases/ is copied in when there is one.
set -eu
[ $# -eq 1 ] || { echo "Usage: sh deploy/standalone/new-customer.sh <folder>"; exit 1; }
KIT="$(cd "$(dirname "$0")" && pwd)"
DIR="$1"
mkdir -p "$DIR/.vscode"
cp "$KIT/team/remote.sh" "$KIT/team/server.sh" "$KIT/install.sh" "$KIT/update.sh" "$KIT/env.standalone.example" "$DIR/"
cp "$KIT/team/customer.env.example" "$KIT/team/README.md" "$DIR/"
cp "$KIT/team/tasks.json" "$DIR/.vscode/tasks.json"
# Never put secrets of this folder in Git by mistake.
[ -f "$DIR/.gitignore" ] || printf '%s\n' 'customer.env' '*.utbundle' '.env' > "$DIR/.gitignore"

RELEASES="$KIT/../../build/releases"
ZIP="$(ls -1t "$RELEASES"/umartechy-shop-*.zip 2>/dev/null | head -n 1 || true)"
if [ -n "$ZIP" ] && [ ! -f "$DIR/$(basename "$ZIP")" ]; then
  cp "$ZIP" "$ZIP.sha256" "$DIR/"
  echo "Release copied: $(basename "$ZIP")"
fi

[ -f "$DIR/customer.env" ] || echo "Next: copy customer.env.example to customer.env in $DIR and fill it in."
echo "Ready: open $DIR in VS Code, then Terminal → Run Task…"
