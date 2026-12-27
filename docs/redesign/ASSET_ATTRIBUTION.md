# Asset attribution (content per lead)

Contract for the ad page (read after #1022) and for anything that shows a video or an image with its leads.

## Storage

`leads.asset_external_id` (string 191, nullable) with index `(tenant_id, asset_external_id)`. Migration
`2027_01_02_100000_add_asset_external_id_to_leads.php`: additive, nullable, `down()` drops the index and the column.
It holds the provider's id only, never a name, a url or customer data.

## Where the value comes from

Only from the lead's own source payload, at creation (`LeadIngestionService::create`), through
`AttributionKeys::asset()`. Accepted keys, folded for case and spelling: `asset_id`, `creative_asset_id`, `video_id`,
`image_id`, `image_hash`, `media_id` (top level, answer lists or nested). `creative_id` stays an **ad** id.
Nothing is inferred from a name, a url or a position, and **no row is back-filled**: an older lead that never carried the
id stays null.

## How it is read

The `content` step of `AdHierarchy` is `coalesce(creative of the lead's ad, leads.asset_external_id)`:

- `GET /ad-hierarchy?level=content&hier[...]` returns one row per content id plus a `none` row (`id: null`, state shown
  as a dash with its reason). Each row's `leads` equals the length of the list its `href` opens
  (`/leads?hier[content]=<id>`); the row `href` and `AdHierarchy::apply` use the same SQL expression.
- `GET /ad-hierarchy/path?hier[content]=<id>` (#1051) gives the lead-to-sale strip of one asset.
- A lead's own chain (`AdHierarchy::chain`) shows the content step as native when either source names it.

Absent is a dash, never `0`: a source that sends no asset id lands in the `none` row, not in an invented asset.

## Isolation and privacy

The expression carries its own tenant predicate; another workspace's leads with the same asset id are never counted
(`AssetAttributionTest`). The content rows carry ids and counts only, no name, phone or email.

## Tests

`backend/tests/Feature/AssetAttributionTest.php`: key extraction, two workspaces, row = list, no personal data,
migration down/up. The webhook test needs PHP 8.4 (the local 8.3 readonly-queue failure is unrelated).
