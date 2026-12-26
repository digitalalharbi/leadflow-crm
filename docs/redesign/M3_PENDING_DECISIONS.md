# M3 pending owner decisions

| Decision | State | Note |
|---|---|---|
| Alert when a source goes late or silent | Pending, not built | `leadflow:watch-connections` warns only about expiry. A late or silent source alert is a new notification to admins; not added before the owner decides. |
| Push-source silence threshold | Decided by the owner, built in #917 | Not a fixed 7 days. `SilenceThreshold`: the owner's own `silent_after_hours` on the source, else five typical gaps measured from the last 30 days of arrivals (floor and cap per source type), else a per-type default when fewer than 5 arrivals. The sync board, integrations cards and the home data-quality list all read `SyncHealthBoard::isSilent`. The daily digest still uses its own one-day rule and is the one screen not yet on it. |
| Ad platform apps (Meta, TikTok, Snapchat, Google Ads, LinkedIn) | Pending, owner only | Every ad channel reads AWAITING_CREDENTIALS until the owner registers each platform's app and enters its id and secret in the console. No ad connection is made or tested before that. |
| Test workspace for history import | Pending, owner only | History import (dry-run, approval, rollback) is closed until the owner names an isolated test workspace in `HISTORY_IMPORT_WORKSPACES`. Nasl and Rawaq are never used. |
| Platform-side counts ("what the platform holds") | Pending, needs the keys above | `platform_count` stays "awaiting credentials" until a real connection can be asked. |
| Ad conversions upload and ad-side reconnect proof | Pending, needs the keys above | Marked AWAITING_CREDENTIALS in the capability matrix; not VERIFIED until a real round trip. |
