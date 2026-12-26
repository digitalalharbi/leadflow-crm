# M7 product audit — customer entry point (links, forms, public pages)

Scope: sections 2, 5 and 10 of MOHTAM_FULL_TRANSFORMATION.md. Status words follow the repository vocabulary. "Real" means the screen reads the server and the server computes the number; nothing here was seen on production.

| Area | Real from UI to server? | State | Evidence | Priority / depends on |
| --- | --- | --- | --- | --- |
| Links centre (period vs previous, funnel, unknown apart) | Yes: `GET /tracking/centre` over `LinkAnalytics` | Built, IMPLEMENTED_NOT_VERIFIED | `LinkCentreTest` | done (#605, #715) |
| Unknown leads base | Yes, `LeadCounters` `attribution_eligible` | Built | `LinkCentreTest` | done (#715) |
| Source with no tracking link, one action | Yes (`unknown.sources`) | Built | `LinkCentreTest` | done (#715) |
| Link figures are all-time, board is per period | Labelled "all time", not unified | Partial | `alltime-*` pill | P2: per-link period figures need a server change |
| Link rows, source detail sheet | UI only over existing figures | Built on `CompactRow` | LinksBoard tests | done (#730) |
| Forms list | Yes (`landing-forms`) | Rows built | FormsPanel tests | done (#730); detail sheet for forms: missing |
| Form to lead, one customer, source kept | Yes | Proven | `FormToReportJourneyTest` (this PR) | done |
| Re-sent submission: no second lead, no second alert | Server dedupes by submission id and phone | Lead side proven; alert side asserted as "unchanged" only | same test | alert delivery needs CI on PHP 8.4 (local 8.3 cannot run queued listeners) |
| Attribution kept when capture fails | Unknown | NOT AUDITED | none | P1 |
| Duplicate messages on resend (WhatsApp/email) | Unknown | NOT AUDITED | none | P1, depends on messaging lane |
| Attribution, destinations, QR, health tabs as compact rows | UI only | Missing (still old boards) | none | P2 |
| Public pages `/p /l /r /reports/share` | Yes | Chrome-free by decision (owner, 26 Dec) | App.tsx | none |
| Marketing pages | Yes | Shared header/footer | `publicChrome.test.ts` | none |
| Report/links duplication | Unknown | NOT AUDITED | none | P2 |

Isolation proof for this work: `LinkCentreTest` and `FormToReportJourneyTest::test_another_workspace_sees_none_of_it`.
