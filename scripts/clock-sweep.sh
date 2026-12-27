#!/usr/bin/env bash
# Runs backend tests at the moments that break clock-dependent tests: the last minutes and the first minutes of the
# workspace day (Riyadh, UTC+3), and the same around UTC midnight.
#   usage: scripts/clock-sweep.sh [phpunit filter or path ...]   (default: a list of the day-bucket tests)
# A test that passes at 12:00 and fails here has a fixture of the form "now plus N minutes" that crosses midnight.
set -uo pipefail
cd "$(git rev-parse --show-toplevel)/backend"
targets=("$@")
[ ${#targets[@]} -eq 0 ] && targets=(tests/Feature/MyDayTest.php tests/Feature/FollowUpTest.php tests/Feature/FollowUpScheduleTest.php tests/Feature/AppointmentTest.php tests/Feature/LeadSavedViewChipsTest.php tests/Feature/ContactSequenceTest.php tests/Feature/InboxMessagingGapsTest.php tests/Feature/ContactToQualifiedScenarioTest.php tests/Feature/MessageCampaignTest.php tests/Feature/TheSweepCatchesWhatWasMissedTest.php)
rc=0
for at in 2026-12-27T23:55:00+03:00 2026-12-28T00:02:00+03:00 2026-12-27T23:57:00+00:00; do
  echo "== clock at $at"
  for t in "${targets[@]}"; do
    TEST_NOW="$at" php artisan test "$t" 2>&1 | grep -E "FAIL|Tests:" | sed "s|^|  $t |"
  done
done
exit $rc
