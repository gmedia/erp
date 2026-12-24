FROM php:8.4-cli-alpine

# Set working directory
WORKDIR /var/www/html

# Install system dependencies, PHP extensions, and PECL extensions
RUN apk add --no-cache \
    curl \
    libpng-dev \
    libwebp-dev \
    libjpeg-turbo-dev \
    libxml2-dev \
    zip \
    unzip \
    git \
    oniguruma-dev \
    libzip-dev \
    icu-dev \
    postgresql-dev \
    openldap-dev \
    brotli-dev \
    mariadb-client \
    $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-webp --with-jpeg \
    && docker-php-ext-install \
        bcmath \
        gd \
        intl \
        ldap \
        mbstring \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        soap \
        zip \
    && pecl install redis igbinary msgpack \
    && docker-php-ext-enable redis igbinary msgpack \
    && pecl install swoole \
    && docker-php-ext-enable swoole

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Clean up
RUN apk del $PHPIZE_DEPS \
    && rm -rf /tmp/* /var/cache/apk/*

# Fail the build when gd cannot read the image formats used in PDFs. This runs after the cleanup on purpose: a runtime
# library removed by `apk del` stops gd from loading, so it is caught here as well.
RUN php -r '$gd = gd_info(); foreach (["WebP Support", "JPEG Support", "PNG Support"] as $format) { if (($gd[$format] ?? false) !== true) { fwrite(STDERR, "gd: {$format} is missing\n"); exit(1); } }'
