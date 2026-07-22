# syntax=docker/dockerfile:1
#
# Image de prod/CI (parité dev/prod). Le dev tourne sur l'hôte via `symfony serve` ;
# cette image sert au déploiement conteneurisé. FrankenPHP sert le HTTP ; le worker
# Messenger réutilise exactement la même image avec une commande surchargée
# (voir compose.prod.yaml).

# ---------- Assets (Vite via Bun) ----------
FROM oven/bun:1 AS assets
WORKDIR /app
COPY package.json bun.lock vite.config.js ./
RUN bun install --frozen-lockfile
COPY assets ./assets
COPY templates ./templates
RUN bun run build

# ---------- Build applicatif (vendor + autoload optimisé) ----------
FROM composer:2 AS builder
WORKDIR /app
ENV APP_ENV=prod
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-progress --ignore-platform-reqs
COPY . .
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --ignore-platform-reqs \
    && composer clear-cache

# ---------- Runtime (FrankenPHP) ----------
FROM dunglas/frankenphp:1-php8.4 AS app
ENV APP_ENV=prod \
    APP_DEBUG=0

WORKDIR /app

RUN install-php-extensions pdo_pgsql intl opcache zip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=builder /app ./

RUN mkdir -p var/cache var/log \
    && chown -R www-data:www-data var

# HTTP servi par FrankenPHP (racine : public/).
# Worker : surcharger la commande → php bin/console messenger:consume async
