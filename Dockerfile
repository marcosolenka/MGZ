FROM php:8.4-fpm-alpine

ENV OPCACHE_VALIDATE_TIMESTAMPS=1

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

RUN apk add --no-cache curl \
    && install-php-extensions zip pdo opcache mongodb redis \
    && rm -f /usr/local/bin/install-php-extensions

COPY php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-vps.conf

WORKDIR /var/www
