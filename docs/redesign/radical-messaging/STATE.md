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
