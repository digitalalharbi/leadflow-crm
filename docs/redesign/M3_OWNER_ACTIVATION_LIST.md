# قائمة تفعيل المالك لكل مصدر

مكتوبة من الكود لا من وعود المنصات. يحرسها `OwnerActivationListTest`: حالة كل صف وأسماء المفاتيح تُقارن بما يردّه `/integrations/capabilities` ومحدِّد التطبيقات `PlatformAppCatalog`. أسماء مفاتيح فقط، لا قيمة سر في أي ملف.

الحالات: `AWAITING_CREDENTIALS` ينتظر مفاتيح تطبيق المنصة في لوحة المنصة. `IMPLEMENTED_NOT_VERIFIED` مبني ومجرَّب بردود مزيّفة، لم يُجرَّب مع منصة حقيقية. لا شيء هنا `LIVE_VERIFIED`: لا تطبيق منصة سُجِّل ولا ربط حقيقي رُئي في المنتج. واستثناء واحد `VERIFIED` بدليل موثق: صفحة الهبوط ونموذجها (5 نوفمبر، `docs/REQUIREMENTS_MATRIX.md` §32-39).

## 1) ما يدخله المالك مرة واحدة في لوحة المنصة

| المنصة | المفاتيح (أسماء فقط) | ما يُسجَّل عند المنصة |
|---|---|---|
| `meta` | `meta.app_id`، `meta.app_secret`، (`meta.verify_token` للويبهوك) | تطبيق، عنوان العودة، عنوان الويبهوك، مراجعة الصلاحيات |
| `tiktok` | `tiktok.app_id`، `tiktok.app_secret` | تطبيق، عنوان العودة، مراجعة |
| `snapchat` | `snapchat.client_id`، `snapchat.client_secret` | تطبيق، عنوان العودة |
| `linkedin` | `linkedin.client_id`، `linkedin.client_secret` | تطبيق، طلب برنامج Lead Sync، عنوان العودة |
| `google_ads` | `google_ads.client_id`، `google_ads.client_secret`، `google_ads.developer_token` | عميل OAuth، رمز المطور، عنوان العودة |
| `google_sheets` | `google_sheets.client_id`، `google_sheets.client_secret`، (`google_sheets.picker_api_key`، `google_sheets.project_number` للمنتقي) | عميل OAuth، عنوان العودة |
| `x` | `x.consumer_key`، `x.consumer_secret` | تطبيق، عنوان العودة، وصول حساب مطور |
| `gmail` | `mailbox.google_client_id`، `mailbox.google_client_secret` | عميل OAuth، عنوان العودة، تحقق Google |
| `outlook` | `mailbox.microsoft_client_id`، `mailbox.microsoft_client_secret`، (`mailbox.microsoft_tenant`) | تطبيق، عنوان العودة |

## 2) كل مصدر: ما تدخله المساحة، وما أُثبت

العمود الثاني هو الحالة كما يقرأها الكود قبل إدخال أي مفتاح. «مزيّفة» تعني اختبارات بردود المنصة المزيّفة في مساحتين. «حي» تعني ربطًا حقيقيًا رُئي في المنتج، وهو غير موجود لأي مصدر ما عدا النموذج.

| المصدر | الحالة | تدخله المساحة (اعتماد المساحة) | مزيّفة (اختبارات موجودة) | حي |
|---|---|---|---|---|
| `meta` | AWAITING_CREDENTIALS | موافقة الحساب (`access_token`) ثم اختيار الصفحات والنماذج | `MetaLeadgenDeliveryTest`، `ConnectingAMetaAccountTest` | لا |
| `tiktok` | AWAITING_CREDENTIALS | موافقة الحساب (`access_token`) و`advertiser_id` | `PlatformOAuthAppsTest`، `IntegrationAppsAndCapabilitiesTest` | لا |
| `snapchat` | AWAITING_CREDENTIALS | موافقة الحساب و`ad_account_id`؛ العملاء يصلون بويبهوك موقّع لكل نموذج، لا سحب | `SnapchatLeadWebhookTest` | لا |
| `linkedin` | AWAITING_CREDENTIALS | موافقة الحساب (`access_token`) و`account_id` | `LinkedInLeadSyncTest`، `LinkedInLeadNotificationTest` | لا |
| `google_ads` | AWAITING_CREDENTIALS | موافقة الحساب؛ العملاء بويبهوك عام بمفتاح `google_key`؛ سحب العملاء غير مفعّل | `WebhookReadinessTest` | لا |
| `x` | AWAITING_CREDENTIALS | مفتاحا التطبيق `consumer_key` و`consumer_secret` من لوحة المنصة (الجدول 1)، وموافقة الحساب تُنتج زوج الوصول (`access_token`، `access_token_secret`)، و`account_id`؛ العملاء بتصدير غير متزامن | `XLeadExportTest` | لا |
| `whatsapp` | IMPLEMENTED_NOT_VERIFIED | `phone_number_id` ثم إما Meta (`access_token`، `verify_token`، `app_secret`) أو WSLA (`wsla_token`)؛ لكل مساحة رقمها | `WhatsappMessagingTest`، `WhatsappSecurityTest`، `WslaWhatsappTest` | لا |
| `email` | IMPLEMENTED_NOT_VERIFIED | صندوق مساحتك بموافقة Gmail أو Outlook، أو عنوان استقبال المنصة (المنصة تضبط `EMAIL_INBOUND_DOMAIN` و`EMAIL_INBOUND_SECRET` في الخادم) | `InboundEmailFirstResponseTest` | لا |
| `website` | IMPLEMENTED_NOT_VERIFIED | لا شيء: نشر الصفحة. النموذج وحده `VERIFIED` (5 نوفمبر) | `LandingSubmitPipelineTest`، `LandingToRevenueAcceptanceTest` | نعم، النموذج |
| `external_crm` | IMPLEMENTED_NOT_VERIFIED | رابط الويبهوك وسره يظهران مرة واحدة؛ التوقيع بالطابع الزمني اختياري | `ExternalCrmInboundTest`، `WebhookSigningTest` | لا |
| `api_key` | IMPLEMENTED_NOT_VERIFIED | مفتاح بصلاحية `leads:write` يُنشأ من المساحة ويظهر مرة | `NonAdSourcesTest` | لا |
| `qr` | IMPLEMENTED_NOT_VERIFIED | لا شيء: رابط ذكي أو QR يُنشأ من المساحة | `NonAdSourcesTest` | لا |

مصادر خارج مصفوفة القدرات (لا مفتاح منصة لها، فلا اختبار حالة آلي):

| المصدر | تدخله المساحة | مزيّفة | حي |
|---|---|---|---|
| ويبهوك عام / CRM خارجي | الرابط والسر يُعرضان مرة واحدة عند الإنشاء؛ التوقيع بالطابع الزمني اختياري (`docs/redesign/M3_WEBHOOK_SIGNING.md`) | `WebhookReadinessTest`، `WebhookSigningTest`، `ExternalCrmInboundTest` | لا |
| Google Sheets | موافقة الحساب (`access_token`) ثم اختيار الملف والعمود؛ مفاتيح المالك في الجدول 1 | `ASheetIsALeadSourceTest`، `AnyLeadSheetMapsItselfTest`، `ASheetRowBecomesRevenueTest` | لا |
| CSV | رفع الملف: لا شيء يدخله المالك | `CsvImportTest` | لا |
| GitHub | سر الويبهوك لكل مستودع، يخص المساحة | `GitHubTellsUsWhatHappenedTest` | لا |

## 3) ما لا يفعله أحد غير المالك

- إدخال المفاتيح في الجدول 1 وتسجيل عناوين العودة في كل منصة (الأرقام والعناوين تظهر في لوحة المنصة، لا هنا).
- كلمة سر بريد المنصة (`MAIL_PASSWORD`) على الخادم.
- أي أمر على الخادم، ووجهة النسخ الاحتياطي خارجه.

## 4) ما يتغير حين تُدخل المفاتيح

كل منصة في الجدول 2 بحالة `AWAITING_CREDENTIALS` تنتقل إلى `IMPLEMENTED_NOT_VERIFIED` عند اكتمال مفاتيحها (`/integrations/capabilities` يقرأ ذلك مباشرة). لا تصير `LIVE_VERIFIED` قبل ربط حقيقي ونتيجة مرئية في المنتج.

## 5) جرد كل مصدر: ربط، استقبال، مزامنة، استيراد، مطابقة، أخطاء

من مصفوفة القدرات في الكود (`IntegrationCapabilities`). «لا» تعني أن المنصة لا تتيحه أو أنه غير مبني، وسببه يظهر في المصفوفة. المطابقة واحدة لكل المصادر: رقم الجوال بصيغه الخمس يُطبَّع لمفتاح واحد (`LeadIngestionService`)، وتكرار نفس العميل يعيد التفاعل ولا يخلق صفًا ثانيًا.

| المصدر | ربط | استقبال | مزامنة | استيراد تاريخي | أخطاء |
|---|---|---|---|---|---|
| Meta | موافقة OAuth | ويبهوك leadgen موقّع | سحب دوري | نعم | حالة «أعد الربط»، تراجع، سجل السحب |
| TikTok | موافقة OAuth | لا (المنصة لا تدفع) | سحب دوري | نعم | كما فوق |
| Snapchat | موافقة OAuth | ويبهوك موقّع لكل نموذج | لا سحب | لا | عدّاد رفض التوقيع، عتبة التوقف |
| Google Ads | موافقة OAuth | ويبهوك عام بمفتاح | لا سحب (اختياري ينتظر #1062) | لا | سجل الويبهوك، عتبة التوقف |
| LinkedIn | موافقة OAuth | لا (يُسحب) | سحب دوري | نعم | حالة «أعد الربط»، سجل السحب |
| X | موافقة OAuth 1.0a | لا | سحب بتصدير غير متزامن | لا | سجل السحب |
| واتساب | رمز لكل مساحة | ويبهوك موقّع | لا | لا | عدّاد الرفض، عتبة التوقف |
| بريد الردود | عنوان أو صندوق | ويبهوك الاستقبال | لا | لا | عدّاد الرفض على مستوى المنصة |
| النموذج / الويبهوك العام | رابط وسر | استقبال مباشر | لا | CSV | عدّاد الرفض، عتبة التوقف |

عتبة توقف المصدر: لكل مصدر مدفوع (يصله دفعًا) رقمه من المالك بضغطة (تلقائي، 6، 12 ساعة، يوم، 3، 7، 14 يوم) على بطاقته؛ التلقائي يقيس معدل وصوله ثم افتراض نوعه. المصدر المسحوب يتأخر بجدول سحبه ولا عتبة صمت له. الحفظ يلمس هذا المفتاح فقط من إعداد المصدر (`PATCH /integrations/{id}/silence`)، واختباره `SourceSilenceSettingTest` بمساحتين.

## 6) خطوات التفعيل والحالة لكل مصدر، بالتفصيل

أسماء فقط، لا قيم أسرار في أي ملف. الحالة بكلمات CLAUDE.md. لا شيء هنا `LIVE_VERIFIED`.

| المصدر | ما يلزم (أسماء) | أين يُدخل | خطوة التفعيل | الحالة |
|---|---|---|---|---|
| Meta | تطبيق Meta: معرّف التطبيق وسرّه؛ صلاحيات `ads_read` و`leads_retrieval` و`pages_*`؛ مراجعة وصول متقدم | لوحة المنصة | تسجيل التطبيق، إدخال المعرّف والسر، ثم ربط الحساب من مساحة العميل | AWAITING_CREDENTIALS / BLOCKED_EXTERNAL (مراجعة) |
| TikTok | تطبيق Business API: معرّف وسر؛ موافقة التطبيق | لوحة المنصة | نفسه | AWAITING_CREDENTIALS / BLOCKED_EXTERNAL |
| Snapchat | تطبيق Marketing API: معرّف وسر | لوحة المنصة | نفسه، ثم تسجيل ويبهوك النموذج. المنصة ترسل فقط ولا تسرد العملاء، فلا استدراك لما فات أثناء التوقف. الفجوة تظهر صمتًا بعتبة قابلة للضبط لكل مصدر (`silent_after_hours`، الافتراضي 24 إلى 72 ساعة). خطوة المالك عند ظهور الصمت: افتح نموذج Snapchat وتأكد أن الويبهوك فعّال، ثم صدّر عملاء الفترة من لوحة Snapchat وارفعهم CSV (يطابق بالجوال بلا تكرار) | AWAITING_CREDENTIALS |
| Google Ads | Developer token، عميل OAuth (معرّف وسر) | لوحة المنصة | موافقة Google على الـtoken ثم الربط. نموذج العميل يصل بـ`user_column_data` (#1004). تفاصيل الأداء (جغرافيا ومواضع وأجهزة وفيديو) من مزامنة الحملات (#1013) | BLOCKED_EXTERNAL |
| LinkedIn | تطبيق Marketing Developer Platform؛ `r_ads` و`r_ads_reporting` و`r_ads_leadgen_automation` | لوحة المنصة | موافقة المنصة ثم الربط | BLOCKED_EXTERNAL |
| X | تطبيق Ads API (مفتاح وسر OAuth 1.0a) + موافقة وصول | لوحة المنصة | موافقة الوصول ثم موافقة كل مساحة. للسجل التاريخي (#1017): الإعداد `x_history_from` (تاريخ) على تكامل X في مساحة اختبار معزولة ببيانات اصطناعية فقط؛ يُقرأ على نوافذ 30 يومًا، نافذة كل جولة | BLOCKED_EXTERNAL / IMPLEMENTED_NOT_VERIFIED (السجل) |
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
| واتساب الوارد والبريد الوارد (قرار) | لا مفاتيح | المساحة | قرر: هل رقم مجهول يراسل يصير عميلًا؟ اليوم لا (عمدًا). وهل يظهر صمت القناتين على لوحة صحة المزامنة؟ التفاصيل في M3_NON_AD_SOURCES_EVIDENCE.md | BLOCKED_EXTERNAL (قرار المالك) |
| جوجل أدس: سحب نماذج العملاء (استدراك) | Developer token موافَق عليه، معرّف العميل (Customer ID)، OAuth (`client_id` و`client_secret` و`refresh_token`) | لوحة المنصة + المساحة | بعد الموافقة: قرار بتفعيل سحب `lead_form_submission_data` لكل تكامل (يلزم عقد `pullsLeadsFor` أولًا، التفاصيل في M3_CONNECTOR_CAPABILITIES §9) | AWAITING_CREDENTIALS |
| ميتا ولينكدن: نافذة إعادة التسليم | لا مفاتيح | — | لا شيء مطلوب: إعادة التسليم القديمة خاملة بمعرف الليد (مثبت باختبار)، ونافذة العمر قد تُسقط ليدًا متأخرًا فلم تُبنَ | قرار موثّق |
| واتساب والبريد الواردان: عتبة الصمت (#1035) | لا مفاتيح | إعدادات المساحة، تبويب العملاء (خيارات بنقرة) | اختيار تلقائي أو 12/24/48 ساعة أو 7/14 يومًا لكل قناة؛ قناة لم تُستخدم أبدًا تظهر «—» ولا تُعدّ صامتة | IMPLEMENTED_NOT_VERIFIED |
| شيت: صمت «لا عملاء جدد» (#1038) | لا مفاتيح إضافية | رقم `silent_after_hours` على المصدر | اترك التلقائي أو حدد ساعات لورقة بطيئة بطبيعتها | IMPLEMENTED_NOT_VERIFIED |
| البريد الوارد: رفض سرّ المسار (#1069) | `services.email_inbound.secret` (على الخادم) | الخادم فقط | يظهر العدّ عند المالك في صحة الخدمات، لا في لوحة أي مساحة (السرّ واحد للمنصة)؛ ارتفاعه يعني سرّ خاطئ عند المزود | IMPLEMENTED_NOT_VERIFIED |
| نماذج الموقع: رقم مالك لكل نموذج | لا مفاتيح | المساحة | بعد دمج #967 وبناء الميزة؛ اليوم العتبة للنوع كله | BLOCKED_EXTERNAL (ينتظر دمج) |
| ماذا تُظهر بطاقة المصدر (حقيقة الحالة) | لا مفاتيح | لوحة التكاملات | بلا مفاتيح: «يحتاج إعدادًا» لا «متصل»؛ توكن مرفوض: «أعد الربط» بالأحمر؛ مربوط ولم يصل أو يُسحب شيء: «لم يصل شيء» بنقطة تحذير لا خضراء؛ الأخضر فقط بعد وصول فعلي أو سحب ناجح | IMPLEMENTED_NOT_VERIFIED |

### ملاحظات
- عتبة «ساكت» لمصادر الدفع ليست رقمًا ثابتًا: `SilenceThreshold` (رقم المالك لكل مصدر، ثم معدل الوصول، ثم افتراضي النوع).
- مراجعة كل مصدر (ربط، استقبال، مزامنة، استدراك، مطابقة، أخطاء) في `M3_CONNECTOR_CAPABILITIES.md`؛ لا يُعدّ موصل أو شاشة دليل نجاح.
