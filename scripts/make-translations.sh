#!/bin/bash
# Merges the template into the bundled pt_BR catalog, then compiles the .mo and the script JSON files.
# Runs as the host user so the bind-mounted files stay writable.
set -euo pipefail

dir=wp-content/plugins/pagbank-for-woocommerce/languages
po=languages/pagbank-for-woocommerce-pt_BR.po

wp() {
	docker compose run --rm --no-deps -u "$(id -u):$(id -g)" -e HOME=/tmp wordpress wp "$@"
}

previous=$(mktemp)
trap 'rm -f "$previous"' EXIT
cp "$po" "$previous"

wp i18n update-po "$dir/pagbank-for-woocommerce.pot" "$dir/pagbank-for-woocommerce-pt_BR.po"

# update-po stamps a new PO-Revision-Date on every run; keep the old one when nothing else changed.
if diff -q <(grep -v '^"PO-Revision-Date: ' "$previous") <(grep -v '^"PO-Revision-Date: ' "$po") >/dev/null; then
	cp "$previous" "$po"
fi

wp i18n make-mo "$dir/pagbank-for-woocommerce-pt_BR.po"
rm -f languages/pagbank-for-woocommerce-pt_BR-*.json
wp i18n make-json "$dir/pagbank-for-woocommerce-pt_BR.po"

pnpm exec tsx scripts/check-translations.ts
