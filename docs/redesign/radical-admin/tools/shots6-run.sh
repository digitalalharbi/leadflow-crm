#!/bin/bash
# After-only shots of the owner board (390/320). One lock acquisition, waits at most 5 minutes, needs >= 2 GB free.
set -u
[ "$(free -m | awk 'NR==2{print $7}')" -ge 2000 ] || { echo "LOW_MEMORY"; exit 3; }
exec 9>/tmp/heavy.lock; flock -w 300 9 || { echo "LOCK_TIMEOUT"; exit 4; }
A=/home/claude/wt/radical-admin
[ -e $A/frontend/node_modules ] || ln -s /home/claude/leadflow-crm/frontend/node_modules $A/frontend/node_modules
[ -d $A/backend/vendor ] || cp -r /home/claude/wt/devfix/backend/vendor $A/backend/vendor
[ -f $A/backend/.env ] || cp /home/claude/wt/devfix/backend/.env $A/backend/.env
export DB_DATABASE=leadflow_testing_radadmin E2E_PLATFORM_OWNER_PASSWORD='Password123!' APP_ENV=local CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION=sync BROADCAST_CONNECTION=log
PGPASSWORD=secret psql -h 127.0.0.1 -U leadflow -d postgres -c "create database leadflow_testing_radadmin" >/dev/null 2>&1
cd $A/backend && php artisan migrate:fresh --force -q && php artisan leadflow:seed-e2e -q && php artisan leadflow:e2e-platform-owner owner@e2e.test
# Labelled test fixtures: two failed jobs tagged to the first company, one unattributed (old data), one outside the window.
PGPASSWORD=secret psql -h 127.0.0.1 -U leadflow -d leadflow_testing_radadmin -q <<'SQL'
insert into failed_jobs (uuid,connection,queue,payload,exception,failed_at,tenant_id) select gen_random_uuid(),'redis','default','{"displayName":"App\\\\Jobs\\\\SendQueuedEmail"}','RuntimeException: test failure (screenshot fixture)',now()-interval '1 hour',(select min(id) from tenants) from generate_series(1,3);
insert into failed_jobs (uuid,connection,queue,payload,exception,failed_at) values (gen_random_uuid(),'redis','default','{"displayName":"App\\\\Jobs\\\\SyncSheetSource"}','RuntimeException: test failure (screenshot fixture, unattributed)',now()-interval '2 hours');
SQL
setsid php artisan serve --host=127.0.0.1 --port=18731 9>&- > /tmp/radadmin_api.log 2>&1 & API=$!
cd $A/frontend && VITE_PROXY_TARGET=http://127.0.0.1:18731 setsid npx vite --host 127.0.0.1 --port 15731 --strictPort 9>&- > /tmp/radadmin_vite_a.log 2>&1 & VA=$!
trap 'kill $VA $API 2>/dev/null' EXIT
sleep 25
export CHROME=/opt/pw-browsers/chromium_headless_shell-1243/chrome-headless-shell-linux64/chrome-headless-shell
node $A/docs/redesign/radical-admin/tools/shots6.mjs http://127.0.0.1:15731
echo SHOTS6_DONE
