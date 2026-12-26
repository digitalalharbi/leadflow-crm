# M2 open gaps inventory (companion to PRODUCT_AUDIT_M2.md in #772)

## Open gaps inventory (26 Dec, after #743 merged)

| Gap | State | Why not closed here | Next safe step |
|---|---|---|---|
| `default` queue: 27 jobs, 39 days old | Visible: the platform console shows depth, oldest age, oldest class (`oldest_job`) and attempts (#743). Not resolved | Discarding or replaying old jobs changes customer data or sends messages; it needs the owner's decision per class and a dry run first | Read the class from the console; if it is a sender, expire it; if idempotent, replay on a test workspace first. A discard action must be owner-approved and audited in the platform trail |
| Custom-role permissions | `message-campaigns` gate agreed with the controller (#766, closes, no widening) | Other `alsoGrantedBy` entries not re-read | Read each `alsoGrantedBy` path against its controller guard with a custom role based on sales |
| Company audit trail | Real; filter is by server-side summary only | Low value change | Filter by action key and actor |
| Isolation of new paths | Tested: `PlatformOwnerJourneyTest`, `WorkspaceActivityTest`, `SetupChecklistTest`, `CampaignsGateAgreesTest`, each with two workspaces | `/creatives` ad isolation gap named by the owner is not mine | Owner's lane: creatives |
| Team goals | Workspace-level goals exist in #770 (`user_id` null) | No team concept below workspace | Needs a team model first |
