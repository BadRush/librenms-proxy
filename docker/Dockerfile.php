FROM php:8.4-cli-alpine

# Note: php:8.4-cli-alpine already ships with PDO and pdo_sqlite built-in.
RUN apk add --no-cache \
        rrdtool \
        git \
        unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /workspace
