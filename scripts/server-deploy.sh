#!/bin/bash
# Runs on the server. Extracts /tmp/finance-src.tgz into /opt/finance/app (or $APP_DIR, e.g. the demo), keeping .env.
set -euo pipefail
APP=${APP_DIR:-/opt/finance/app}
mkdir -p "$APP"
cd "$APP"

# Replace code, keep .env (secrets live only on the server). Check the archive first: never wipe for a bad upload.
tar -tzf /tmp/finance-src.tgz ./compose.yaml ./artisan >/dev/null
find . -mindepth 1 -maxdepth 1 ! -name .env -exec rm -rf {} +
tar -xzf /tmp/finance-src.tgz -C "$APP"
rm -f /tmp/finance-src.tgz
find . -type f \( -name '*.sh' -o -name '*.php' -o -name '*.yaml' -o -name '.env.example' \) -exec sed -i 's/\r$//' {} +
chmod +x docker/postgres-init/*.sh

if [ ! -f .env ]; then
  echo "First deploy: creating .env with a generated DB password"
  cp .env.example .env
  sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" .env
  chmod 600 .env
fi

sudo docker compose build -q
if ! grep -q '^APP_KEY=base64:' .env; then
  key=$(sudo docker compose run --rm --no-deps -T scheduler php artisan key:generate --show)
  sed -i "s|^APP_KEY=.*|APP_KEY=$key|" .env
fi

sudo docker compose up -d --wait postgres
if [ "$APP" = /opt/finance/app ]; then
  sudo bash scripts/backup.sh # snapshot before migrations (the demo's data is disposable)
fi
sudo docker compose run --rm -T scheduler sh -c 'php artisan migrate --force && php artisan db:seed --force'
sudo docker compose up -d
sudo docker image prune -f >/dev/null # drop the previous build
sudo docker compose ps --format 'table {{.Service}}\t{{.Status}}'

if [ "${1:-}" = "--test" ]; then
  sudo docker build -q --build-arg INSTALL_DEV=1 -t finance-app:test . >/dev/null
  # RefreshDatabase reuses an existing schema, so rebuild the test DB to pick up new migrations.
  sudo docker run --rm --network app_default --env-file .env -e DB_DATABASE=finance_test -e LOG_CHANNEL=null finance-app:test \
    sh -c 'php artisan migrate:fresh --force -q && vendor/bin/phpunit'
fi
