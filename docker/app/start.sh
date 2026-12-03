#!/bin/sh
# Dev entrypoint: makes `docker compose up` work on a fresh clone.
set -e

[ -d vendor ] || composer install --no-interaction
if [ ! -f .env ]; then
    cp .env.example .env
    php artisan key:generate
fi
php artisan migrate --force

exec php artisan serve --host=0.0.0.0 --port=8000
