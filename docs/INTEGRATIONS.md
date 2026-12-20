# Integrations

## Contract

Every lead source implements one interface:

```php
interface LeadProviderInterface
{
    public function key(): string;
    public function toIncomingLead(array $payload, ?Integration $i = null): IncomingLead;
    public function isConfigured(?Integration $i = null): bool;
    public function fetch(Integration $i): array;      // push-based providers return []
    public function requiredCredentials(): array;
}
```

Adding a source means writing one class. Nothing downstream changes, because
everything converges on `IncomingLead` before the ingestion service sees it.

## The pipeline

```
Provider payload
   │
   ▼  provider->toIncomingLead()   field mapping + aliases
IncomingLead (canonical DTO)
   │
   ▼  LeadIngestionService
   ├─ normalise phone to E.164
   ├─ validate (needs a phone or an email)
   ├─ duplicate check on (tenant_id, phone_normalized)   ← row lock
   ├─ create  ──or──  re-engage existing
   ├─ record a lead_source_event (always, duplicate or not)
   ├─ assign (explicit → round robin → unassigned)
   ├─ log an activity
   └─ notify the assignee
```

The row lock matters: two webhooks delivering the same number at the same
moment cannot both create a lead.

## Providers

| Provider | Delivery | Credentials | Status without them |
| --- | --- | --- | --- |
| **Generic webhook** | push | none | Works today |
| **CSV import** | upload | none | Works today |
| Google Sheets | pull | `access_token` | Sandbox: returns no rows |
| Meta (FB + IG) | push or pull | `access_token` | Configuration required |
| TikTok | pull | `access_token`, `advertiser_id` | Configuration required |
| Google Ads | push | `google_key` | Configuration required |
| LinkedIn | pull | `access_token`, `account_id` | Configuration required |
| Snapchat | pull | `access_token`, `ad_account_id` | Configuration required |

A provider without credentials never throws. It reports "configuration required"
on the Integrations page and the rest of the product carries on.

## Capability matrix — what each platform really does (20 December 2026)

Written from the code, not from the platform's brochure; the same matrix is `App\Domain\Integrations\IntegrationCapabilities`,
served at `GET /integrations/capabilities` and drawn as small icons on the Integrations page and in the platform console.
A test pins it to the code (`IntegrationAppsAndCapabilitiesTest`). Words are those of `CLAUDE.md`; `—` means not offered
(with the reason). **No cell is `LIVE_VERIFIED`: no platform app has been registered and tried with a real account.**

| Platform | Approval (OAuth) | Lead pull | Webhook in | Periodic sync | History import | Results to platform | Reconnect |
|---|---|---|---|---|---|---|---|
| Meta | INV, AWAITING_CREDENTIALS until the app keys are in the console | INV (forms of the approved pages) | INV (`/integrations/meta/webhook`) | INV (leads every 5 min, campaigns hourly) | INV | INV (Meta events + offline pipeline) | INV |
| TikTok | INV, AWAITING_CREDENTIALS | INV (per instant-form page) | — platform does not push to us | INV | INV | INV (Events API + offline pipeline) | INV |
| Snapchat | INV, AWAITING_CREDENTIALS | INV | — | INV | INV | — no adapter | INV |
| Google Ads | INV, AWAITING_CREDENTIALS (needs the developer token too) | — Google pushes only | INV (shared `google_key` on the generic webhook) | INV (campaigns only) | — | — no adapter | INV |
| LinkedIn | INV, AWAITING_CREDENTIALS | INV (token entered by hand; not yet borrowed from the approval) | — | INV | INV | — | INV |
| X | — OAuth 1.0a keys are per workspace | — X Ads has no lead forms | — | INV (campaigns, hand-entered keys) | — | — | — |
| WhatsApp | — token per workspace | — | INV (Meta Cloud and WSLA webhooks) | — | — | — | — |
| Email | — | — | INV (inbound mailbox hook) | — | — | — | — |
| Website and forms | — | — | VERIFIED (published page, submission, lead, UTM, 5 Nov; `REQUIREMENTS_MATRIX.md` §32-39) | — | — | INV (page events) | — |

INV = `IMPLEMENTED_NOT_VERIFIED`: written and tested against faked responses only. Messaging for WhatsApp and email is INV too;
platform mail has failed SMTP authentication since 3 November (`BLOCKED_EXTERNAL`, owner: `MAIL_PASSWORD`, see `PROJECT_STATE.md`),
which a static matrix cannot know, so the dated record lives there and not in the cell.

## App keys in the console, and what a workspace does with them

The platform's own app (id and secret per platform) is entered once in the platform console, **Settings**; a company then
only approves, and pastes nothing. Rules in force:

- Secrets are encrypted at rest, applied to config, and never returned, logged or written to a file; the audit trail names
  the keys that changed (and `rotated` when a saved key was replaced), never a value.
- Per platform the console shows which required keys are still missing (`PlatformSettings::REQUIRED`), the return
  addresses to register, and the last answer of **Test**. Test asks the platform whether the saved app is its own with a token
  request that can only fail (unknown client versus bad code); it reads no company, account or lead and only a code word is
  remembered. TikTok offers no such call, so its test says `unchecked` rather than fine.
- A workspace has one connection per platform. An ad account approved in two workspaces is two rows, one per workspace
  (`unique(tenant_id, platform, external_id)`); campaigns, spend and leads are attributed to the workspace and project that
  synced them, and neither can read, change or disconnect the other's connection.
- A connection says when it needs approving again (`reconnect`: the grant ended, or the platform refused the token on the
  last read), and the card then offers one tap to do it.

## The generic webhook

The most important integration in the MVP, because it accepts anything.

```bash
curl -X POST 'https://api.example.com/api/v1/integrations/webhooks/<key>/leads' \
  -H 'Content-Type: application/json' \
  -H 'X-Webhook-Secret: <secret>' \
  -d '{"name":"سعود الحربي","mobile":"0512345678","city_name":"الرياض"}'
```

### Field mapping

Stored per integration as `jsonb`, `{ "incoming": "canonical" }`:

```json
{ "اسم_العميل": "full_name", "رقم_الاتصال": "phone", "المنطقة": "city" }
```

Common names are recognised without any mapping at all: `name`, `fullname`,
`الاسم`, `mobile`, `phone_number`, `الجوال`, `city_name`, `المدينة`, `campaign`,
`utm_campaign`, and more. Nested payloads are dot-flattened, and the leaf name is
also exposed — so `lead.phone` maps as `phone` without configuration.

### Defaults

```json
{ "platform": "tiktok", "source": "landing_page", "project_id": 3 }
```

Applied only where the payload left the field empty.

## Meta

Meta delivers `field_data` rather than a flat object:

```json
{ "id": "lead-99", "form_id": "f-1",
  "field_data": [
    { "name": "full_name",    "values": ["نورة الشمري"] },
    { "name": "phone_number", "values": ["+966512345678"] }
  ] }
```

`MetaLeadProvider` flattens that before the standard mapping runs. The `GET` on
the webhook path answers Meta's subscription handshake using `META_VERIFY_TOKEN`.

## CSV import

Upload → preview → map columns → validate → import → results.

The mapping step is pre-filled by matching headers against known names, including
Arabic ones (`الاسم`, `الجوال`, `المدينة`), so most files need one click. The
import runs on the queue, rows are processed individually, and a failed row is
recorded with its reason rather than aborting the file. The uploaded file is
deleted once processing finishes.

## Adding a provider

1. Extend `AbstractLeadProvider`, implement `provider()`
2. Override `aliases()` if the platform uses unusual field names
3. Override `toIncomingLead()` only if the payload is not a flat object
4. Implement `fetch()` for pull-based sources
5. List it in `ProviderRegistry::$map` and `connectable()`
6. Add `requiredCredentials()` and a `config/integrations.php` entry
7. Write a test using a captured real payload

Step 7 is what makes a provider trustworthy without live credentials.
