#!/usr/bin/env bash
# Runs the e2e tests against the production zip instead of the working copy: what a store receives.
#
#   e2e-package.sh [zip] [playwright arguments...]
set -euo pipefail

cd "$(dirname "$0")/.."

zip=$(ls -t build/pagbank-for-woocommerce-*.zip 2>/dev/null | head -n 1 || true)
if [[ ${1:-} == *.zip ]]; then
	zip=$1
	shift
fi
if [ ! -f "$zip" ]; then
	echo "No zip in build/: run pnpm export first." >&2
	exit 1
fi

package=build/e2e-package
restore() {
	unset PAGBANK_PLUGIN_DIR
	docker compose --progress quiet up -d --wait --no-build --no-deps wordpress
}

rm -rf "$package"
unzip -q "$zip" -d "$package"
trap restore EXIT

echo "Testing $zip"
PAGBANK_PLUGIN_DIR=./$package/pagbank-for-woocommerce docker compose --progress quiet up -d --wait --no-build --no-deps wordpress
npx playwright test "$@"
