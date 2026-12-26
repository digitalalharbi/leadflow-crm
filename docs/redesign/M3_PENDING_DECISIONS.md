# M3 pending owner decisions

| Decision | State | Note |
|---|---|---|
| Alert when a source goes late or silent | Pending, not built | `leadflow:watch-connections` warns only about expiry. A late or silent source alert is a new notification to admins; not added before the owner decides. |
| Push-source silence threshold on the home screen | Changed in #917 | 3 days became 7 days, to match the sync board and the integrations cards (`SyncHealthBoard::PUSH_SILENT_DAYS`). The owner confirms or changes it at merge. |
