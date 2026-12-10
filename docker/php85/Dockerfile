FROM php:8.5-cli

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip pkg-config libcurl4-openssl-dev libicu-dev \
    && docker-php-ext-install sockets curl pcntl intl \
    && pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

WORKDIR /app

CMD ["php", "-v"]
