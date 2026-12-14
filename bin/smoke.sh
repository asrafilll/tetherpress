#!/usr/bin/env bash
# Runs the end-to-end smoke tests against the local wp-env site.
# The site address comes from TP_URL, else WP_ENV_PORT, else the port in
# .wp-env.override.json, else 8888. Every wp-env call uses that port.
set -euo pipefail
cd "$(dirname "$0")/.."

override_port=$(node -e "try{const p=require('./.wp-env.override.json').port;if(p)console.log(p)}catch{}")
export TP_URL=${TP_URL:-http://localhost:${WP_ENV_PORT:-${override_port:-8888}}}
TP_PORT=$(node -e "const u=new URL(process.argv[1]);console.log(u.port||(u.protocol==='https:'?443:80))" "$TP_URL")

WPENV="env WP_ENV_PORT=$TP_PORT npx -y @wordpress/env@10"
export TP_WP="$WPENV run cli wp"

# Pretty permalinks with a real .htaccess so /wp-json/ routes resolve.
$WPENV run cli wp rewrite structure '/%postname%/' --hard >/dev/null 2>&1

# Fresh application password for the admin user.
PASS=$($WPENV run cli wp user application-password create admin "smoke-$(date +%s)" --porcelain 2>/dev/null | tail -1 | tr -d '\r')
export TP_URL TP_USER=admin TP_PASS="$PASS"

$WPENV run cli wp option update tetherpress_disabled_abilities '[]' --format=json >/dev/null
# A classic menu and a comment, so the menu and comment groups have something to work on.
$WPENV run cli wp menu create "Smoke menu" >/dev/null 2>&1 || true
$WPENV run cli wp comment create --comment_post_ID=1 --comment_content="Smoke comment" --comment_approved=1 >/dev/null 2>&1 || true
status=0
node bin/smoke.mjs || status=$?

echo "--- gate: disabled ability must be refused on every path"
$WPENV run cli wp option update tetherpress_disabled_abilities '["tetherpress/site-info"]' --format=json >/dev/null
node bin/smoke.mjs --denied tetherpress/site-info || status=$?
$WPENV run cli wp option update tetherpress_disabled_abilities '[]' --format=json >/dev/null

echo "--- gate: AI access paused must refuse every path"
$WPENV run cli wp option update tetherpress_enabled 0 >/dev/null
node bin/smoke.mjs --denied tetherpress/site-info || status=$?
$WPENV run cli wp option update tetherpress_enabled 1 >/dev/null

echo "--- oauth: sign-in flow, tokens, revocation, consent states"
node bin/oauth-smoke.mjs || status=$?
exit $status
