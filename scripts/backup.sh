#!/bin/bash
# Daily PostgreSQL backup (run by root via /etc/cron.d/finance-backup).
# Writes a custom-format dump to /opt/finance/backups and keeps KEEP_DAYS days.
set -euo pipefail

DIR=/opt/finance/backups
KEEP_DAYS=${KEEP_DAYS:-14}
COMPOSE="docker compose -f /opt/finance/app/compose.yaml"

mkdir -p "$DIR"
chmod 700 "$DIR"

file="$DIR/finance-$(date -u +%Y%m%d-%H%M%S).dump"
$COMPOSE exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$file.tmp"
# A truncated dump fails to list; never keep a broken file as the latest backup.
$COMPOSE exec -T postgres pg_restore --list < "$file.tmp" > /dev/null
mv "$file.tmp" "$file"
chmod 600 "$file"

find "$DIR" -name 'finance-*.dump' -mtime +"$KEEP_DAYS" -delete
echo "$(date -u +%FT%TZ) backup ok: $file ($(du -h "$file" | cut -f1))"
