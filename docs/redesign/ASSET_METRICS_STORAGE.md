# Asset metrics storage (M4 owns the migration, M3 syncs into it)

Migration `2027_01_01_100000_add_reach_and_video_metrics_to_metric_snapshots.php`: additive, nullable, no back-fill, with `down()`.

Table `metric_snapshots` (one row per level, entity and day) gains:

| Column | Type | Meaning |
|---|---|---|
| `reach` | unsigned bigint null | the platform's distinct people for that day. Never summed across days or platforms |
| `frequency` | decimal(8,3) null | impressions per person, same day, same platform |
| `video_views` | unsigned bigint null | views by the platform's own definition. Additive over days |
| `video_p25`, `video_p50`, `video_p75`, `video_p100` | unsigned bigint null | watched to 25/50/75/100 percent. Additive over days |
| `video_avg_watch_seconds` | decimal(8,2) null | average watch time that day. Not additive |

Rules for writers: `CampaignSyncer::optional()` writes a key only when the adapter row carries it (`array_key_exists` and not null); a missing key stays NULL. A reported zero is written as 0. Do not write 0 for "not reported".
Rules for readers: absent is shown as a dash. Reach is read as one platform's value for one day (`CreativePerformance` returns the latest day as `reach.{date,value,frequency}`), never a total across platforms. Video counts are summed with SQL `sum()`, which stays NULL when no row had a value.
Not stored here (M3 adds, on top): geography, placement, device and demographic breakdowns, and per-asset claims.
