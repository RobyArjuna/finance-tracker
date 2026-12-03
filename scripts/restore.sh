#!/bin/bash
# Restore a dump made by backup.sh.
#   sudo bash restore.sh <dump-file> [target-db]
# Default target is the live database: stop the bot and scheduler first
#   (sudo docker compose stop bot scheduler) and start them again afterwards.
# Pass another database name (e.g. finance_restore_check) to test a backup without touching live data.
set -euo pipefail

dump=${1:?usage: restore.sh <dump-file> [target-db]}
COMPOSE="docker compose -f /opt/finance/app/compose.yaml"
target=${2:-$($COMPOSE exec -T postgres sh -c 'echo "$POSTGRES_DB"')}

$COMPOSE exec -T postgres sh -c "createdb -U \"\$POSTGRES_USER\" \"$target\" 2>/dev/null || true"
$COMPOSE exec -T postgres sh -c "pg_restore -U \"\$POSTGRES_USER\" -d \"$target\" --clean --if-exists --no-owner --exit-on-error" < "$dump"
echo "restored $dump into $target"
