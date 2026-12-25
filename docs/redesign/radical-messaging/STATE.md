# M6 messaging lane — resume state

Branch family: `feat/radical2-messaging*`. Status words per CLAUDE.md; nothing here is LIVE_VERIFIED.

## Merged
- #591 communications centre (decision cards, approvals queue, card-logic conversations) — merged into develop.

## Open (this branch)
- Slice 2: inbox desktop split (list | thread | context), phone list -> thread -> context flow, send-state chips
  (queued/accepted/delivered/read/failed/unknown; unknown is never resent), shared `BoardCard` for centre + approvals,
  tests for every new board. Screenshots in this folder (390 and 1440, fixtures labelled `(fixture)`).

## Next
1. WhatsApp channel centre + template library over #578-#583 (reuse ChannelStateStrip / WhatsappTemplatesPanel), WhatsApp campaign funnel (unknown stays unknown, link clicks are not messages).
2. Email performance board + mailbox status in the delivery tab; campaign builder and approval-gated sequences.
3. Notifications centre (works without SMTP/WhatsApp).

## How to take screenshots here
System chromium: `/usr/bin/google-chrome` with `--no-sandbox --disable-dev-shm-usage --disable-gpu`, playwright-core `executablePath`;
own DB, `php artisan serve --port 87xx`, `VITE_PROXY_TARGET=... npx vite --port 58xx`; one viewport per browser launch (the machine is short of memory).

## Update
- Slice 2 open as PR #624 (head f582b116): inbox split, context panel, send-state chips, BoardCard migration.
- Not started: slice 3 (WhatsApp centre, template library view, WhatsApp funnel), slice 4 (email performance board, mailbox status, approval-gated campaign builder), slice 5 (notifications centre).
- /tmp/heavy.lock was held by a leaked vite child of another lane's links_shots.sh, so queued jobs never started; one job ran unlocked while load was ~0.

## Update 2
- #626 (slice 3, base feat/radical2-messaging): WhatsApp centre tab + `/communications/funnel` + ChannelFunnelBoard. Backend ChannelFunnelTest 6 pass.
- #627 (slice 4, base slice 3): email performance + mailbox status in the delivery tab.
- #628 (slice 5, base slice 4): card-logic notification centre + channel truth chips. Funnel period passes from the delivery board (period prop) landed in this branch.
- Screenshots `after3-*` (390 and 1440): whatsapp tab, delivery tab, notifications, inbox. Fixture workspace, so funnels are empty and mailboxes are not connected.
- Not built: approval-gated multi-step sequences (needs a new table; prefix 2026_12_27_30), notification project filter, unified timeline with actions, smart strip with SLA/closed/approval counts and project/owner/period filters.
