#!/bin/sh
# Runs once, on first init of the pgdata volume: create the database used by the test suite.
set -e
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
  -c "CREATE DATABASE ${POSTGRES_DB}_test OWNER \"$POSTGRES_USER\";"
