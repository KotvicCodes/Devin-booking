#!/bin/bash
# Dumps the database once a day and keeps the dumps for 30 days.
# The app only checks that the files exist: nobody but root can read them.
set -uo pipefail
umask 077

# A dump interrupted by a restart stays behind unfinished, and nothing else would ever delete it.
rm -f /backups/backup-*.sql.gz.part

while true; do
    file="/backups/backup-$(date +%F-%H%M%S).sql.gz"

    # Written under another name first, so an interrupted dump never looks like a backup.
    if mysqldump --single-transaction --quick --no-tablespaces -h db -u "$DB_USERNAME" "$DB_DATABASE" | gzip > "$file.part" \
        && gzip -dc "$file.part" | tail -n 1 | grep -q 'Dump completed'; then
        mv "$file.part" "$file"
        echo "Backup saved: $file"
        # Old backups go away only after a new one succeeded.
        find /backups -maxdepth 1 -type f -name 'backup-*.sql.gz' -mtime +30 -delete
        sleep 86400
    else
        rm -f "$file.part"
        echo 'Backup failed, trying again in 15 minutes.' >&2
        sleep 900
    fi
done
