#!/usr/bin/env bash
# Installs the plugins that cannot be downloaded or committed here, such as WooCommerce Subscriptions,
# in the dev site. Each one is a zip or a folder of private-plugins/, which git ignores. A worktree
# without its own private-plugins/ uses the main checkout's.
set -euo pipefail

cd "$(dirname "$0")/.."

source_dir=private-plugins
if [ ! -d "$source_dir" ]; then
	source_dir="$(dirname "$(git rev-parse --path-format=absolute --git-common-dir)")/private-plugins"
fi

unpacked=$(mktemp -d)
trap 'rm -rf "$unpacked"' EXIT

# Replaces the installed copy, so updating the source and running this again updates the site
install_folder() {
	local name target
	name=$(basename "$1")
	target=wp/wp-content/plugins/$name

	rm -rf "$target"
	mkdir -p "$target"
	tar -C "$1" --exclude=./.git --exclude=./.github -cf - . | tar -C "$target" -xf -
	echo "Installed $name from $source_dir"
}

shopt -s nullglob
for plugin in "$source_dir"/*/; do
	install_folder "$plugin"
done

# After the folders, so a zip wins over a folder of the same plugin
for zip in "$source_dir"/*.zip; do
	unzip -q "$zip" -d "$unpacked/$(basename "$zip" .zip)"
	for plugin in "$unpacked/$(basename "$zip" .zip)"/*/; do
		[ "$(basename "$plugin")" = __MACOSX ] || install_folder "$plugin"
	done
done
