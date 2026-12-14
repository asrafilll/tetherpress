#!/usr/bin/env bash
# Installs a release zip into a throwaway WordPress (wp-env), activates it and
# checks that the MCP endpoint answers `initialize` with an application password.
# The environment is destroyed afterwards, pass or fail.
#
# Usage: bin/test-zip.sh [dist/tetherpress-x.y.z.zip]
# Env:   TP_TEST_PORT (default 8896), TP_TEST_TESTS_PORT (default 8897)
#        TP_KEEP=1 keeps the site running afterwards (for bin/fresh-site.mjs); the
#        script prints the folder and the command that destroys it.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD

ZIP=${1:-$(ls -t dist/tetherpress-*.zip 2>/dev/null | head -1)}
[ -f "$ZIP" ] || { echo "No zip found. Run bin/build-zip.sh first." >&2; exit 1; }
ZIP=$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")
PORT=${TP_TEST_PORT:-8896}
TESTS_PORT=${TP_TEST_TESTS_PORT:-8897}
WPENV="npx -y @wordpress/env@10"

ENVDIR=$(mktemp -d "${TMPDIR:-/tmp}/tetherpress-zip-test.XXXXXX")
mkdir -p "$ENVDIR/dist"
cp "$ZIP" "$ENVDIR/dist/"
cat > "$ENVDIR/.wp-env.json" <<JSON
{
	"core": "WordPress/WordPress#6.9",
	"phpVersion": "8.1",
	"plugins": [],
	"port": $PORT,
	"testsPort": $TESTS_PORT,
	"mappings": { "tp-dist": "./dist" }
}
JSON

cleanup() {
	if [ -n "${TP_KEEP:-}" ]; then
		echo "--- kept the test site at http://localhost:$PORT (admin / password)"
		echo "    destroy it with: (cd $ENVDIR && yes | $WPENV destroy) && rm -rf $ENVDIR"
		return
	fi
	echo "--- destroying test environment"
	(cd "$ENVDIR" && yes | $WPENV destroy >/dev/null 2>&1) || true
	rm -rf "$ENVDIR"
}
trap cleanup EXIT

cd "$ENVDIR"
echo "--- starting WordPress 6.9 on port $PORT"
$WPENV start >/dev/null || { echo "wp-env start failed, retrying once"; sleep 5; $WPENV start >/dev/null; }

cli() { $WPENV run cli "$@" 2>/dev/null | tr -d '\r'; }

echo "--- installing $(basename "$ZIP")"
cli wp plugin install "/var/www/html/tp-dist/$(basename "$ZIP")" --activate --force
cli wp plugin is-active tetherpress || { echo "FAIL: plugin did not activate" >&2; exit 1; }
cli wp rewrite structure '/%postname%/' --hard >/dev/null

PASS=$(cli wp user application-password create admin "zip-test-$(date +%s)" --porcelain | tail -1)
[ -n "$PASS" ] || { echo "FAIL: could not create an application password" >&2; exit 1; }

echo "--- MCP initialize"
RESPONSE=$(curl -sS -u "admin:$PASS" \
	-H 'Content-Type: application/json' \
	-H 'Accept: application/json, text/event-stream' \
	-d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"tetherpress-zip-test","version":"0"}}}' \
	"http://localhost:$PORT/wp-json/mcp/tetherpress")
echo "$RESPONSE" | head -c 400; echo
if echo "$RESPONSE" | grep -q '"serverInfo"'; then
	echo "PASS: zip installs, activates and answers initialize"
else
	echo "FAIL: initialize did not return serverInfo" >&2
	exit 1
fi
