#!/usr/bin/env bash
# Builds the installable release zip: dist/tetherpress-<version>.zip
#
# The zip holds one folder, tetherpress/, with the plugin files, the built
# admin app (build/, when package.json exists) and a production vendor/
# (composer install --no-dev, run in Docker on a temporary copy, so the
# worktree's dev vendor/ is never touched).
#
# Usage: bin/build-zip.sh            build the zip
#        SKIP_NPM=1 bin/build-zip.sh  reuse an existing build/ folder
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD

VERSION=$(sed -n 's/^[ *]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' tetherpress.php | head -1)
[ -n "$VERSION" ] || { echo "Could not read Version from tetherpress.php" >&2; exit 1; }
echo "Building TetherPress $VERSION"

# 1. Admin app (only once the React admin exists).
if [ -f package.json ] && [ -z "${SKIP_NPM:-}" ]; then
	echo "--- npm ci && npm run build"
	npm ci --no-audit --no-fund
	npm run build
fi

# 2. Copy plugin files into a temporary stage.
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
STAGE="$WORK/tetherpress"
mkdir -p "$STAGE"
rsync -a --exclude-from=.distignore "$ROOT/" "$STAGE/"

# 3. Production dependencies, installed in Docker into the stage.
echo "--- composer install --no-dev (docker composer:2)"
cp composer.json composer.lock "$STAGE/"
docker run --rm \
	--user "$(id -u):$(id -g)" \
	-e COMPOSER_HOME=/tmp/composer \
	-v "$STAGE":/app -w /app \
	composer:2 install --no-dev --optimize-autoloader --classmap-authoritative \
	--no-interaction --no-progress --prefer-dist --quiet
# composer.json stays: Plugin Check and reviewers expect it next to vendor/.
rm -f "$STAGE/composer.lock"
# Docs and tests that ship inside dependencies are not needed at runtime.
find "$STAGE/vendor" -type d \( -name tests -o -name .github -o -name docs \) -prune -exec rm -rf {} +

# 4. Sanity checks: required files present, dev files absent.
for f in tetherpress.php uninstall.php readme.txt LICENSE src vendor/autoload_packages.php; do
	[ -e "$STAGE/$f" ] || { echo "Missing from build: $f" >&2; exit 1; }
done
if [ -f package.json ] && [ ! -f "$STAGE/build/index.js" ]; then
	echo "package.json exists but build/index.js is missing (npm run build failed?)" >&2; exit 1
fi
for f in design tests bin docs node_modules src-ui .github .git .wp-env.json package.json; do
	[ ! -e "$STAGE/$f" ] || { echo "Dev file leaked into build: $f" >&2; exit 1; }
done
stray_md=$(cd "$STAGE" && find . -maxdepth 1 -name '*.md')
[ -z "$stray_md" ] || { echo "Markdown files leaked into build: $stray_md" >&2; exit 1; }
STABLE=$(sed -n 's/^Stable tag:[[:space:]]*//p' "$STAGE/readme.txt" | tr -d '\r')
if [ "$STABLE" != "$VERSION" ]; then
	# A release must match; a development build only warns (run bin/bump-version.sh to fix).
	if [ -n "${RELEASE:-}" ]; then
		echo "readme.txt Stable tag ($STABLE) does not match plugin Version ($VERSION)" >&2; exit 1
	fi
	echo "Warning: readme.txt Stable tag ($STABLE) does not match plugin Version ($VERSION)" >&2
fi

# 5. Zip.
mkdir -p dist
ZIP="$ROOT/dist/tetherpress-$VERSION.zip"
rm -f "$ZIP"
(cd "$WORK" && zip -rqX "$ZIP" tetherpress)

COUNT=$(unzip -Z1 "$ZIP" | grep -vc '/$')
SIZE=$(du -h "$ZIP" | cut -f1)
echo "Built $ZIP ($SIZE, $COUNT files)"
