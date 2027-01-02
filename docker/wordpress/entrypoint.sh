#!/bin/sh
set -e

# A certificate in certs/ replaces the self-signed one baked into the image.
if ls /etc/ssl/custom-certs/*.crt >/dev/null 2>&1; then
	cp /etc/ssl/custom-certs/*.crt /etc/ssl/certs/server.crt
	cp /etc/ssl/custom-certs/*.key /etc/ssl/private/server.key
	chmod 600 /etc/ssl/private/server.key
fi

# www-data takes the IDs of the host user who owns the checkout, so whatever WordPress writes to
# wp/, logs/ and the WP-CLI cache stays writable and deletable from the host.
plugin=/var/www/html/wp-content/plugins/pagbank-for-woocommerce
# webhook-url has no checkout, only wp/, which the wordpress container has handed over by then.
if [ -n "$(ls -A "$plugin" 2>/dev/null)" ]; then
	owner=$(stat -c '%u:%g' "$plugin")
else
	owner=$(stat -c '%u:%g' /var/www/html)
fi
uid=${owner%:*}
gid=${owner#*:}

if [ "$(id -u)" = 0 ] && [ "$uid" != 0 ]; then
	# Editing the files directly, since usermod would chown everything under /var/www, checkout included.
	sed -i "s/^www-data:x:[0-9]*:[0-9]*:/www-data:x:$uid:$gid:/" /etc/passwd
	sed -i "s/^www-data:x:[0-9]*:/www-data:x:$gid:/" /etc/group

	# Hands over what the image's www-data (33) or Docker (root) created before this mapping existed.
	chown www-data:www-data /var/www
	for dir in /var/www/html /var/log/wordpress /var/www/.wp-cli; do
		if [ -d "$dir" ]; then
			find "$dir" -path "$plugin" -prune -o \( -user 33 -o -user 0 \) -exec chown -h www-data:www-data {} +
		fi
	done
	if [ -d "$plugin" ] && [ -z "$(ls -A "$plugin")" ]; then
		chown www-data:www-data "$plugin"
	fi
fi

case "$1" in
apache2*) exec docker-entrypoint.sh "$@" ;;
esac

if [ "$(id -u)" = 0 ]; then
	export HOME=/var/www
	exec setpriv --reuid=www-data --regid=www-data --init-groups "$@"
fi

exec "$@"
