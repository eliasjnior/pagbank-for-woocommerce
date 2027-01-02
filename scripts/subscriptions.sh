#!/usr/bin/env bash
# Turns WooCommerce Subscriptions on or off in the dev site. It comes from private-plugins/ (README
# "Subscriptions").
#
#   subscriptions.sh on   activate it and seed the subscription products
#   subscriptions.sh off  deactivate it
set -euo pipefail

cd "$(dirname "$0")/.."

PLUGIN=woocommerce-subscriptions

wp() {
	docker compose exec -T -u www-data wordpress wp "$@"
}

case "${1:-}" in
	on)
		if ! wp plugin is-installed "$PLUGIN"; then
			echo "$PLUGIN is not installed: put it in private-plugins/ and run scripts/private-plugins.sh." >&2
			exit 1
		fi
		wp plugin activate "$PLUGIN"
		wp eval-file /repo/scripts/seed-subscriptions.php
		;;
	off)
		if wp plugin is-active "$PLUGIN"; then
			wp plugin deactivate "$PLUGIN"
		fi
		;;
	*)
		echo "Usage: $0 <on|off>" >&2
		exit 1
		;;
esac
