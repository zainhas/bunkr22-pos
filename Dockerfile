# Bunkr22 POS — PHP + Apache image for Railway.
# PHP 8.5 matches the XAMPP install the restaurant runs today (8.5.12).
FROM php:8.5-apache

# MySQL driver for PDO, and PHP's production defaults (errors hidden, logged).
RUN docker-php-ext-install pdo_mysql \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-bunkr22.ini"

# Railway tells the app which port to use through $PORT.
# Apache expands ${PORT} at startup; 8080 is the default for local runs.
ENV PORT=8080
RUN sed -i 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
 && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
 && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/zz-bunkr22.conf \
 && a2enconf zz-bunkr22

# The app creates its tables from db/schema.sql on first run.
COPY db/schema.sql /var/www/db/schema.sql
COPY public/ /var/www/html/
