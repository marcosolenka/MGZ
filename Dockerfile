FROM php:8.4-fpm-alpine

ENV OPCACHE_VALIDATE_TIMESTAMPS=1

RUN apk add --no-cache \
        libzip \
        openssl \
        curl \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        linux-headers \
        libzip-dev \
        openssl-dev \
        pkgconf \
    && docker-php-ext-install -j"$(nproc)" zip pdo opcache \
    && pecl install mongodb redis \
    && docker-php-ext-enable mongodb redis \
    && apk del .build-deps \
    && rm -rf /tmp/pear /var/cache/apk/*

COPY php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-vps.conf

WORKDIR /var/www
