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

# Plugin packs: install the supported plugins in the dev site (same versions as the
# tests environment in .wp-env.json), test over MCP, then uninstall them. Set TP_SKIP_PACKS=1 to skip.
# A plugin that cannot be installed (offline) is skipped by packs-smoke.mjs.
if [ "${TP_SKIP_PACKS:-}" != "1" ]; then
	echo "--- packs: abilities for third-party plugins over MCP"
	# Seven plugins at once need more than the default 128 MB (only while they are installed;
	# wp-env copies this wp-config into the PHPUnit config on start, so it is removed again below).
	$WPENV run cli -- wp config set WP_MEMORY_LIMIT 512M >/dev/null 2>&1 || true
	$WPENV run cli -- wp config set WP_MAX_MEMORY_LIMIT 512M >/dev/null 2>&1 || true
	PACK_PLUGINS="wordpress-seo@28.7 seo-by-rank-math slim-seo polylang woocommerce@11.0.2 advanced-custom-fields kadence-blocks"
	active=()
	for spec in $PACK_PLUGINS; do
		slug=${spec%@*}
		version=$([ "$spec" != "$slug" ] && echo "--version=${spec#*@}" || true)
		if $WPENV run cli -- wp plugin install "$slug" $version --activate >/dev/null 2>&1 \
			|| $WPENV run cli -- wp plugin activate "$slug" >/dev/null 2>&1; then
			active+=("$slug")
		else
			echo "SKIP  could not install $slug"
		fi
	done
	export TP_PACKS_FIXTURES
	TP_PACKS_FIXTURES=$($WPENV run cli -- wp eval-file "wp-content/plugins/$(basename "$PWD")/bin/packs-smoke-setup.php" 2>/dev/null | grep '^{' | tail -1 || true)
	node bin/packs-smoke.mjs || status=$?

	echo "--- packs: a pack an administrator turned off is gone on every path"
	$WPENV run cli wp option update tetherpress_packs_disabled '["kadence"]' --format=json >/dev/null
	node bin/packs-smoke.mjs --off kadence || status=$?
	$WPENV run cli wp option update tetherpress_packs_disabled '[]' --format=json >/dev/null

	# Remove them again: the checks above run on bare WordPress, and wp-env copies the
	# dev site's files when it rebuilds the tests site.
	if [ ${#active[@]} -gt 0 ]; then
		$WPENV run cli -- wp plugin uninstall --deactivate "${active[@]}" >/dev/null 2>&1 || true
	fi
	$WPENV run cli -- wp config delete WP_MEMORY_LIMIT >/dev/null 2>&1 || true
	$WPENV run cli -- wp config delete WP_MAX_MEMORY_LIMIT >/dev/null 2>&1 || true
fi
exit $status
