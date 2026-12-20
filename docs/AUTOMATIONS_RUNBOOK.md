# Automations runbook

**Model:** trigger → conditions (all / any) → actions, each with an optional delay; business hours and quiet hours per
workspace timezone; "unless replied" and stop-processing guards; a per-lead depth limit stops loops.

## Triggers
lead created / updated (stage changed) / assigned / qualified / replied / no reply / interest changed / score changed /
outcome recorded / appointment created / **reservation created** / won / lost / SLA breached / re-engaged / email opened or
clicked / file opened / sheet row / call completed.

## Actions
send WhatsApp (approved template outside 24h), send email, send brochure/file (signed link), create follow-up, assign,
change stage, add tag, notify user/manager, schedule call, send webhook — see Automation Centre for the live list.

## Stop conditions (built in)
A lead stops receiving automated messages when they reply (human conversation takes over), a person writes by hand
(human takeover pause), a visit or reservation is created, the lead is won or lost, or the channel is opted out /
suppressed / invalid / bounced.

## Default nurture journey
Installed on every workspace and editable: immediate welcome → 15 min → 1 day → 2 days, inside business hours, one
message per step, no step after a reply.

## Debugging a lead
Lead page → Automation trace shows each rule that matched, skipped (and why) or acted. The rule simulator replays a rule
against past leads without sending anything.

## Why coverage is low, and what to check
Coverage counts leads that automation reached with a message that did not fail. The journey rules install **switched
off** on every workspace; a workspace that never switches them on has coverage near zero by design. Next, a message that
fails (platform mail authentication, WhatsApp template not approved, a number with no consent) counts against the
delivery-health ring, never for coverage. Read the reason per failure in Automation → History → Failed.

One-click templates (installed switched off): intake with complete contact, no-reply cadence (day 1, day 3), stage on
reply, stage on appointment, agent for leads waiting for a person, and dormant revival (recommend mode: each message
waits for a person's approval).

The workload share and minutes saved are estimates from the action log and `platform.manual_action_minutes`; with no
data they read "—".
