#!/bin/sh
set -e

# Ensure the data directory is writable by www-data regardless of host ownership.
# This runs as root (before Apache drops to www-data), so it works even when
# the bind-mounted directory is owned by a different host user.
chown -R www-data:www-data /var/www/html/data

exec "$@"
