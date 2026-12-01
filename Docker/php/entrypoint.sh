#!/usr/bin/env bash
# Start cron daemon then exec the passed command (usually php -S ...)
service cron start
exec "$@"
