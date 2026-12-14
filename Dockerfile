# Stage 1: PHP Composer dependencies
FROM composer:2 AS composer_deps
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-reqs

# Stage 2: Frontend Vite/React PWA build
FROM node:22-alpine AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY resources/ ./resources/
COPY public/ ./public/
COPY vite.config.js tsconfig.json ./
COPY --from=composer_deps /app/vendor ./vendor
RUN npm run build

# Stage 3: Production PHP-FPM + Nginx + Queue Worker + Scheduler
FROM php:8.4-fpm-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    nginx \
    supervisor \
    gettext-base \
    ca-certificates \
    libpq-dev \
    libxml2-dev \
    libzip-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libonig-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        soap \
        xml \
        zip \
        gd \
        mbstring \
        bcmath \
        opcache \
        pcntl \
    && rm -rf /var/lib/apt/lists/*

RUN { \
        echo "upload_max_filesize=10M"; \
        echo "post_max_size=12M"; \
        echo "memory_limit=256M"; \
        echo "opcache.enable=1"; \
        echo "opcache.validate_timestamps=0"; \
    } > /usr/local/etc/php/conf.d/99-app.ini

WORKDIR /var/www/html

COPY . .
COPY --from=composer_deps /app/vendor ./vendor
COPY --from=frontend /app/public/build ./public/build

RUN rm -f /etc/nginx/sites-enabled/default /etc/nginx/conf.d/default.conf \
    && mkdir -p /etc/nginx/templates /etc/supervisor/conf.d /etc/supervisor/roles \
    && cp docker/nginx.conf.template /etc/nginx/templates/default.conf.template \
    && cp docker/supervisor/*.conf /etc/supervisor/roles/ \
    && cp docker/openssl.cnf /etc/ssl/openssl-legacy.cnf \
    && cp docker/entrypoint.sh /usr/local/bin/entrypoint.sh \
    && sed -i 's/\r$//' /usr/local/bin/entrypoint.sh /etc/supervisor/roles/*.conf /etc/nginx/templates/default.conf.template /etc/ssl/openssl-legacy.cnf \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && OPENSSL_CONF=/etc/ssl/openssl-legacy.cnf openssl list -providers | grep -qi legacy \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

ENV OPENSSL_CONF=/etc/ssl/openssl-legacy.cnf

EXPOSE 10000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
