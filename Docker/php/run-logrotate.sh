#!/usr/bin/env bash
# Run logrotate for dashboard metrics (status files)
logrotate -s /var/www/html/var/metrics/logrotate.status /etc/logrotate.conf
