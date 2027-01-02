#!/usr/bin/env bash
# Switches the dev site between marketplaces and seeds the test vendors, customer and products.
#
#   marketplace.sh dokan    activate Dokan (and only Dokan), then seed
#   marketplace.sh wcfm     activate WCFM (and only WCFM), then seed
#   marketplace.sh off      deactivate both, and WooCommerce Subscriptions, which they activate when installed
#   marketplace.sh install  install both, seed each, leave both inactive (used by initial-setup.sh)
#
# PAGBANK_VENDOR1_ACCOUNT_ID / PAGBANK_VENDOR2_ACCOUNT_ID override the placeholder account ids. --sandbox after
# the marketplace takes them from the main checkout's .env, which every worktree shares.
set -euo pipefail

cd "$(dirname "$0")/.."

if [ "${2:-}" = --sandbox ]; then
	main_env="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")/.env"

	for key in PAGBANK_VENDOR1_ACCOUNT_ID PAGBANK_VENDOR2_ACCOUNT_ID; do
		if [ -z "${!key:-}" ]; then
			value=$(sed -n "s/^$key=//p" "$main_env" 2>/dev/null | tail -n 1 | tr -d "'\"")

			if [ -z "$value" ]; then
				echo "No $key in $main_env." >&2
				exit 1
			fi

			export "$key=$value"
		fi
	done
elif [ -n "${2:-}" ]; then
	echo "Unknown option: $2" >&2
	exit 1
fi

DOKAN_PLUGINS=(dokan-lite)
# Order matters: the marketplace add-on needs the frontend manager loaded first.
WCFM_PLUGINS=(wc-frontend-manager wc-multivendor-marketplace)
SUBSCRIPTIONS_PLUGIN=woocommerce-subscriptions
SEED=/repo/scripts/marketplace/seed.php

wp() {
	docker compose exec -T -u www-data \
		-e "PAGBANK_VENDOR1_ACCOUNT_ID=${PAGBANK_VENDOR1_ACCOUNT_ID:-}" \
		-e "PAGBANK_VENDOR2_ACCOUNT_ID=${PAGBANK_VENDOR2_ACCOUNT_ID:-}" \
		wordpress wp "$@"
}

install_plugins() {
	local plugin
	for plugin in "$@"; do
		wp plugin is-installed "$plugin" || wp plugin install "$plugin"
	done
}

# Callers list add-ons after the plugin they extend, so walk the list backwards.
deactivate_plugins() {
	local i
	for ((i = $#; i > 0; i--)); do
		local plugin=${!i}
		if wp plugin is-active "$plugin"; then
			wp plugin deactivate "$plugin"
		fi
	done
}

activate() {
	local marketplace=$1
	shift

	install_plugins "$@"
	# All at once: a marketplace leaves a redirect behind that silently ends the next `wp plugin` command
	if [ -d "wp/wp-content/plugins/$SUBSCRIPTIONS_PLUGIN" ]; then
		wp plugin activate "$SUBSCRIPTIONS_PLUGIN" "$@"
	else
		wp plugin activate "$@"
	fi

	wp eval-file "$SEED" "$marketplace"
}

case "${1:-}" in
	dokan)
		deactivate_plugins "${WCFM_PLUGINS[@]}"
		activate dokan "${DOKAN_PLUGINS[@]}"
		;;
	wcfm)
		deactivate_plugins "${DOKAN_PLUGINS[@]}"
		activate wcfm "${WCFM_PLUGINS[@]}"
		;;
	off)
		deactivate_plugins "$SUBSCRIPTIONS_PLUGIN" "${DOKAN_PLUGINS[@]}" "${WCFM_PLUGINS[@]}"
		;;
	install)
		"$0" dokan
		"$0" wcfm
		"$0" off
		;;
	*)
		echo "Usage: $0 <dokan|wcfm|off|install> [--sandbox]" >&2
		exit 1
		;;
esac
