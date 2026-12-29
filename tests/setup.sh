#!/usr/bin/env bash
# Make a throwaway WordPress site for the tests.
# Usage: tests/setup.sh /path/to/new-site
#
# Needs PHP, WP-CLI, and a MySQL or MariaDB server. Settings, with defaults:
#   DB_NAME=bachs_donation_tests DB_USER=root DB_PASSWORD= DB_HOST=127.0.0.1 WP_VERSION=latest
set -euo pipefail
site="${1:?Give the path of the site to create}"
plugin="$(cd "$(dirname "$0")/.." && pwd)"
if [ -e "$site" ]; then
	echo "$site already exists. Choose a new path." >&2
	exit 1
fi

mkdir -p "$site"
site="$(cd "$site" && pwd)"
run() { php -d memory_limit=512M "$(command -v wp)" --path="$site" "$@"; }

run core download --version="${WP_VERSION:-latest}"
run config create --dbname="${DB_NAME:-bachs_donation_tests}" --dbuser="${DB_USER:-root}" --dbpass="${DB_PASSWORD:-}" --dbhost="${DB_HOST:-127.0.0.1}" --skip-check
run config set BACHS_DONATIONS_TEST_SITE true --raw
run config set DISABLE_WP_CRON true --raw
# This stops when the database exists, so a real one is never reused.
run db create
run core install --url=http://localhost --title=Tests --admin_user=admin --admin_password="$(openssl rand -hex 16)" --admin_email=admin@example.test --skip-email
run rewrite structure '/%postname%/'
ln -s "$plugin" "$site/wp-content/plugins/bachs-donations"
run plugin activate bachs-donations
echo "Ready. Run: tests/run.sh $site"
