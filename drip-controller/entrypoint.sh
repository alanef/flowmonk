#!/bin/sh

# Ensure data directory is world-writable for shared access
chmod -R 777 /data 2>/dev/null || true

# Ensure any existing database files are writable by all
if [ -f /data/drip-config.db ]; then
    chmod 666 /data/drip-config.db 2>/dev/null || true
    chmod 666 /data/drip-config.db-journal 2>/dev/null || true
    chmod 666 /data/drip-config.db-wal 2>/dev/null || true
    chmod 666 /data/drip-config.db-shm 2>/dev/null || true
fi

# Export environment variables to a file for cron to use
# Cron doesn't inherit container environment variables
# (busybox crond also passes its own environment to jobs, so FREEMIUS_TOKEN_* reach
# licence-sync.php without being written to this file)
printenv | grep -E '^(LISTMONK_|LOG_LEVEL|DRY_RUN|DATABASE_|LICENCE_|DRIP_|TRIAL_|FLOWMONK_HOLD|LOG_RETENTION_DAYS|LOG_STDOUT)' > /etc/environment

# Update crontab to source environment before running
cat > /etc/crontabs/root <<'CRON'
*/15 * * * * . /etc/environment; /app/run-logged.sh cron /app/drip-runner.php
15 3 * * * . /etc/environment; /app/run-logged.sh licence-sync /app/licence-sync.php --apply
CRON

# Start cron in foreground
exec crond -f -l 2