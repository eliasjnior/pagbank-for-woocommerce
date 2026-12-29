#!/bin/bash
set -euo pipefail
docker compose run --rm --no-deps wordpress wp i18n make-pot wp-content/plugins/pagbank-for-woocommerce wp-content/plugins/pagbank-for-woocommerce/languages/pagbank-for-woocommerce.pot --exclude="vendor,wp,build,private-plugins" --slug="pagbank-for-woocommerce" --domain="pagbank-for-woocommerce"
pnpm exec tsx scripts/strip-pot-lines.ts
