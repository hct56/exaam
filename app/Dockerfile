FROM composer:2 AS dependencies

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --classmap-authoritative

FROM php:8.3-cli-alpine

WORKDIR /var/www/html

COPY --from=dependencies --chown=www-data:www-data /app/vendor ./vendor
COPY --chown=www-data:www-data index.php ./
COPY --chown=www-data:www-data trace.php ./
COPY --chown=www-data:www-data google_auth.php ./
COPY --chown=www-data:www-data mailer.php ./
COPY --chown=www-data:www-data assets/ ./assets/
COPY --chown=www-data:www-data custom-plugin/ ./custom-plugin/
COPY app-logging.ini /usr/local/etc/php/conf.d/zz-app-logging.ini
RUN mkdir -p /var/log/php && chown www-data:www-data /var/log/php && chmod 0755 /var/log/php

USER www-data

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 CMD ["php", "-r", "$s=@fsockopen('127.0.0.1',8080); if ($s) { fclose($s); exit(0); } exit(1);"]

CMD ["php", "-S", "0.0.0.0:8080", "-t", "/var/www/html", "/var/www/html/index.php"]
