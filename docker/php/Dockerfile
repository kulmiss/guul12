# Local development only (secondary PC, DECISIONS #87). Not used on the live server.
FROM php:8.3-cli

# PHP extensions Laravel, Nova and the tests need; mysql client for `php artisan guul:backup`.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql intl zip gd bcmath exif pcntl opcache \
    && apt-get update && apt-get install -y --no-install-recommends git unzip default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/guul12.ini

# Run as the WSL user, so files made in the container (vendor/, logs) stay yours.
ARG UID=1000
ARG GID=1000
RUN groupadd --gid "${GID}" dev && useradd --uid "${UID}" --gid "${GID}" --create-home dev
USER dev

WORKDIR /var/www/backend
