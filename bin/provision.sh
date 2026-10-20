#!/usr/bin/env sh
#
# Fully provisions the test environment:
#   1. host prep (.env + persistence dirs)   -> via bin/setup-env.sh
#   2. PHP dependencies                      -> via the `composer` service
#   3. start the stack
#   4. install WordPress (English (UK); Nederlands available) if needed
#   5. install WooCommerce + the Storefront theme (idempotent)
#   6. optionally set up a WooCommerce test shop -> via bin/setup-test-shop.sh
#
# Usage:
#    - `sudo bin/provision.sh`     # if your user cannot use the Docker socket
#    - `bin/provision.sh`          # if your user is in the `docker` group
#
# Under sudo it uses SUDO_USER for .env/ownership (see bin/setup-env.sh).
#
set -eu

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"
cd "$(dirname -- "$SCRIPT_DIR")"

# Host prep (writes .env, creates + owns the persistence dirs).
sh bin/setup-env.sh

# Pick a Docker Compose invocation that works for the current user.
# Rootless Docker needs no sudo even though `sudo docker info` may also work there.
if docker info >/dev/null 2>&1; then
	dc() { docker compose "$@"; }
else
	dc() { sudo docker compose "$@"; }
fi

# Compose reads .env from the project directory; provision.sh runs from there.
# shellcheck disable=SC1091
. ./.env

# Site details for `wp core install` (override via the environment).
WP_PORT="${WP_PORT:-80}"
if [ "$WP_PORT" = "80" ]; then
	SITE_URL="${SITE_URL:-http://localhost}"
else
	SITE_URL="${SITE_URL:-http://localhost:$WP_PORT}"
fi
SITE_TITLE="${SITE_TITLE:-Postcode.eu Test Shop}"
ADMIN_USER="${ADMIN_USER:-admin}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-password}"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.com}"

echo "Installing PHP dependencies..."
dc run --rm composer install

echo "Starting the stack..."
if ! dc up -d --wait --wait-timeout 180; then
	echo "The stack did not become ready. Recent database log:" >&2
	dc logs --tail=80 db >&2 || :
	exit 1
fi

echo "Installing WordPress (if needed)..."
dc run --rm \
	-e SITE_URL="$SITE_URL" \
	-e SITE_TITLE="$SITE_TITLE" \
	-e ADMIN_USER="$ADMIN_USER" \
	-e ADMIN_PASSWORD="$ADMIN_PASSWORD" \
	-e ADMIN_EMAIL="$ADMIN_EMAIL" \
	tests sh -c '
		set -eu
		tries=30
		while [ ! -f /var/www/html/wp-load.php ]; do
			tries=$((tries - 1))
			if [ "$tries" -le 0 ]; then
				echo "wp-load.php did not appear within 30s; is the wordpress container running?" >&2
				exit 1
			fi
			sleep 1
		done
		tries=30
		until mysql -h "$WORDPRESS_DB_HOST" -u "$WORDPRESS_DB_USER" -p"$WORDPRESS_DB_PASSWORD" -e "SELECT 1" >/dev/null 2>&1; do
			tries=$((tries - 1))
			if [ "$tries" -le 0 ]; then
				echo "The database at $WORDPRESS_DB_HOST is unreachable after 30s." >&2
				exit 1
			fi
			sleep 1
		done
		wp core is-installed || wp core install \
			--url="$SITE_URL" --title="$SITE_TITLE" \
			--admin_user="$ADMIN_USER" --admin_password="$ADMIN_PASSWORD" \
			--admin_email="$ADMIN_EMAIL" --locale=en_GB --skip-email
		# Site language: English (UK); Nederlands installed so it can be switched to.
		wp language core install en_GB nl_NL || true
		wp option update WPLANG en_GB
	'

echo "Installing WooCommerce and the Storefront theme..."
dc run --rm tests sh -c '
	set -eu
	wp plugin is-installed woocommerce || wp plugin install woocommerce
	wp plugin activate woocommerce
	wp theme is-installed storefront || wp theme install storefront
	wp theme activate storefront
'

# Optional test-shop setup. Non-interactive runs skip the prompt unless SETUP_SHOP
# is set explicitly; the setup script itself is idempotent.
setup_shop=0
# Set SETUP_SHOP=1 or 0 to answer without prompting.
case "${SETUP_SHOP:-ask}" in
	1|yes|true)
		setup_shop=1
		;;
	0|no|false)
		setup_shop=0
		;;
	*)
		if [ -t 0 ]; then
			printf 'Set up a WooCommerce test shop now? [y/N] ' >&2
			answer=
			read -r answer || :
			case "$answer" in
				[yY]|[yY][eE][sS])
					setup_shop=1
					;;
			esac
		fi
		;;
esac

if [ "$setup_shop" = "1" ]; then
	echo "Setting up the WooCommerce test shop..."
	dc run --rm -i \
		-e ADMIN_USER="$ADMIN_USER" \
		-e ADMIN_PASSWORD="$ADMIN_PASSWORD" \
		tests bash bin/setup-test-shop.sh
fi

echo "Done. Site: $SITE_URL (admin: $ADMIN_USER / $ADMIN_PASSWORD)"
