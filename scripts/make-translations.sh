#!/bin/bash
# Merges the template into the bundled pt_BR catalog, then compiles the .mo and the script JSON files.
# Runs as the host user so the bind-mounted files stay writable.
set -euo pipefail

dir=wp-content/plugins/pagbank-for-woocommerce/languages
po="$dir/pagbank-for-woocommerce-pt_BR.po"

docker compose run --rm --no-deps -u "$(id -u):$(id -g)" -e HOME=/tmp wordpress bash -c "
	set -e
	wp i18n update-po $dir/pagbank-for-woocommerce.pot $po
	wp i18n make-mo $po
	rm -f $dir/pagbank-for-woocommerce-pt_BR-*.json
	wp i18n make-json $po --no-purge
"

pnpm exec tsx scripts/check-translations.ts
