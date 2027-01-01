FROM php:8.4-cli
RUN apt-get update && apt-get install -y git unzip libpq-dev && docker-php-ext-install pdo_pgsql
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
RUN composer create-project laravel/laravel . "^13.0" --no-interaction && rm .env
COPY app.php bootstrap/app.php
COPY api.php routes/api.php
COPY cors.php config/cors.php
COPY create_payments.php database/migrations/2027_01_01_000000_create_payments.php
ENV CACHE_STORE=file SESSION_DRIVER=array LOG_CHANNEL=stderr
CMD php artisan migrate --force && php artisan serve --host=0.0.0.0 --port=${PORT:-10000}
