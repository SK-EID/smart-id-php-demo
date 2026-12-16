FROM php:8.4-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends unzip libicu-dev \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install -j"$(nproc)" intl opcache

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app

ENV APP_ENV=prod \
    COMPOSER_ALLOW_SUPERUSER=1 \
    PHP_CLI_SERVER_WORKERS=4

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist

COPY . .

RUN composer dump-autoload --no-dev --classmap-authoritative \
 && php bin/console importmap:install \
 && php bin/console asset-map:compile \
 && php bin/console cache:warmup \
 && chmod +x docker/entrypoint.sh \
 && chown -R www-data:www-data var

USER www-data
EXPOSE 8000

ENTRYPOINT ["docker/entrypoint.sh"]
