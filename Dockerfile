FROM php:8.5-cli-alpine

RUN apk add --no-cache libpq \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev \
    && docker-php-ext-install pdo_pgsql pcntl \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# 1 = include dev dependencies (for running tests), 0 = production
ARG INSTALL_DEV=0

COPY composer.json composer.lock ./
RUN composer install --no-interaction --prefer-dist --no-scripts --no-autoloader \
    $( [ "$INSTALL_DEV" = "1" ] || echo --no-dev )

COPY . .
RUN composer dump-autoload --optimize $( [ "$INSTALL_DEV" = "1" ] || echo --no-dev ) \
    && mkdir -p storage/framework/cache storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data

CMD ["php", "artisan", "schedule:work"]
