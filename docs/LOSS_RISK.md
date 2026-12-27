# Loss risk — the written contract

`App\Domain\Insights\LossRisk` says who is about to be lost, from facts the workspace already holds. It is computed
inside the system only: nothing is sent to a model, nothing is sent or changed by it.

## Signals

| kind | what it saw | rule (one definition) | list the number opens | recommended action |
|---|---|---|---|---|
| `first_reply_late` | no first contact past the workspace's target | `LeadCounters` `awaiting_contact` | `/leads?view=awaiting_contact` | `call_now` |
| `customer_waiting` | the customer wrote last, nobody answered | `LeadCounters` `reply_waiting` | `/leads?view=reply_waiting` | `reply_now` |
| `follow_up_overdue` | a follow-up date has passed | `LeadCounters` `overdue` | `/leads?view=overdue` | `call_now` |
| `stage_stalled` | the stage has not moved | `LeadCounters` `stalled` | `/leads?view=stalled` | `review_stage` |
| `no_answer_48h` | we wrote, no answer in two days | `LeadCounters` `no_reply_48h` | `/leads?view=no_reply_48h` | `try_another_channel` |
| `visit_missed` | a visit marked no-show in the last 14 days | appointments `status = no_show` | `/appointments?status=no_show&from=&to=` | `rebook_visit` |

## Shape

`{kind, reason, evidence{count, open}, sample, confidence, link, action, automatic:false}`

- `count` is the length of the list at `link` (tested: each signal against its list, per signal).
- `sample` is the number of open leads; `confidence` is `low` under 15, `medium` from 15, `high` from 50. No open leads: no
  signal at all (and no confidence to state).
- A rule with nothing to show is absent from the answer. It is never a zero, and screens show a dash for what is absent.
- `automatic` is always `false`. `action` is a recommendation: carrying it out is a proposal a person approves inside Mohtam
  (the recommended-action contract, `ActionGateway` for anything that reaches a customer, spends, or changes access).
- `forLead(lead)` returns the kinds that apply to one lead by the same predicates, so a lead is in a count if and only if it
  is in that list.

## Isolation and privacy

Every read runs under the workspace's tenant scope; `LossRiskTest::test_another_workspaces_leads_and_visits_never_count`
proves one workspace does not move another's numbers. Evidence is whole counts; no spend, no name, no phone.

Status: `IMPLEMENTED_NOT_VERIFIED` (service, tests and this contract; no screen yet).
