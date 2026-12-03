#!/bin/sh
set -eu

cd /var/www/html
sh scripts/00-laravel-deploy.sh

exec /usr/bin/supervisord -n -c /etc/supervisord.conf
