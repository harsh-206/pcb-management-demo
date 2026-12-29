FROM php:8.4-apache

# Install system libraries required for PostgreSQL, ZIP, and multibyte string extensions.
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libzip-dev \
        libonig-dev \
    && docker-php-ext-install -j"$(nproc)" \
        pdo \
        pdo_pgsql \
        pgsql \
        zip \
        mbstring \
    && rm -rf /var/lib/apt/lists/*

# Enable Apache URL rewriting and security headers.
RUN a2enmod rewrite headers

# Configure Apache DocumentRoot and allow .htaccess overrides.
ENV APACHE_DOCUMENT_ROOT=/var/www/html
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf '<Directory /var/www/html>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/pcb-app.conf \
    && a2enconf pcb-app

# Configure production PHP settings (matching 10 MB QC upload limit).
RUN { \
        echo 'expose_php = Off'; \
        echo 'display_errors = Off'; \
        echo 'display_startup_errors = Off'; \
        echo 'log_errors = On'; \
        echo 'error_log = /dev/stderr'; \
        echo 'upload_max_filesize = 12M'; \
        echo 'post_max_size = 16M'; \
        echo 'max_execution_time = 60'; \
        echo 'session.use_strict_mode = 1'; \
        echo 'session.use_only_cookies = 1'; \
        echo 'session.cookie_httponly = 1'; \
        echo 'session.cookie_samesite = Lax'; \
        echo 'date.timezone = Asia/Kolkata'; \
    } > /usr/local/etc/php/conf.d/pcb-production.ini

# Default Render settings (overridable via Render environment variables).
ENV APP_BASE="" \
    APP_TIMEZONE="Asia/Kolkata" \
    PRIVATE_STORAGE_PATH="/var/data/pcb_management_private" \
    PORT=10000

WORKDIR /var/www/html
COPY . /var/www/html

# Prepare entrypoint script for Render's dynamic $PORT and persistent disk permissions.
COPY docker/entrypoint.sh /usr/local/bin/pcb-entrypoint.sh
RUN chmod +x /usr/local/bin/pcb-entrypoint.sh \
    && chown -R www-data:www-data /var/www/html \
    && find /var/www/html -type d -exec chmod 755 {} \; \
    && find /var/www/html -type f -exec chmod 644 {} \; \
    && mkdir -p /var/data/pcb_management_private \
    && chown -R www-data:www-data /var/data/pcb_management_private \
    && chmod 700 /var/data/pcb_management_private

EXPOSE 10000

ENTRYPOINT ["/usr/local/bin/pcb-entrypoint.sh"]
CMD ["apache2-foreground"]
