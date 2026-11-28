#!/usr/bin/env bash
# Build the release zip: dist/<slug>-<version>.zip and dist/<slug>-latest.zip.
# Uses local php/wp when available, otherwise Docker images for linting and translations.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

SLUG="cryptonly-crypto-payments-for-fluentcart"
MAIN="${SLUG}.php"
VERSION="$(grep -E '^ \* Version:' "$MAIN" | head -1 | sed 's/.*Version:[[:space:]]*//')"
STABLE="$(grep -E '^Stable tag:' readme.txt | sed 's/Stable tag:[[:space:]]*//')"
CONSTANT="$(grep -E "define\( 'CRYPTONLY_FCT_VERSION'" "$MAIN" | sed -E "s/.*'([0-9.]+)'.*/\1/")"

if [[ "$VERSION" != "$STABLE" || "$VERSION" != "$CONSTANT" ]]; then
	echo "Version mismatch: header=$VERSION readme=$STABLE constant=$CONSTANT" >&2
	exit 1
fi

run_php() {
	if command -v php >/dev/null 2>&1; then php "$@"; else docker run --rm -v "$ROOT_DIR":/app -w /app php:8.3-cli php "$@"; fi
}

run_wp() {
	# Mounted under the slug: make-pot names the support URL after the folder.
	if command -v wp >/dev/null 2>&1; then wp "$@"; else docker run --rm -u "$(id -u):$(id -g)" -v "$ROOT_DIR":"/${SLUG}" -w "/${SLUG}" wordpress:cli wp "$@"; fi
}

for file in "$MAIN" uninstall.php includes/*.php; do
	run_php -l "$file" >/dev/null
done

# Translation template and compiled catalogues.
run_wp i18n make-pot . "languages/${SLUG}.pot" --domain="$SLUG" --exclude=dist,scripts,tests,vendor --skip-js=false --quiet
run_wp i18n make-mo languages languages --quiet 2>/dev/null || run_wp i18n make-mo languages languages
run_wp i18n make-php languages 2>/dev/null || true

DIST_DIR="${ROOT_DIR}/dist"
STAGE_DIR="${DIST_DIR}/stage/${SLUG}"
rm -rf "${DIST_DIR}/stage"
mkdir -p "$STAGE_DIR"

cp "$MAIN" readme.txt uninstall.php LICENSE "$STAGE_DIR/"
cp -R includes assets languages "$STAGE_DIR/"
find "$STAGE_DIR" -name '.DS_Store' -delete

ZIP_PATH="${DIST_DIR}/${SLUG}-${VERSION}.zip"
rm -f "$ZIP_PATH"
( cd "${DIST_DIR}/stage" && zip -qr "$ZIP_PATH" "$SLUG" )
cp "$ZIP_PATH" "${DIST_DIR}/${SLUG}-latest.zip"

"${ROOT_DIR}/scripts/verify-release.sh" "$ZIP_PATH"

echo "Built ${ZIP_PATH}"
