#!/bin/sh
set -eu

php artisan config:cache
php artisan migrate --force
php artisan seed:copy-images
php artisan db:seed-if-empty
php artisan storage:link