# سجل المؤشرات: أيها له قائمة وأيها بلا قائمة، ولماذا

المصدر: `KpiRegistry::all()` على develop (54 مؤشرًا). الإثبات: `EveryKpiMatchesItsListTest` (PR #1008) يقارن كل مؤشر له رابط قائمة بـ`meta.total` لقائمته على مساحة متنوعة البيانات، ويتأكد أن مساحة ثانية لا تتأثر.

| الفئة | العدد | رابطها | الرقم = القائمة؟ |
|---|---|---|---|
| وجهات `LeadViews` (needs_human وhot وoverdue وغيرها) | 30 | `/leads?view=<مفتاح>` | نعم، باختبار #1008 |
| محاولات التواصل (`attempted`, `unattempted`, `reached`, `attempted_in_target`) | 4 | `/leads?contact=<مفتاح>` | نعم |
| درجات القمع (`contacted`, `qualified`, `interested`, `visit`, `reservation`, `won`) | 6 | `/leads?funnel=<درجة>` | نعم |
| `won_revenue` | 1 | `/leads?funnel=won` | القائمة هي العملاء المكسوبون، والرقم مجموع قيمهم لا عددهم: لا مقارنة عدد |
| مؤشرات الإعلان (`ad_*`) | 13 | `/campaigns` | لا قائمة عملاء، والسبب لكل مؤشر أدناه |

## مؤشرات الإعلان بلا قائمة عملاء
| المؤشر | السبب |
|---|---|
| `ad_spend`, `ad_cpc`, `ad_cpm`, `ad_cpl`, `ad_cost_per_qualified` | مبالغ ونسب مالية من لقطات المنصة، لا عدد عملاء |
| `ad_impressions`, `ad_clicks`, `ad_ctr` | أرقام المنصة نفسها، لا عملاء عندنا |
| `ad_platform_leads` | ما تدّعيه المنصة، ومنفصل عمدًا عما وصلنا |
| `ad_reach`, `ad_frequency` | غير متاحة من المنصة ولا تُجمع عبر المنصات (قيمة غائبة «—») |
| `ad_leads`, `ad_qualified` | لها قائمة عبر `campaign_ref[]` و`funnel=qualified`، ويثبتها `ExternalAdFiguresEqualInternalEqualListTest` (#1043) |

## المؤشرات الآمنة للرابط الخارجي
`external_safe` (PR #1036) يُقرَّر لكل مؤشر، ويفشل `KpiRegistryTest` لأي مؤشر غير محسوم، أو مالي معلَّم آمنًا. تماثل الداخلي = الخارجي = القائمة: #1040 (القمع) و#1043 (الإعلان).
