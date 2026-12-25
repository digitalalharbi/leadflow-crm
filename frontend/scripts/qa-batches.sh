#!/bin/bash
# The M10 sweep in small batches: one (role, state, theme, locale, width) test per lock acquisition, so the machine's one
# heavy-job slot (/tmp/heavy.lock) is never held for more than a few minutes and other agents' tests interleave.
#   frontend/scripts/qa-batches.sh                       # default plan
#   QA_PLAN="admin:normal:light:ar:390,1440" frontend/scripts/qa-batches.sh
# Needs the stack from docs/redesign/RESOURCES.md running (E2E_BASE_URL, E2E_API_URL). Status lines go to /tmp/qa_batches.status.
cd "$(dirname "$0")/.." || exit 1
: "${E2E_BASE_URL:?set E2E_BASE_URL}" "${E2E_API_URL:?set E2E_API_URL}"
export E2E_NO_SERVER=1
ALL_W=320,360,390,430,768,1024,1366,1440
PLAN="${QA_PLAN:-admin:normal:light:ar:$ALL_W admin:normal:dark:ar:390,1440 admin:normal:light:en:390,1440 admin:normal:dark:en:390,1440 manager,rep1,finance,marketing,client,broker,owner,anonymous,isolation:normal:light:ar:390,1440 admin:loading,error,empty,stress:light:ar:390,1440}"
for item in $PLAN; do
  IFS=: read -r roles states themes locales widths <<< "$item"
  for role in ${roles//,/ }; do for state in ${states//,/ }; do for width in ${widths//,/ }; do
    echo "$(date +%T) start $role/$state/$themes/$locales/$width" >> /tmp/qa_batches.status
    QA_ROLES=$role QA_STATES=$state QA_THEMES=$themes QA_LOCALES=$locales QA_WIDTHS=$width flock /tmp/heavy.lock npx playwright test -c playwright.qa.config.ts > "/tmp/qa_batch_${role}_${state}_${themes//,/+}_${locales//,/+}_${width}.log" 2>&1
    echo "$(date +%T) done $role/$state/$themes/$locales/$width exit $?" >> /tmp/qa_batches.status
  done; done; done
done
echo "$(date +%T) ALL DONE" >> /tmp/qa_batches.status
