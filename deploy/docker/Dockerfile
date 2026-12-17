FROM node:22-bookworm-slim AS frontend
WORKDIR /app/web
RUN npm install -g pnpm@11.13.1
COPY web/package.json web/pnpm-lock.yaml web/pnpm-workspace.yaml ./
RUN pnpm install --frozen-lockfile
COPY web/ ./
RUN UMI_APP_DEMO=0 pnpm build

FROM nginx:stable-alpine AS web
COPY deploy/docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=frontend /app/web/dist/ /usr/share/nginx/html/

FROM python:3.12-slim AS worker
WORKDIR /app/worker
COPY worker/requirements.txt ./
RUN pip install --no-cache-dir -r requirements.txt && install -d -o nobody -m 700 /runtime
COPY worker/ deploy/docker/bind.py ./
USER nobody
CMD ["sh", "-ec", "until test -s /runtime/worker.json; do sleep 2; done; exec python runner.py --config /runtime/worker.json --mock"]

FROM composer:2 AS composer
FROM php:8.4-fpm-bookworm AS api
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev \
    && docker-php-ext-install -j2 pdo_mysql pcntl zip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/publisher.ini
WORKDIR /app/api
COPY api/composer.json api/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-autoloader --no-scripts \
    && composer check-platform-reqs --no-dev
COPY api/ ./
COPY doc/ /app/doc/
COPY deploy/check-runtime.php /app/deploy/
COPY deploy/docker/keys.php /app/keys.php
RUN mkdir -p bootstrap/cache storage/app/private storage/app/public storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && chown -R www-data:www-data bootstrap/cache storage \
    && install -d -o www-data /app/keys /app/dbkeys \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && ln -s /app/keys/.env .env
USER www-data
