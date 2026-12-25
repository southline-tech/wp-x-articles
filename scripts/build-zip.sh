#!/usr/bin/env bash
# Build a WordPress.org-ready dist/x-articles-publisher.zip (runtime files only).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist"
STAGE="$DIST/x-articles-publisher"
ZIP="$DIST/x-articles-publisher.zip"

# GitHub release asset name (e.g. x-articles-publisher-1.1.3.zip).
VERSION="$(
	grep -E "define\(\s*'WPXA_VERSION'" "$ROOT/x-articles-publisher.php" \
		| head -n1 \
		| sed -E "s/.*'WPXA_VERSION',\s*'([^']+)'.*/\1/"
)"
if [[ -z "$VERSION" || "$VERSION" == *"WPXA_VERSION"* ]]; then
	echo "ERROR: could not parse WPXA_VERSION from x-articles-publisher.php" >&2
	exit 1
fi
VERSIONED_ZIP="$DIST/x-articles-publisher-${VERSION}.zip"

rm -rf "$DIST"
mkdir -p "$STAGE"

copy_item() {
	local item="$1"
	if [[ -e "$ROOT/$item" ]]; then
		cp -a "$ROOT/$item" "$STAGE/$item"
	fi
}

copy_item "x-articles-publisher.php"
copy_item "uninstall.php"
copy_item "LICENSE"
copy_item "readme.txt"
copy_item "includes"
copy_item "assets"
copy_item "blocks"
copy_item "languages"

# Dev / sandbox / test tooling must not ship in the release zip.
rm -rf \
	"$STAGE/playground" \
	"$STAGE/e2e" \
	"$STAGE/tests" \
	"$STAGE/docs" \
	"$STAGE/scripts" \
	"$STAGE/node_modules" \
	"$STAGE/vendor" \
	"$STAGE/.git" \
	"$STAGE/.github" \
	"$STAGE/test-results" \
	"$STAGE/playwright-report" \
	"$STAGE/e2e-screenshots" \
	"$STAGE/dist"

rm -f \
	"$STAGE/package.json" \
	"$STAGE/package-lock.json" \
	"$STAGE/playwright.config.ts" \
	"$STAGE/composer.json" \
	"$STAGE/composer.lock" \
	"$STAGE/phpunit.xml.dist" \
	"$STAGE/README.md" \
	"$STAGE/.gitignore" \
	"$STAGE/.DS_Store"

find "$STAGE" -name '.DS_Store' -delete
find "$STAGE" -name '*.log' -delete
find "$STAGE" -name 'index.php' -print >/dev/null

(
	cd "$DIST"
	zip -rq "x-articles-publisher.zip" "x-articles-publisher"
)

cp -f "$ZIP" "$VERSIONED_ZIP"
echo "Built $ZIP"
echo "Built $VERSIONED_ZIP"
# Capture once so head/grep -q cannot SIGPIPE unzip under pipefail.
ZIP_LIST="$(unzip -l "$ZIP")"
echo "--- zip listing (head) ---"
head -n 40 <<< "$ZIP_LIST"
echo "---"
test -f "$STAGE/x-articles-publisher.php"
test -f "$VERSIONED_ZIP"
grep -q 'x-articles-publisher/x-articles-publisher.php' <<< "$ZIP_LIST"
echo "OK: x-articles-publisher/x-articles-publisher.php present"
echo "OK: versioned zip x-articles-publisher-${VERSION}.zip"

# Gutenberg "Read on X" block editor script must ship in every release zip.
if [[ ! -f "$STAGE/blocks/read-on-x/block.js" ]]; then
	echo "ERROR: staged blocks/read-on-x/block.js missing" >&2
	exit 1
fi
if ! grep -q 'x-articles-publisher/blocks/read-on-x/block.js' <<< "$ZIP_LIST"; then
	echo "ERROR: x-articles-publisher/blocks/read-on-x/block.js missing from ZIP" >&2
	exit 1
fi
echo "OK: x-articles-publisher/blocks/read-on-x/block.js present"
