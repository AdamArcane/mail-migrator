FROM composer:2 AS composer
FROM php:8.4-apache-bookworm AS base

RUN apt-get update && apt-get install -y --no-install-recommends unzip python3 socat \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && a2disconf other-vhosts-access-log \
    && docker-php-ext-install pcntl
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/views storage/framework/sessions \
    storage/framework/cache storage/logs /var/lib/migrator \
    && mkdir -p /run/arcane-transfers /worker-config \
    && touch /var/lib/migrator/database.sqlite \
    && chown -R www-data:www-data bootstrap/cache storage /var/lib/migrator /run/arcane-transfers /worker-config \
    && chmod 700 /run/arcane-transfers /worker-config
COPY docker/site.conf /etc/apache2/sites-available/000-default.conf

FROM base AS test
RUN composer install --no-interaction --prefer-dist

FROM base AS app
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
