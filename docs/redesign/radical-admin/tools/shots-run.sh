#!/bin/bash
# Boots a seeded API and two dev Vite servers (before/after), takes platform screenshots, tears everything down by PID.
set -u
A=/home/claude/wt/radical-admin; B=/home/claude/wt/radical-admin-before
for d in $A $B; do [ -e $d/frontend/node_modules ] || ln -s /home/claude/leadflow-crm/frontend/node_modules $d/frontend/node_modules; done
[ -d $A/backend/vendor ] || cp -r /home/claude/wt/devfix/backend/vendor $A/backend/vendor
cp /home/claude/wt/devfix/backend/.env $A/backend/.env
export DB_DATABASE=leadflow_testing_radadmin E2E_PLATFORM_OWNER_PASSWORD='Password123!' APP_ENV=local CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION=sync BROADCAST_CONNECTION=log
PGPASSWORD=secret psql -h 127.0.0.1 -U leadflow -d postgres -c "create database leadflow_testing_radadmin" >/dev/null 2>&1
cd $A/backend && php artisan migrate:fresh --force -q && php artisan leadflow:seed-e2e -q && php artisan leadflow:e2e-platform-owner owner@e2e.test
setsid php artisan serve --host=127.0.0.1 --port=18731 > /tmp/radadmin_api.log 2>&1 & API=$!
cd $A/frontend && VITE_PROXY_TARGET=http://127.0.0.1:18731 setsid npx vite --host 127.0.0.1 --port 15731 --strictPort > /tmp/radadmin_vite_a.log 2>&1 & VA=$!
cd $B/frontend && VITE_PROXY_TARGET=http://127.0.0.1:18731 setsid npx vite --host 127.0.0.1 --port 15732 --strictPort > /tmp/radadmin_vite_b.log 2>&1 & VB=$!
trap 'kill -- -$VA -$VB -$API 2>/dev/null' EXIT
sleep 25
ROUTES="/platform /platform/services /platform/usage /platform/audit /platform/apps /platform/plans /platform/settings /platform/security /platform/queues /platform/support"
node /tmp/radadmin_shot.mjs before http://127.0.0.1:15732 $ROUTES
node /tmp/radadmin_shot.mjs after http://127.0.0.1:15731 $ROUTES
kill $VA $VB $API 2>/dev/null
echo SHOTS_DONE
