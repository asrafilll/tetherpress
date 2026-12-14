#!/usr/bin/env bash
# Runs the end-to-end smoke test against the local wp-env site.
set -euo pipefail
cd "$(dirname "$0")/.."

WPENV="npx -y @wordpress/env@10"

# Pretty permalinks with a real .htaccess so /wp-json/ routes resolve.
$WPENV run cli wp rewrite structure '/%postname%/' --hard >/dev/null 2>&1

# Fresh application password for the admin user.
PASS=$($WPENV run cli wp user application-password create admin "smoke-$(date +%s)" --porcelain 2>/dev/null | tail -1 | tr -d '\r')
export TP_URL=${TP_URL:-http://localhost:8888} TP_USER=admin TP_PASS="$PASS"

$WPENV run cli wp option update tetherpress_disabled_abilities '[]' --format=json >/dev/null
node bin/smoke.mjs

echo "--- gate: disabled ability must be refused on every path"
$WPENV run cli wp option update tetherpress_disabled_abilities '["tetherpress/site-info"]' --format=json >/dev/null
status=0
node bin/smoke.mjs --denied tetherpress/site-info || status=$?
$WPENV run cli wp option update tetherpress_disabled_abilities '[]' --format=json >/dev/null

echo "--- gate: AI access paused must refuse every path"
$WPENV run cli wp option update tetherpress_enabled 0 >/dev/null
node bin/smoke.mjs --denied tetherpress/site-info || status=$?
$WPENV run cli wp option update tetherpress_enabled 1 >/dev/null
exit $status
