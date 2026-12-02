#!/bin/sh
set -eu

port="${PORT:-10000}"
case "$port" in
    ''|*[!0-9]*)
        printf '%s\n' 'PORT must be a numeric TCP port.' >&2
        exit 64
        ;;
esac

sed -i "s/^Listen 80$/Listen 0.0.0.0:${port}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \\*:80>/<VirtualHost *:${port}>/" /etc/apache2/sites-available/000-default.conf

exec "$@"
