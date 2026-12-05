#!/usr/bin/env sh
set -eu

# CONTAINER_ROLE decides what this container runs, so the same image scales by adding services:
#   all       web + queue worker + scheduler (default: one free instance for the first clients)
#   web       nginx + php-fpm only (run as many as traffic needs)
#   worker    queue worker only (QUEUE_WORKERS processes; add containers for more SUNAT throughput)
#   scheduler scheduler only (exactly one in the whole deployment)
#   worker+scheduler  both background roles in one container (a single paid background service)
ROLE="${CONTAINER_ROLE:-all}"
export PORT="${PORT:-10000}"
export QUEUE_WORKERS="${QUEUE_WORKERS:-1}"

case "$ROLE" in
    all) PARTS="web worker scheduler" ;;
    web) PARTS="web" ;;
    worker) PARTS="worker" ;;
    scheduler) PARTS="scheduler" ;;
    worker+scheduler) PARTS="worker scheduler" ;;
    *) echo "CONTAINER_ROLE desconocido: $ROLE (usa all, web, worker, scheduler o worker+scheduler)"; exit 1 ;;
esac

mkdir -p \
    /var/www/html/storage/app/private \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

php /var/www/html/artisan config:cache
php /var/www/html/artisan route:cache
php /var/www/html/artisan view:cache

case " $PARTS " in
    *" web "*)
        envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf
        if [ ! -e /var/www/html/public/storage ]; then
            php /var/www/html/artisan storage:link || true
        fi

        # Only containers that serve the web migrate: background containers wait for them below.
        attempt=1
        until php /var/www/html/artisan migrate --force; do
            if [ "$attempt" -ge 5 ]; then
                echo "Error: no se pudo ejecutar migrate --force tras $attempt intentos."
                exit 1
            fi
            attempt=$((attempt + 1))
            sleep 3
        done
        ;;
    *)
        # A worker must not process jobs against an older schema than its code expects.
        attempt=1
        until php /var/www/html/artisan migrate:status --pending=1 > /dev/null 2>&1; do
            if [ "$attempt" -ge 60 ]; then
                echo "Error: la base de datos sigue con migraciones pendientes; despliega primero el servicio web."
                exit 1
            fi
            attempt=$((attempt + 1))
            sleep 5
        done
        ;;
esac

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

CONF=/etc/supervisor/conf.d/supervisord.conf
cat /etc/supervisor/roles/base.conf > "$CONF"
case "$QUEUE_WORKERS" in
    ""|*[!0-9]*) echo "QUEUE_WORKERS debe ser un número entero: $QUEUE_WORKERS"; exit 1 ;;
esac
for part in $PARTS; do
    sed "s/__QUEUE_WORKERS__/$QUEUE_WORKERS/" "/etc/supervisor/roles/$part.conf" >> "$CONF"
done

echo "Iniciando rol: $ROLE ($PARTS)"
exec /usr/bin/supervisord -c "$CONF"
