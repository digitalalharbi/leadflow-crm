# Template replies — the written contract

`App\Domain\Messaging\ReplyDrafts` drafts a reply to one customer from the workspace's own saved messages and holds it
for a person's approval. `POST /api/v1/leads/{uuid}/template-reply` files it. (The older `reply-draft` route asks an AI
model to write free text; this one never does, and nothing here leaves the system.)

## What it does

1. Picks the channel: the one the customer last wrote on; otherwise WhatsApp when allowed; otherwise email. A channel the
   customer opted out of (`whatsapp_opt_out_at`, `email_opt_out_at`), a bounced address or a missing number or address is
   never chosen. Nothing allowed: `status: none, reason: unreachable`.
2. Picks the saved message with `TemplatePicker`: `welcome` for a customer nobody has contacted, otherwise a follow-up
   purpose, project and language first. None found: `status: none, reason: no_template`. A text is never invented.
3. Fills it with `TemplateRenderer`. A placeholder nothing honest can fill is removed, never sent; `dropped` lists them so the
   approver sees it. If a `{{` would remain, no draft is filed (`empty_after_filling`).
4. Files one row in the automation history (`needs_human`, mode recommend, `trigger = reply_draft`), the same row an
   assistant's proposal makes. Asking twice returns the same row.

## What it never does

- It does not send. A person with the right to decide approves it in the history (`/automation/history/{id}/approve`), and
  only then does the executor send, through the same guardrails (opt-out, quiet hours, duplicate, channel health), which
  are checked again at send time.
- It does not use a model, and it does not send any customer, spend or commercial figure anywhere outside Mohtam.

## Who may ask

Whoever may update the lead: a rep only for a customer they own (another rep's customer answers 404/403), a manager for any
customer they see, never an outsider. Another workspace's customers and saved messages do not exist for the caller.

Status: `IMPLEMENTED_NOT_VERIFIED`: service, route, tests and this contract; no screen yet.
