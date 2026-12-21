# syntax=docker/dockerfile:1@sha256:4edf897a3ffa55b89f906fc8cc78afdb3f1834cc9c7083565e611a8a7d5fe99e
# Safe non-runnable defaults: pass every reviewed base pin from images.env.
ARG PHP_BASE_IMAGE=scratch
ARG COMPOSER_BASE_IMAGE=scratch
ARG NODE_BASE_IMAGE=scratch
ARG NGINX_BASE_IMAGE=scratch
FROM ${COMPOSER_BASE_IMAGE} AS composer-bin
FROM ${NODE_BASE_IMAGE} AS frontend
WORKDIR /build
COPY app/package.json app/package-lock.json ./
RUN npm ci --ignore-scripts
COPY app/resources ./resources
COPY app/vite.config.ts app/vite.widget.config.ts app/tsconfig.json ./
RUN npm run typecheck && npm run build

FROM ${PHP_BASE_IMAGE} AS php-base
RUN sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
    && apt-get update && apt-get install -y --no-install-recommends libicu-dev libzip-dev libfcgi-bin unzip \
    && docker-php-ext-install -j2 pdo_mysql intl zip pcntl \
    && rm -rf /var/lib/apt/lists/*
# PHP's bundled extensions cover application requirements; use Laravel's supported
# Predis client, locked by Composer, rather than an unpinned PECL download.
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY app/composer.json app/composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-autoloader
COPY app ./
COPY --from=frontend /build/public/build ./public/build
COPY --from=frontend /build/public/widget ./public/widget
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
COPY docker/php/app.ini /usr/local/etc/php/conf.d/itoc.ini
COPY docker/php/pool.conf /usr/local/etc/php-fpm.d/zz-itoc.conf
COPY docker/php/healthcheck.sh /usr/local/bin/itoc-healthcheck
COPY docker/php/entrypoint.sh /usr/local/bin/itoc-entrypoint
USER 33:33
RUN php-fpm -t && php /var/www/html/artisan route:list --except-vendor >/dev/null
ENTRYPOINT ["/bin/sh", "/usr/local/bin/itoc-entrypoint"]
CMD ["php-fpm", "-F"]

FROM ${NGINX_BASE_IMAGE} AS web
COPY --from=php-base /var/www/html/public /var/www/html/public
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
USER 101:101
RUN nginx -t
