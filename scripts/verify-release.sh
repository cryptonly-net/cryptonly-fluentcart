#!/usr/bin/env bash
# Fail when the release zip (or, with no argument, the repository) contains development
# files or references that do not belong in a public plugin.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PATTERN='podkopaev|api-core|front-core|gitlab|sandbox-1|prod-[0-9]|host\.docker\.internal|localtest\.me|ngrok|/tenant-api-key|:80[0-9]{2}\b|([0-9]{1,3}\.){3}[0-9]{1,3}'

scan() {
	# $1: directory to scan
	local hits
	hits="$(grep -RInE "$PATTERN" "$1" \
		--exclude-dir=vendor --exclude-dir=dist --exclude-dir=.git --exclude-dir=node_modules \
		--exclude='*.png' --exclude='*.mo' --exclude='*.svg' --exclude='LICENSE' --exclude='verify-release.sh' \
		| grep -vE '127\.0\.0\.1' || true)"
	if [[ -n "$hits" ]]; then
		echo "Forbidden references found:" >&2
		echo "$hits" >&2
		return 1
	fi
}

if [[ $# -eq 0 ]]; then
	scan "$ROOT_DIR"
	echo "Repository is clean."
	exit 0
fi

ZIP="$1"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
unzip -q "$ZIP" -d "$WORK"

SLUG="cryptonly-crypto-payments-for-fluentcart"
for required in "$SLUG/$SLUG.php" "$SLUG/readme.txt" "$SLUG/uninstall.php" "$SLUG/LICENSE" "$SLUG/includes/Gateway.php" "$SLUG/assets/js/checkout.js" "$SLUG/languages/$SLUG.pot"; do
	[[ -f "$WORK/$required" ]] || { echo "Missing $required" >&2; exit 1; }
done

unexpected="$(cd "$WORK" && find . -type f | grep -E '/(tests|scripts|vendor|node_modules|\.git|\.wordpress-org)/|composer\.(json|lock)|phpunit|package\.json|\.distignore|\.gitignore' || true)"
if [[ -n "$unexpected" ]]; then
	echo "Development files in the zip:" >&2
	echo "$unexpected" >&2
	exit 1
fi

scan "$WORK"
echo "Release zip is clean: $ZIP"
