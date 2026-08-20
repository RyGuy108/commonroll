#!/usr/bin/env sh
set -eu

mkdir -p /var/lib/iskcon
chown -R www-data:www-data /var/lib/iskcon
chmod 0750 /var/lib/iskcon

exec docker-php-entrypoint "$@"
