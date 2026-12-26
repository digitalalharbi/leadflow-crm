# عقد الاكتشاف والتنبيه (M9 مع M6)

الحالة: مقترح من M9، لم يؤكده M6 بعد. عدّله هنا عند الرد.

| من | ماذا |
| --- | --- |
| M9 (AnomalyDetector) | يكتب نتيجة واحدة لكل (kind, subject, detected_on) على بيانات الأمس المكتملة. لا يمنع التكرار بين الأيام ولا يصعّد. |
| M6 (AlertLedger) | التهدئة، التصعيد مرة واحدة، الإغلاق عند التعافي، والإشعار نفسه. |

شكل النتيجة: Anomaly->context['frame'] = period{from,to}، scope{kind,name}، confidence (high|medium|low|null)، evidence{observed,expected,sample}، action، link.

- مفتاح التهدئة المقترح: anomaly:{kind}:{subject}:{project_id|0}.
- التعافي: يوم مكتمل شغّل فيه الكاشف ولم تخرج النتيجة.
- الرابط في الإشعار هو frame.link فقط، والرقم في النتيجة يساوي طول القائمة التي يفتحها (AnomalyRulesTest).
- لا أحد منهما يرسل لعميل أو ينفق أو يغيّر صلاحية؛ ذلك ينتظر موافقة داخل مهتم (RecommendedActions).
- لا أرقام إنفاق تذهب لنموذج قبل قرار المالك (RoutineModelPolicy).
