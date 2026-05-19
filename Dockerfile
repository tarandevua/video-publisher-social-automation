FROM php:8.2-cli-alpine

LABEL maintainer="video-publisher"
LABEL description="Social media video publisher for Instagram Reels, YouTube Shorts, TikTok"

# Install system dependencies
RUN apk add --no-cache \
    curl \
    git \
    unzip \
    libzip-dev \
    oniguruma-dev \
    openssl-dev \
    && docker-php-ext-install \
        zip \
        mbstring \
        pcntl \
        sockets

# Install Composer
COPY --from=composer:2.7 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Copy dependency files first (layer caching)
COPY composer.json composer.lock* ./

# Install PHP dependencies (no dev deps in production)
RUN composer install --no-dev --no-scripts --optimize-autoloader

# Copy application source
COPY . .

# Run composer scripts after full copy
RUN composer run-script post-autoload-dump 2>/dev/null || true

# Create storage directories with correct permissions
RUN mkdir -p storage/logs storage \
    && chmod -R 755 storage \
    && chmod +x cron.php auth/youtube_auth.php auth/tiktok_auth.php

# Use non-root user
RUN addgroup -g 1001 publisher && adduser -u 1001 -G publisher -D publisher
RUN chown -R publisher:publisher /app
USER publisher

CMD ["php", "cron.php"]
