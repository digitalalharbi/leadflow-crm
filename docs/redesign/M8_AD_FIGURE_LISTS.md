# مؤشرات الإعلان: أيها يفتح قائمة عملاء وأيها لا (13 مؤشرًا)

`/api/v1/ad-kpis` يعيد لكل حملة أو مجموعة أو إعلان حقل `lists` بروابط الرقمين اللذين هما عملاء عندنا. الاختبار `AdFigureLinksOpenTheirListsTest`: الرقم = `meta.total` لقائمته على المستويات الثلاثة، ومساحة ثانية لا تدخل.

| المؤشر | قائمة؟ | السبب |
|---|---|---|
| leads | نعم `lists.leads` | `/leads?{campaign_ref\|ad_set_ref\|ad_ref}[]=<uuid>&date_from&date_to` (أضيف `ad_set_ref`) |
| qualified | نعم `lists.qualified` | الرابط نفسه مع `funnel=qualified` |
| spend, cpc, cpm, cpl, cost_per_qualified | لا | مبالغ ونسب مالية من لقطات المنصة |
| impressions, clicks, ctr | لا | أرقام المنصة، لا عملاء عندنا |
| platform_leads | لا | ما تدّعيه المنصة، منفصل عمدًا عمّا وصلنا |
| reach, frequency | لا | غير متاحة من المنصة ولا تُجمع عبر المنصات (تظهر «—») |

الواجهة: لا شاشة تقرأ هذه الأرقام كرابط اليوم، فلا يظهر رقم منصة كأنه قائمة. من يضيف عارضًا يستخدم `lists` فقط.
