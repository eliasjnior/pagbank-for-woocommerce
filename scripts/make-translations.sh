#!/bin/bash
# Regenerates the template, merges it into the bundled pt_BR catalog, compiles it and checks it.
set -euo pipefail

dir=wp-content/plugins/pagbank-for-woocommerce/languages
po=languages/pagbank-for-woocommerce-pt_BR.po

./scripts/make-pot.sh

docker compose run --rm --no-deps wordpress wp i18n update-po "$dir/pagbank-for-woocommerce.pot" "$dir/pagbank-for-woocommerce-pt_BR.po"

# update-po stamps both dates on every run and branches conflict on them; WordPress only reads them in WP_LANG_DIR.
sed -i.bak -E '/^"(PO-Revision-Date|POT-Creation-Date): /d' "$po"
rm "$po.bak"

pnpm exec tsx scripts/compile-translations.ts
pnpm exec tsx scripts/check-translations.ts
