#!/bin/bash
set -euo pipefail
# Runs as the host user so the template, a bind-mounted file the host owns, stays writable.
docker compose run --rm --no-deps -u "$(id -u):$(id -g)" -e HOME=/tmp wordpress wp i18n make-pot wp-content/plugins/pagbank-for-woocommerce wp-content/plugins/pagbank-for-woocommerce/languages/pagbank-for-woocommerce.pot --exclude="vendor,wp" --slug="pagbank-for-woocommerce" --domain="pagbank-for-woocommerce"
pnpm exec tsx scripts/strip-pot-lines.ts
