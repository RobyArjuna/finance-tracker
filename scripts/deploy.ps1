# Upload source to the server (/opt/finance/app), keep the server's .env, rebuild and migrate.
# Usage: .\scripts\deploy.ps1            (deploy)
#        .\scripts\deploy.ps1 -Test      (deploy, then run the test suite on the server)
#        .\scripts\deploy.ps1 -Demo      (deploy the public demo to /opt/finance/demo, see docs/demo.md)
param([switch]$Test, [switch]$Demo)
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$tgz = Join-Path $env:TEMP 'finance-src.tgz'

tar -czf $tgz -C $root --exclude=.git --exclude=vendor --exclude=node_modules --exclude=.env `
    --exclude=storage/logs/* --exclude=database/database.sqlite .
scp -o BatchMode=yes $tgz oci:/tmp/finance-src.tgz
Remove-Item $tgz
scp -o BatchMode=yes (Join-Path $PSScriptRoot 'server-deploy.sh') oci:/tmp/finance-deploy.sh
$flag = if ($Test) { '--test' } else { '' }
$dir = if ($Demo) { 'APP_DIR=/opt/finance/demo ' } else { '' }
ssh -o BatchMode=yes oci "sed -i 's/\r$//; 1s/^\xEF\xBB\xBF//' /tmp/finance-deploy.sh && ${dir}bash /tmp/finance-deploy.sh $flag; rm -f /tmp/finance-deploy.sh"
