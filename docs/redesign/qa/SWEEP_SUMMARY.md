# QA sweep summary (M10)

Build: develop 5613c2ad, `vite build` served by `vite preview`, own API and database, Chromium only (WebKit and Firefox cannot be
downloaded here; CI is their arbiter). Roles, routes and states come from the router inventory (180 matrix rows). Run as one
(role, state, theme, locale, width) test per `/tmp/heavy.lock` acquisition (`scripts/qa-batches.sh`). Raw findings: `frontend/e2e/.qa-report/chromium.jsonl`
(not committed), summary: `npm run qa:report`.

## Done in this pass

| Run | Hard | Soft | Page scrolls sideways |
| --- | --- | --- | --- |
| admin, light, ar, normal, 390 | 28 | 127 | no route |
| admin, light, ar, normal, 1440 | 3 | 72 | no route |

Not run yet in this pass (queued in `qa-batches.sh`, status in `/tmp/qa_batches.status`): 320, 768, 1024, dark, en, the other nine roles, and the
loading/error/empty/stress states. This file says what ran; it is not the full matrix.

The earlier pass (before the measure fixes) reported 1024px sideways scroll on every workspace route from the account menu and 890 hard findings, most of them
false positives of the measure (sr-only text, `{{name}}` inside template editors). The shell overflow is gone on this build; the measure is corrected.

## Hard findings by owner (390px, admin)

- Tap targets under 24px tall, inline links and chips: /my-day, /tasks, /data-quality (sales lane); /projects and seven project tabs (workspace lane, PR #644 adds min-h-7); /integrations provider chips (integrations lane); /inbox and /emails delivery tab `mailbox-connect` and /notifications `nc-setup`, `notification-open` (messaging lane); /automation rule matches (automation lane); /settings tabs (admin lane).
- Ellipsis without a full name in `title`: /automation (status span, routine lines), /tracking health tab heading, /integrations feedback tab, /readiness, /settings/profile (session user agent), and at 1440 /work queue reasons.

The "clipped span" on /leads at 390 reported earlier is `span.sr-only` (1x1px) inside the brand link: a measure false positive, fixed in measure.ts, not a visual defect (`leads-390-brand-span.jpg`).
`/reports` did not crash in a quiet probe (`reports-390.jpg`); the earlier crash happened under shared-machine memory pressure with the unbundled dev server, and is not reproduced on the preview build.

## E2E on main

See `E2E_MAIN_FAILURES.md` (PR #622).
