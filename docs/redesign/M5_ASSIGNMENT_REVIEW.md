# M5 — assignment review against the master spec (2026-12-26)

Scope: `LeadAssignmentService`, `WorkloadBalancer`, `SlaSweeper::maybeReassign`, the Work screen numbers. Read from code; nothing was
run against a real workspace. Status: IMPLEMENTED_NOT_VERIFIED. Nothing here was rebuilt; these are gaps to schedule.

Spec line: "قواعد توزيع حسب الفريق والقدرة والمشروع، إعادة تعيين بصلاحية، SLA".

## What exists (kept as is)
- Narrowing, not competing strategies: project membership, language, region, deal type, then one strategy
  (workload by default, round robin, performance). `lastWhy` records which rules applied and how many candidates were left.
- Capacity: `max_open_leads` per person; a person at the cap leaves the pool (`at_capacity`).
- Fairness: fewest open leads per unit of `assignmentWeight()`, ties to whoever waited longest; performance mode never
  picks someone more than three leads (per weight) above the freest.
- Presence: `User::available()` (active and not `away_until`) and `BusinessHours::forPerson` (on-shift preferred, whole pool if nobody is in).
- Reassign on delay: `SlaSweeper::maybeReassign` after `sla_reassign_after_minutes`, once per lead, logged on the timeline.

## Gaps
1. **Presence is declared, not observed.** `away_until` is typed by a person; there is no signal from a live session or last
   activity, so a rep who forgot to set it still receives leads.
2. **Reassign happens once.** `sla_reassigned_at` blocks a second hand-over; if the second rep is also silent nothing moves the
   lead again (it escalates, it is not reassigned).
3. **Reassign is by time since arrival, not by time since the owner was told.** A lead assigned late in the shift counts its whole age.
4. **Capacity counts every open lead the same.** A hot overdue lead and a parked one weigh one each; the cap and the balance
   do not see urgency.
5. **Capacity is per person, not per team or per project.** The spec says team and capacity; teams exist only as project membership.
6. **No manager-facing proof of fairness.** `lastWhy` is written on the lead's story, but there is no screen that shows load
   per person against weight over a period (`/sales/capacity` shows current open, stalled, overdue).
7. **Imported history is counted as load.** `openCounts` uses closed-status only; imported history is not excluded, which
   inflates a person's load (contrast `LeadCounters::liveSql()`, which first-contact metrics use).
8. **Work queue total has no list.** `remaining` on `/work/next` is the ranked queue (open, minus leads the journey still nurtures
   unless hot, priority or qualified). No `?view=` reproduces it, so its number cannot open an equal list. The queue chip now shows
   `shown/total`; a named view for it is the proper fix.

## Numbers on Work, checked
- Pulse tiles (uncontacted, first contact overdue, follow-ups overdue, hot) come from `LeadCounters::tally` and link to the
  matching `?view=`; `WorkScreensAgreeTest` pins them to the lists (two workspaces).
- The reached ring is measured on live leads (`open_live`), fixed in the Work PR.
- The `automated` tile is a count of nurturing leads with no list behind it (gap 8 applies).

## Closed without a migration (branch `fix/m5-assignment-gaps`)
- Gap 7: `WorkloadBalancer::openCounts` skips imported history. Test: `WorkloadBalancerTest` (a rep with six archived leads and one live lead is not busier than a rep with three; a second workspace sees none of it).
- The `automated` tile is a named rule (`LeadCounters` `automated`, view `automated`) and opens `/leads?view=automated`. Test: `WorkAutomatedTileTest` (number equals list length, two workspaces).
- Gap 8: `remaining` stays the ranked window the screen draws from. The queue chip names the shown part against the total; a view that reproduces the ranking would need the ranker in SQL, so it is left as is on purpose.

## Needs the owner's decision (each needs a migration, none built)
1. **Observed presence (gap 1).** Needs a `last_seen_at` on users (or a sessions read) and a threshold in settings. Decision: how many minutes without activity make a rep "away" for assignment, and whether a manager can override.
2. **Reassign more than once (gap 2).** Needs a count and a log in place of the single `sla_reassigned_at`. Decision: the maximum number of hand-overs, and whether the last one goes to a manager instead of another rep.
3. **Time since the owner was told (gap 3).** Needs `assigned_at` on leads. Decision: the clock for the reassign rule starts at assignment, not at arrival.
4. **Capacity by urgency (gap 4).** Needs a weight per urgency in the workspace settings. Decision: weights (for example hot overdue counts as two) and whether the cap uses them.
5. **Team or project capacity (gap 5) and a fairness screen (gap 6).** A team table or a per-project cap, and a period report of load against weight. Decision: whether teams exist beyond project membership.
