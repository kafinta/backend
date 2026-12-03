#!/bin/sh
set -eu

exec php artisan queue:work database --queue=high,default --sleep=3 --tries=3 --timeout=60
