#!/usr/bin/env bash
# Regenerates languages/tetherpress.pot with `wp i18n make-pot` (WP-CLI in Docker).
# Scans PHP in the plugin root and src/, and the built admin app in build/ when present.
set -euo pipefail
cd "$(dirname "$0")/.."

mkdir -p languages

docker run --rm \
	--user "$(id -u):$(id -g)" \
	-e HOME=/tmp \
	-v "$PWD":/app -w /app \
	wordpress:cli \
	wp i18n make-pot . languages/tetherpress.pot \
	--slug=tetherpress \
	--domain=tetherpress \
	--package-name="TetherPress" \
	--headers='{"Report-Msgid-Bugs-To":"https://github.com/asrafilll/tetherpress/issues"}' \
	--exclude=vendor,node_modules,tests,bin,design,docs,dist,assets/src,languages \
	--skip-audit

echo "Wrote languages/tetherpress.pot ($(grep -c '^msgid ' languages/tetherpress.pot) strings)"
