# M3 — قائمة المالك الموحدة: مفاتيح وصلاحيات وإعدادات وخطوات التفعيل لكل مصدر

أسماء فقط، لا قيم أسرار في أي ملف. الحالة بكلمات CLAUDE.md. لا شيء هنا `LIVE_VERIFIED`.

| المصدر | ما يلزم (أسماء) | أين يُدخل | خطوة التفعيل | الحالة |
|---|---|---|---|---|
| Meta | تطبيق Meta: معرّف التطبيق وسرّه؛ صلاحيات `ads_read` و`leads_retrieval` و`pages_*`؛ مراجعة وصول متقدم | لوحة المنصة | تسجيل التطبيق، إدخال المعرّف والسر، ثم ربط الحساب من مساحة العميل | AWAITING_CREDENTIALS / BLOCKED_EXTERNAL (مراجعة) |
| TikTok | تطبيق Business API: معرّف وسر؛ موافقة التطبيق | لوحة المنصة | نفسه | AWAITING_CREDENTIALS / BLOCKED_EXTERNAL |
| Snapchat | تطبيق Marketing API: معرّف وسر | لوحة المنصة | نفسه، ثم تسجيل ويبهوك النموذج | AWAITING_CREDENTIALS |
| Google Ads | Developer token، عميل OAuth (معرّف وسر) | لوحة المنصة | موافقة Google على الـtoken ثم الربط | BLOCKED_EXTERNAL |
| LinkedIn | تطبيق Marketing Developer Platform؛ `r_ads` و`r_ads_reporting` و`r_ads_leadgen_automation` | لوحة المنصة | موافقة المنصة ثم الربط | BLOCKED_EXTERNAL |
| X | تطبيق Ads API (مفتاح وسر OAuth 1.0a) + موافقة وصول | لوحة المنصة | موافقة الوصول ثم موافقة كل مساحة | BLOCKED_EXTERNAL |
| Google Sheets | عميل OAuth لـGoogle | لوحة المنصة | ربط حساب Google من المساحة | AWAITING_CREDENTIALS |
| واتساب | رمز ورقم وسر التطبيق (Meta Cloud) أو WSLA | إعدادات المساحة | إدخال القيم ثم اختبار الإرسال | IMPLEMENTED_NOT_VERIFIED |
| البريد (منصة) | `MAIL_PASSWORD` | الخادم فقط | تدوير كلمة المرور في Hostinger وملف البيئة | BLOCKED_EXTERNAL |
| صندوق Gmail/Outlook | عميل OAuth لكل مزود | لوحة المنصة | ربط من المساحة | AWAITING_CREDENTIALS |
| المكالمات (Twilio) | معرّف الحساب والرمز ورقم | إعدادات المساحة | إدخال ثم مكالمة تجريبية | IMPLEMENTED_NOT_VERIFIED |
| الموقع وصفحات الهبوط | لا مفاتيح | المساحة | نشر صفحة ثم نموذج تجريبي | موثّق بإثبات على الإنتاج (5 نوفمبر) |
| CRM خارجي | سر ويبهوك للمساحة (يظهر مرة)، ومفتاح توقيع اختياري (يظهر مرة، #980) | المساحة | إنشاء ويبهوك، إدخال العنوان والسر في الـCRM؛ للتوقيع: ترويستا X-Mohtam-Timestamp وX-Mohtam-Signature وIdempotency-Key (التفاصيل في M3_WEBHOOK_SIGNING.md) | IMPLEMENTED_NOT_VERIFIED |
| QR والروابط الذكية | لا مفاتيح | المساحة | إنشاء رابط من نوع QR | IMPLEMENTED_NOT_VERIFIED |
| مفتاح API | مفتاح بصلاحية `leads:write` | المساحة | إنشاء المفتاح (يظهر مرة) | IMPLEMENTED_NOT_VERIFIED |
| استيراد CSV (معاينة قبل التنفيذ، #992) | لا مفاتيح | المساحة | رفع الملف ثم `POST /imports/{id}/preview` يعطي الجدد والمعروفين والمكررين داخل الملف والفاشلين بأسبابهم دون كتابة | IMPLEMENTED_NOT_VERIFIED |
| استيراد السجل | `HISTORY_IMPORT_WORKSPACES` = مساحة اختبار معزولة | الخادم | تسمية المساحة، بيانات مصنوعة فقط، لا نصل ولا رواق | BLOCKED_EXTERNAL |

## ملاحظات
- عتبة «ساكت» لمصادر الدفع ليست رقمًا ثابتًا: `SilenceThreshold` (رقم المالك لكل مصدر، ثم معدل الوصول، ثم افتراضي النوع).
- مراجعة كل مصدر (ربط، استقبال، مزامنة، استدراك، مطابقة، أخطاء) في `M3_CONNECTOR_CAPABILITIES.md`؛ لا يُعدّ موصل أو شاشة دليل نجاح.
