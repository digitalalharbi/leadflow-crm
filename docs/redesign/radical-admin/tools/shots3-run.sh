#!/bin/bash
# Apps screen opened on a provider, before/after at 390 and 320. One lock acquisition (waits at most 5 minutes), needs >= 2 GB free.
set -u
[ "$(free -m | awk 'NR==2{print $7}')" -ge 2000 ] || { echo "LOW_MEMORY"; exit 3; }
exec 9>/tmp/heavy.lock; flock -w 300 9 || { echo "LOCK_TIMEOUT"; exit 4; }
A=/home/claude/wt/radical-admin; B=/home/claude/wt/radical-admin-before
for d in $A $B; do [ -e $d/frontend/node_modules ] || ln -s /home/claude/leadflow-crm/frontend/node_modules $d/frontend/node_modules; done
[ -d $A/backend/vendor ] || cp -r /home/claude/wt/devfix/backend/vendor $A/backend/vendor
cp /home/claude/wt/devfix/backend/.env $A/backend/.env
export DB_DATABASE=leadflow_testing_radadmin E2E_PLATFORM_OWNER_PASSWORD='Password123!' APP_ENV=local CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION=sync BROADCAST_CONNECTION=log
PGPASSWORD=secret psql -h 127.0.0.1 -U leadflow -d postgres -c "create database leadflow_testing_radadmin" >/dev/null 2>&1
cd $A/backend && php artisan migrate:fresh --force -q && php artisan leadflow:seed-e2e -q && php artisan leadflow:e2e-platform-owner owner@e2e.test
setsid php artisan serve --host=127.0.0.1 --port=18731 9>&- > /tmp/radadmin_api.log 2>&1 & API=$!
cd $A/frontend && VITE_PROXY_TARGET=http://127.0.0.1:18731 setsid npx vite --host 127.0.0.1 --port 15731 --strictPort 9>&- > /tmp/radadmin_vite_a.log 2>&1 & VA=$!
cd $B/frontend && VITE_PROXY_TARGET=http://127.0.0.1:18731 setsid npx vite --host 127.0.0.1 --port 15732 --strictPort 9>&- > /tmp/radadmin_vite_b.log 2>&1 & VB=$!
trap 'kill $VA $VB $API 2>/dev/null' EXIT
sleep 25
export CHROME=/opt/pw-browsers/chromium_headless_shell-1243/chrome-headless-shell-linux64/chrome-headless-shell
node $A/docs/redesign/radical-admin/tools/shots3.mjs before http://127.0.0.1:15732
node $A/docs/redesign/radical-admin/tools/shots3.mjs after http://127.0.0.1:15731
echo SHOTS3_DONE
