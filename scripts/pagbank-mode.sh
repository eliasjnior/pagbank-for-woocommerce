#!/usr/bin/env bash
# Chooses which PagBank the development site talks to.
#
#   pagbank-mode.sh mock      every PagBank request goes to dev/pagbank-mock
#   pagbank-mode.sh sandbox   the real PagBank, in the environment each gateway is set to
#   pagbank-mode.sh status    print the current mode
set -euo pipefail

cd "$(dirname "$0")/.."

LOADER=wp-content/mu-plugins/pagbank-mock.php

if [ -f .env ]; then
	set -a
	. ./.env
	set +a
fi

in_wordpress() {
	docker compose exec -T -u www-data wordpress "$@"
}

mode() {
	if in_wordpress test -f "$LOADER"; then echo mock; else echo sandbox; fi
}

# Always runs while the loader is absent: the options are the mock's whenever the loader is there.
switch_options() {
	in_wordpress wp eval-file /repo/scripts/pagbank-mode.php "$1"
}

case "${1:-status}" in
	mock)
		docker compose up -d --wait pagbank-mock
		switch_options mock
		in_wordpress sh -c "mkdir -p wp-content/mu-plugins && printf '%s\n' '<?php' 'require \"/repo/dev/mu-plugins/pagbank-mock.php\";' > $LOADER"
		echo "PagBank: mock. Dashboard: http://localhost:${PAGBANK_MOCK_PORT:-8082}"
		;;
	sandbox)
		in_wordpress rm -f "$LOADER"
		switch_options sandbox
		echo "PagBank: real API."
		;;
	status)
		mode
		;;
	*)
		echo "Usage: $0 <mock|sandbox|status>" >&2
		exit 1
		;;
esac
