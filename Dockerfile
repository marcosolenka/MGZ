FROM php:8.4-fpm-alpine

ENV OPCACHE_VALIDATE_TIMESTAMPS=1
ARG MONGODB_EXT_VERSION=2.6.0
ARG REDIS_EXT_VERSION=6.3.0

ADD https://github.com/mongodb/mongo-php-driver/releases/download/${MONGODB_EXT_VERSION}/mongodb-${MONGODB_EXT_VERSION}.tgz /tmp/mongodb.tgz
ADD https://github.com/phpredis/phpredis/archive/refs/tags/${REDIS_EXT_VERSION}.tar.gz /tmp/redis.tgz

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
    && docker-php-ext-install -j"$(nproc)" zip opcache \
    && mkdir -p /tmp/mongodb /tmp/redis \
    && tar -xzf /tmp/mongodb.tgz -C /tmp/mongodb --strip-components=1 \
    && (cd /tmp/mongodb && phpize && ./configure && make -j"$(nproc)" && make install) \
    && tar -xzf /tmp/redis.tgz -C /tmp/redis --strip-components=1 \
    && (cd /tmp/redis && phpize && ./configure && make -j"$(nproc)" && make install) \
    && docker-php-ext-enable mongodb redis \
    && apk del .build-deps \
    && rm -rf /tmp/mongodb /tmp/mongodb.tgz /tmp/redis /tmp/redis.tgz /var/cache/apk/*

COPY php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-vps.conf

WORKDIR /var/www
