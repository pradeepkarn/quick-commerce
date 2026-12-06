#!/usr/bin/env bash
# One-time setup of WaahShop on the Ubuntu 24.04 Lightsail server, next to the sites already there.
# Needs Nginx, PHP 8.3-FPM, MariaDB, Supervisor, Composer and certbot (all already installed).
#
# Usage, from the repo root on the server:
#   sudo bash deploy/server-setup.sh app.waahshop.com
#
# Safe to run again: it never overwrites an existing .env or database password.
set -euo pipefail

DOMAIN="${1:?Pass the domain, e.g. app.waahshop.com}"
APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BACKEND="$APP_DIR/backend"
OWNER="$(stat -c %U "$APP_DIR")"
NAME=waahshop
DB_NAME=waahshop
DB_USER=waahshop
FPM_SOCK=/run/php/php8.3-fpm.sock

[ "$(id -u)" -eq 0 ] || { echo "Run this with sudo."; exit 1; }
[ "$OWNER" != root ] || { echo "Clone the repo as your normal user (e.g. ubuntu), not root."; exit 1; }

step() { echo; echo "== $*"; }
as_web() { sudo -u www-data php "$BACKEND/artisan" "$@"; }

step "PHP extensions"
apt-get install -y -q php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip \
  php8.3-bcmath php8.3-intl php8.3-gd unzip >/dev/null
echo "ok"

step "Database and .env"
cd "$BACKEND"
if [ ! -f .env ]; then
  DB_PASS="$(openssl rand -hex 20)"
  mysql -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
            ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
            GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
            FLUSH PRIVILEGES;"
  cp .env.example .env
  set_env() {
    if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >> .env; fi
  }
  set_env APP_NAME WaahShop
  set_env APP_ENV production
  set_env APP_KEY "base64:$(openssl rand -base64 32)"
  set_env APP_DEBUG false
  set_env APP_URL "https://$DOMAIN"
  set_env SEO_INDEXING false
  set_env LOG_LEVEL warning
  set_env DB_CONNECTION mysql
  set_env DB_HOST 127.0.0.1
  set_env DB_PORT 3306
  set_env DB_DATABASE "$DB_NAME"
  set_env DB_USERNAME "$DB_USER"
  set_env DB_PASSWORD "$DB_PASS"
  set_env SESSION_SECURE_COOKIE true
  echo "Created .env with a new database password (not shown)."
else
  echo ".env already exists, left as it is."
fi
chown "$OWNER":www-data .env
chmod 640 .env

step "Composer packages"
chown -R "$OWNER":www-data "$APP_DIR"
sudo -u "$OWNER" composer install --no-dev --optimize-autoloader --no-interaction --no-progress -q
echo "ok"

step "Folder permissions"
usermod -aG www-data "$OWNER"
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 2775 {} +
find storage bootstrap/cache -type f -exec chmod 664 {} +
ln -sfn ../storage/app/public public/storage
echo "ok"

step "Migrations, starter data, caches"
as_web migrate --force
as_web db:seed --force
as_web permissions:sync
as_web optimize

step "Nginx site"
cat > /etc/nginx/sites-available/$NAME <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;
    root $BACKEND/public;
    index index.php;
    charset utf-8;
    client_max_body_size 20M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ ^/index\.php(/|\$) {
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_split_path_info ^(.+\.php)(/.*)\$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
NGINX
ln -sfn /etc/nginx/sites-available/$NAME /etc/nginx/sites-enabled/$NAME
nginx -t
systemctl reload nginx
echo "ok"

step "Queue worker (Supervisor)"
cat > /etc/supervisor/conf.d/$NAME-worker.conf <<SUP
[program:$NAME-worker]
command=/usr/bin/php $BACKEND/artisan queue:work --sleep=3 --tries=3 --max-time=3600 --memory=128
user=www-data
numprocs=1
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=120
redirect_stderr=true
stdout_logfile=$BACKEND/storage/logs/worker.log
SUP
supervisorctl reread >/dev/null
supervisorctl update
supervisorctl status $NAME-worker || true

step "Scheduler (cron)"
echo "* * * * * www-data cd $BACKEND && /usr/bin/php artisan schedule:run >> /dev/null 2>&1" > /etc/cron.d/$NAME
chmod 644 /etc/cron.d/$NAME
echo "ok"

step "SSL certificate"
SERVER_IP="$(curl -s --max-time 5 https://checkip.amazonaws.com || true)"
DNS_IP="$(getent ahostsv4 "$DOMAIN" | awk 'NR==1{print $1}' || true)"
if [ -n "$SERVER_IP" ] && [ "$SERVER_IP" = "$DNS_IP" ]; then
  certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos --redirect
  as_web optimize
else
  echo "Skipped: $DOMAIN points to '${DNS_IP:-nothing}', this server is '$SERVER_IP'."
  echo "Once the DNS record is live, run:  sudo certbot --nginx -d $DOMAIN --redirect"
fi

step "Done"
echo "Next: add your keys to $BACKEND/.env, then run:  sudo bash deploy/update.sh"
echo "Create the first admin with:  sudo -u www-data php $BACKEND/artisan admin:create"
