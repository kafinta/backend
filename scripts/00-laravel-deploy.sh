#!/bin/sh
set -eu

php artisan config:cache
php artisan migrate --force
php artisan storage:link