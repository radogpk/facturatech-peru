#!/usr/bin/env sh
set -eu

export PORT="${PORT:-10000}"

envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

mkdir -p \
    /var/www/html/storage/app/private \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

if [ ! -e /var/www/html/public/storage ]; then
    php /var/www/html/artisan storage:link || true
fi

php /var/www/html/artisan config:cache
php /var/www/html/artisan route:cache
php /var/www/html/artisan view:cache

attempt=1
until php /var/www/html/artisan migrate --force; do
    if [ "$attempt" -ge 5 ]; then
        echo "Error: no se pudo ejecutar migrate --force tras $attempt intentos."
        exit 1
    fi
    attempt=$((attempt + 1))
    sleep 3
done

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
