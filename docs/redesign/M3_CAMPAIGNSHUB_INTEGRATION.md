# Mohtam and CampaignsHub — recommendation (short)

Status: recommendation, nothing built. The CampaignsHub checkout the brief names (`~/Developer/CampaignsHub`) is not on this
machine, so this is written from what Mohtam already contains and from `docs/UPGRADE_PROGRAM.md`'s own read of CampaignsHub.
Check the CampaignsHub side before building.

## The split that avoids two systems doing one job

| Owns | Mohtam | CampaignsHub |
|---|---|---|
| The person: lead, phone (one key), conversation, stage, lost reason, sale | yes | no |
| Confirmed outcomes (qualified, appointment, won) | yes: `Conversions` ledger with consent | reads them |
| Ad account truth: spend, impressions, clicks, platform-side conversions, budgets, caps | no (hand-entered `campaign_spend` and a lighter sync) | yes |
| Optimisation, pacing, automation rules on ad spend | no | yes |

Rule: the platform's own numbers and Mohtam's confirmed numbers are never added together or mixed in one figure. They sit side
by side, each labelled with its source, which is how the store classification in CampaignsHub already treats them.

## Two links, both on mechanisms that already exist

1. **Spend into Mohtam, read-only.** A workspace admin enters a CampaignsHub read token in the integrations centre (one card,
   like a sheet source). A daily job writes `campaign_spend` rows per campaign and day, marked `source = campaignshub`, never
   overwriting hand-entered rows. Cost per qualified lead and cost per sale then appear where spend exists and show a dash where
   it does not.
2. **Confirmed outcomes out to CampaignsHub.** Mohtam's outbound webhooks (`WebhookSubscription`) already carry events with a
   signature. A `lead.qualified` and `lead.won` event, keyed by campaign id and project, lets CampaignsHub show what each
   campaign produced beyond the platform's own pixel, without Mohtam holding any ad-platform budget logic.

## What not to do

- Do not copy CampaignsHub's budget, pacing or rules into Mohtam.
- Do not send customer names or phones to CampaignsHub: campaign id, project, stage and counts are enough.
- Do not store a CampaignsHub token in a file; it lives encrypted on the integration row like any other credential.

## Open decisions for the owner

- Whether workspaces of Mohtam map one to one to CampaignsHub workspaces (needs a stable id on each side).
- Whether link 1 or link 2 comes first; link 2 needs no new credential and is the smaller step.
