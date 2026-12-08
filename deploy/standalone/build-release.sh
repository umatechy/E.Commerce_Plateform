#!/bin/sh
# ADR-006 (Phase X3) — on a developer's machine or in CI: the release ZIP a
# store's own server runs. One release for the platform and every store: no
# per-customer code (a customer's folder holds this ZIP, the store's bundle,
# its .env and, from X4, its licence).
#
#   PHP=... COMPOSER_BIN=... sh deploy/standalone/build-release.sh [OUT_DIR]
#
# Built from HEAD (commit first), with production PHP packages and the built
# storefront and admin. It holds no .env and no secrets. Next to the ZIP, a
# .sha256 file to check it on the server, install.sh and the .env example.
set -eu
[ -z "$(git status --porcelain)" ] || [ "${ALLOW_DIRTY:-0}" = "1" ] || { echo "Commit first: the release is built from HEAD."; exit 1; }
PHP="${PHP:-php}"
VERSION="$(git describe --tags --always --dirty)"
SHA="$(git rev-parse --short HEAD)"
OUT_DIR="${1:-$(pwd)/build/releases}"
OUT="$OUT_DIR/umartechy-shop-$VERSION.zip"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP" "$TMP.files"' EXIT
mkdir -p "$OUT_DIR"

if [ "${ALLOW_DIRTY:-0}" = "1" ]; then
  # A developer's test of uncommitted work (the version ends in "-dirty"): the
  # files as they are now, new ones included. Never give such a release to a customer.
  git ls-files -c -o --exclude-standard -- . ':!tests' ':!docs' ':!resources/js/test' ':!docker' ':!.github' ':!build' > "$TMP.files.all"
  while IFS= read -r f; do [ -f "$f" ] && printf '%s\n' "$f"; done < "$TMP.files.all" > "$TMP.files"
  rm -f "$TMP.files.all"
  tar -cf - -T "$TMP.files" | tar -x -C "$TMP"
else
  git -c core.autocrlf=false archive HEAD -- . ':!tests' ':!docs' ':!resources/js/test' ':!docker' ':!.github' | tar -x -C "$TMP"
fi
npm run build
rm -f public/hot
cp -r public/build "$TMP/public/build"
# COMPOSER_BIN: a composer.phar, run with $PHP; otherwise the `composer` on the PATH.
if [ -n "${COMPOSER_BIN:-}" ]; then
  (cd "$TMP" && "$PHP" "$COMPOSER_BIN" install --no-dev --no-interaction --no-scripts --optimize-autoloader --quiet)
else
  (cd "$TMP" && composer install --no-dev --no-interaction --no-scripts --optimize-autoloader --quiet)
fi
rm -f "$TMP/bootstrap/cache/"*.php
printf '%s\n' "$VERSION" > "$TMP/RELEASE"
printf '%s\n' "$SHA" > "$TMP/RELEASE_COMMIT"

"$PHP" deploy/standalone/release-zip.php pack "$TMP" "$OUT"
(cd "$OUT_DIR" && sha256sum "$(basename "$OUT")" > "$(basename "$OUT").sha256")
# What the team puts beside the ZIP in the customer's folder.
cp deploy/standalone/install.sh deploy/standalone/update.sh deploy/standalone/env.standalone.example "$OUT_DIR/"
echo "$OUT"
