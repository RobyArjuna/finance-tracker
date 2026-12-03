#!/bin/bash
# Runs on the server as the forced command of the CI deploy key (see docs/ci-cd.md).
# Install as /opt/finance/ci-deploy.sh. Reads a source tarball on stdin, then runs the same
# scripts/server-deploy.sh as a manual deploy. Fails if a service is not running afterwards.
set -euo pipefail

exec 9>/tmp/finance-deploy.lock
flock -n 9 || { echo "another deploy is running"; exit 1; }

head -c 52428800 > /tmp/finance-src.tgz # 50 MB cap
tar -xzOf /tmp/finance-src.tgz ./scripts/server-deploy.sh > /tmp/finance-deploy.sh
bash /tmp/finance-deploy.sh
rm -f /tmp/finance-deploy.sh

sleep 10
cd /opt/finance/app
running=$(sudo docker compose ps --status running --services)
for s in postgres bot scheduler; do
  grep -qx "$s" <<<"$running" || { echo "service $s is not running after deploy"; exit 1; }
done
echo "deploy ok"
