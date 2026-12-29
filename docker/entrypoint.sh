#!/bin/sh
set -eu

PORT="${PORT:-80}"

# Bind Apache to Render's assigned $PORT.
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/*.conf

# Ensure private QC document directory exists on the persistent disk (outside web root).
STORAGE_DIR="${PRIVATE_STORAGE_PATH:-/var/data/pcb_management_private}"
mkdir -p "${STORAGE_DIR}"
chown -R www-data:www-data "${STORAGE_DIR}" 2>/dev/null || true
chmod 700 "${STORAGE_DIR}" 2>/dev/null || true

exec "$@"
