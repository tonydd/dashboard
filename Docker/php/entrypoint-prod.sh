#!/bin/sh
set -e

# Le volume nommé `camera_media` est créé par Docker en root : Apache tourne en
# www-data et doit pouvoir y écrire les clichés et les clips des événements.
if [ -d /srv/camera-media ] || mkdir -p /srv/camera-media 2>/dev/null; then
    chown -R www-data:www-data /srv/camera-media 2>/dev/null || true
fi

exec "$@"
