#!/usr/bin/env bash
# Installs and configures the development site. Safe to run again: every step skips what is done.
set -euo pipefail

pnpm install --frozen-lockfile

# Reserve this worktree's ports before Docker uses them; the main checkout keeps the defaults
npx tsx scripts/worktree-env.ts
if [ -f .env ]; then
	set -a
	. ./.env
	set +a
fi
WP_URL=${WP_URL:-http://wordpress.localhost}

# The stack boots while the dependencies install and the assets build
# Docker would create a missing vendor/ as root, and Composer could not write to it
mkdir -p logs vendor
docker compose up -d --wait >logs/docker-up.log 2>&1 &
docker_up=$!
# CI tests the production zip, which already has both
if [ -z "${PAGBANK_PLUGIN_DIR:-}" ]; then
	./scripts/composer.sh install
	pnpm run build
fi
if ! wait "$docker_up"; then
	cat logs/docker-up.log
	exit 1
fi

wp() {
	docker compose exec -T -u www-data wordpress wp "$@"
}

if ! wp core is-installed 2>/dev/null; then
	wp core install --url="$WP_URL" --title="Loja Exemplo" --admin_user=wordpress --admin_password=wordpress --admin_email=you@example.com --skip-email
	# The post and the page WordPress creates are in English
	wp post delete 1 2 --force
fi

if [ -n "${PAGBANK_VERSIONS:-}" ]; then
	./scripts/pin-versions.sh
else
	# The image may ship an older WordPress than the latest WooCommerce requires
	wp core update
fi
wp core update-db

# Development mode: report everything, log it to logs/debug.log and load unminified scripts
wp config set WP_ENVIRONMENT_TYPE development
wp config set WP_DEBUG true --raw
wp config set WP_DEBUG_LOG /var/log/wordpress/debug.log
wp config set SCRIPT_DEBUG true --raw

wp rewrite structure '/%postname%/'

# The store is in Portuguese, like its customers; the end-to-end tests switch it to English while they run
locale=pt_BR
wp language core install "$locale" --activate

# Its language pack comes before the activation, which creates the pages of the store
wp plugin is-installed woocommerce || wp plugin install woocommerce
wp language plugin install woocommerce "$locale"
# Outside English, WooCommerce raises a notice while it is activated, and WP-CLI fails when it is shown
wp config set WP_DEBUG_DISPLAY false --raw
wp plugin activate woocommerce
wp config set WP_DEBUG_DISPLAY true --raw
# The redirect to WooCommerce's setup wizard would silently end the next `wp plugin` command
wp transient delete _wc_activation_redirect

wp plugin activate pagbank-for-woocommerce

# Third-party Brazilian checkout fields, installed but inactive so the plugin's own fields are the
# ones under test (`pnpm checkout-fields <linknacional|brazilian-market>` activates one)
./scripts/checkout-fields.sh install
wp plugin delete akismet hello 2>/dev/null || true

wp theme install storefront --activate
wp language theme install storefront "$locale"
# Kept inactive to test the classic checkout: both narrow the payment column and restyle its inputs
extra_themes="astra oceanwp"
for theme in $extra_themes; do
	if ! wp theme is-installed "$theme"; then
		wp theme install "$theme"
	fi
done
unused_themes=()
for theme in $(wp theme list --status=inactive --field=name); do
	if [[ " $extra_themes " != *" $theme "* ]]; then
		unused_themes+=("$theme")
	fi
done
if [ ${#unused_themes[@]} -gt 0 ]; then
	wp theme delete "${unused_themes[@]}"
fi

# WooCommerce's own sample catalogue: simple, variable, grouped and downloadable products with images
if [ "$(wp post list --post_type=product --format=count)" = 0 ]; then
	wp plugin install wordpress-importer --activate
	wp import wp-content/plugins/woocommerce/sample-data/sample_products.xml --authors=skip --skip=image_resize --quiet
	wp plugin uninstall wordpress-importer --deactivate
fi

# Settings, pages and PagBank gateways
wp eval-file /repo/scripts/store-settings.php

# The widgets of a new WordPress land in Storefront's sidebar, which every other page would show
wp widget reset sidebar-1

# The real connection below must not land on the mock's options
pagbank_mode=${PAGBANK_MODE:-$(./scripts/pagbank-mode.sh status)}
./scripts/pagbank-mode.sh sandbox

# The PagBank connection saved with `pnpm pagbank:save-credentials` spares a new OAuth per worktree
main_env="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")/.env"
for environment in sandbox production; do
	key="PAGBANK_CONNECT_DATA_$(echo "$environment" | tr '[:lower:]' '[:upper:]')"
	line=$(grep -E "^$key=" "$main_env" 2>/dev/null || true)
	if [ -n "$line" ]; then
		value=${line#*=}
		value=${value#\'}
		value=${value%\'}
		wp option update "woocommerce_pagbank_connect_data_$environment" "$value" --format=json
	elif [ "$environment" = sandbox ] && ! wp option get woocommerce_pagbank_connect_data_sandbox >/dev/null 2>&1; then
		echo "No sandbox PagBank connection in $main_env, so the site uses the mocked API. To use the real one, connect the plugin once and run pnpm pagbank:save-credentials."
		pagbank_mode=mock
	fi
done

# One order per payment outcome, 3DS included; each is created once
wp eval-file /repo/scripts/seed-orders.php

# Paid plugins, such as WooCommerce Subscriptions, installed but inactive
./scripts/private-plugins.sh

# Dokan and WCFM with the marketplace test data, both left inactive (`pnpm marketplace <dokan|wcfm>`)
./scripts/marketplace.sh install

# Company customer, coupon, free shipping and products with test prices
wp eval-file /repo/scripts/seed-store.php

# Subscription products, left inactive too (`pnpm subscriptions <on|off>`)
if wp plugin is-installed woocommerce-subscriptions; then
	./scripts/subscriptions.sh on
	./scripts/subscriptions.sh off
fi

# This plugin is left out: WordPress prefers a pack over the translation in languages/, the one under test
for plugin in $(wp plugin list --field=name --status=active,inactive); do
	if [ "$plugin" != pagbank-for-woocommerce ]; then
		wp language plugin install "$plugin" "$locale"
	fi
done

./scripts/pagbank-mode.sh "$pagbank_mode"

echo "Setup complete: $WP_URL (wordpress / wordpress)"

if [ "${PAGBANK_WEBHOOK_TUNNEL:-1}" != 0 ]; then
	for _ in $(seq 30); do
		if webhook_url=$(./scripts/tunnel-url.sh 2>/dev/null); then
			echo "PagBank webhooks: $webhook_url"
			exit 0
		fi
		sleep 1
	done
	echo "The webhook tunnel is not up yet; check it later with pnpm tunnel:url."
fi
