FROM php:8.6.1-apache-trixie@sha256:2d32fba858407e43fb6693f2c90054dede2f4277c74380910c4482f4091491ac AS base

RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev libonig5 \
    && docker-php-ext-install -j"$(nproc)" mbstring \
    && apt-get purge -y --auto-remove libonig-dev \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite \
    && a2dismod -f status autoindex negotiation \
    && mkdir -p /var/www/site \
    && chown -R www-data:www-data /var/www/site

COPY tuning.conf /etc/apache2/conf-available/tuning.conf
RUN a2enconf tuning

WORKDIR /var/www/site

FROM base AS dev

RUN apt-get update && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer
