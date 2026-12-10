#!/bin/sh
# Run a PHP job with its stdout and stderr appended to a dated log file in
# /var/log/drip, so the files can be pruned by age (Logger::cleanOldLogs, which
# keeps LOG_RETENTION_DAYS, default 14). Kept in a script so the crontab needs no
# "%" escaping.
#   run-logged.sh <name> <php script> [args...]
name="$1"; shift
exec php "$@" >> "/var/log/drip/${name}-$(date +%Y-%m-%d).log" 2>&1
