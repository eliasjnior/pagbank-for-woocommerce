#!/usr/bin/env bash
# Installs exact versions of WordPress and of plugins from WordPress.org, pre-releases included, on a new site.
# initial-setup.sh runs it when PAGBANK_VERSIONS is set, and keeps the plugins it finds installed.
#
#   PAGBANK_VERSIONS="wordpress@7.2 woocommerce@11.5.0-beta.1" pnpm run setup
set -euo pipefail

cd "$(dirname "$0")/.."

wp() {
	docker compose exec -T -u www-data wordpress wp "$@"
}

# WordPress updates itself in the background, a pre-release even to the nightly build
wp config set WP_AUTO_UPDATE_CORE false --raw

for pin in $PAGBANK_VERSIONS; do
	name=${pin%@*}
	version=${pin##*@}

	if [ "$name" = wordpress ]; then
		wp core update "https://wordpress.org/wordpress-$version.zip" --force
		installed=$(wp core version)
	else
		wp plugin install "$name" --version="$version" --force
		installed=$(wp plugin get "$name" --field=version)
	fi

	echo "$name: asked for $version, installed $installed"
done
