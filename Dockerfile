FROM php:8.3.4-fpm

RUN apt-get update -y && apt-get install -y \
    libzip-dev \
    libssl-dev \
    pkg-config \
    zip \
    unzip \
    curl \
    && docker-php-ext-install zip pdo \
    && pecl install mongodb redis \
    && docker-php-ext-enable mongodb redis \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
