FROM php:8.4

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    zip \
    curl \
    ffmpeg \
    libicu-dev \
    libzip-dev \
    libonig-dev \
    libxml2-dev \
    libpq-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    && docker-php-ext-configure zip \
    && docker-php-ext-configure intl \
    && docker-php-ext-install \
        pdo_mysql \
        zip \
        intl \
        mbstring \
        opcache \
        xml \
        gd

# Installer Xdebug
RUN pecl install xdebug \
    && docker-php-ext-enable xdebug

# Configuration Xdebug
RUN echo "xdebug.mode=debug" >> /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.start_with_request=yes" >> /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.client_port=9003" >> /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.log=/tmp/xdebug.log" >> /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.log_level=10" >> /usr/local/etc/php/conf.d/xdebug.ini \
    && echo "xdebug.discover_client_host=true" >> /usr/local/etc/php/conf.d/xdebug.ini

# Installer Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Installer l'extension Redis pour Valkey
RUN pecl install redis \
    && docker-php-ext-enable redis

# Install logrotate & cron (for daily metric rotation)
RUN apt-get update && apt-get install -y logrotate cron && rm -rf /var/lib/apt/lists/*

# Copy entrypoint script that starts cron then the PHP server
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Copy logrotate helper script
COPY run-logrotate.sh /usr/local/bin/run-logrotate.sh
RUN chmod +x /usr/local/bin/run-logrotate.sh

# Configure cron to run logrotate daily at 3 am
RUN echo "0 3 * * * www-data /usr/local/bin/run-logrotate.sh > /dev/null 2>&1" > /etc/cron.d/logrotate-dashboard \
    && chmod 0644 /etc/cron.d/logrotate-dashboard \
    && crontab -u www-data /etc/cron.d/logrotate-dashboard