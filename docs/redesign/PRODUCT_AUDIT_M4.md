# Product audit, M4: Marketing Intelligence (section 5)

Read from the code on `origin/develop` at 175291df, 26 Dec 2026. "Real" means UI to server to data, not a display. Nothing here was run against Nasl or Rawaq.

| Capability | State | Where | Gap and next step |
|---|---|---|---|
| Lead sources, campaigns, ads, content as one chain | Partial | `ProjectLeadSources` (sources), `/campaigns`, `/creatives`, project files | Four screens, no single path from a source to its campaigns to its ads. Needs a drill from a source row to the campaigns and creatives of that platform. Not started |
| Journey from source to conversion | Real | `LeadFunnel`, `SourceAttribution`, `/reports` marketing-sales | One funnel rule everywhere (`LeadFunnel::counts`) |
| One UTM, campaign id and platform vocabulary | Partial | `PlatformCapabilities::sourceOf` (aliases), `LeadOrigins`, tracking | Tracking and home merge aliases (snap, snapchat; facebook, instagram into meta). `SourceAttribution` (reports, digest) still groups the raw `leads.platform`, so snap and snapchat read as two rows there. Next: group through `sourceOf` and keep the name leads use most, as home does |
| "Unknown" source | Partial | `SourceAttribution`: no platform becomes `unknown` | Honest, but it hides the reason (no UTM, no click id, a bare form). `LeadOrigins` already names five classes; the report row should link to them |
| Quality per source / campaign / content | Partial | `CampaignQuality` (campaign), `SourceAttribution` (source) | Per content item (creative, page) is not computed from leads. Not started |
| Cost per qualified, opportunity and sale | Real, gated | `CampaignMetrics` | A dash when no spend is synced (`spend` null), never zero. Cost per opportunity needs an opportunity stage definition: not done |
| Marketing against sales | Partial | `marketing_sales` report section | Side by side by platform; no rep-level view of the same sources |
| Sources that bring unqualified leads | **Done in this PR** | `SourceQualityList` | Flag is against the workspace's own qualified rate, needs 10 or more leads |
| Why campaign leads were lost | **Done in this PR** | `SourceAttribution` rows carry `lost` and the top three `lost_reasons` | Per campaign (not per source) still missing: needs the same grouped query over `campaign_ref_id` |
| Platform numbers apart from confirmed ones | Real | `ConversionHealth`, `confirmed` blocks, store figures apart | Verified by reading, not by a journey test |
| Send confirmed conversions to platforms | Real, awaiting credentials | `ConversionExport`, `/tracking` | `AWAITING_CREDENTIALS` per platform |
| Cards where a list serves the decision | Partial | Projects, sources, files, derived campaigns are rows (#734, #744, #746, #728) | Creatives stay cover cards by decision |

Order of value: (1) group `SourceAttribution` through `sourceOf` so every surface counts one source once; (2) lost reasons per campaign; (3) quality per content item; (4) the source to campaign to ad drill. Only the two lines marked "Done in this PR" are built here.
