ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli

# Install git, unzip, and native libraries required for Drupal module test PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libfreetype-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd zip \
    && pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

# Verify standard Drupal module test extensions are loaded
RUN php -r 'foreach (["gd", "openssl", "SimpleXML", "PDO", "mbstring", "xdebug"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing required PHP extension: {$ext}\n"); exit(1); } }'

# Install Composer 2
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# PHP CLI defaults
COPY php.ini /usr/local/etc/php/conf.d/99-omnia-dev.ini

# Container entrypoint (normalize CRLF in case the repo was checked out on Windows)
COPY entrypoint.sh /usr/local/bin/omnia-test-matrix-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/omnia-test-matrix-entrypoint \
    && chmod +x /usr/local/bin/omnia-test-matrix-entrypoint

ENV COMPOSER_CACHE_DIR=/composer-cache \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    XDEBUG_MODE=off

WORKDIR /app

ARG OMNIA_CONTEXT_HASH=unknown
LABEL org.omnia-dev.context-hash="${OMNIA_CONTEXT_HASH}"

ENTRYPOINT ["/usr/local/bin/omnia-test-matrix-entrypoint"]
