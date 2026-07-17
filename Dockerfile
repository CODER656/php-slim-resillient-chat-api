FROM php:8.3-cli-alpine

# Install pdo_sqlite (sqlite3 dev headers are already in the base image)
RUN docker-php-ext-install pdo_sqlite

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Copy dependency manifests first so the layer is cached
COPY composer.json composer.lock ./

RUN composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

# Copy the rest of the application
COPY . .

# Ensure the data directory exists (SQLite file is written here at runtime)
RUN mkdir -p /app/data

EXPOSE 8080

CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
