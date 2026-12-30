FROM php:8.2-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git libpq-dev unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql pdo_pgsql

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# The container runs as the host user, which has no home directory here.
ENV COMPOSER_HOME=/tmp/composer

WORKDIR /app
