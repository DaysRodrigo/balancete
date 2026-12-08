FROM composer:2.11.3 AS composer

FROM php:8.4.28-cli-bookworm

ARG UID=1000
ARG GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libicu-dev libzip-dev \
    && docker-php-ext-install pdo_pgsql pgsql intl zip bcmath pcntl \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer /usr/bin/composer /usr/bin/composer

# On Windows the bind-mounted repo is not owned by the container user, so git
# (used by Composer) would refuse it as "dubious ownership".
RUN git config --system --add safe.directory /var/www/html

# Run as the host user so files written to the bind mount are not owned by root.
RUN groupadd --gid ${GID} app \
    && useradd --uid ${UID} --gid ${GID} --create-home app

USER app
WORKDIR /var/www/html

EXPOSE 8000
CMD ["sh", "docker/app/start.sh"]
