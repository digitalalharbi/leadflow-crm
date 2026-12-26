# M2 open gaps (updated 26 Dec)

| Gap | State | Next |
|---|---|---|
| Waiting default-queue jobs | Read side (#808), owner decision per class in the console (keep / for review, audited, nothing deleted or replayed). The real-Redis test runs where a Redis answers (CI) and is skipped, not passed, elsewhere | A confirmed discard or replay action per class, only after the owner marks it, with a dry run first |
| Custom-role gates | Message campaigns (#766) and the other studio reads (#808) agree with their controllers | Re-read when a new `alsoGrantedBy` path is added; the test of two custom roles is the pattern |
| Company audit trail | Server filters by actor, source, category, bucket, action, lead and period (#808) | The Audit screen offers action and period chips; today only the API takes them |
| Isolation | Every item above has a two-workspace or console-404 test | Same rule for each new path |
| Team goals | Workspace goals exist (#770, `user_id` null) | Needs a team model first |
| `/creatives` ad isolation | M4's lane | |
