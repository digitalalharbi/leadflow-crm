#!/bin/bash
# One route at one width per /tmp/heavy.lock acquisition, only while free memory is >= 2 GB. Worst routes first.
#   QA_LIST="/projects /automation" QA_W="390 320" frontend/scripts/qa-small.sh
cd "$(dirname "$0")/.." || exit 1
: "${E2E_BASE_URL:?}" "${E2E_API_URL:?}"; export E2E_NO_SERVER=1
for route in ${QA_LIST:?}; do for w in ${QA_W:-390}; do
  while [ "$(free -m | awk 'NR==2{print $7}')" -lt 2000 ]; do sleep 30; done
  echo "$(date +%T) start $route@$w" >> /tmp/qa_small.status
  QA_ROLES=${QA_ROLE:-admin} QA_STATES=normal QA_THEMES=${QA_THEME:-light} QA_LOCALES=${QA_LOCALE:-ar} QA_WIDTHS=$w QA_ROUTES=$route flock /tmp/heavy.lock npx playwright test -c playwright.qa.config.ts > "/tmp/qa_small_$(echo $route | tr '/:' '__')_$w.log" 2>&1
  echo "$(date +%T) done $route@$w exit $?" >> /tmp/qa_small.status
done; done
echo "$(date +%T) ALL DONE" >> /tmp/qa_small.status
