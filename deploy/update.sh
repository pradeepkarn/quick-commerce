#!/usr/bin/env bash
# Pull the latest main and apply it. Usage, from the repo root on the server:
#   sudo bash deploy/update.sh
set -euo pipefail
APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BACKEND="$APP_DIR/backend"
OWNER="$(stat -c %U "$APP_DIR")"
as_web() { sudo -u www-data php "$BACKEND/artisan" "$@"; }

[ "$(id -u)" -eq 0 ] || { echo "Run this with sudo."; exit 1; }

sudo -u "$OWNER" git -C "$APP_DIR" pull --ff-only
cd "$BACKEND"
sudo -u "$OWNER" composer install --no-dev --optimize-autoloader --no-interaction --no-progress -q
chown -R www-data:www-data storage bootstrap/cache
as_web migrate --force
as_web permissions:sync
as_web optimize:clear >/dev/null
as_web optimize
as_web queue:restart
systemctl reload php8.3-fpm
echo "Updated to $(git -C "$APP_DIR" log --oneline -1)"
