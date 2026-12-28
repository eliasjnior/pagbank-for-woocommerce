#!/bin/bash
# Regenerates the template, merges it into the bundled pt_BR catalog, compiles it and checks it.
# Runs as the host user so the bind-mounted files stay writable.
set -euo pipefail

dir=wp-content/plugins/pagbank-for-woocommerce/languages
po=languages/pagbank-for-woocommerce-pt_BR.po

./scripts/make-pot.sh

previous=$(mktemp)
trap 'rm -f "$previous"' EXIT
cp "$po" "$previous"

docker compose run --rm --no-deps -u "$(id -u):$(id -g)" -e HOME=/tmp wordpress \
	wp i18n update-po "$dir/pagbank-for-woocommerce.pot" "$dir/pagbank-for-woocommerce-pt_BR.po"

# update-po stamps both dates on every run; keep the old ones when nothing else changed.
volatile='^"(PO-Revision-Date|POT-Creation-Date): '
if diff -q <(grep -vE "$volatile" "$previous") <(grep -vE "$volatile" "$po") >/dev/null; then
	cp "$previous" "$po"
fi

pnpm exec tsx scripts/compile-translations.ts
pnpm exec tsx scripts/check-translations.ts
