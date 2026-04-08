FROM docker.io/library/php:8.3-apache

# Install SQLite3 extension (dev package must come before ext-install)
RUN apt-get update \
 && apt-get install -y --no-install-recommends libsqlite3-dev \
 && docker-php-ext-install pdo_sqlite \
 && rm -rf /var/lib/apt/lists/*

# Enable mod_rewrite for front-controller routing
RUN a2enmod rewrite

# Replace default vhost with project config
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

# Copy application files
COPY --chown=www-data:www-data . /var/www/html

# data/ must be writable so SQLite can create the database
RUN mkdir -p /var/www/html/data

# Entrypoint runs as root and chowns data/ before Apache starts,
# so bind-mounted volumes get correct permissions regardless of host UID.
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 80
ENTRYPOINT ["/entrypoint.sh"]
CMD ["apache2-foreground"]
