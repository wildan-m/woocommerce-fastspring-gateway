#!/usr/bin/env bash
# Starts a throwaway WordPress Playground site with WooCommerce and this plugin,
# seeded as the fictional Kernfield Type Foundry store.
#
#   ./playground/start.sh                       serves http://127.0.0.1:9420
#   PORT=9500 ./playground/start.sh             another port
#   PHP_VERSION=8.1 ./playground/start.sh       another PHP version (default 8.3)
#   HPOS=no ./playground/start.sh               posts order storage (default HPOS)
#
# Needs Node.js 24.18+ (WordPress Playground CLI), Composer, git and an internet
# connection (WordPress and WooCommerce are downloaded on start). The site lives in
# memory: stopping the server discards it, and the next start seeds a fresh one.
#
# The plugin is mounted from a copy of the last commit, so commit before starting.
# FSG_ADMIN_PASSWORD and FSG_WEBHOOK_SECRET choose the seeded password and webhook
# secret; without them random ones are generated and printed.
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
port="${PORT:-9420}"
php_version="${PHP_VERSION:-8.3}"
work="${FSG_WORKDIR:-$repo/.playground}"
plugin="$work/plugin"
seed="$work/seed"

if ! node -e 'const [a, b] = process.versions.node.split(".").map(Number); process.exit(a > 24 || (a === 24 && b >= 18) ? 0 : 1)'; then
	echo "WordPress Playground CLI needs Node.js 24.18 or newer; this is $(node --version)." >&2
	exit 1
fi

rm -rf "$plugin" "$seed"
mkdir -p "$plugin" "$seed/fixtures"

# Mount a copy of the committed plugin with production autoloading only, so PHPUnit
# and the other dev tools never load inside WordPress.
git -C "$repo" archive HEAD | tar -x -C "$plugin"
composer install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir="$plugin"

cp -R "$repo/playground/." "$seed/"
cp "$repo"/tests/fixtures/*.json "$seed/fixtures/"
random() { php -r 'echo bin2hex(random_bytes((int) $argv[1]));' "$1"; }
password="${FSG_ADMIN_PASSWORD:-$(random 9)}"
secret="${FSG_WEBHOOK_SECRET:-$(random 16)}"
printf '%s' "$password" >"$seed/admin-password"
printf '%s' "$secret" >"$seed/webhook-secret"
printf '%s' "${HPOS:-yes}" >"$seed/hpos"

echo "Seeding Kernfield Type Foundry on http://127.0.0.1:$port with PHP $php_version, HPOS ${HPOS:-yes} (first start takes a few minutes)."
echo "Sign in at http://127.0.0.1:$port/wp-login.php as admin or customer1 with password: $password"
echo "Webhook HMAC secret: $secret"
echo "When the server is ready, run: php playground/check.php"

exec npx -y @wp-playground/cli@latest server \
	--php="$php_version" \
	--port="$port" \
	--mount="$plugin:/wordpress/wp-content/plugins/woocommerce-fastspring-gateway" \
	--mount="$seed:/seed" \
	--blueprint="$seed/blueprint.json"
