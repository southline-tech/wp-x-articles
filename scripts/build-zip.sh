#!/usr/bin/env bash
# Build a WordPress.org-ready dist/wp-x-articles.zip (runtime files only).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist"
STAGE="$DIST/wp-x-articles"
ZIP="$DIST/wp-x-articles.zip"

rm -rf "$DIST"
mkdir -p "$STAGE"

copy_item() {
	local item="$1"
	if [[ -e "$ROOT/$item" ]]; then
		cp -a "$ROOT/$item" "$STAGE/$item"
	fi
}

copy_item "wp-x-articles.php"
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
	zip -rq "wp-x-articles.zip" "wp-x-articles"
)

echo "Built $ZIP"
echo "--- zip listing (head) ---"
unzip -l "$ZIP" | head -n 40
echo "---"
test -f "$STAGE/wp-x-articles.php"
unzip -l "$ZIP" | grep -q 'wp-x-articles/wp-x-articles.php'
echo "OK: wp-x-articles/wp-x-articles.php present"
