# عقد الاكتشاف والتنبيه (M9 مع M6)

الحالة: متفق عليه بين M9 وM6.

| من | ماذا |
| --- | --- |
| M9 (AnomalyDetector) | يكتب نتيجة واحدة لكل (kind, subject, detected_on) على بيانات الأمس المكتملة. لا يمنع التكرار بين الأيام ولا يصعّد. |
| M6 (AlertLedger) | التهدئة، التصعيد مرة واحدة، الإغلاق عند التعافي، والإشعار نفسه. |

شكل النتيجة: Anomaly->context['frame'] = period{from,to}، scope{kind,name}، confidence (high|medium|low|null)، evidence{observed,expected,sample}، action، link.

- مفتاح الحلقة: budget_anomaly:{kind}:{subject} كما يمرّره keep() اليوم. لو أضيف المشروع للمفتاح يغيّر M9 النص في keep() ويحدّث M6 الإغلاق في commit واحد، ويُخبَر M6 قبل ذلك.
- التعافي: ImportantAlerts::closeQuietAnomalies (M6، PR #914) تغلق الحلقة حين لا توجد Anomaly بهذا (kind, subject) منذ أمس، من WatchTracking المجدول. لا حاجة لحقل أو استدعاء من M9.
- الرابط في الإشعار هو frame.link فقط، والرقم في النتيجة يساوي طول القائمة التي يفتحها (AnomalyRulesTest).
- لا أحد منهما يرسل لعميل أو ينفق أو يغيّر صلاحية؛ ذلك ينتظر موافقة داخل مهتم (RecommendedActions).
- لا أرقام إنفاق تذهب لنموذج قبل قرار المالك (RoutineModelPolicy).
